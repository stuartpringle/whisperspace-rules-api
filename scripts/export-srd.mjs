// scripts/export-srd.mjs
// Writes the Whisperspace System Reference Document (SRD) as one Markdown file: a frozen snapshot of
// the mechanics chapters of one rules version, with setting names taken out, and the official
// bestiary's stat blocks (decided 19 Dec 2026; .codex/plans/creator-kit.md). The rules are the
// published ones (public/rules-api/latest); the export refuses any other version than SRD_RULES_VERSION,
// so a later rules change can't slip into SRD 1.0.
//
// Usage: node scripts/export-srd.mjs <output-dir> [--npcs <records.json>] [--site-entry <file.md>] [--draft]
//   --npcs        official NPC records (a JSON array of NpcRecordV1) instead of fetching them
//                 from the live API (GET /character-api/npcs?scope=official, then each record)
//   --site-entry  also write the site's Statamic entry (creator_licences/srd-1-0.md) with the same text
//   --draft       mark that entry as a draft (the page says so) until the SRD is published
//
// Writes <output-dir>/whisperspace-srd-<version>.md and its pictures under <output-dir>/images/.
// The text is scrubbed by the REWRITES below; the export stops if a setting name is left in it,
// or if a rewrite would break a paragraph's bold or links.

import fs from "node:fs";
import path from "node:path";
import process from "node:process";
import { pathToFileURL } from "node:url";
import { SAFE_SLUG_RE, escapeInline, renderSection } from "./lib/rules-markdown.mjs";

const ROOT = process.cwd();
const LATEST_DIR = path.join(ROOT, "public", "rules-api", "latest");
const ECOSYSTEM = process.env.WS_ECOSYSTEM_ROOT || path.resolve(ROOT, "..");
const CHARACTER_API = (process.env.CHARACTER_API_URL || "https://rules-api.whisperspace.com/character-api").replace(/\/+$/, "");
// Where the site serves the SRD's pictures (the creators branch: public/assets/creators/srd-1-0/).
const IMAGE_BASE = (process.env.SRD_IMAGE_BASE || "https://whisperspace.com/assets/creators/srd-1-0").replace(/\/+$/, "");

/** SRD 1.0 is rules 0.2.0 (generated 14 Dec 2026). */
const SRD_RULES_VERSION = "0.2.0";

/** Chapters in, in the SRD's order (agreed 19 Dec). Left out: the setting, the voice chapters and the empty ones. */
const CHAPTERS = [
  "core-mechanics",
  "core-game-principles",
  "attributes-and-skills",
  "character-creation",
  "character-progression",
  "archetypes-and-feats",
  "combat",
  "conditions",
  "health-wounds",
  "stress",
  "movement",
  "stealth",
  "environments",
  "resting",
  "hacking",
  "nanomancy",
  "empaths",
  "equipment-gear",
  "starships",
  "enemy-npcs-villains-and-monsters",
];

/** Chapters whose text is replaced by a note (Resting's text is a fragment pointing at Downtime, not yet written). */
const REPLACED = {
  resting: "Resting rules come in a later version of this document, with the Downtime rules.",
};

/**
 * Setting names out (agreed 19 Dec), applied in order to every text, span and heading. "Whisperspace"
 * means two things in the rules: the game (becomes "the game") and the void ships travel through
 * (becomes "the void", a placeholder until Stuart picks the word). Whisper-Touched becomes
 * Void-Touched (proposed).
 */
