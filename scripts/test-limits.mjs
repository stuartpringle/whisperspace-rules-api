#!/usr/bin/env node
// Limits and trust regression test: record size caps, Owlbear room backups kept per user, the
// admin delete-all needing CSRF, owlbear.rodeo not a trusted origin (no credentials), and pictures only from here.
import assert from "node:assert/strict";
import http from "node:http";
import { readFileSync } from "node:fs";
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

const { base, Client, signup, makeAdmin, php, work, finish } = startCharacterApi("limits", { WS_IMAGE_IMPORT_ORIGINS: cdnOrigin, WS_CHARACTER_API_KEY: "test-api-key" });
const guard = JSON.parse(readFileSync(join(ECOSYSTEM, "sdk/fixtures/npc-record.station-guard.json"), "utf8"));
const now = new Date().toISOString();
const character = (extra = {}) => ({ id: `c-${Math.random().toString(36).slice(2)}`, name: "Vey", attributes: { phys: 1, ref: 1, soc: 1, ment: 1 }, skills: {}, createdAt: now, updatedAt: now, version: 1, ...extra });

async function run() {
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
  // The retired per-room sheet store: not with a capability.
  assert.equal((await b.client.req("PUT", `/obr-instance/i1?roomId=${room}`, { json: { sheet: character() }, headers: { "X-WS-OBR-Room-Capability": capB } })).status, 403);

  // Admin delete-all needs the CSRF token.
  makeAdmin(a.id);
  const cookieOnly = new Client();
  cookieOnly.cookies = new Map([...a.client.cookies].filter(([k]) => k !== "ws_csrf"));
  assert.equal((await cookieOnly.req("DELETE", "/admin/characters?confirm=1")).status, 403, "no CSRF token");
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
