#!/bin/bash
# Validate a HIS migration filename against rateb-erp/migrations-his.
# Rejects path traversal, arbitrary paths, and files outside that directory.
set -euo pipefail

SELECTED="${1:-}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIR="${ROOT}/rateb-erp/migrations-his"

if [ -z "$SELECTED" ]; then
  echo "::error::HIS migration filename is required."
  exit 2
fi
if [[ "$SELECTED" == *"/"* || "$SELECTED" == *"\\"* || "$SELECTED" == *".."* ]]; then
  echo "::error::Migration path traversal and arbitrary paths are refused."
  exit 2
fi
if [[ ! "$SELECTED" =~ ^[0-9]{4}_[a-z0-9_]+\.php$ ]]; then
  echo "::error::Migration must be a HIS migration filename such as 0007_his_mpi_encounters.php."
  exit 2
fi
if [ ! -d "$DIR" ]; then
  echo "::error::HIS migrations directory is missing."
  exit 2
fi

FILE="${DIR}/${SELECTED}"
if [ ! -f "$FILE" ] || [ -L "$FILE" ]; then
  echo "::error::Selected migration is not a file in the HIS migrations directory."
  exit 2
fi

REAL_DIR="$(realpath "$DIR")"
REAL_FILE="$(realpath "$FILE")"
case "$REAL_FILE" in
  "$REAL_DIR"/*) ;;
  *)
    echo "::error::Selected migration resolves outside the HIS migrations directory."
    exit 2
    ;;
esac

echo "Validated HIS migration: ${SELECTED}"