const REWRITES = [
  // The place.
  ["travel through the starless void; while in Whisperspace", "travel through the starless void; while in the void"],
  ["the mysteries of Whisperspace itself", "the mysteries of the void itself"],
  ["enter Whisperspace at jump points", "enter the void at jump points"],
  ["Whisperspace entrance", "void entrance"],
  ["true nature of Whisperspace", "true nature of the void"],
  ["nothingness within Whisperspace", "nothingness within the void"],
  ["caused by Whisperspace itself", "caused by the void itself"],
  ["emerge from Whisperspace changed", "emerge from the void changed"],
  ["travelling through Whisperspace", "travelling through the void"],
  ["Whisperspace is poorly understood", "The void is poorly understood"],
  ["what Whisperspace really is", "what the void really is"],
  // The game.
  ["To save room in this version of the rulebook, I’ve put these in another document: Whisperspace Prebuilt Ships", "Prebuilt ship models aren’t part of this document."],
  ["Whisperspace Prebuilt Ships", ""],
  ["an integral part of Whisperspace;", "an integral part of the game;"],
  ["In Whisperspace, ", "In the game, "],
  ["Characters in Whisperspace", "Characters in the game"],
  ["playing Whisperspace.", "playing the game."],
  ["Whisperspace’s ruleset", "the game’s ruleset"],
  ["the Whisperspace system", "the game’s system"],
  ["Whisperspace includes many frameworks", "The game includes many frameworks"],
  ["choices in Whisperspace will", "choices in the game will"],
  ["NPCs in Whisperspace use", "NPCs in the game use"],
  ["relatively uncommon in Whisperspace,", "relatively uncommon in the game’s setting,"],
  ["Whisperspace uses", "the game uses"],
  ["Starships in Whisperspace", "Starships in the game"],
  // Other names.
  ["Whisper-Touched", "Void-Touched"],
  ["Kessler Burner", "Burner"],
  ["all over the Shatterbelt", "all over settled space"],
];
/** Headings that are a setting name on their own. */
const TITLE_REWRITES = { Whisperspace: "The Void" };
const SLUG_REWRITES = [
  [/whisper-touched/g, "void-touched"],
  [/^whisperspace$/, "the-void"],
];
/**
 * Names that mustn't be left in the SRD's text (the front matter, added afterwards, names the game).
 * Empaths, Nanomancers and Sensitives stay: they are rule terms with their own chapters.
 */
const FORBIDDEN = [
  "Whisperspace", "Whisper-Touched", "Whisper Touched", "Shatterbelt", "Halcyon", "Anchorate", "Kessler", "Orrica",
  "Whisper Cult", "Children of Silence", "New Dawn", "Kael", "Black Sun",
];

const readJson = (file) => JSON.parse(fs.readFileSync(file, "utf8"));
const scrub = (text) => REWRITES.reduce((s, [from, to]) => s.split(from).join(to), String(text ?? ""));
const scrubSlug = (slug) => SLUG_REWRITES.reduce((s, [re, to]) => s.replace(re, to), String(slug ?? ""));

/** Rewrites a block's text and spans together; stops if a span no longer matches its text. */
function scrubBlock(block, where) {
  const out = { ...block };
  if (typeof out.text === "string") out.text = scrub(out.text);
  if (Array.isArray(out.spans)) {
    out.spans = out.spans.map((span) => ({ ...span, text: scrub(span.text) }));
    let cursor = 0;
    for (const span of out.spans) {
      if (!span.text) continue;
      const at = out.text.indexOf(span.text, cursor);
      if (at < 0) throw new Error(`A rewrite broke a span in ${where}: ${JSON.stringify(span.text)} is no longer in ${JSON.stringify(out.text)}`);
      cursor = at + span.text.length;
    }
  }
  for (const key of ["items", "blocks"]) if (Array.isArray(out[key])) out[key] = out[key].map((b) => scrubBlock(b, where));
  if (Array.isArray(out.rows)) out.rows = out.rows.map((row) => row.map((cell) => scrubBlock(cell, where)));
  if (typeof out.alt === "string") out.alt = scrub(out.alt);
  return out;
}

function scrubSection(section, chapterSlug) {
  const title = TITLE_REWRITES[section.title] ?? scrub(section.title);
  return {
    ...section,
    title,
    slug: scrubSlug(section.slug),
    content: (section.content || []).map((b) => scrubBlock(b, `${chapterSlug} › ${title}`)),
    sections: (section.sections || []).map((s) => scrubSection(s, chapterSlug)),
  };
}

/**
 * Anchors for one document: a section keeps its slug unless the slug comes up more than once,
 * then it's "<chapter>-<slug>" (and "-2", "-3" within a chapter). Links resolve to the first
 * section with that slug in the linked chapter.
 */
