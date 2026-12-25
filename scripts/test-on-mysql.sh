#!/usr/bin/env bash
# Runs API tests on a private, throwaway MySQL (the live API runs on MySQL; the tests use SQLite by default).
#   scripts/test-on-mysql.sh [test names...]     e.g. updates list-homebrew; none: every scripts/test-*.mjs
# It never touches the server's own MySQL: its own data folder and socket, no network port. Whatever happens, the
# database is stopped BEFORE its folder is deleted: one left running over a deleted folder once wrote 120 GB of
# errors to a log no one could see (2026-12-24). `timeout` ends it even if this script is killed outright.
set -euo pipefail
cd "$(dirname "$0")/.."

DIR="$(mktemp -d "${TMPDIR:-/tmp}/ws-mysql-XXXXXX")"
SOCK="$DIR/s"
PID=""

ours() { [ -n "$PID" ] && [ -r "/proc/$PID/cmdline" ] && { tr '\0' ' ' < "/proc/$PID/cmdline"; } 2>/dev/null | grep -qF -- "--datadir=$DIR/data"; }
cleanup() {
  trap '' INT TERM
  if ours; then
    timeout 20 mysqladmin --no-defaults -uroot -S "$SOCK" shutdown >/dev/null 2>&1 || true
    for _ in $(seq 1 30); do ours || break; sleep 0.5; done
    # Only ever this one, checked by its own data folder.
    if ours; then kill -9 "$PID" || true; sleep 1; fi
  fi
  if ours; then
    echo "test-on-mysql: mysqld $PID won't stop; its folder is left at $DIR" >&2
  else
    rm -rf -- "${DIR:?}"
  fi
}
trap cleanup EXIT
trap 'exit 130' INT TERM

mysqld --no-defaults --initialize-insecure --datadir="$DIR/data" --log-error="$DIR/init.log"
timeout -k 30 45m mysqld --no-defaults --datadir="$DIR/data" --socket="$SOCK" --pid-file="$DIR/pid" --skip-networking --mysqlx=OFF \
  --log-error="$DIR/err.log" --log-error-verbosity=1 --innodb-flush-log-at-trx-commit=0 --skip-log-bin &
for _ in $(seq 1 60); do mysqladmin --no-defaults -uroot -S "$SOCK" ping >/dev/null 2>&1 && break; sleep 0.5; done
PID="$(cat "$DIR/pid")"
ours || { echo "test-on-mysql: the database didn't start" >&2; exit 1; }

export WS_IGNORE_ENV_FILES=1 WS_TEST_DB_DRIVER=mysql DB_CONNECTION=mysql DB_HOST= DB_SOCKET="$SOCK" DB_DATABASE=wstest DB_USERNAME=root DB_PASSWORD=
if [ $# -eq 0 ]; then
  for f in scripts/test-*.mjs; do n="${f#scripts/test-}"; set -- "$@" "${n%.mjs}"; done
fi
failed=0
for t in "$@"; do
  mysql --no-defaults -uroot -S "$SOCK" -e "DROP DATABASE IF EXISTS wstest; CREATE DATABASE wstest CHARACTER SET utf8mb4"
  if timeout 280 node "scripts/test-$t.mjs" > "$DIR/$t.log" 2>&1; then echo "ok $t"; else
    failed=1
    echo "FAIL $t"
    grep -v "Accepted\|Closing\|\]: [A-Z]* /" "$DIR/$t.log" | tail -12 | cut -c1-300
  fi
done
exit "$failed"
