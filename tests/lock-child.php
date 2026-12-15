<?php

declare(strict_types=1);

/*
 * Helper for the lock test in tests/db.php (not a test by itself): a second database connection that
 * tries to take the lock of a survey row, as Responses::submit() does, and says whether it got it.
 *
 *   php tests/lock-child.php <survey id>
 *
 * Prints one JSON line: {"locked_out": true} if the lock was refused after one second (the test
 * holds it), {"locked_out": false} if it was granted.
 */

if (PHP_SAPI !== 'cli' || !isset($argv[1]) || !ctype_digit($argv[1])) {
    exit(1);
}

$_SERVER['REQUEST_URI'] = '/';
require __DIR__ . '/../src/bootstrap.php';

db()->exec('SET SESSION innodb_lock_wait_timeout = 1');
db()->beginTransaction();
try {
    db()->prepare('SELECT id FROM surveys WHERE id = ? FOR UPDATE')->execute([(int) $argv[1]]);
    echo json_encode(['locked_out' => false]), "\n";
} catch (PDOException $e) {
    echo json_encode(['locked_out' => in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true)]), "\n";
}
