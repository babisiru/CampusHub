<?php
/** Run with php backend/tests/study-year-level.php. No database required. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/services/RegistrationService.php';

$cases = [
    ['1st Year', 1], ['2nd Year', 2], ['3rd Year', 3], ['5th Year', 5],
    ['Year 4', 4], [' 6 ', 6], ['Seventh Year', 7], ['', null],
    [null, null], ['2026/2027', null], ['Unknown', null], ['8th Year', null],
];
foreach ($cases as [$input, $expected]) {
    $actual = RegistrationService::studentYearLevel($input);
    if ($actual !== $expected) {
        fwrite(STDERR, 'Unexpected level for ' . var_export($input, true) . PHP_EOL);
        exit(1);
    }
}
echo "Study year mapping tests passed.\n";
