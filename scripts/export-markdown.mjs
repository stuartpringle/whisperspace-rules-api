// scripts/export-markdown.mjs
// Renders the published rules (public/rules-api/latest/rules.json) as one Markdown file per
// chapter plus a README index, for the GitHub rules repo that AI tools (e.g. ChatGPT's
// GitHub connector) read directly.
//
// Usage: node scripts/export-markdown.mjs <output-dir>
//
// Output is deterministic: dates come from each chapter's updatedAt in chapters/index.json,
// which only changes when that chapter's content changes, so re-running with unchanged
// rules produces byte-identical files.

import fs from "node:fs";
import path from "node:path";
import process from "node:process";
import { SAFE_SLUG_RE, escapeInline, renderSection } from "./lib/rules-markdown.mjs";

const ROOT = process.cwd();
const LATEST_DIR = path.join(ROOT, "public", "rules-api", "latest");
const RULES_API_PUBLIC_URL = (
  process.env.RULES_API_PUBLIC_URL || "https://rules-api.whisperspace.com/rules-api/latest"
).replace(/\/+$/, "");
const DOCS_PUBLIC_URL = (process.env.DOCS_PUBLIC_URL || "https://rules.whisperspace.com").replace(/\/+$/, "");
const CHAPTERS_DIR_NAME = "chapters";

function readJson(filePath) {
  return JSON.parse(fs.readFileSync(filePath, "utf8"));
}

function renderChapter(chapter, entry, ctx) {
  const updated = entry?.updatedAt ? entry.updatedAt.slice(0, 10) : "";
  const meta = [
    `> Whisperspace rules, chapter: **${escapeInline(chapter.title)}**`,
    `> Web version: ${DOCS_PUBLIC_URL}/${chapter.slug}/`,
    updated ? `> Last changed: ${updated}` : "",
    "> Generated from the official rules. Do not edit by hand; changes are overwritten.",
  ].filter(Boolean);
  return `${renderSection(chapter, 1, ctx, meta.join("\n"))}\n`;
}

function renderReadme(chapters, index) {
  const details = [
    `- Rules version: ${index.version || "unknown"}`,
    index.updatedAt ? `- Last rules change: ${index.updatedAt.slice(0, 10)}` : null,
    `- Web version: ${DOCS_PUBLIC_URL}/`,
    `- Machine-readable JSON: ${RULES_API_PUBLIC_URL}/rules.json (per chapter: ${RULES_API_PUBLIC_URL}/chapters/index.json)`,
  ].filter(Boolean);
  const lines = [
    "# Whisperspace Rules",
    "",
    "The complete rules for **Whisperspace**, a science-fiction tabletop roleplaying game, as",
    "plain Markdown: one file per chapter in [`chapters/`](chapters/).",
    "",
    "This repository is generated automatically from the official rules every time they",
    "change. Don't edit it by hand.",
    "",
    ...details,
    "",
    "## Chapters",
    "",
    "| Chapter | File | Last changed |",
    "| --- | --- | --- |",
  ];
  const entryBySlug = new Map((index.chapters || []).map((entry) => [entry.slug, entry]));
  for (const chapter of chapters) {
    const updated = entryBySlug.get(chapter.slug)?.updatedAt?.slice(0, 10) || "";
    lines.push(
      `| ${escapeInline(chapter.title).replace(/\|/g, "\\|")} | [${chapter.slug}.md](${CHAPTERS_DIR_NAME}/${chapter.slug}.md) | ${updated} |`
    );
  }
  return `${lines.join("\n")}\n`;
}

function main() {
  const outDir = process.argv[2];
  if (!outDir) {
    console.error("Usage: node scripts/export-markdown.mjs <output-dir>");
    process.exit(2);
  }
  const rules = readJson(path.join(LATEST_DIR, "rules.json"));
  let index = { chapters: [] };
  try {
    index = readJson(path.join(LATEST_DIR, "chapters", "index.json"));
  } catch {
    console.warn("[export-markdown] chapters/index.json missing; dates will be omitted");
  }
  const entryBySlug = new Map((index.chapters || []).map((entry) => [entry.slug, entry]));

  const chapters = rules.filter((chapter) => {
    const ok = SAFE_SLUG_RE.test(chapter?.slug || "");
    if (!ok) console.warn(`[export-markdown] Skipping chapter with unsafe slug ${JSON.stringify(chapter?.slug)}`);
    return ok;
  });
  const chapterSlugByFile = new Map(chapters.map((chapter) => [chapter.file, chapter.slug]));
  const ctx = {
    // Links point at the matching chapter file.
    hrefFor: (file, anchor) => {
      const slug = chapterSlugByFile.get(file);
      return slug ? `${slug}.md${anchor ? `#${anchor}` : ""}` : "";
    },
    imageUrl: (src) => `${RULES_API_PUBLIC_URL}/${src}`,
  };

  const chaptersDir = path.join(outDir, CHAPTERS_DIR_NAME);
  fs.mkdirSync(chaptersDir, { recursive: true });
  const expected = new Set();
  for (const chapter of chapters) {
    const name = `${chapter.slug}.md`;
    expected.add(name);
    fs.writeFileSync(path.join(chaptersDir, name), renderChapter(chapter, entryBySlug.get(chapter.slug), ctx), "utf8");
  }
  // Remove chapters that no longer exist in the rules.
  for (const name of fs.readdirSync(chaptersDir)) {
    if (name.endsWith(".md") && !expected.has(name)) fs.rmSync(path.join(chaptersDir, name));
  }
  fs.writeFileSync(path.join(outDir, "README.md"), renderReadme(chapters, index), "utf8");
  console.log(`[export-markdown] Wrote ${chapters.length} chapters to ${outDir}`);
}

main();
