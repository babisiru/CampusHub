<?php
/** Add class types to an existing CampusHub database. Run once after backing up. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/core/cli_bootstrap.php';
try {
    App::boot();
    $exists = (int) Database::value(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = ? AND table_name = 'class_schedules' AND column_name = 'session_type'",
        's', [App::config()['db']['name']]
    );
    if ($exists) { echo "Timetable migration already applied.\n"; exit(0); }
    Database::exec("ALTER TABLE class_schedules
        ADD COLUMN session_type ENUM('lecture','lab','tutorial') NOT NULL DEFAULT 'lecture'");
    echo "Timetable migration applied. Existing classes are marked Lecture.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
