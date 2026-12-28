#!/usr/bin/env node
// Limits and trust regression test: record size caps, Owlbear room backups kept per user (and
// their total size), the
// admin delete-all needing CSRF, owlbear.rodeo not a trusted origin (no credentials), and pictures only from here.
import assert from "node:assert/strict";
import http from "node:http";
import { mkdirSync, readFileSync, rmSync } from "node:fs";
import { join } from "node:path";
import { startCharacterApi, ECOSYSTEM } from "./lib/character-api-test.mjs";

// Stand-in for Owlbear Rodeo's image CDN: /pic.png is a picture, /moved redirects, /big is too large.
let png = Buffer.alloc(0);
const cdn = http.createServer((req, res) => {
  if (req.url === "/pic.png") return res.writeHead(200, { "Content-Type": "image/png" }).end(png);
  if (req.url === "/moved") return res.writeHead(302, { Location: "/pic.png" }).end();
  if (req.url === "/big") return res.writeHead(200).end(Buffer.alloc(8 * 1024 * 1024));
  res.writeHead(404).end();
});
await new Promise((r) => cdn.listen(0, "127.0.0.1", r));
const cdnOrigin = `http://127.0.0.1:${cdn.address().port}`;

const { base, Client, signup, makeAdmin, php, sql, work, finish } = startCharacterApi("limits", { WS_IMAGE_IMPORT_ORIGINS: cdnOrigin, WS_CHARACTER_API_KEY: "test-api-key",
  // On MySQL (test-on-mysql.sh, as live), requests really at once.
  ...(process.env.WS_TEST_DB_DRIVER === "mysql" ? { PHP_CLI_SERVER_WORKERS: "6" } : {}) });
const guard = JSON.parse(readFileSync(join(ECOSYSTEM, "sdk/fixtures/npc-record.station-guard.json"), "utf8"));
const now = new Date().toISOString();
const character = (extra = {}) => ({ id: `c-${Math.random().toString(36).slice(2)}`, name: "Vey", attributes: { phys: 1, ref: 1, soc: 1, ment: 1 }, skills: {}, createdAt: now, updatedAt: now, version: 1, ...extra });

