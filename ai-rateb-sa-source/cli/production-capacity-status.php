<?php
declare(strict_types=1);

/**
 * CLI: RATEB AI production capacity dashboard (read-only; no spend).
 * Usage: php cli/production-capacity-status.php
 */

$secrets = '/home/admin/.secrets/rateb-ai-env.php';
if (PHP_SAPI === 'cli' && is_readable($secrets)) {
    require_once $secrets;
}

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/video/provider.php';
require_once __DIR__ . '/../app/video/free-adapters.php';
require_once __DIR__ . '/../app/video/production-capacity.php';

echo json_encode(rateb_production_capacity_dashboard(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
