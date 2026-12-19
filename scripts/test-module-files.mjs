#!/usr/bin/env node
// Module files regression test: chunked uploads (offsets, sizes, types checked), the quota, files
// listed in a module and as section blocks, signed links (who may have one, expiry, lasting links
// for pictures only), downloads with Range, versions keeping files, and the sweep of unused ones.
import assert from "node:assert/strict";
import { existsSync, readdirSync, readFileSync } from "node:fs";
import { join } from "node:path";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, finish, php, sql, work, base } = startCharacterApi("module-files");
const filesDir = join(work, "module-files", "files");

async function run() {
  const anon = new Client();
  const author = await signup("author@example.com");
  await author.client.req("PUT", "/account/display-name", { json: { displayName: "Sela" } });
  const gm = await signup("gm@example.com");
  const A = author.client;
  const G = gm.client;
  const list = (await A.req("POST", "/npc-lists", { json: { name: "Dock Job", visibility: "public" } })).data.list;
  const other = (await A.req("POST", "/npc-lists", { json: { name: "Other", visibility: "public" } })).data.list;

  const upload = async (client, listId, name, mime, bytes, chunk = 4 * 1024 * 1024) => {
    const start = await client.req("POST", `/npc-lists/${listId}/files`, { json: { name, mime, bytes: bytes.length } });
    if (start.status !== 201) return { start };
    const id = start.data.file.id;
    for (let at = 0; at < bytes.length; at += chunk) {
      const r = await client.req("PUT", `/npc-lists/${listId}/files/${id}?offset=${at}`, { body: bytes.subarray(at, at + chunk), contentType: "application/octet-stream" });
      assert.equal(r.status, 200, JSON.stringify(r.data));
    }
    return { start, done: await client.req("POST", `/npc-lists/${listId}/files/${id}/complete`), id };
  };

  // A PDF (two chunks, as the client sends them) and a picture.
  const pdf = Buffer.concat([Buffer.from("%PDF-1.4\n"), Buffer.alloc(5 * 1024 * 1024, 65), Buffer.from("\n%%EOF\n")]);
  const pngPath = join(work, "map.png");
  php('$i=imagecreatetruecolor(600,400); imagepng($i,$argv[1]);', pngPath);
  const png = readFileSync(pngPath);

  const book = await upload(A, list.id, "../Dock Job.pdf", "application/pdf", pdf);
  assert.equal(book.start.data.chunkSize, 4 * 1024 * 1024);
  assert.equal(book.done.status, 200, JSON.stringify(book.done.data));
  assert.deepEqual([book.done.data.file.name, book.done.data.file.bytes, book.done.data.file.status], ["Dock Job.pdf", pdf.length, "ready"], "name without a path");
  const map = await upload(A, list.id, "map.png", "image/png", png);
  assert.deepEqual([map.done.data.file.width, map.done.data.file.height], [600, 400], "pictures get their size");
  const playerMap = await upload(A, list.id, "map-players.png", "image/png", png);

  // Checks on the way in.
  assert.equal((await A.req("POST", `/npc-lists/${list.id}/files`, { json: { name: "x.exe", mime: "application/x-msdownload", bytes: 10 } })).status, 400, "only PDFs and pictures");
  assert.equal((await A.req("POST", `/npc-lists/${list.id}/files`, { json: { name: "big.png", mime: "image/png", bytes: 51 * 1024 * 1024 } })).status, 413, "pictures up to 50 MB");
  assert.equal((await G.req("POST", `/npc-lists/${list.id}/files`, { json: { name: "a.pdf", mime: "application/pdf", bytes: 10 } })).status, 404, "owner only");
  const liar = await upload(A, list.id, "fake.pdf", "application/pdf", Buffer.from("not a pdf at all"));
  assert.equal(liar.done.status, 400, "contents must match the type");
  assert.equal(sql("SELECT COUNT(*) AS n FROM module_files WHERE id = ?", liar.id)[0].n, 0, "a failed file is forgotten");
  const partial = await A.req("POST", `/npc-lists/${list.id}/files`, { json: { name: "p.pdf", mime: "application/pdf", bytes: 20 } });
  const pid = partial.data.file.id;
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/files/${pid}?offset=5`, { body: Buffer.from("%PDF-"), contentType: "application/octet-stream" })).status, 409, "chunks in order");
  const ok = await A.req("PUT", `/npc-lists/${list.id}/files/${pid}?offset=0`, { body: Buffer.from("%PDF-"), contentType: "application/octet-stream" });
  assert.equal(ok.data.received, 5);
  const again = await A.req("PUT", `/npc-lists/${list.id}/files/${pid}?offset=0`, { body: Buffer.from("%PDF-"), contentType: "application/octet-stream" });
  assert.deepEqual([again.status, again.data.details.received], [409, 5], "a chunk sent twice says where to carry on");
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/files/${pid}?offset=5`, { body: Buffer.alloc(16, 66), contentType: "application/octet-stream" })).status, 400, "not past the file's size");
  assert.equal((await A.req("POST", `/npc-lists/${list.id}/files/${pid}/complete`)).status, 409, "incomplete");
  // Quota: what's stored counts, unfinished uploads included.
  sql("UPDATE module_files SET bytes = ? WHERE id = ?", 2 * 1024 * 1024 * 1024 - 100, pid);
  assert.equal((await A.req("POST", `/npc-lists/${list.id}/files`, { json: { name: "b.pdf", mime: "application/pdf", bytes: 10 * 1024 * 1024 } })).status, 413, "quota");
  sql("UPDATE module_files SET bytes = 20 WHERE id = ?", pid);
  const listed = await A.req("GET", `/npc-lists/${list.id}/files`);
  assert.deepEqual(listed.data.items.map((f) => f.name).sort(), ["Dock Job.pdf", "map-players.png", "map.png"], "ready files only");
  assert.ok(listed.data.usedBytes >= pdf.length + 2 * png.length);

  // In the module: described files and file blocks. Unknown files, other lists' files and repeats are dropped.
  const otherFile = await upload(A, other.id, "o.png", "image/png", png);
  const put = await A.req("PUT", `/npc-lists/${list.id}/module`, { json: {
    files: [
      { id: book.id, title: "The adventure", kind: "map" },
      { id: map.id, kind: "map", gridSize: 70, playerFileId: playerMap.id, name: "hacked", bytes: 1 },
      { id: map.id, kind: "image" },
      { id: otherFile.id },
      { id: "nope" },
    ],
    sections: [{ id: "s1", title: "Docks", blocks: [{ type: "file", fileId: map.id }, { type: "file", fileId: map.id }, { type: "file", fileId: playerMap.id }, { type: "file", fileId: book.id }] }],
  } });
  assert.equal(put.status, 200, JSON.stringify(put.data));
  const files = put.data.list.module.files;
  assert.deepEqual(files.map((f) => [f.id, f.kind]), [[book.id, "pdf"], [map.id, "map"]], "a PDF is a PDF whatever it's called; repeats and strangers dropped");
  assert.equal(files[0].title, "The adventure");
  assert.deepEqual([files[1].name, files[1].bytes, files[1].width, files[1].gridSize, files[1].playerFileId], ["map.png", png.length, 600, 70, playerMap.id], "details from the upload, not the request");
  assert.deepEqual(put.data.list.module.sections[0].blocks.map((b) => b.fileId), [map.id, book.id], "file blocks: the module's files, once; the player version isn't a file of its own");

  // Links: the owner and anyone the module's shared with; not for files outside it.
  const link = async (client, fileId, query = "") => client.req("GET", `/community/lists/${list.id}/files/${fileId}/link${query}`);
  const mine = await link(A, book.id);
  assert.equal(mine.status, 200);
  assert.ok(mine.data.expiresAt, "links expire");
  assert.equal((await link(G, map.id)).status, 200, "a GM who can see the module");
  assert.equal((await link(anon, playerMap.id)).status, 200, "the player version too");
  assert.equal((await link(G, liar.id)).status, 404);
  const loose = await upload(A, list.id, "loose.png", "image/png", png);
  assert.equal((await link(A, loose.id)).status, 200, "the owner: any of the list's files");
  assert.equal((await link(G, loose.id)).status, 404, "others: only files in the module");
  assert.equal((await link(G, book.id, "?lasting=1")).status, 400, "lasting links are for pictures");
  const lasting = await link(G, map.id, "?lasting=1");
  assert.equal(lasting.data.expiresAt, null);

  // Downloads: whole, a range, from any origin; a bad or expired signature gets nothing.
  const path = (url) => url.slice(url.indexOf("/character-api") + "/character-api".length);
  const whole = await fetch(base + path(mine.data.url));
  assert.equal(whole.status, 200);
  assert.equal(whole.headers.get("content-type"), "application/pdf");
  assert.equal(Buffer.from(await whole.arrayBuffer()).equals(pdf), true, "the same bytes back");
  const part = await fetch(base + path(mine.data.url), { headers: { Range: "bytes=0-4" } });
  assert.equal(part.status, 206);
  assert.equal(await part.text(), "%PDF-");
  assert.equal(part.headers.get("content-range"), `bytes 0-4/${pdf.length}`);
  const tail = await fetch(base + path(mine.data.url), { headers: { Range: "bytes=-6" } });
  assert.equal(await tail.text(), "%%EOF\n", "the last bytes");
  const cross = await fetch(base + path(lasting.data.url), { headers: { Origin: "https://www.owlbear.rodeo" } });
  assert.equal(cross.status, 200, "any origin may load them");
  assert.equal(cross.headers.get("access-control-allow-origin"), "*");
  assert.match(cross.headers.get("cache-control"), /immutable/);
  assert.equal((await fetch(base + path(mine.data.url).replace(/sig=[^&]+/, "sig=AAAA"))).status, 404, "bad signature");
  assert.equal((await fetch(base + path(mine.data.url).replace(/exp=\d+/, "exp=0"))).status, 404, "can't make a link lasting");
  const old = Math.floor(Date.now() / 1000) - 10;
  const sign = (id, exp) => php('$k=trim(file_get_contents($argv[1])); echo rtrim(strtr(base64_encode(substr(hash_hmac("sha256","$argv[2]|$argv[3]",$k,true),0,24)),"+/","-_"),"=");', join(work, "module-files", ".link-secret"), id, String(exp));
  assert.equal((await fetch(`${base}/module-files/${book.id}?exp=${old}&sig=${sign(book.id, old)}`)).status, 410, "expired");

  // Versions keep their files; the sweep removes what nothing refers to once it's a day old.
  const published = await A.req("POST", `/npc-lists/${list.id}/versions`, { json: { label: "1", changelog: "First." } });
  assert.equal(published.status, 201, JSON.stringify(published.data));
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { sections: [] } })).status, 200, "the live module drops its files");
  assert.equal((await link(G, map.id)).status, 200, "a follower's version still has them");
  const ago = new Date(Date.now() - 2 * 86400 * 1000).toISOString();
  sql("UPDATE module_files SET created_at = ?", ago);
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { sections: [] } })).status, 200);
  const left = sql("SELECT id FROM module_files WHERE list_id = ?", list.id).map((r) => r.id).sort();
  assert.deepEqual(left, [book.id, map.id, playerMap.id].sort(), "the version's files stay; the loose picture and the unfinished upload go");
  assert.equal(existsSync(join(filesDir, `${loose.id}.png`)), false);
  assert.equal(existsSync(join(work, "module-files", "uploads", `${pid}.part`)), false);
  // Deleting the list takes every file with it.
  assert.equal((await A.req("DELETE", `/npc-lists/${list.id}`)).status, 200);
  assert.equal(sql("SELECT COUNT(*) AS n FROM module_files WHERE list_id = ?", list.id)[0].n, 0);
  assert.deepEqual(readdirSync(filesDir).filter((f) => !f.startsWith(otherFile.id)), [], "only the other list's file is left on disk");
}

finish(run, "Module files API regression test passed");
