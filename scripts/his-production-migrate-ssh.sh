#!/bin/bash
# GitHub Actions helper. Opens one SSH session to the documented production host
# and runs the existing HIS migration runner. Never prints secret values.
set -euo pipefail

MODE="${1:-}"
SELECTED="${2:-}"

require_secret() {
  local name="$1"
  if [ -z "${!name:-}" ]; then
    echo "::error::Missing required secret ${name}."
    exit 2
  fi
}

trim_identity() {
  local name="$1"
  local value="${!name-}"
  value="${value//$'\r'/}"
  value="${value#$'\xEF\xBB\xBF'}"
  value="${value#"${value%%[![:space:]]*}"}"
  value="${value%"${value##*[![:space:]]}"}"
  printf -v "$name" '%s' "$value"
}

require_secret HIS_MIGRATE_SSH_HOST
require_secret HIS_MIGRATE_SSH_USER
require_secret HIS_MIGRATE_SSH_PRIVATE_KEY
require_secret RATEB_HIS_MIGRATOR_USER
require_secret RATEB_HIS_MIGRATOR_PASS

trim_identity HIS_MIGRATE_SSH_HOST
trim_identity HIS_MIGRATE_SSH_USER
trim_identity RATEB_HIS_MIGRATOR_USER

if [ -z "${RATEB_HIS_MIGRATOR_USER}" ]; then
  echo "::error::Missing required secret RATEB_HIS_MIGRATOR_USER."
  exit 2
fi

if [ "$MODE" != "dry-run" ] && [ "$MODE" != "apply" ]; then
  echo "::error::Mode must be dry-run or apply."
  exit 2
fi
if [ -z "$SELECTED" ]; then
  echo "::error::Selected HIS migration is required."
  exit 2
fi
if [ "${RATEB_HIS_MIGRATOR_USER}" != "admin_rateb_his_mig" ]; then
  echo "::error::RATEB_HIS_MIGRATOR_USER must be admin_rateb_his_mig."
  exit 2
fi
case "${HIS_MIGRATE_SSH_HOST}" in
  167.233.71.107|rateb.sa) ;;
  *)
    echo "::error::SSH host is not the documented production host."
    exit 2
    ;;
esac
if [ "${HIS_MIGRATE_SSH_USER}" != "admin" ]; then
  echo "::error::SSH user is not the documented production user."
  exit 2
fi

KEY_FILE="$(mktemp)"
cleanup() {
  rm -f "$KEY_FILE"
}
trap cleanup EXIT
umask 077
printf '%s\n' "$HIS_MIGRATE_SSH_PRIVATE_KEY" > "$KEY_FILE"
chmod 600 "$KEY_FILE"

SSH_PORT="${HIS_MIGRATE_SSH_PORT:-22}"
REMOTE_BASE="${HIS_MIGRATE_REMOTE_BASE:-/home/admin/domains/rateb.sa/public_html}"
mkdir -p "${HOME}/.ssh"
chmod 700 "${HOME}/.ssh"

APPLY_FLAG=0
if [ "$MODE" = "apply" ]; then
  APPLY_FLAG=1
fi

# Credentials and the remote helper travel on SSH stdin, not in the remote command line.
{
  printf 'set -euo pipefail\n'
  printf 'export RATEB_HIS_MIGRATOR_USER=%q\n' "$RATEB_HIS_MIGRATOR_USER"
  printf 'export RATEB_HIS_MIGRATOR_PASS=%q\n' "$RATEB_HIS_MIGRATOR_PASS"
  printf 'export HIS_MIGRATE_REMOTE_BASE=%q\n' "$REMOTE_BASE"
  printf 'export HIS_MIGRATE_APPLY_APPROVED=%q\n' "$APPLY_FLAG"
  printf 'set -- %q %q\n' "$MODE" "$SELECTED"
  sed '1{/^#!/d;}' scripts/his-production-migrate-remote.sh
} | ssh -i "$KEY_FILE" -p "$SSH_PORT" \
  -o BatchMode=yes \
  -o IdentitiesOnly=yes \
  -o StrictHostKeyChecking=accept-new \
  -o UserKnownHostsFile="${HOME}/.ssh/his_migrate_known_hosts" \
  "${HIS_MIGRATE_SSH_USER}@${HIS_MIGRATE_SSH_HOST}" \
  'bash -s'
