#!/bin/bash
# GitHub Actions helper. Pins the production SSH host key, then opens one SSH
# session and runs the existing HIS migration runner. Never prints secret values.
# Never discovers or trusts a host key from the network.
set -euo pipefail

MODE="${1:-}"
SELECTED="${2:-}"

fail() {
  echo "::error::$1"
  exit 2
}

require_secret() {
  local name="$1"
  if [ -z "${!name:-}" ]; then
    fail "Missing required secret ${name}."
  fi
}

require_secret HIS_MIGRATE_SSH_HOST
require_secret HIS_MIGRATE_SSH_USER
require_secret HIS_MIGRATE_SSH_PRIVATE_KEY
require_secret HIS_MIGRATE_SSH_KNOWN_HOSTS
require_secret RATEB_HIS_MIGRATOR_USER
require_secret RATEB_HIS_MIGRATOR_PASS

if [ "$MODE" != "dry-run" ] && [ "$MODE" != "apply" ]; then
  fail "Mode must be dry-run or apply."
fi
if [ -z "$SELECTED" ]; then
  fail "Selected HIS migration is required."
fi
if [ "${RATEB_HIS_MIGRATOR_USER}" != "admin_rateb_his_mig" ]; then
  fail "RATEB_HIS_MIGRATOR_USER must be admin_rateb_his_mig."
fi
case "${HIS_MIGRATE_SSH_HOST}" in
  167.233.71.107|rateb.sa) ;;
  *)
    fail "SSH host is not the documented production host."
    ;;
esac
if [ "${HIS_MIGRATE_SSH_USER}" != "admin" ]; then
  fail "SSH user is not the documented production user."
fi

SSH_PORT="${HIS_MIGRATE_SSH_PORT:-22}"
REMOTE_BASE="${HIS_MIGRATE_REMOTE_BASE:-/home/admin/domains/rateb.sa/public_html}"
if ! printf '%s' "$SSH_PORT" | grep -Eq '^[0-9]+$' || [ "$SSH_PORT" -lt 1 ] || [ "$SSH_PORT" -gt 65535 ]; then
  fail "SSH port is invalid."
fi

if printf '%s' "$HIS_MIGRATE_SSH_KNOWN_HOSTS" | grep -q 'PRIVATE KEY'; then
  fail "Pinned SSH host key is malformed."
fi

KNOWN_HOSTS_FILE="$(mktemp)"
KEY_FILE=""
cleanup() {
  rm -f "$KNOWN_HOSTS_FILE"
  if [ -n "$KEY_FILE" ]; then
    rm -f "$KEY_FILE"
  fi
}
trap cleanup EXIT
umask 077
printf '%s\n' "$HIS_MIGRATE_SSH_KNOWN_HOSTS" > "$KNOWN_HOSTS_FILE"
chmod 600 "$KNOWN_HOSTS_FILE"

if ! ssh-keygen -lf "$KNOWN_HOSTS_FILE" >/dev/null 2>&1; then
  fail "Pinned SSH host key is malformed."
fi

HOST_LOOKUP="${HIS_MIGRATE_SSH_HOST}"
if [ "$SSH_PORT" != "22" ]; then
  HOST_LOOKUP="[${HIS_MIGRATE_SSH_HOST}]:${SSH_PORT}"
fi
if ! ssh-keygen -F "$HOST_LOOKUP" -f "$KNOWN_HOSTS_FILE" >/dev/null 2>&1; then
  fail "Pinned SSH host key does not match the configured production host."
fi

# The client key is written only after the pinned host key is accepted locally.
KEY_FILE="$(mktemp)"
printf '%s\n' "$HIS_MIGRATE_SSH_PRIVATE_KEY" > "$KEY_FILE"
chmod 600 "$KEY_FILE"

APPLY_FLAG=0
if [ "$MODE" = "apply" ]; then
  APPLY_FLAG=1
fi

# Host-key verification happens during the SSH handshake, before client
# authentication and before migrator credentials are sent on stdin.
# StrictHostKeyChecking=yes refuses any key that is not already pinned.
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
  -o StrictHostKeyChecking=yes \
  -o UserKnownHostsFile="$KNOWN_HOSTS_FILE" \
  -o GlobalKnownHostsFile=/dev/null \
  -o UpdateHostKeys=no \
  -o CheckHostIP=no \
  "${HIS_MIGRATE_SSH_USER}@${HIS_MIGRATE_SSH_HOST}" \
  'bash -s'
