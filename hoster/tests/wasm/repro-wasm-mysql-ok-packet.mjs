#!/usr/bin/env node
/*
 * REPRODUCER for a PHP-WebAssembly (@php-wasm/node 3.1.73, PHP 8.3) bug:
 * after a statement that returns an OK packet (no result set: DO, SET, CREATE,
 * INSERT, UPDATE, DELETE), the MySQL connection goes out of sync and the next
 * query fails with "Cannot execute queries while other unbuffered queries are
 * active" (mysqli: "Commands out of sync"). SELECT results work fine.
 *
 * Result on 2026-12-30: reproduced with MySQL 5.7.29 (sandbox server, see
 * hoster/tests/mysql/setup-sandbox-mysql.sh) and identical with
 * --session-track-* disabled. Native PHP is not affected (not verified here,
 * no native PHP in the sandbox). Therefore the PHP deployment cannot be run end
 * to end against MySQL inside Wasm; use run-http-sqlite.mjs + schema_check.py.
 *
 * Usage: MYSQL_PORT=3307 node hoster/tests/wasm/repro-wasm-mysql-ok-packet.mjs
 * Expected while the bug exists: 'DO 0 (OK packet) -> false' with an empty error,
 * then a Fatal error "Commands out of sync" on the SELECT after DO.
 */
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

const phpwasmDir = process.env.PHPWASM_DIR || '/tmp/phpwasm';
const { PHP } = await import(pathToFileURL(join(phpwasmDir, 'node_modules/@php-wasm/universal/index.js')).href);
const { loadNodeRuntime } = await import(pathToFileURL(join(phpwasmDir, 'node_modules/@php-wasm/node/index.js')).href);

const port = process.env.MYSQL_PORT || '3307';
const php = new PHP(await loadNodeRuntime('8.3', { emscriptenOptions: { processId: 1 } }));
const code = `<?php
$m = mysqli_connect('127.0.0.1', 'root', '', '', ${Number(port)});
if (!$m) { echo 'connect failed: ', mysqli_connect_error(), "\\n"; exit; }
echo 'SELECT 1 -> ', mysqli_fetch_row(mysqli_query($m, 'SELECT 1'))[0], "\\n";
$ok = mysqli_query($m, 'DO 0');
echo 'DO 0 (OK packet) -> ', var_export($ok, true), ' error="', mysqli_error($m), "\\n";
$after = mysqli_query($m, 'SELECT 2');
echo 'SELECT after DO -> ', $after ? mysqli_fetch_row($after)[0] : 'FAIL: ' . mysqli_error($m), "\\n";
`;
const result = await php.cli(['php', '-r', code.replace(/^<\?php/, '')], {});
console.log((await result.stdoutText).trim());
process.exit(0);
