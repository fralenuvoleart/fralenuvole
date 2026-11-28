#!/bin/bash

# --- CONFIGURATION ---
# Repository root. Override CODE_ROOT when the workspace moves; the guard below
# still fails loudly if the resulting path does not exist.
CODE_ROOT="${CODE_ROOT:-$HOME/code}"
WORKSPACE_DIR="$CODE_ROOT/pbservices/wp-content/plugins/fralenuvole/"
BACKUP_DIR="${BACKUP_DIR:-/mnt/backup/BACKUP/WEB}"   # plugin zips live here
MAIN_PLUGIN_FILE="$WORKSPACE_DIR/fralenuvole.php"

# Local-only guard: WORKSPACE_DIR is a hardcoded absolute path specific to
# this local backup-mirror machine. It doesn't exist on the Kinsta server —
# fail loudly instead of zipping the wrong (or no) directory.
if [[ ! -d "$WORKSPACE_DIR" ]]; then
    echo "❌ Error: $WORKSPACE_DIR not found. backup-local.sh must run on the local backup-mirror machine, not on Kinsta." >&2
    exit 1
fi

# 1. DYNAMICALLY EXTRACT PLUGIN VERSION
# Reads the 'Version: X.X.X' line from fralenuvole.php
if [ -f "$MAIN_PLUGIN_FILE" ]; then
    PLUGIN_VERSION=$(grep -m 1 -i "Version:" "$MAIN_PLUGIN_FILE" | sed -E 's/.*Version:[[:space:]]*//' | tr -d '[:space:]\r\n')
else
    PLUGIN_VERSION="latest"
fi

# 2. TIMESTAMP FORMAT (YYYYMMDDHHMM)
TIMESTAMP=$(date +%Y%m%d-%H%M)

# 3. ZIP NAME FORMAT (fralenuvole-VERSION-TIMESTAMP.zip)
ZIP_NAME="fralenuvole-${PLUGIN_VERSION}-${TIMESTAMP}.zip"

# --- CUSTOM ROOT EXCLUDE LIST ---
EXCLUDE_LIST=(
    "vendor"
    "composer*"
    "plans"
    "phpcs.xml"
    "logs"
    "AGENTS.md"
    "tests"
    "tools"
    "check.sh"
    "backups"
)

# --- ZIP & COPY (READ ONLY) ---
echo "🔎 Extracted Plugin Version: $PLUGIN_VERSION"
echo "📦 Creating zip archive..."

# Ensure the backup directory exists
mkdir -p "$BACKUP_DIR"

# Dynamically extract the folder name safely
FOLDER_NAME=$(basename "$WORKSPACE_DIR")

# Move to the parent directory of the plugin
cd "$(dirname "$WORKSPACE_DIR")" || exit 1

# Automatically exclude all root dot-items and nested OS metadata files
ZIP_EXCLUDES=(
    "-x" "$FOLDER_NAME/.*"
    "-x" "$FOLDER_NAME/.*/*"
    "-x" "*/.directory"
    "-x" "*/.DS_Store"
)

# Dynamically add your custom exclusions to the zip
for item in "${EXCLUDE_LIST[@]}"; do
    ZIP_EXCLUDES+=("-x" "$FOLDER_NAME/$item" "-x" "$FOLDER_NAME/$item/*")
done

# Run the zip command
if ! zip -r "$BACKUP_DIR/$ZIP_NAME" "$FOLDER_NAME" "${ZIP_EXCLUDES[@]}"; then
    echo "❌ Error: Failed to create the zip archive."
    exit 1
fi

echo "✅ Backup successfully saved to: $BACKUP_DIR/$ZIP_NAME"