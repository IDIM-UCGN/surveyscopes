<?php

declare(strict_types=1);

/**
 * Writing instance settings (reading: setting() in content.php). Values are
 * stored as JSON with source 'admin', so a newer instance seed never
 * overwrites them (see sync_seed()).
 */
final class Settings
{
    /** Keys an admin may edit on the preferences page; internal keys start with "_". */
    public const EDITABLE = ['site_name', 'mail_from', 'color_scheme', 'show_survey_list'];

    public static function set(string $key, mixed $value): void
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $now = db_now();
        // Portable upsert (MySQL and MariaDB): no row alias, no VALUES().
        db()->prepare("INSERT INTO settings (setting_key, value, source, updated_at) VALUES (?, ?, 'admin', ?)
            ON DUPLICATE KEY UPDATE value = ?, source = 'admin', updated_at = ?")
            ->execute([$key, $json, $now, $json, $now]);
        settings_all(true);
    }

    public static function delete(string $key): void
    {
        db()->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([$key]);
        settings_all(true);
    }
}
