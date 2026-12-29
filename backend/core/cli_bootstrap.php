<?php
/**
 * Loads the core classes a command-line script needs (same set as the web entry point).
 * Used by backend/scripts/*.php. Web requests load these from backend/api/index.php.
 */
declare(strict_types=1);

$core = dirname(__DIR__) . '/core';
foreach (['App', 'HttpError', 'Database', 'Request', 'Response', 'Csrf', 'Auth', 'Throttle',
          'Validator', 'Audit', 'Tfa', 'Files'] as $name) {
    require_once $core . '/' . $name . '.php';
}
require_once dirname(__DIR__) . '/services/BackupService.php';
