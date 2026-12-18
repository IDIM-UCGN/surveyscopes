<?php

declare(strict_types=1);

/**
 * Surveys and their translations (title, description per locale). A survey
 * always has a translation in its default locale; others are optional and
 * fall back to it. The slug is made here and never changed.
 */
final class Surveys
{
    public const STATUSES = ['draft', 'open', 'closed'];
    public const MODES = ['anonymous', 'identified'];

    /** Characters; title is VARCHAR(200), description TEXT. */
    public const TITLE_MAX = 200;
    public const DESCRIPTION_MAX = 2000;

    /**
     * Create a draft survey with its title in the default locale; returns the id.
     * $title must be cleaned (survey_clean_line()). An identified survey cannot be public.
     */
    public static function create(string $defaultLocale, string $title, string $mode, bool $isPublic, int $createdBy): int
    {
        self::assertMode($mode, $isPublic);
        $now = db_now();
        $own = !db()->inTransaction();
        if ($own) {
            db()->beginTransaction();
        }
        try {
            // 128 random bits: the link cannot be guessed, whether the survey is listed or not
            db()->prepare("INSERT INTO surveys (slug, default_locale, status, answer_mode, is_public, created_by, created_at, updated_at)
                VALUES (?, ?, 'draft', ?, ?, ?, ?, ?)")
                ->execute([bin2hex(random_bytes(16)), $defaultLocale, $mode, $isPublic ? 1 : 0, $createdBy, $now, $now]);
            $id = (int) db()->lastInsertId();
            self::saveTranslation($id, $defaultLocale, $title, null);
            SurveyPages::create($id, 1); // every survey has a first page
            if ($own) {
                db()->commit();
            }
            return $id;
        } catch (Throwable $e) {
            if ($own && db()->inTransaction()) {
                db()->rollBack();
            }
            throw $e;
        }
    }

    /** One survey with 'response_count', or null. */
    public static function find(int $id): ?array
    {
        $stmt = db()->prepare(self::SELECT . ' WHERE s.id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return is_array($row) ? self::cast($row) : null;
    }

    public static function findBySlug(string $slug): ?array
    {
        $stmt = db()->prepare(self::SELECT . ' WHERE s.slug = ?');
        $stmt->execute([$slug]);
        $row = $stmt->fetch();
        return is_array($row) ? self::cast($row) : null;
    }

    /** All surveys, newest first, with 'title' (default locale) and 'response_count'. */
    public static function listAll(): array
    {
        $stmt = db()->query('SELECT s.id, s.slug, s.default_locale, s.status, s.answer_mode, s.is_public, s.answer_mode_locked_at,
                s.created_by, s.created_at, t.title,
                (SELECT COUNT(*) FROM responses r WHERE r.survey_id = s.id) AS response_count
            FROM surveys s LEFT JOIN survey_translations t ON t.survey_id = s.id AND t.locale = s.default_locale
            ORDER BY s.id DESC');
        return array_map(self::cast(...), $stmt->fetchAll());
    }

    /**
     * Surveys whose slug or any translated title contains $term (case-insensitive), newest first:
     * ['total' => all matches, 'items' => up to $limit rows with id, slug, status, title (default locale)].
     */
    public static function search(string $term, int $limit = 8): array
    {
        $term = mb_substr(trim($term), 0, 100, 'UTF-8');
        if ($term === '') {
            return ['total' => 0, 'items' => []];
        }
        // Slugs are ASCII (an ascii column): comparing one with a pattern that has other characters is a
        // collation error, and could not match anyway, so only an ASCII term looks at the slug.
        $where = " WHERE EXISTS (SELECT 1 FROM survey_translations x WHERE x.survey_id = s.id AND x.title LIKE ? ESCAPE '!')";
        $params = [db_like_contains($term)];
        if (preg_match('/\A[\x20-\x7e]+\z/', $term) === 1) {
            $where = " WHERE s.slug LIKE ? ESCAPE '!' OR EXISTS (SELECT 1 FROM survey_translations x WHERE x.survey_id = s.id AND x.title LIKE ? ESCAPE '!')";
            $params = [db_like_contains(strtolower($term)), db_like_contains($term)];
        }
        $count = db()->prepare('SELECT COUNT(*) FROM surveys s' . $where);
        $count->execute($params);
        $stmt = db()->prepare('SELECT s.id, s.slug, s.status, t.title FROM surveys s
            LEFT JOIN survey_translations t ON t.survey_id = s.id AND t.locale = s.default_locale'
            . $where . ' ORDER BY s.id DESC LIMIT ' . max(1, $limit));
        $stmt->execute($params);
        return ['total' => (int) $count->fetchColumn(), 'items' => $stmt->fetchAll()];
    }

    /**
     * Open, public surveys for the public list: slug, title, description and
     * 'fallback' (true if there is no translation in $locale, so the default
     * locale's text is shown; then 'locale' is that locale).
     */
    public static function listPublic(string $locale): array
    {
        $stmt = db()->prepare("SELECT s.slug, s.default_locale,
                COALESCE(tl.title, td.title) AS title,
                CASE WHEN tl.id IS NULL THEN td.description ELSE tl.description END AS description,
                (tl.id IS NULL) AS fallback
            FROM surveys s
            LEFT JOIN survey_translations tl ON tl.survey_id = s.id AND tl.locale = ?
            LEFT JOIN survey_translations td ON td.survey_id = s.id AND td.locale = s.default_locale
            WHERE s.status = 'open' AND s.is_public = 1
            ORDER BY s.id DESC");
        $stmt->execute([$locale]);
        return array_map(static fn (array $r): array => [
            'slug' => (string) $r['slug'],
            'title' => (string) $r['title'],
            'description' => (string) ($r['description'] ?? ''),
            'fallback' => (int) $r['fallback'] === 1,
            'locale' => (string) $r['default_locale'],
        ], $stmt->fetchAll());
    }

    public static function setStatus(int $id, string $status): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Unknown status: ' . $status);
        }
        db()->prepare('UPDATE surveys SET status = ?, updated_at = ? WHERE id = ?')->execute([$status, db_now(), $id]);
    }

    /**
     * Change answer mode, visibility and the invited-only limit, at any time, also after
     * responses exist. Responses already stored keep how they were collected. assertMode()
     * and the table's CHECKs keep an identified survey from being public and an anonymous
     * one from being invited-only (an anonymous survey always stores invited_only = 0). A
     * response being written at the same moment is serialized by the survey row lock (see
     * Responses::submit()).
     */
    public static function setAccess(int $id, string $mode, bool $isPublic, bool $invitedOnly = false): void
    {
        self::assertMode($mode, $isPublic);
        db()->prepare('UPDATE surveys SET answer_mode = ?, is_public = ?, invited_only = ?, updated_at = ? WHERE id = ?')
            ->execute([$mode, $isPublic ? 1 : 0, $mode === 'identified' && $invitedOnly ? 1 : 0, db_now(), $id]);
    }

    /**
     * Delete a survey that has no responses (its questions and translations go with it).
     * Returns false, changing nothing, if responses exist or the id is unknown. The survey
     * row is locked first; submitting a response locks it too, so the two cannot overlap.
     */
    public static function deleteWithoutResponses(int $id): bool
    {
        $own = !db()->inTransaction();
        if ($own) {
            db()->beginTransaction();
        }
        try {
            $stmt = db()->prepare('SELECT id FROM surveys WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $deleted = false;
            if ($stmt->fetchColumn() !== false) {
                $count = db()->prepare('SELECT COUNT(*) FROM responses WHERE survey_id = ?');
                $count->execute([$id]);
                if ((int) $count->fetchColumn() === 0) {
                    // the rules first: a rule refuses the deletion of its source question, which the cascade from the survey would try
                    db()->prepare('DELETE FROM survey_rules WHERE survey_id = ?')->execute([$id]);
                    db()->prepare('DELETE FROM surveys WHERE id = ?')->execute([$id]);
                    $deleted = true;
                }
            }
            if ($own) {
                db()->commit();
            }
            return $deleted;
        } catch (Throwable $e) {
            if ($own && db()->inTransaction()) {
                db()->rollBack();
            }
            throw $e;
        }
    }

    /** ['de' => ['title' => ..., 'description' => ...], ...] */
    public static function translations(int $id): array
    {
        $stmt = db()->prepare('SELECT locale, title, description FROM survey_translations WHERE survey_id = ? ORDER BY locale');
        $stmt->execute([$id]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(string) $row['locale']] = ['title' => (string) $row['title'], 'description' => (string) ($row['description'] ?? '')];
        }
        return $out;
    }

    /** Create or replace one translation (values cleaned by the caller; empty description = NULL). */
    public static function saveTranslation(int $id, string $locale, string $title, ?string $description): void
    {
        $now = db_now();
        // Portable upsert (MySQL and MariaDB): no row alias, no VALUES().
        db()->prepare('INSERT INTO survey_translations (survey_id, locale, title, description, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE title = ?, description = ?, updated_at = ?')
            ->execute([$id, $locale, $title, $description, $now, $now, $title, $description, $now]);
        db()->prepare('UPDATE surveys SET updated_at = ? WHERE id = ?')->execute([$now, $id]);
    }

    /** Remove a translation; the default locale's cannot be removed (returns false). */
    public static function deleteTranslation(int $id, string $locale): bool
    {
        $stmt = db()->prepare('DELETE FROM survey_translations WHERE survey_id = ? AND locale = ?
            AND locale <> (SELECT default_locale FROM surveys WHERE id = ?)');
        $stmt->execute([$id, $locale, $id]);
        return $stmt->rowCount() === 1;
    }

    private const SELECT = 'SELECT s.id, s.slug, s.default_locale, s.status, s.answer_mode, s.is_public, s.invited_only, s.answer_mode_locked_at,
            s.created_by, s.created_at, s.updated_at,
            (SELECT COUNT(*) FROM responses r WHERE r.survey_id = s.id) AS response_count
        FROM surveys s';

    private static function assertMode(string $mode, bool $isPublic): void
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('Unknown answer mode: ' . $mode);
        }
        if ($mode === 'identified' && $isPublic) {
            throw new InvalidArgumentException('An identified survey cannot be public.');
        }
    }

    private static function cast(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['created_by'] = (int) $row['created_by'];
        $row['is_public'] = (int) $row['is_public'] === 1;
        $row['invited_only'] = (int) ($row['invited_only'] ?? 0) === 1;
        $row['response_count'] = (int) ($row['response_count'] ?? 0);
        return $row;
    }
}
