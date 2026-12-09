#!/usr/bin/env bash
set -euo pipefail

echo "[publish:runtime] Publishing character API endpoints..."
CHAR_API_SRC="public/character-api"
CHAR_API_DEST="${PWD}/dist/character-api"
mkdir -p "${CHAR_API_DEST}"
# Every PHP file, so a new include (index.php require_once) can't be left behind.
for php_file in "${CHAR_API_SRC}"/*.php; do
  cp "${php_file}" "${CHAR_API_DEST}/$(basename "${php_file}")"
done
cp "${CHAR_API_SRC}/.htaccess" "${CHAR_API_DEST}/.htaccess"
if [[ -f "${CHAR_API_SRC}/.env.example" ]]; then
  cp "${CHAR_API_SRC}/.env.example" "${CHAR_API_DEST}/.env.example"
fi

if [[ -f "index.html" ]]; then
  echo "[publish:runtime] Building Vite dist..."
  npm run build
  if [[ -f "public/.htaccess" ]]; then
    cp "public/.htaccess" "dist/.htaccess"
    echo "[publish:runtime] Copied public/.htaccess to dist/.htaccess"
  fi
else
  echo "[publish:runtime] Skipping Vite dist build (index.html not found)."
fi
