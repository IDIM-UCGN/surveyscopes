<?php

declare(strict_types=1);

/**
 * The pages of a survey and their titles per locale (not to be confused with Pages, the
 * site's own pages). Every survey has at least one page; its questions sit on pages. A page
 * with questions cannot be deleted, and neither can the last page of a survey.
 */
final class SurveyPages
{
    /** Characters; survey_page_translations.title is VARCHAR(250), intro TEXT. */
    public const TITLE_MAX = 250;
    public const INTRO_MAX = 2000;
    public const POSITION_MAX = 9999;

    /** The pages of a survey in order: ['id', 'position', 'import_key', 'question_count', 'titles' => [locale => title], 'intros' => [locale => text]]. */
    public static function listForSurvey(int $surveyId): array
    {
        $stmt = db()->prepare('SELECT p.id, p.position, p.import_key,
                (SELECT COUNT(*) FROM questions q WHERE q.page_id = p.id) AS question_count
            FROM survey_pages p WHERE p.survey_id = ? ORDER BY p.position ASC, p.id ASC');
        $stmt->execute([$surveyId]);
        $pages = [];
        foreach ($stmt->fetchAll() as $row) {
            $pages[(int) $row['id']] = [
                'id' => (int) $row['id'],
                'position' => (int) $row['position'],
                'import_key' => $row['import_key'] === null ? null : (string) $row['import_key'],
                'question_count' => (int) $row['question_count'],
                'titles' => [],
                'intros' => [],
            ];
        }
        if ($pages !== []) {
            $texts = db()->prepare('SELECT t.page_id, t.locale, t.title, t.intro FROM survey_page_translations t
                JOIN survey_pages p ON p.id = t.page_id WHERE p.survey_id = ? ORDER BY t.locale');
            $texts->execute([$surveyId]);
            foreach ($texts->fetchAll() as $row) {
                $pages[(int) $row['page_id']]['titles'][(string) $row['locale']] = (string) $row['title'];
                if ($row['intro'] !== null && $row['intro'] !== '') {
                    $pages[(int) $row['page_id']]['intros'][(string) $row['locale']] = (string) $row['intro'];
                }
            }
        }
        return array_values($pages);
    }

    /** One page of the survey, or null. */
    public static function find(int $id, int $surveyId): ?array
    {
        foreach (self::listForSurvey($surveyId) as $page) {
            if ($page['id'] === $id) {
                return $page;
            }
        }
        return null;
    }

    /** The id of the first page; a survey without any page (it should not exist) gets one. */
    public static function firstId(int $surveyId): int
    {
        $stmt = db()->prepare('SELECT id FROM survey_pages WHERE survey_id = ? ORDER BY position ASC, id ASC LIMIT 1');
        $stmt->execute([$surveyId]);
        $id = $stmt->fetchColumn();
        return $id !== false ? (int) $id : self::create($surveyId, 1);
    }

    /** The position after the last page. */
    public static function nextPosition(int $surveyId): int
    {
        $stmt = db()->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM survey_pages WHERE survey_id = ?');
        $stmt->execute([$surveyId]);
        return min(self::POSITION_MAX, (int) $stmt->fetchColumn());
    }

    /** Add a page (no title yet); returns its id. $importKey is for the import tool only. */
    public static function create(int $surveyId, int $position, ?string $importKey = null): int
    {
        $now = db_now();
        db()->prepare('INSERT INTO survey_pages (survey_id, position, import_key, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$surveyId, max(0, min(self::POSITION_MAX, $position)), $importKey, $now, $now]);
        return (int) db()->lastInsertId();
    }

    /** Move a page; false if it is not a page of the survey. */
    public static function setPosition(int $id, int $surveyId, int $position): bool
    {
        $stmt = db()->prepare('UPDATE survey_pages SET position = ?, updated_at = ? WHERE id = ? AND survey_id = ?');
        $stmt->execute([max(0, min(self::POSITION_MAX, $position)), db_now(), $id, $surveyId]);
        return self::find($id, $surveyId) !== null;
    }

    /** Create or replace the title (and optional intro) in one locale; $title cleaned and not empty. */
    public static function saveTranslation(int $pageId, string $locale, string $title, ?string $intro): void
    {
        $now = db_now();
        db()->prepare('INSERT INTO survey_page_translations (page_id, locale, title, intro, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE title = ?, intro = ?, updated_at = ?')
            ->execute([$pageId, $locale, $title, $intro, $now, $now, $title, $intro, $now]);
    }

    public static function deleteTranslation(int $pageId, string $locale): void
    {
        db()->prepare('DELETE FROM survey_page_translations WHERE page_id = ? AND locale = ?')->execute([$pageId, $locale]);
    }

    /**
     * Delete a page of the survey. Returns false, changing nothing, if it has questions, is the last
     * page of the survey, or does not belong to the survey. The survey row is locked so two
     * requests cannot delete the last two pages together.
     */
    public static function delete(int $id, int $surveyId): bool
    {
        $own = !db()->inTransaction();
        if ($own) {
            db()->beginTransaction();
        }
        try {
            $lock = db()->prepare('SELECT id FROM surveys WHERE id = ? FOR UPDATE');
            $lock->execute([$surveyId]);
            $deleted = false;
            if ($lock->fetchColumn() !== false && count(self::listForSurvey($surveyId)) > 1) {
                $stmt = db()->prepare('DELETE FROM survey_pages WHERE id = ? AND survey_id = ?
                    AND NOT EXISTS (SELECT 1 FROM questions q WHERE q.page_id = survey_pages.id)');
                $stmt->execute([$id, $surveyId]);
                $deleted = $stmt->rowCount() === 1;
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
}
