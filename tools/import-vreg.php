<?php

declare(strict_types=1);

/*
 * CLI: build a draft survey from the V-reg (VACCELERATE Volunteer Registry) codebook export.
 *   php tools/import-vreg.php <codebook.csv> --mode=anonymous|identified [--user=<admin e-mail>] [--title=...] [--year=YYYY] [--dry-run]
 *
 * --dry-run reads and plans only: no database is touched (and none is needed) and --user may be left out.
 * Without it a NEW draft survey is created in one transaction (never an update of an earlier import), owned by --user.
 * The survey is in English, not public and has no rules: conditions are added by hand afterwards. See src/vreg_import.php.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$options = ['mode' => null, 'user' => null, 'title' => null, 'year' => (int) date('Y'), 'dry' => false];
$file = null;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $options['dry'] = true;
    } elseif (preg_match('/\A--(mode|user|title|year)=(.*)\z/s', $arg, $m) === 1) {
        $options[$m[1]] = $m[1] === 'year' ? (int) $m[2] : $m[2];
    } elseif ($file === null && !str_starts_with($arg, '--')) {
        $file = $arg;
    } else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        exit(2);
    }
}
if ($file === null || !in_array($options['mode'], ['anonymous', 'identified'], true)) {
    fwrite(STDERR, "Usage: php tools/import-vreg.php <codebook.csv> --mode=anonymous|identified [--user=<admin e-mail>] [--title=...] [--year=YYYY] [--dry-run]\n");
    exit(2);
}
if ($options['year'] < 2000 || $options['year'] > 2100) {
    fwrite(STDERR, "--year must be a year between 2000 and 2100.\n");
    exit(2);
}
if (!$options['dry'] && ($options['user'] === null || $options['user'] === '')) {
    fwrite(STDERR, "--user=<e-mail of an admin> is required (without --dry-run).\n");
    exit(2);
}
$text = is_file($file) ? file_get_contents($file) : false;
if ($text === false) {
    fwrite(STDERR, "Cannot read $file\n");
    exit(1);
}

if ($options['dry']) { // only the constants of the repositories are needed: no bootstrap, no database
    foreach (['Surveys', 'SurveyPages', 'Questions', 'QuestionOptions'] as $class) {
        require_once __DIR__ . '/../src/repositories/' . $class . '.php';
    }
} else {
    $_SERVER['REQUEST_URI'] = '/';
    require __DIR__ . '/../src/bootstrap.php';
    if (!db_configured()) {
        fwrite(STDERR, "No database configured.\n");
        exit(1);
    }
}
require_once __DIR__ . '/../src/vreg_import.php';

try {
    $plan = vreg_plan(vreg_parse($text), $options['year']);
    if ($options['title'] !== null) {
        $title = trim((string) preg_replace('/\s+/u', ' ', $options['title']));
        if ($title === '' || mb_strlen($title, 'UTF-8') > Surveys::TITLE_MAX) {
            throw new RuntimeException('--title is empty or too long.');
        }
        $plan['title'] = $title;
    }
    $counts = vreg_counts($plan);

    echo 'Survey: ' . $plan['title'] . ' (' . $options['mode'] . ", draft, no rules)\n";
    foreach ($plan['pages'] as $i => $page) {
        printf("  page %2d  %-9s %3d questions  %s\n", $i + 1, $page['import_key'], count($page['questions']), $page['title']);
    }
    echo "Excluded:\n";
    foreach ($plan['excluded'] as $line) {
        echo "  $line\n";
    }
    echo "Numbers:\n";
    foreach ($plan['stats'] + $counts as $name => $value) {
        echo "  $name: $value\n";
    }

    if ($options['dry']) {
        echo "Dry run: nothing was created.\n";
        exit(0);
    }
    $user = Users::findByEmail((string) $options['user']);
    if ($user === null || !$user['is_admin']) {
        throw new RuntimeException('--user must be the e-mail of an existing admin.');
    }
    run_migrations(db());
    $result = vreg_create($plan, (string) $options['mode'], (int) $user['id']);
    echo 'Created draft survey #' . $result['id'] . ' (' . $result['slug'] . "). Not public; open it in the admin area.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Import failed: ' . $e->getMessage() . "\n");
    exit(1);
}
