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

    /** Set the import key of a page (import tool only). */
    public static function setImportKey(int $pageId, ?string $importKey): void
    {
        db()->prepare('UPDATE survey_pages SET import_key = ? WHERE id = ?')->execute([$importKey, $pageId]);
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
     * Run $fn in a transaction (this one, or a new one) that holds the lock of the survey row, the lock
     * Responses::submit() takes too. Every edit that reads the order of the questions and then
     * rewrites it (page breaks, moving a question, deleting one) goes through here, so two requests
     * cannot work from each other's stale picture. Null if the survey does not exist.
     */
    public static function locked(int $surveyId, callable $fn): mixed
    {
        $own = !db()->inTransaction();
        if ($own) {
            db()->beginTransaction();
        }
        try {
            $lock = db()->prepare('SELECT id FROM surveys WHERE id = ? FOR UPDATE');
            $lock->execute([$surveyId]);
            $result = $lock->fetchColumn() !== false ? $fn() : null;
            if ($own) {
                db()->commit();
            }
            return $result;
        } catch (Throwable $e) {
            if ($own && db()->inTransaction()) {
                db()->rollBack();
            }
            throw $e;
        }
    }

    /**
     * The structure of the survey as the editor shows it: a list of ['id' => page id, 'questions' =>
     * [question ids in order]], pages in order, empty pages included. Read it inside locked().
     */
    public static function layout(int $surveyId): array
    {
        $pages = db()->prepare('SELECT id FROM survey_pages WHERE survey_id = ? ORDER BY position ASC, id ASC');
        $pages->execute([$surveyId]);
        $layout = [];
        foreach ($pages->fetchAll(PDO::FETCH_COLUMN) as $pageId) {
            $layout[(int) $pageId] = ['id' => (int) $pageId, 'questions' => []];
        }
        $questions = db()->prepare('SELECT q.id, q.page_id FROM questions q JOIN survey_pages p ON p.id = q.page_id
            WHERE q.survey_id = ? ORDER BY p.position ASC, p.id ASC, q.position ASC, q.id ASC');
        $questions->execute([$surveyId]);
        foreach ($questions->fetchAll() as $row) {
            $layout[(int) $row['page_id']]['questions'][] = (int) $row['id'];
        }
        return array_values($layout);
    }

    /**
     * Make the survey look like $layout (the shape layout() returns): pages numbered 1..n in that
     * order, each question on its page and numbered 1..n there; rows that already match are not
     * written. Pages that exist but are not in $layout are deleted, after their questions have moved
     * out (a page that still has questions is never deleted, that would cascade: it throws). Only
     * page_id and position of a question are written, never its wording or required flag, so no
     * answer changes meaning. Call inside locked(); new pages must exist already. Throws RuleOrderException (after
     * writing: let the transaction roll back) if a rule would then have its source on the page of its target or after it.
     */
    public static function apply(int $surveyId, array $layout): void
    {
        $now = db_now();
        $pages = db()->prepare('SELECT id, position FROM survey_pages WHERE survey_id = ?');
        $pages->execute([$surveyId]);
        $pagePositions = array_map('intval', $pages->fetchAll(PDO::FETCH_KEY_PAIR));
        $questions = db()->prepare('SELECT id, page_id, position FROM questions WHERE survey_id = ?');
        $questions->execute([$surveyId]);
        $current = [];
        foreach ($questions->fetchAll() as $row) {
            $current[(int) $row['id']] = [(int) $row['page_id'], (int) $row['position']];
        }
        $setPage = db()->prepare('UPDATE survey_pages SET position = ?, updated_at = ? WHERE id = ? AND survey_id = ?');
        $setQuestion = db()->prepare('UPDATE questions SET page_id = ?, position = ?, updated_at = ? WHERE id = ? AND survey_id = ?');
        $kept = [];
        foreach ($layout as $i => $page) {
            $kept[] = $page['id'];
            if (!isset($pagePositions[$page['id']])) {
                throw new InvalidArgumentException('The page does not belong to the survey.');
            }
            if ($pagePositions[$page['id']] !== min(self::POSITION_MAX, $i + 1)) {
                $setPage->execute([min(self::POSITION_MAX, $i + 1), $now, $page['id'], $surveyId]);
            }
            foreach ($page['questions'] as $j => $questionId) {
                if (!isset($current[$questionId])) {
                    throw new InvalidArgumentException('The question does not belong to the survey.');
                }
                $want = [$page['id'], min(Questions::POSITION_MAX, $j + 1)];
                if ($current[$questionId] !== $want) {
                    $setQuestion->execute([$want[0], $want[1], $now, $questionId, $surveyId]);
                }
            }
        }
        $drop = db()->prepare('DELETE FROM survey_pages WHERE id = ? AND survey_id = ?
            AND NOT EXISTS (SELECT 1 FROM questions q WHERE q.page_id = survey_pages.id)');
        foreach (array_diff(array_keys($pagePositions), $kept) as $pageId) {
            $drop->execute([$pageId, $surveyId]);
            if ($drop->rowCount() !== 1) {
                throw new RuntimeException('A page that still has questions cannot be removed.');
            }
        }
        // every change of the order of pages and questions ends here: a rule must still look at an earlier page
        // (RuleOrderException; the caller's lock rolls the whole change back)
        SurveyRules::assertOrder($surveyId);
    }

    /**
     * Start a new page after the question: the questions behind it on its page move to a new page
     * that follows it. Returns the id of the new page, or null (changing nothing) if the question
     * is not in the survey or is the last one of its page (a break there would make an empty page).
     */
    public static function insertBreakAfter(int $surveyId, int $questionId): ?int
    {
        $result = self::locked($surveyId, static function () use ($surveyId, $questionId): ?int {
            $layout = self::layout($surveyId);
            foreach ($layout as $i => $page) {
                $k = array_search($questionId, $page['questions'], true);
                if ($k === false) {
                    continue;
                }
                if ($k === count($page['questions']) - 1) {
                    return null;
                }
                $new = self::create($surveyId, 0);
                $tail = array_splice($layout[$i]['questions'], $k + 1);
                array_splice($layout, $i + 1, 0, [['id' => $new, 'questions' => $tail]]);
                self::apply($surveyId, $layout);
                return $new;
            }
            return null;
        });
        return is_int($result) ? $result : null;
    }

    /**
     * Remove the break above a page: its questions join the end of the previous page and the page,
     * with its title and intro, is gone. False, changing nothing, for the first page (it has no break
     * above it, so a survey always keeps its first page) or a page that is not the survey's.
     * RuleException if the page has conditions (they would be lost) or RuleOrderException if the merge breaks a rule's order.
     */
    public static function removeBreak(int $surveyId, int $pageId): bool
    {
        return self::locked($surveyId, static function () use ($surveyId, $pageId): bool {
            $layout = self::layout($surveyId);
            $at = array_search($pageId, array_column($layout, 'id'), true);
            if ($at === false || $at === 0) {
                return false;
            }
            if (SurveyRules::forTarget(SurveyRules::listForSurvey($surveyId), 'page', $pageId) !== []) {
                // the page goes, and its conditions with it: its questions would silently apply to everybody
                throw new RuleException('survey.rule_break_in_use');
            }
            $layout[$at - 1]['questions'] = array_merge($layout[$at - 1]['questions'], $layout[$at]['questions']);
            array_splice($layout, $at, 1);
            self::apply($surveyId, $layout);
            return true;
        }) === true;
    }

    /** Delete the pages without questions, except that a survey keeps at least one page. */
    public static function dropEmpty(int $surveyId): void
    {
        self::locked($surveyId, static function () use ($surveyId): void {
            $layout = self::layout($surveyId);
            $keep = array_values(array_filter($layout, static fn (array $p): bool => $p['questions'] !== []));
            if ($keep === [] && $layout !== []) {
                $keep = [$layout[0]];
            }
            if (count($keep) < count($layout)) {
                self::apply($surveyId, $keep);
            }
        });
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
