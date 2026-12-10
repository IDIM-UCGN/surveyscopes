<?php

declare(strict_types=1);

/*
 * CLI: delete basic users nobody uses (Users::purgeUnused()).
 *
 *   php tools/purge-users.php
 *
 * A users row (a signed-in identity that is not a member) is deleted two hours after it was
 * created if no member has the same e-mail address and no response refers to it. One response
 * keeps it for good. The site does this by itself, now and then, while people register and sign
 * in; this tool is for operators who have a real scheduler and want it done on a clock, for
 * example every night:
 *
 *   17 3 * * *  php /path/to/surveyscopes/tools/purge-users.php
 *
 * Prints the number of deleted users. Exit code 0 on success; 1 on any error, with one line on STDERR.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$_SERVER['REQUEST_URI'] = '/';
require __DIR__ . '/../src/bootstrap.php';

if (!db_configured()) {
    fwrite(STDERR, "No database configured.\n");
    exit(1);
}

try {
    $stats = [];
    $deleted = Users::purgeUnused($stats);
} catch (Throwable $e) {
    fwrite(STDERR, 'Purging failed: ' . $e->getMessage() . "\n");
    exit(1);
}
echo $deleted, ' unused user(s) deleted', ($stats['raced'] ?? 0) > 0 ? ', ' . $stats['raced'] . ' kept because a response arrived meanwhile' : '', ".\n";