function planAnchors(chapters) {
  const count = new Map();
  const visit = (s, fn) => {
    fn(s);
    for (const c of s.sections || []) visit(c, fn);
  };
  for (const ch of chapters) visit(ch, (s) => count.set(s.slug, (count.get(s.slug) || 0) + 1));
  const bySection = new Map();
  const byLink = new Map();
  const used = new Set();
  for (const ch of chapters) {
    visit(ch, (s) => {
      let id = s === ch || count.get(s.slug) === 1 ? s.slug : `${ch.slug}-${s.slug}`;
      for (let n = 2; used.has(id); n++) id = `${s === ch || count.get(s.slug) === 1 ? s.slug : `${ch.slug}-${s.slug}`}-${n}`;
      used.add(id);
      bySection.set(s, id);
      const key = `${ch.file}#${s.slug}`;
      if (!byLink.has(key)) byLink.set(key, id);
    });
  }
  return { bySection, byLink };
}

/** Official NPC records: from --npcs, or every official NPC on the live API. */
async function officialNpcs(file) {
  if (file) return readJson(file);
  const list = await fetch(`${CHARACTER_API}/npcs?scope=official`).then((r) => {
    if (!r.ok) throw new Error(`Couldn't list official NPCs (HTTP ${r.status})`);
    return r.json();
  });
  const records = [];
  for (const item of list.items || []) {
    const res = await fetch(`${CHARACTER_API}/npcs/${encodeURIComponent(item.id)}`);
    if (!res.ok) throw new Error(`Couldn't read official NPC ${item.id} (HTTP ${res.status})`);
    records.push((await res.json()).record);
  }
  return records;
}

/** The sdk (stat blocks, gear) and its creator kit (SRD version, credit line), through the sdk's own tsx. */
async function loadSdk() {
  const tsx = await import(pathToFileURL(path.join(ECOSYSTEM, "sdk/node_modules/tsx/dist/esm/api/index.mjs")).href);
  const [main, kit] = await Promise.all(["index.ts", "creatorKit.ts"].map((f) => tsx.tsImport(path.join(ECOSYSTEM, "sdk/src", f), import.meta.url)));
  return { ...main, ...kit };
}

function args(argv) {
  const out = { dir: null, npcs: null, siteEntry: null, draft: false };
  for (let i = 0; i < argv.length; i++) {
    if (argv[i] === "--npcs") out.npcs = argv[++i];
    else if (argv[i] === "--site-entry") out.siteEntry = argv[++i];
    else if (argv[i] === "--draft") out.draft = true;
    else if (!out.dir) out.dir = argv[i];
  }
  return out;
}

