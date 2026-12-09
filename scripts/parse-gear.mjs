// scripts/parse-gear.mjs
// Parse rules gear tables from src/data/rules/equipment-gear.yaml into data YAML files.

import fs from "node:fs";
import path from "node:path";
import YAML from "yaml";
import { cellText } from "./lib/rules-cell.mjs";

const ROOT = process.cwd();
const RULES_GEAR = path.join(ROOT, "src", "data", "rules", "equipment-gear.yaml");

const OUT_WEAPONS = path.join(ROOT, "src", "data", "weapons.yaml");
const OUT_ARMOUR = path.join(ROOT, "src", "data", "armour.yaml");
const OUT_ITEMS = path.join(ROOT, "src", "data", "items.yaml");
const OUT_CYBERWARE = path.join(ROOT, "src", "data", "cyberware.yaml");
const OUT_NARCOTICS = path.join(ROOT, "src", "data", "narcotics.yaml");
const OUT_HACKING = path.join(ROOT, "src", "data", "hacking_gear.yaml");
const OUT_WEAPON_KEYWORDS = path.join(ROOT, "src", "data", "weapon_keywords.yaml");
const OUT_ARMOUR_KEYWORDS = path.join(ROOT, "src", "data", "armour_keywords.yaml");

function slugify(name) {
  return String(name || "")
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, "_")
    .replace(/^_+|_+$/g, "");
}

function parseNumber(v, fallback = 0) {
  const n = Number(String(v ?? "").replace(/[^0-9.-]/g, ""));
  return Number.isFinite(n) ? n : fallback;
}

function parseTier(v) {
  const m = String(v ?? "").match(/(\d+)/);
  return m ? Number(m[1]) : parseNumber(v, 0);
}

/** "A, B (1, 2), C" -> ["A", "B (1, 2)", "C"]: commas inside brackets don't split. */
function splitKeywords(text) {
  const raw = String(text ?? "").trim();
  if (!raw || raw === "-" || /^none$/i.test(raw)) return [];
  const out = [];
  let depth = 0;
  let current = "";
  for (const ch of raw) {
    if (ch === "(") depth++;
    if (ch === ")") depth = Math.max(0, depth - 1);
    if (ch === "," && depth === 0) {
      out.push(current);
      current = "";
    } else {
      current += ch;
    }
  }
  out.push(current);
  return out.map((s) => s.trim()).filter(Boolean);
}

