<?php

/**
 * @file
 * A second PostgreSQL client for the shared drafts lock tests (R3.3).
 *
 * Takes the page's {node} row, says "locked" on stdout, waits, runs the given
 * statements (another save committing while the test's own connection waits
 * for the row) and commits. Plain PDO: no Drupal, so it really is a second
 * process, and the test's connection can block on the row meanwhile.
 *
 * Usage: php node-row-holder.php '<json>' with keys dsn, user, pass, lock
 * (the SELECT … FOR UPDATE), then (list of SQL statements), wait_ms.
 */

declare(strict_types=1);

$job = json_decode($argv[1] ?? '', TRUE, 512, JSON_THROW_ON_ERROR);
$pdo = new PDO($job['dsn'], $job['user'], $job['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->beginTransaction();
if ($pdo->query($job['lock'])->fetchColumn() === FALSE) {
  fwrite(STDOUT, "no-row\n");
  exit(1);
}
fwrite(STDOUT, "locked\n");
fflush(STDOUT);
usleep((int) $job['wait_ms'] * 1000);
foreach ($job['then'] as $sql) {
  $pdo->exec($sql);
}
$pdo->commit();
fwrite(STDOUT, "committed\n");
