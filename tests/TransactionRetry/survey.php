<?php
/**
 * Prints the survey of transaction closures as Markdown.
 *
 * usage: php tests/TransactionRetry/survey.php [directory ...]
 */

use Tests\TransactionRetry\TransactionClosureSurvey;

require __DIR__ . '/../../vendor/autoload.php';

$root = dirname(__DIR__, 2);
$directories = array_slice($argv, 1) ?: ['app'];
$survey = new TransactionClosureSurvey();

$closures = 0;
$findings = [];
foreach ($directories as $directory) {
    $result = $survey->run($root . '/' . $directory);
    $closures += $result['closures'];
    $findings = array_merge($findings, $result['findings']);
}

$by_file = [];
foreach ($findings as $finding) {
    $by_file[substr($finding['file'], strlen($root) + 1)][] = $finding;
}
uasort($by_file, fn($a, $b) => count($b) <=> count($a));

$count = fn(string $key) => count(array_filter($findings, fn($f) => !empty($f[$key])));

printf("# Transaction closures that may not survive a retry\n\n");
printf("%d outermost closures, %d flagged in %d files.\n", $closures, count($findings), count($by_file));
printf("entity: %d, unknown: %d, by reference: %d, getCurrentUser inside: %d (a closure can count in several)\n",
    $count('entity'), $count('unknown'), $count('by_ref'), $count('current_user'));

foreach ($by_file as $file => $items) {
    printf("\n## %s (%d)\n\n", $file, count($items));
    foreach ($items as $item) {
        $notes = [];
        foreach (['entity', 'unknown', 'by_ref'] as $key) {
            if ($item[$key]) $notes[] = $key . ': $' . implode(', $', $item[$key]);
        }
        if ($item['current_user']) $notes[] = 'getCurrentUser()';
        printf("- [ ] `%s` line %d, %s\n", $item['method'], $item['line'], implode('; ', $notes));
    }
}
