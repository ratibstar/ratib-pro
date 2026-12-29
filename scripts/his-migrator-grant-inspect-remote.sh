#!/bin/bash
# Read-only production inspect. Prints account identity and grant scopes only.
# Never prints passwords, password hashes, or private keys. Does not migrate.
set -euo pipefail

REMOTE_BASE="${HIS_MIGRATE_REMOTE_BASE:-${DEPLOY_REMOTE_BASE:-/home/admin/domains/rateb.sa/public_html}}"
ERP_ROOT="${REMOTE_BASE}/rateb-erp"

RATEB_HIS_MIGRATOR_USER="${RATEB_HIS_MIGRATOR_USER-}"
RATEB_HIS_MIGRATOR_USER="${RATEB_HIS_MIGRATOR_USER//$'\r'/}"
RATEB_HIS_MIGRATOR_USER="${RATEB_HIS_MIGRATOR_USER#"${RATEB_HIS_MIGRATOR_USER%%[![:space:]]*}"}"
RATEB_HIS_MIGRATOR_USER="${RATEB_HIS_MIGRATOR_USER%"${RATEB_HIS_MIGRATOR_USER##*[![:space:]]}"}"
export RATEB_HIS_MIGRATOR_USER

if [ "${RATEB_HIS_MIGRATOR_USER}" != "admin_rateb_his_mig" ]; then
  echo "Refusing: migrator account must be admin_rateb_his_mig." >&2
  exit 2
fi
if [ -z "${RATEB_HIS_MIGRATOR_PASS:-}" ]; then
  echo "Refusing: migrator credentials are missing." >&2
  exit 2
fi
if [ ! -f "${ERP_ROOT}/app/His/HisMigrationGuard.php" ] || [ ! -f "${ERP_ROOT}/app/His/HisDatabase.php" ]; then
  echo "Refusing: deployed HIS migration guard is missing." >&2
  exit 2
fi

export RATEB_ENV=production
export RATEB_HIS_DB_NAME=admin_his
unset RATEB_HIS_MIGRATE_ALLOW_PRODUCTION || true

cd "$ERP_ROOT"
php -r '
declare(strict_types=1);
define("RATEB_ROOT", getcwd());
require_once RATEB_ROOT . "/app/Core/Bootstrap.php";
Rateb\App\Core\Bootstrap::init(RATEB_ROOT);

$redact = static function (string $grant): string {
    $grant = preg_replace("/IDENTIFIED BY PASSWORD\s+\x27[^\x27]*\x27/i", "IDENTIFIED BY PASSWORD [redacted]", $grant) ?? $grant;
    $grant = preg_replace("/IDENTIFIED BY\s+\x27[^\x27]*\x27/i", "IDENTIFIED BY [redacted]", $grant) ?? $grant;
    return $grant;
};

echo "deployed_guard_sha256=" . hash_file("sha256", RATEB_ROOT . "/app/His/HisMigrationGuard.php") . PHP_EOL;
echo "deployed_database_sha256=" . hash_file("sha256", RATEB_ROOT . "/app/His/HisDatabase.php") . PHP_EOL;

$pdo = Rateb\App\His\HisDatabase::migratorConnection();
$user = (string) $pdo->query("SELECT USER()")->fetchColumn();
$current = (string) $pdo->query("SELECT CURRENT_USER()")->fetchColumn();
$database = (string) $pdo->query("SELECT DATABASE()")->fetchColumn();
echo "USER()=" . $user . PHP_EOL;
echo "CURRENT_USER()=" . $current . PHP_EOL;
echo "DATABASE()=" . $database . PHP_EOL;

$grants = $pdo->query("SHOW GRANTS FOR CURRENT_USER()")->fetchAll(PDO::FETCH_COLUMN) ?: [];
echo "SHOW_GRANTS_ROWS=" . count($grants) . PHP_EOL;
foreach ($grants as $i => $grant) {
    $grant = (string) $grant;
    echo "GRANT_ROW_" . $i . "=" . $redact($grant) . PHP_EOL;
    echo "PARSED_SCOPE_" . $i . "=" . Rateb\App\His\HisMigrationGuard::grantScope($grant) . PHP_EOL;
    echo "PARSED_PRIVS_" . $i . "=" . implode(",", Rateb\App\His\HisMigrationGuard::grantPrivileges($grant)) . PHP_EOL;
}

try {
    Rateb\App\His\HisMigrationGuard::assertGrants(array_map("strval", $grants));
    echo "assertGrants=accepted" . PHP_EOL;
} catch (Throwable $e) {
    echo "assertGrants=" . $e->getMessage() . PHP_EOL;
}

try {
    foreach (Rateb\App\His\HisMigrationGuard::inspect($pdo) as $line) {
        echo $line . PHP_EOL;
    }
    echo "inspect=accepted" . PHP_EOL;
} catch (Throwable $e) {
    echo "inspect=" . $e->getMessage() . PHP_EOL;
}
'