async function run() {
  // Requests are counted, also with a folder in the way that another system user left (this name was once shared).
  const inTheWay = join(work, "whisperspace_character_rate");
  rmSync(inTheWay, { recursive: true, force: true });
  mkdirSync(inTheWay, { mode: 0o555 });
  const left = async () => Number((await fetch(`${base}/health`)).headers.get("x-ratelimit-remaining"));
  const atFirst = await left();
  assert.equal(await left(), atFirst - 1, "each request counts towards the limit");

  const a = await signup("limits-a@example.com");
  const b = await signup("limits-b@example.com");

  // Size limits: characters and NPCs.
  const longName = await a.client.req("POST", "/characters", { json: character({ name: "x".repeat(70000) }) });
  assert.equal(longName.status, 400, "70k-character name is a 400, not a 500");
  assert.match(longName.data.details.join(" "), /too large|too long/);
  assert.equal((await a.client.req("POST", "/characters", { json: character({ name: "x".repeat(121) }) })).status, 400, "name over 120");
  assert.equal((await a.client.req("POST", "/characters", { json: character({ notes: "y".repeat(20001) }) })).status, 400, "notes over 20k");
  assert.equal((await a.client.req("POST", "/characters", { json: character({ notes: "y".repeat(20000) }) })).status, 201, "20k notes is fine");
  assert.equal((await a.client.req("POST", "/characters", { json: character({ tags: Array(501).fill("t") }) })).status, 400, "list over 500");
  const bigNpc = await a.client.req("POST", "/npcs", { json: { ...guard, id: undefined, description: "z".repeat(120000) } });
  assert.equal(bigNpc.status, 400, "120 KB NPC description");
  assert.equal((await a.client.req("POST", "/npcs", { json: { ...guard, id: undefined, name: "n".repeat(121) } })).status, 400, "NPC name over 120");
  const fastNpc = await a.client.req("POST", "/npcs", { json: { ...guard, id: undefined, movement: -50 } });
  assert.equal(fastNpc.status, 400, "negative movement");
  assert.match(fastNpc.data.details.join(" "), /movement must be at least 0/);
  assert.equal((await a.client.req("POST", "/npcs", { json: { ...guard, id: undefined, movement: 99999999999 } })).status, 400, "absurd movement");
  const okNpc = await a.client.req("POST", "/npcs", { json: { ...guard, id: undefined } });
  assert.equal(okNpc.status, 201, JSON.stringify(okNpc.data));

  // The API key works only as a header: in the address it would end up in logs.
  assert.equal((await new Client({ Authorization: "Bearer test-api-key" }).req("GET", "/obr-room-backups?roomId=any")).status, 200, "key in the header");
  assert.notEqual((await new Client().req("GET", "/obr-room-backups?roomId=any&api_key=test-api-key")).status, 200, "key in the address is ignored");

  // Room backups: each user sees and trims only their own.
  const room = "room-xyz";
  const capability = async (c) => (await c.req("POST", "/auth/obr-room-capability", { json: { roomId: room } })).data.capability;
  const capA = await capability(a.client);
  const capB = await capability(b.client);
  const snapshot = (label) => ({ createdAt: Date.now(), source: "manual", sheets: [{ tokenId: "t1", label, sheet: { name: label } }] });
  const backup = (c, cap, label) => c.req("POST", `/obr-room-backups?roomId=${room}`, { json: { snapshot: snapshot(label) }, headers: { "X-WS-OBR-Room-Capability": cap } });
  assert.equal((await backup(a.client, capA, "GM sheet")).status, 200);
  for (const n of [1, 2, 3]) assert.equal((await backup(b.client, capB, `junk ${n}`)).status, 200);
  const listA = await a.client.req("GET", `/obr-room-backups?roomId=${room}`, { headers: { "X-WS-OBR-Room-Capability": capA } });
  assert.equal(listA.data.length, 1, "B's junk backups didn't push out A's");
  const latestB = await b.client.req("GET", `/obr-room-backups/latest?roomId=${room}`, { headers: { "X-WS-OBR-Room-Capability": capB } });
  assert.match(latestB.data.backup.snapshot.sheets[0].label, /^junk/, "B sees only B's"); // same-second backups tie on created_at
  const latestA = await a.client.req("GET", `/obr-room-backups/latest?roomId=${room}`, { headers: { "X-WS-OBR-Room-Capability": capA } });
  assert.equal(latestA.data.backup.snapshot.sheets[0].label, "GM sheet");
  assert.equal((await backup(b.client, capA, "stolen cap")).status, 403, "someone else's capability can't write as them");
  const huge = { createdAt: Date.now(), source: "manual", sheets: Array(301).fill({ tokenId: "t", sheet: {} }) };
  assert.equal((await a.client.req("POST", `/obr-room-backups?roomId=${room}`, { json: { snapshot: huge }, headers: { "X-WS-OBR-Room-Capability": capA } })).status, 400, "too many sheets");
  // All of an account's backups together: past 100 MB another is refused and nothing is lost. A room's
  // own older copy doesn't count (saving replaces it), nor does anyone else's.
  const backupsOf = (id) => sql("SELECT room_id, total_bytes FROM obr_room_backups WHERE created_by_user_id=? ORDER BY room_id", id);
  const insertBackup = (id, user, inRoom, bytes) => sql("INSERT INTO obr_room_backups (id, room_id, created_by_user_id, source, data, entry_count, total_bytes, created_at) VALUES (?, ?, ?, 'manual', '{}', 0, ?, '2026-01-01T00:00:00+00:00')", id, inRoom, user, bytes);
  const limit = 100 * 1024 * 1024;
  insertBackup("full-1", a.id, "another-room", limit - 1000);
  assert.equal((await backup(a.client, capA, "still fits")).status, 200, "under the limit");
  const before = backupsOf(a.id);
  assert.equal((await backup(a.client, capA, "x".repeat(900))).status, 409, "over the limit");
  const refused = await backup(a.client, capA, "x".repeat(900));
  assert.equal(refused.data.error, "backup_space_limit");
  assert.match(refused.data.details.message, /space for room backups is full/);
  assert.deepEqual(backupsOf(a.id), before, "a refused backup removes nothing");
  assert.equal((await backup(b.client, capB, "x".repeat(900))).status, 200, "someone else's are their own");
  sql("DELETE FROM obr_room_backups WHERE created_by_user_id=?", a.id);
  insertBackup("old-1", a.id, room, limit);
  insertBackup("old-2", a.id, "another-room", 5000);
  sql("UPDATE obr_room_backups SET created_at='2025-01-01T00:00:00+00:00' WHERE id=?", "old-1");
  assert.equal((await backup(a.client, capA, "one")).status, 409, "a room's newest copy counts: it stays beside the new one");
  insertBackup("old-3", a.id, room, 100);
  assert.equal((await backup(a.client, capA, "two")).status, 200, "the copy it pushes out doesn't");
  assert.deepEqual(sql("SELECT id FROM obr_room_backups WHERE id='old-1'"), [], "pushed out");

  // Saved for six rooms at the same moment, with space for one: one is kept.
  sql("DELETE FROM obr_room_backups WHERE created_by_user_id=?", a.id);
  insertBackup("full-2", a.id, "another-room", limit - 1500);
  const rooms = await Promise.all([1, 2, 3, 4, 5, 6].map(async (n) => ({ id: `room-at-once-${n}`, pass: (await a.client.req("POST", "/auth/obr-room-capability", { json: { roomId: `room-at-once-${n}` } })).data.capability })));
  const atOnce = await Promise.all(rooms.map((r) => a.client.req("POST", `/obr-room-backups?roomId=${r.id}`, { json: { snapshot: snapshot("x".repeat(1000)) }, headers: { "X-WS-OBR-Room-Capability": r.pass } })));
  assert.deepEqual(atOnce.map((r) => r.status).sort(), [200, 409, 409, 409, 409, 409], "together they can't pass the limit");

  // The retired per-room sheet store: not with a capability.
  assert.equal((await b.client.req("PUT", `/obr-instance/i1?roomId=${room}`, { json: { sheet: character() }, headers: { "X-WS-OBR-Room-Capability": capB } })).status, 403);

  // There is no deleting everyone's characters at once, for an admin or the API key (removed 2026-12-27).
  makeAdmin(a.id);
  assert.equal((await a.client.req("DELETE", "/admin/characters?confirm=1")).status, 405);
  assert.equal((await a.client.req("GET", "/admin/characters")).data.count > 0, true, "nothing deleted");

  // owlbear.rodeo is not a trusted origin: like any unlisted origin it gets no credentials (the
  // cookie is ignored there; test-open-origin.mjs); our own sites get them.
  const cors = async (origin) => {
    const h = (await fetch(`${base}/auth/session`, { headers: { Origin: origin } })).headers;
    return [h.get("access-control-allow-origin"), h.get("access-control-allow-credentials")];
  };
  assert.deepEqual(await cors("https://www.owlbear.rodeo"), ["https://www.owlbear.rodeo", null]);
  assert.deepEqual(await cors("https://owlbear.rodeo"), ["https://owlbear.rodeo", null]);
  assert.deepEqual(await cors("https://obr.whisperspace.com"), ["https://obr.whisperspace.com", "true"]);

  // Pictures only from here: handouts, and encounter snapshots drop others.
  const ours = `${base}/npc-media/${"a".repeat(32)}.webp`;
  const spoof = `https://evil.example/character-api/npc-media/${"b".repeat(32)}.webp`;
  assert.equal((await a.client.req("POST", "/homebrew", { json: { kind: "handout", entry: { name: "Letter", image: spoof } } })).status, 400, "look-alike media URL");
  const enc = await a.client.req("POST", "/homebrew", { json: { kind: "encounter", entry: { name: "Ambush", groups: [
    { npc: { id: "g1", record: { ...guard, images: { portrait: spoof, token: ours } } }, count: 1 },
    { npc: { id: "g2", record: { ...guard, images: { portrait: spoof } } }, count: 1 },
  ] } } });
  assert.equal(enc.status, 201, JSON.stringify(enc.data));
  const groups = enc.data.item.entry.groups;
  assert.deepEqual(groups[0].npc.record.images, { token: ours }, "only our picture kept");
  assert.equal(groups[1].npc.record.images, undefined, "no pictures left");

  // Copying an Owlbear library picture for a handout: only from the allowed image origin.
  php('$i=imagecreatetruecolor(40,30); imagepng($i,$argv[1]);', `${work}/pic.png`);
  png = readFileSync(`${work}/pic.png`);
  const imported = await a.client.req("POST", "/homebrew/media/import", { json: { url: `${cdnOrigin}/pic.png` } });
  assert.equal(imported.status, 201, JSON.stringify(imported.data));
  assert.ok(imported.data.url.startsWith(`${base}/npc-media/`));
  assert.equal((await a.client.req("POST", "/homebrew", { json: { kind: "handout", entry: { name: "Map", image: imported.data.url } } })).status, 201, "imported picture is ours");
  for (const [url, status] of [
    ["https://evil.example/pic.png", 400],
    [`${cdnOrigin}@evil.example/pic.png`, 400],
    [`${cdnOrigin}\\@evil.example/pic.png`, 400],
    [`${cdnOrigin}/moved`, 422],
    [`${cdnOrigin}/big`, 413],
    [`${cdnOrigin}/missing`, 422],
  ]) assert.equal((await a.client.req("POST", "/homebrew/media/import", { json: { url } })).status, status, url);
  assert.equal((await new Client().req("POST", "/homebrew/media/import", { json: { url: `${cdnOrigin}/pic.png` } })).status, 403, "signed in only (refused at the CSRF check)");
  cdn.close();
}

finish(run, "limits API regression test passed");
