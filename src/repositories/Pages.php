<?php

declare(strict_types=1);

/**
 * Admin-editable pages (front page, imprint, privacy) per language. Rows the
 * admin saves get source 'admin', so a newer instance seed never overwrites
 * them (see sync_seed()). Reading for display: page_content() in content.php.
 */
final class Pages
{
    /** The pages an admin can edit, in display order. */
    public const EDITABLE = ['front', 'imprint', 'privacy'];

    /** Characters; the columns are VARCHAR(200), MEDIUMTEXT and VARCHAR(300). */
    public const TITLE_MAX = 200;
    public const BODY_MAX = 100000;
    public const META_MAX = 300;

    /** ['title', 'body', 'meta_description', 'source'] of one page in one language, or null. */
    public static function find(string $pageKey, string $locale): ?array
    {
        $stmt = db()->prepare('SELECT title, body, meta_description, source FROM page_translations
            WHERE page_key = ? AND locale = ?');
        $stmt->execute([$pageKey, $locale]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }
        return [
            'title' => (string) $row['title'],
            'body' => (string) $row['body'],
            'meta_description' => (string) $row['meta_description'],
            'source' => (string) $row['source'],
        ];
    }

    /** Create or replace one page in one language (values already validated). */
    public static function save(string $pageKey, string $locale, string $title, string $body, string $metaDescription): void
    {
        if (!in_array($pageKey, self::EDITABLE, true)) {
            throw new InvalidArgumentException('Unknown page: ' . $pageKey);
        }
        $now = db_now();
        db()->prepare('INSERT IGNORE INTO pages (page_key, created_at) VALUES (?, ?)')->execute([$pageKey, $now]);
        // Portable upsert (MySQL and MariaDB): no row alias, no VALUES().
        db()->prepare("INSERT INTO page_translations (page_key, locale, title, body, meta_description, source, updated_at)
                VALUES (?, ?, ?, ?, ?, 'admin', ?)
            ON DUPLICATE KEY UPDATE title = ?, body = ?, meta_description = ?, source = 'admin', updated_at = ?")
            ->execute([$pageKey, $locale, $title, $body, $metaDescription, $now, $title, $body, $metaDescription, $now]);
    }
}
