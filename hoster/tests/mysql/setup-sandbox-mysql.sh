#!/usr/bin/env bash
# SANDBOX ONLY: start a real MySQL 5.7 server without apt/Docker.
#
# Why this exists: agent sandboxes often cannot run apt-get (deb.debian.org is
# blocked) but the npm registry is reachable. The npm package
# `mysql-server-5.7-lin-x64` contains a Linux mysqld binary. It needs libaio.so.1,
# which is not installed; sandbox-libaio/ builds a tiny test-only stub (native AIO
# is disabled with --innodb-use-native-aio=0, so the stub is never really used).
#
# Usage (from repo root):
#   hoster/tests/mysql/setup-sandbox-mysql.sh            # start in foreground
#   MYSQL_SANDBOX_PORT=3307 hoster/tests/mysql/setup-sandbox-mysql.sh &
# Then, in another shell:
#   CMS_TEST_DB_PORT=3307 python3 hoster/tests/mysql/schema_check.py
#
# Root has an empty password (local test server only). Never reuse this server
# or its data directory for real data. Requires gcc, npm, tar, python3.
set -euo pipefail

DIR="${MYSQL_SANDBOX_DIR:-/tmp/mysql57}"
PORT="${MYSQL_SANDBOX_PORT:-3307}"
HERE="$(cd "$(dirname "$0")" && pwd)"
PKG="mysql-server-5.7-lin-x64"
PKG_VERSION="1.0.0"

mkdir -p "$DIR"
cd "$DIR"

if [ ! -x "$DIR/package/server/mysqld" ]; then
    echo "Downloading $PKG@$PKG_VERSION from npm into $DIR ..." >&2
    npm pack "$PKG@$PKG_VERSION" --silent >/dev/null
    tar xzf "$PKG-$PKG_VERSION.tgz"
fi
SERVER="$DIR/package/server"

if [ ! -f "$DIR/stub/libaio.so.1" ]; then
    mkdir -p "$DIR/stub"
    cp "$HERE/sandbox-libaio/aio.c" "$HERE/sandbox-libaio/map.ver" "$DIR/stub/"
    (cd "$DIR/stub" && gcc -shared -fPIC -Wl,--version-script=map.ver \
        -Wl,-soname,libaio.so.1 -o libaio.so.1 aio.c)
fi
export LD_LIBRARY_PATH="$DIR/stub"

if [ ! -d "$DIR/data/mysql" ]; then
    echo "Initializing data directory $DIR/data ..." >&2
    "$SERVER/mysqld" --no-defaults --initialize-insecure --basedir="$SERVER" \
        --datadir="$DIR/data" --user="$(id -un)" > "$DIR/init.log" 2>&1
fi

echo "MySQL 5.7 sandbox on 127.0.0.1:$PORT (datadir $DIR/data)" >&2
exec "$SERVER/mysqld" --no-defaults --basedir="$SERVER" --datadir="$DIR/data" \
    --user="$(id -un)" --port="$PORT" --bind-address=127.0.0.1 \
    --socket="$DIR/mysql.sock" --secure-file-priv= --innodb-use-native-aio=0 \
    --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci \
    --log-error="$DIR/error.log" --pid-file="$DIR/mysqld.pid"
