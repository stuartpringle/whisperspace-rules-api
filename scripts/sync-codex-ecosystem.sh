#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_SHARED="$(cd "${SCRIPT_DIR}/../codex-shared" && pwd)"
source "${ROOT_SHARED}/ecosystem-paths.sh"

echo "[sync] syncing AGENTS stubs"
bash "${ROOT_SHARED}/sync-agents-stubs.sh"

echo "[sync] syncing CI workflow"
bash "${ROOT_SHARED}/sync-ci-workflow.sh"

echo "[sync] installing managed hooks"
bash "${SCRIPT_DIR}/install-codex-hooks-ecosystem.sh"

echo "[sync] verifying managed hooks"
bash "${ROOT_SHARED}/verify-hooks.sh"
