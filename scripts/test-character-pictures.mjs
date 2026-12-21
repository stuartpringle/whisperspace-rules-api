#!/usr/bin/env node
// Characters' pictures (a portrait and a round token, as NPCs have) and the admin character list:
// uploads, the record keeping only this API's media, old pictures cleaned up, everyone listing
// only their own characters, and admins finding anyone's.
import assert from "node:assert/strict";
import { existsSync } from "node:fs";
import { join } from "node:path";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { signup, makeAdmin, finish, php, work, mediaDir } = startCharacterApi("character-pictures");

const character = (extra = {}) => ({
  id: crypto.randomUUID(), name: "Rook", version: 1, createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(),
  attributes: { phys: 1, ref: 1, soc: 1, ment: 1 }, skills: {}, ...extra,
});

async function run() {
  const player = await signup("player@example.com");
  await player.client.req("PUT", "/account/display-name", { json: { displayName: "Kestrel" } });
  const other = await signup("other@example.com");
  const admin = await signup("admin@example.com");
  makeAdmin(admin.id);
  const P = player.client;

  const png = join(work, "face.png");
  php('$i=imagecreatetruecolor(1200,900); imagefill($i,0,0,imagecolorallocate($i,200,80,40)); imagepng($i,$argv[1]);', png);
  const { readFileSync } = await import("node:fs");
  const bytes = readFileSync(png);
  const png2 = join(work, "face2.png");
  php('$i=imagecreatetruecolor(900,900); imagefill($i,0,0,imagecolorallocate($i,20,90,200)); imagepng($i,$argv[1]);', png2);
  const bytes2 = readFileSync(png2);
  const upload = (client, kind, query = "", body = bytes) => client.req("POST", `/characters/media?kind=${kind}${query}`, { body, contentType: "image/png" });

  const portrait = await upload(P, "portrait");
  assert.equal(portrait.status, 201, JSON.stringify(portrait.data));
  const token = await upload(P, "token");
  assert.equal(token.status, 201);
  assert.notEqual(portrait.data.url, token.data.url, "the token is framed and square");
  assert.equal((await upload(P, "banner")).status, 400, "portrait or token");
  assert.equal((await P.req("POST", "/characters/media?kind=portrait", { body: Buffer.from("not a picture"), contentType: "image/png" })).status, 415);

  // Saved on the record; pictures from elsewhere are refused.
  const rook = character({ images: { portrait: portrait.data.url, token: token.data.url } });
  const created = await P.req("POST", "/characters", { json: rook });
  assert.equal(created.status, 201, JSON.stringify(created.data));
  assert.equal((await P.req("GET", `/characters/${rook.id}`)).data.images.token, token.data.url);
  const foreign = await P.req("POST", "/characters", { json: character({ images: { portrait: "https://example.com/x.webp" } }) });
  assert.equal(foreign.status, 400, "only pictures uploaded here");

  // Replacing the portrait deletes the old one (nothing else uses it).
  const oldFile = join(mediaDir, portrait.data.url.split("/").pop());
  assert.ok(existsSync(oldFile));
  const newer = await upload(P, "portrait", "", bytes2);
  const fresh = await P.req("GET", `/characters/${rook.id}`);
  const put = await P.req("PUT", `/characters/${rook.id}`, { json: { ...fresh.data, images: { ...fresh.data.images, portrait: newer.data.url } } });
  assert.equal(put.status, 200, JSON.stringify(put.data));
  assert.notEqual(newer.data.url, portrait.data.url);
  assert.ok(!existsSync(oldFile), "the replaced portrait went");

  // A copy shares the pictures: deleting one keeps them for the other.
  const copy = character({ name: "Rook copy", images: { token: token.data.url } });
  await P.req("POST", "/characters", { json: copy });
  const tokenFile = join(mediaDir, token.data.url.split("/").pop());
  assert.equal((await P.req("DELETE", `/characters/${rook.id}`)).status, 200);
  assert.ok(existsSync(tokenFile), "still used by the copy");
  assert.equal((await P.req("DELETE", `/characters/${copy.id}`)).status, 200);
  assert.ok(!existsSync(tokenFile), "gone with the last character using it");

  // Everyone lists only their own characters; admins find anyone's under /admin/characters.
  const mine = character({ name: "Vesper" });
  await P.req("POST", "/characters", { json: mine });
  await other.client.req("POST", "/characters", { json: character({ name: "Other one" }) });
  await admin.client.req("POST", "/characters", { json: character({ name: "Admin's own" }) });
  const adminOwn = await admin.client.req("GET", "/characters");
  assert.deepEqual(adminOwn.data.map((c) => c.name), ["Admin's own"], "an admin's list is their own");
  const all = await admin.client.req("GET", "/admin/characters");
  assert.equal(all.data.count, 3);
  const vesper = all.data.items.find((c) => c.name === "Vesper");
  assert.deepEqual(vesper.owner, { id: player.id, displayName: "Kestrel" });
  assert.equal(JSON.stringify(all.data).includes("player@example.com"), false, "never emails");
  assert.deepEqual((await admin.client.req("GET", "/admin/characters?q=kestrel")).data.items.map((c) => c.name), ["Vesper"], "by display name");
  assert.deepEqual((await admin.client.req("GET", "/admin/characters?q=PLAYER@example.com")).data.items.map((c) => c.name), ["Vesper"], "by exact email");
  assert.equal((await admin.client.req("GET", "/admin/characters?q=player@")).data.count, 0, "not by part of an email");
  assert.deepEqual((await admin.client.req("GET", "/admin/characters?limit=1&offset=1")).data.items.length, 1);
  assert.equal((await P.req("GET", "/admin/characters")).status, 403);
  // An admin removes one (the same route owners use).
  assert.equal((await admin.client.req("DELETE", `/characters/${mine.id}`)).status, 200);
  assert.equal((await admin.client.req("GET", "/admin/characters")).data.count, 2);
}

finish(run, "Character pictures API regression test passed");
