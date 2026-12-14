// Builds the published core module (public/rules-api/latest/core/*.js) for browsers and Node, so
//   import { … } from "https://rules-api.whisperspace.com/rules-api/latest/core/index.js"
// works with no bundler or import map: one file per source file (the file list in meta.json stays
// the same), zod bundled in, and code they share split into chunks/ imported by full relative
// paths, so each module (the hook bus included) exists once however a page imports them.
// Usage: node scripts/core-bundle.mjs <outDir>
import { build } from "esbuild";
import { readdirSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const root = join(dirname(fileURLToPath(import.meta.url)), "..");
const src = join(root, "packages/core/src");
const outdir = process.argv[2];
if (!outdir) throw new Error("usage: core-bundle.mjs <outDir>");

await build({
  entryPoints: readdirSync(src).filter((f) => f.endsWith(".ts")).map((f) => join(src, f)),
  outdir,
  bundle: true,
  splitting: true,
  chunkNames: "chunks/[name]-[hash]",
  format: "esm",
  platform: "neutral",
  target: "es2020",
  minify: true,
  legalComments: "eof",
  nodePaths: [join(root, "packages/core/node_modules")],
  logLevel: "warning",
});
