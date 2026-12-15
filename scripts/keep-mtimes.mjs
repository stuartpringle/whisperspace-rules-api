// Keeps the modification time of files a rebuild didn't change. Vite empties dist/ on every
// build (the hourly rules publish), so every file got a new mtime and with it a new ETag and
// Last-Modified: browsers could never get a 304 and re-downloaded rules.json (850 KB raw) each
// visit. `snapshot` records each file's hash and mtime; `restore` puts the old mtime back on
// files whose content is the same.
//   node scripts/keep-mtimes.mjs snapshot <dir> <state.json>
//   node scripts/keep-mtimes.mjs restore  <dir> <state.json>
import { execFileSync } from "node:child_process";
import { createHash } from "node:crypto";
import fs from "node:fs";
import path from "node:path";

const [mode, dir, stateFile] = process.argv.slice(2);
if (!["snapshot", "restore"].includes(mode) || !dir || !stateFile) {
  console.error("usage: keep-mtimes.mjs snapshot|restore <dir> <state.json>");
  process.exit(2);
}

function* files(root) {
  if (!fs.existsSync(root)) return;
  for (const entry of fs.readdirSync(root, { withFileTypes: true })) {
    const full = path.join(root, entry.name);
    if (entry.isDirectory()) yield* files(full);
    else if (entry.isFile()) yield full;
  }
}
const hash = (file) => createHash("sha256").update(fs.readFileSync(file)).digest("hex");

if (mode === "snapshot") {
  const state = {};
  for (const file of files(dir)) {
    // Nanoseconds, exactly: Apache's ETag includes the mtime to the microsecond.
    state[path.relative(dir, file)] = { sha256: hash(file), mtimeNs: fs.statSync(file, { bigint: true }).mtimeNs.toString() };
  }
  fs.writeFileSync(stateFile, JSON.stringify(state));
  console.log(`[keep-mtimes] recorded ${Object.keys(state).length} files`);
} else {
  const state = fs.existsSync(stateFile) ? JSON.parse(fs.readFileSync(stateFile, "utf8")) : {};
  let kept = 0;
  let changed = 0;
  for (const file of files(dir)) {
    const before = state[path.relative(dir, file)];
    if (before?.mtimeNs && before.sha256 === hash(file)) {
      // fs.utimes takes seconds as a float and rounds; GNU touch sets the nanoseconds exactly.
      const ns = BigInt(before.mtimeNs);
      const stamp = `@${ns / 1_000_000_000n}.${String(ns % 1_000_000_000n).padStart(9, "0")}`;
      execFileSync("touch", ["-m", "-d", stamp, file]);
      kept++;
    } else {
      changed++;
    }
  }
  console.log(`[keep-mtimes] kept ${kept} unchanged, ${changed} new or changed`);
}