/** A keyword's name without its value: "Resist (Ballistic 1)" and "Resist (Type X)" -> "resist". */
function keywordBase(text) {
  return String(text ?? "").replace(/\s*\(.*$/, "").trim().toLowerCase();
}

function tableToTextRows(table) {
  return (table?.rows ?? []).map((row) => row.map((cell) => cellText(cell)));
}


function collectTables(node, out = []) {
  const content = node?.content ?? [];
  content.forEach((b) => {
    if (b?.type === "table") out.push(b);
  });
  (node?.sections ?? []).forEach((s) => collectTables(s, out));
  return out;
}

function getCategory(tableRows) {
  const first = (tableRows[0] ?? [])[0] ?? "";
  return first.trim().toLowerCase();
}

function buildIndexMap(headerRow) {
  const map = new Map();
  headerRow.forEach((h, i) => {
    map.set(String(h).toLowerCase(), i);
  });
  return map;
}

function getCell(row, map, key) {
  const idx = map.get(key);
  if (idx === undefined) return "";
  return row[idx] ?? "";
}

function normalizeEffectKey(raw) {
  const key = String(raw ?? "").trim().toLowerCase().replace(/[^a-z0-9\s_]/g, "").replace(/\s+/g, " ");
  if (!key) return "";
  if (key === "cuf" || key === "cool under fire") return "cool_under_fire";
  if (key === "inventory slots" || key === "inventory slot" || key === "carrying capacity") return "carrying_capacity";
  if (["phys", "ref", "soc", "ment"].includes(key)) return key;
  return key.replace(/\s+/g, "_");
}

function inferGameplayEffectsFromText(raw) {
  const text = String(raw ?? "");
  if (!text.trim()) return [];
  const lower = text.toLowerCase();
  const out = [];
  const push = (k, amt) => {
    const key = normalizeEffectKey(k);
    const num = Number(amt);
    if (!key || !Number.isFinite(num) || num === 0) return;
    const sign = num >= 0 ? "+" : "-";
    out.push(`${key}${sign}${Math.abs(Math.trunc(num))}`);
  };

  const p1 = /(?:increase|decrease|reduce|gain|lose|grant|grants|add|adds)\s+([a-z][a-z\s_]+?)\s+(?:by\s+)?\(?([+\-]?\d+)\)?/gi;
  let m;
  while ((m = p1.exec(text)) !== null) {
    const phrase = String(m[0] ?? "").toLowerCase();
    if (phrase.includes("penalty die") || phrase.includes("bonus die")) continue;
    const key = m[1];
    let amt = Number(m[2]);
    if (!Number.isFinite(amt)) continue;
    if (phrase.includes("decrease") || phrase.includes("reduce") || phrase.includes("lose")) {
      amt = -Math.abs(amt);
    }
    push(key, amt);
  }

  const p2 = /([+\-]\d+)\s*(?:to|for)\s+([a-z][a-z\s_]+?)(?=$|[.,;:])/gi;
  while ((m = p2.exec(text)) !== null) {
    const before = lower.slice(Math.max(0, m.index - 20), m.index);
    if (before.includes("penalty die") || before.includes("bonus die")) continue;
    push(m[2], Number(m[1]));
  }

  const p3 = /([+\-]?\d+)\s*(inventory slots?|carrying capacity|cool under fire|cuf)\b/gi;
  while ((m = p3.exec(text)) !== null) {
    push(m[2], Number(m[1]));
  }

  return Array.from(new Set(out));
}

function getGameplayEffects(row, map, ...textSources) {
  const raw =
    getCell(row, map, "gameplay effects") ||
    getCell(row, map, "gameplay effect") ||
    getCell(row, map, "gameplay");
  const text = String(raw ?? "").trim();
  if (text && text !== "-") return text;

  const inferred = inferGameplayEffectsFromText(textSources.join(" "));
  if (inferred.length) {
    return inferred.join(", ");
  }
  return "";
}

function parseWeapons(tableRows) {
  const header = tableRows[1] ?? [];
  const map = buildIndexMap(header);
  const out = [];
  for (const row of tableRows.slice(2)) {
    const name = getCell(row, map, "name");
    if (!name) continue;
    const type = getCell(row, map, "type") || getCell(row, map, "class");
    const id = slugify(name);
    const typeNorm = String(type).toLowerCase();
    let skillId = "weapons_medium";
    if (typeNorm.startsWith("light")) skillId = "weapons_light";
    else if (typeNorm.startsWith("med")) skillId = "weapons_medium";
    else if (typeNorm.startsWith("heavy")) skillId = "weapons_heavy";
    else if (typeNorm.startsWith("exotic")) skillId = "weapons_exotic";
    else if (typeNorm.startsWith("melee")) skillId = "melee_weapons";
    else if (typeNorm.startsWith("unarmed")) skillId = "melee_unarmed";

    const dc = parseNumber(getCell(row, map, "dc"));
    const dmg = parseNumber(getCell(row, map, "dmg"));
    const rng = getCell(row, map, "rng");
    const ammo = parseNumber(getCell(row, map, "ammo"));
    const bulk = parseNumber(getCell(row, map, "blk"));
    const req = getCell(row, map, "req.") || getCell(row, map, "req");
    const special = getCell(row, map, "special") || getCell(row, map, "traits");
    const damageType = getCell(row, map, "damage type");
    const cost = parseNumber(getCell(row, map, "cost"));
    const gameplayEffects = getGameplayEffects(row, map, special, name);

    const item = {
      id,
      name,
      skillId,
      useDC: dc,
      damage: dmg,
      range: rng,
      ammo,
      bulk,
      cost,
    };
    if (req && req !== "-") item.req = req;
    const keywords = splitKeywords(special);
    if (keywords.length) item.keywords = keywords;
    if (damageType && damageType !== "-") item.damageType = damageType;
    if (gameplayEffects) item.gameplayEffects = gameplayEffects;
    out.push(item);
  }
  return out;
}

function parseArmor(tableRows) {
  const header = tableRows[1] ?? [];
  const map = buildIndexMap(header);
  const out = [];
  for (const row of tableRows.slice(2)) {
    const name = getCell(row, map, "name");
    if (!name) continue;
    const id = slugify(name);
    const prot = parseNumber(getCell(row, map, "prot"));
    const durability = parseNumber(getCell(row, map, "durability"));
    const bulk = parseNumber(getCell(row, map, "blk"));
    const req = getCell(row, map, "req.") || getCell(row, map, "req");
    const special = getCell(row, map, "special") || getCell(row, map, "traits");
    const cost = parseNumber(getCell(row, map, "cost"));
    const gameplayEffects = getGameplayEffects(row, map, special, name);

    const item = {
      id,
      name,
      protection: prot,
      durability,
      bulk,
      cost,
    };
    if (req && req !== "-") item.req = req;
    if (special && special !== "-") item.special = special;
    if (gameplayEffects) item.gameplayEffects = gameplayEffects;
    out.push(item);
  }
  return out;
}

function parseItems(tableRows) {
  const header = tableRows[1] ?? [];
  const map = buildIndexMap(header);
  const out = [];
  for (const row of tableRows.slice(2)) {
    const name = getCell(row, map, "item name") || getCell(row, map, "name");
    if (!name) continue;
    const effect = getCell(row, map, "effect");
    const uses = getCell(row, map, "uses");
    const bulk = parseNumber(getCell(row, map, "bulk"));
    const cost = parseNumber(getCell(row, map, "cost"));
    const gameplayEffects = getGameplayEffects(row, map, effect, name);
    const item = { name, effect, uses, bulk, cost };
    if (gameplayEffects) item.gameplayEffects = gameplayEffects;
    out.push(item);
  }
  return out;
}

function parseCyberware(tableRows) {
  const header = tableRows[1] ?? [];
  const map = buildIndexMap(header);
  const out = [];
  for (const row of tableRows.slice(2)) {
    const name = getCell(row, map, "name");
    if (!name) continue;
    const tier = parseTier(getCell(row, map, "tier"));
    const effect = getCell(row, map, "effect");
    const installationDifficulty = parseNumber(getCell(row, map, "installation difficulty"));
    const requirements = getCell(row, map, "req.") || getCell(row, map, "req");
    const physicalImpact = getCell(row, map, "physical impact");
    const cost = parseNumber(getCell(row, map, "cost"));
    out.push({
      name,
      tier,
      effect,
      installationDifficulty,
      requirements: requirements || "-",
      physicalImpact,
      cost,
    });
  }
  return out;
}

function parseNarcotics(tableRows) {
  const header = tableRows[1] ?? [];
  const map = buildIndexMap(header);
  const out = [];
  for (const row of tableRows.slice(2)) {
    const name = getCell(row, map, "name");
    if (!name) continue;
    const effect = getCell(row, map, "effect");
    const uses = parseNumber(getCell(row, map, "uses"));
    const addictionScore = parseNumber(getCell(row, map, "addiction score"));
    const legality = getCell(row, map, "legality");
    const cost = parseNumber(getCell(row, map, "cost"));
    out.push({ name, effect, uses, addictionScore, legality, bulk: 1, cost });
  }
  return out;
}

function parseRigs(tableRows) {
  const header = tableRows[1] ?? [];
  const map = buildIndexMap(header);
  const out = [];
  for (const row of tableRows.slice(2)) {
    const name = getCell(row, map, "name");
    if (!name) continue;
    const systemTierAccess = parseTier(getCell(row, map, "system tier access"));
    const maxSoftwareTier = parseTier(getCell(row, map, "max software tier"));
    const bulk = parseNumber(getCell(row, map, "bulk"));
    const cost = parseNumber(getCell(row, map, "cost"));
    out.push({ name, systemTierAccess, maxSoftwareTier, bulk, cost });
  }
  return out;
}

function parseSoftware(tableRows) {
  const header = tableRows[1] ?? [];
  const map = buildIndexMap(header);
  const out = [];
  for (const row of tableRows.slice(2)) {
    const name = getCell(row, map, "software") || getCell(row, map, "name");
    if (!name) continue;
    const tier = parseTier(getCell(row, map, "tier"));
    const notes = getCell(row, map, "notes");
    const cost = parseNumber(getCell(row, map, "cost"));
    out.push({ name, tier, notes, cost });
  }
  return out;
}

function parseKeywordTable(tableRows) {
  // Unlike the other gear tables, this one has no header row: row 0 is the
  // title bar, and every row after that is a name/description pair.
  const out = [];
  for (const row of tableRows.slice(1)) {
    const name = (row[0] ?? "").trim();
    const description = (row[1] ?? "").trim();
    if (!name) continue;
    out.push({ name, description });
  }
  return out;
}

function writeYaml(filePath, data) {
  const doc = YAML.stringify(data, { indent: 2 });
  fs.writeFileSync(filePath, doc, "utf8");
}

function main() {
  if (!fs.existsSync(RULES_GEAR)) {
    console.error(`[parse-gear] Missing ${RULES_GEAR}`);
    process.exit(1);
  }
  const raw = fs.readFileSync(RULES_GEAR, "utf8");
  const parsed = YAML.parse(raw);
  const tables = collectTables(parsed, []);

  let weapons = [];
  let armor = [];
  let items = [];
  let cyberware = [];
  let narcotics = [];
  let rigs = [];
  let software = [];
  let weaponKeywords = [];
  let armourKeywords = [];

  for (const table of tables) {
    const rows = tableToTextRows(table);
    if (rows.length < 2) continue;
    const cat = getCategory(rows);
    if (cat === "weapons") weapons = parseWeapons(rows);
    else if (cat === "armour" || cat === "armor") armor = parseArmor(rows);
    else if (cat === "items") items = parseItems(rows);
    else if (cat === "cyberware") cyberware = parseCyberware(rows);
    else if (cat === "narcotics") narcotics = parseNarcotics(rows);
    else if (cat === "rigs") rigs = parseRigs(rows);
    else if (cat === "software") software = parseSoftware(rows);
    else if (cat === "weapon keywords") weaponKeywords = parseKeywordTable(rows);
    else if (cat === "armour keywords" || cat === "armor keywords") armourKeywords = parseKeywordTable(rows);
  }

  // Armour traits that are all armour keywords become `keywords` (like weapons); free text such
  // as the EVA suits' rules stays only in `special`.
  const armourKeywordBases = new Set(armourKeywords.map((k) => keywordBase(k.name)));
  for (const piece of armor) {
    const traits = splitKeywords(piece.special);
    if (traits.length && traits.every((t) => armourKeywordBases.has(keywordBase(t)))) piece.keywords = traits;
    if (/^none$/i.test(piece.special ?? "")) delete piece.special;
  }
  // Stable ids for every catalog entry (weapons and armour already have them).
  const withIds = (list) => list.map((entry) => ({ id: slugify(entry.name), ...entry }));
  items = withIds(items);
  cyberware = withIds(cyberware);
  narcotics = withIds(narcotics);
  rigs = withIds(rigs);
  software = withIds(software);

  writeYaml(OUT_WEAPONS, { weapons });
  writeYaml(OUT_ARMOUR, { armor });
  writeYaml(OUT_ITEMS, { items });
  writeYaml(OUT_CYBERWARE, { cyberware });
  writeYaml(OUT_NARCOTICS, { narcotics });
  writeYaml(OUT_HACKING, { rigs, software });
  writeYaml(OUT_WEAPON_KEYWORDS, { keywords: weaponKeywords });
  writeYaml(OUT_ARMOUR_KEYWORDS, { keywords: armourKeywords });

  console.log("[parse-gear] Wrote weapons, armour, items, cyberware, narcotics, hacking_gear, weapon_keywords, armour_keywords.");
}

main();
