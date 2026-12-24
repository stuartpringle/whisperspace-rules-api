#!/usr/bin/env node
// No query may name a parameter twice (:now ... :now): the tests' SQLite takes it, the live MySQL doesn't
// (SQLSTATE HY093; it broke confirming an email change). Reads the source: each prepare(...) call.
import assert from "node:assert/strict";
import { readFileSync, readdirSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const dir = join(dirname(fileURLToPath(import.meta.url)), "../public/character-api");

/** Names used twice in one prepare() of this source, with their lines. */
function repeats(source) {
  const found = [];
  for (const start of source.matchAll(/prepare\(/g)) {
    // To the call's own closing bracket (brackets in the SQL balance).
    let depth = 1, end = start.index + start[0].length;
    for (; end < source.length && depth; end++) depth += source[end] === "(" ? 1 : source[end] === ")" ? -1 : 0;
    const names = [...source.slice(start.index, end).matchAll(/(?<!:):([a-z_][a-z0-9_]*)/gi)].map((m) => m[1]);
    const twice = [...new Set(names.filter((n, i) => names.indexOf(n) !== i))];
    if (twice.length) found.push(`line ${source.slice(0, start.index).split("\n").length}: :${twice.join(", :")}`);
  }
  return found;
}

assert.deepEqual(repeats('$pdo->prepare("UPDATE users SET a = :now, b = :now WHERE id = IN (:id)")->execute([":now" => 1]);'), ["line 1: :now"]);
assert.deepEqual(repeats('$pdo->prepare("SELECT :a, :b")->execute([":a" => 1, ":b" => 2]);'), []);
const problems = readdirSync(dir).filter((f) => f.endsWith(".php")).flatMap((f) => repeats(readFileSync(join(dir, f), "utf8")).map((p) => `${f} ${p}`));
assert.deepEqual(problems, [], "a parameter is named twice in one query");
console.log("SQL parameters test passed");