async function main() {
  const opts = args(process.argv.slice(2));
  if (!opts.dir) {
    console.error("Usage: node scripts/export-srd.mjs <output-dir> [--npcs <records.json>] [--site-entry <file.md>] [--draft]");
    process.exit(2);
  }
  const meta = readJson(path.join(LATEST_DIR, "meta.json"));
  if (meta.version !== SRD_RULES_VERSION) {
    throw new Error(`SRD 1.0 is rules ${SRD_RULES_VERSION}; the published rules are ${meta.version}. A new rules version means a new SRD version.`);
  }
  const sdk = await loadSdk();
  const rules = readJson(path.join(LATEST_DIR, "rules.json"));

  const chapters = CHAPTERS.map((slug) => {
    const chapter = rules.find((c) => c.slug === slug);
    if (!chapter) throw new Error(`Chapter ${slug} is missing from rules ${meta.version}`);
    if (REPLACED[slug]) return { ...chapter, content: [{ type: "paragraph", text: REPLACED[slug], spans: [] }], sections: [] };
    return scrubSection(chapter, slug);
  });
  const anchors = planAnchors(chapters);
  const included = new Set(chapters.map((c) => c.file));
  const images = new Set();
  const ctx = {
    // Links within the SRD stay links; links to chapters it leaves out become plain text.
    hrefFor: (file, anchor) => {
      if (!included.has(file)) return "";
      const chapter = chapters.find((c) => c.file === file);
      return `#${anchors.byLink.get(`${file}#${scrubSlug(anchor || chapter.slug)}`) ?? chapter.slug}`;
    },
    imageUrl: (src) => {
      if (!SAFE_SLUG_RE.test(path.basename(src, path.extname(src)))) return "";
      images.add(src);
      return `${IMAGE_BASE}/${path.basename(src)}`;
    },
    anchorFor: (section) => anchors.bySection.get(section),
  };
  const body = chapters.map((c) => renderSection(c, 2, ctx));

  // The bestiary: each official NPC's stat block, written by the sdk (faction left out: setting names).
  const npcs = (await officialNpcs(opts.npcs)).slice().sort((a, b) => (a.tier ?? 0) - (b.tier ?? 0) || String(a.name).localeCompare(String(b.name)));
  if (npcs.length) {
    const gear = await sdk.loadNpcGearData(async (file) => readJson(path.join(LATEST_DIR, file)));
    const blocks = npcs.map((record) => {
      const text = scrub(sdk.npcToStatBlockText({ ...record, faction: null }, gear));
      return `### ${escapeInline(scrub(record.name))}\n\n\`\`\`text\n${text.replace(/```/g, "'''")}\n\`\`\``;
    });
    body.push(`<a id="bestiary"></a>\n## Bestiary\n\nStat blocks for the official bestiary, in the format of the NPC Stat Block Template above.\n\n${blocks.join("\n\n")}`);
  } else {
    console.warn("[export-srd] No official NPCs: the Bestiary chapter is left out.");
  }
  const text = body.join("\n\n");

  const left = FORBIDDEN.flatMap((name) => {
    const hits = [];
    for (let at = text.indexOf(name); at >= 0; at = text.indexOf(name, at + 1)) hits.push(`${name}: …${text.slice(Math.max(0, at - 60), at + 60).replace(/\n/g, " ")}…`);
    return hits;
  });
  if (left.length) throw new Error(`Setting names left in the SRD:\n${left.join("\n")}`);

  const title = `Whisperspace System Reference Document ${sdk.SRD_VERSION}`;
  const front = [
    `# ${title}`,
    "",
    `By ${sdk.CREATOR_LICENSOR}. Rules version ${meta.version}.`,
    "",
    `This document is licensed under the [Creative Commons Attribution 4.0 International licence (CC BY 4.0)](https://creativecommons.org/licenses/by/4.0/). You may copy, change and share it, and use it in your own products, including ones you sell, as long as you give credit. To give credit, include this line:`,
    "",
    `> ${sdk.srdCredit()}`,
    "",
    "Not licensed: the Whisperspace name and other trademarks, the setting's names, the logo and all art. The Whisperspace Badge Licence covers the badge and a list of setting names (https://whisperspace.com/licence).",
    "",
    "## Contents",
    "",
    ...chapters.map((c) => `- [${escapeInline(c.title)}](#${anchors.bySection.get(c)})`),
    ...(npcs.length ? ["- [Bestiary](#bestiary)"] : []),
  ].join("\n");
  const markdown = `${front}\n\n${text}\n`;

  fs.mkdirSync(path.join(opts.dir, "images"), { recursive: true });
  const fileName = `whisperspace-srd-${sdk.SRD_VERSION}.md`;
  fs.writeFileSync(path.join(opts.dir, fileName), markdown, "utf8");
  for (const src of images) fs.copyFileSync(path.join(LATEST_DIR, src), path.join(opts.dir, "images", path.basename(src)));
  if (opts.siteEntry) {
    // The site page: the same text under the licence page's template (the heading comes from the title).
    const entry = [
      "---",
      "id: 5c2e9a7d-4b1f-4e8a-9d3c-2f6b8a1e0c47",
      `title: '${title}'`,
      `download: /assets/creators/${fileName}`,
      ...(opts.draft ? ["draft_notice: true"] : []),
      "---",
      markdown.replace(/^# .*\n\n/, ""),
    ].join("\n");
    fs.writeFileSync(opts.siteEntry, entry, "utf8");
  }
  console.log(`[export-srd] Wrote ${fileName}: ${chapters.length} chapters, ${npcs.length} official NPCs, ${images.size} picture(s).`);
}

main().catch((error) => {
  console.error(`[export-srd] ${error.message}`);
  process.exit(1);
});
