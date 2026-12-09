<?php

declare(strict_types=1);

/*
 * Helper for the race test in tests/db.php (not a test by itself): a second database connection
 * that runs Users::purgeUnusedBefore() while the test holds an uncommitted response open.
 *
 *   php tests/purge-child.php "<cutoff, UTC Y-m-d H:i:s>"
 *
 * Prints "ready" before the delete (the delete may block on a row lock), then one JSON line.
 */

if (PHP_SAPI !== 'cli' || !isset($argv[1])) {
    exit(1);
}

$_SERVER['REQUEST_URI'] = '/';
require __DIR__ . '/../src/bootstrap.php';

echo "ready\n";
flush();
$stats = [];
try {
    $deleted = Users::purgeUnusedBefore($argv[1], $stats);
    echo json_encode(['deleted' => $deleted, 'stats' => $stats]), "\n";
} catch (Throwable $e) {
    echo json_encode(['error' => get_class($e) . ': ' . $e->getMessage()]), "\n";
    exit(1);
}
