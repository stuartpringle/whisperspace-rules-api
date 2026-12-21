#!/usr/bin/env node
// Module files regression test: chunked uploads (offsets, sizes, types checked), the quota, files
// listed in a module and as section blocks, signed links (who may have one, expiry, lasting links
// for pictures only), downloads with Range, versions keeping files, the sweep of unused ones, and
// AI maps (admins queue, the worker's picture becomes a module file).
import assert from "node:assert/strict";
import { existsSync, readdirSync, readFileSync } from "node:fs";
import { join } from "node:path";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, makeAdmin, finish, php, sql, work, base, workerKey } = startCharacterApi("module-files");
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
  // Quota: what's stored counts, unfinished uploads included. Free accounts: 200 MB, PDFs up to
  // 100 MB; supporters (anyone who has paid): 2 GB, PDFs up to 300 MB.
  const MB = 1024 * 1024;
  const startPdf = (bytes) => A.req("POST", `/npc-lists/${list.id}/files`, { json: { name: "b.pdf", mime: "application/pdf", bytes } });
  const limits = (await A.req("GET", `/npc-lists/${list.id}/files`)).data;
  assert.deepEqual([limits.quotaBytes, limits.pdfMaxBytes], [200 * MB, 100 * MB], "free limits");
  const bigFree = await startPdf(101 * MB);
  assert.deepEqual([bigFree.status, bigFree.data.error, bigFree.data.details?.maxBytes], [413, "file_too_large", 100 * MB], "free PDFs up to 100 MB");
  sql("UPDATE module_files SET bytes = ? WHERE id = ?", 200 * MB - 100, pid);
  const full = await startPdf(10 * MB);
  assert.deepEqual([full.status, full.data.error, full.data.details?.quotaBytes], [413, "quota_exceeded", 200 * MB], "free quota");
  sql("INSERT INTO user_supporters (user_id, since, until, source) VALUES (?, ?, NULL, 'test')", author.id, new Date().toISOString());
  const paid = (await A.req("GET", `/npc-lists/${list.id}/files`)).data;
  assert.deepEqual([paid.quotaBytes, paid.pdfMaxBytes], [2048 * MB, 300 * MB], "supporter limits");
  assert.equal((await startPdf(301 * MB)).status, 413, "supporters' PDFs up to 300 MB");
  const roomy = await startPdf(150 * MB);
  assert.equal(roomy.status, 201, "a supporter's 150 MB PDF fits");
  sql("DELETE FROM module_files WHERE id = ?", roomy.data.file.id);
  sql("UPDATE module_files SET bytes = ? WHERE id = ?", 2048 * MB - 100, pid);
  assert.equal((await startPdf(10 * MB)).status, 413, "supporter quota");
  sql("DELETE FROM user_supporters WHERE user_id = ?", author.id);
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

  // AI maps: admins only; the worker draws it and the picture becomes one of the module's files.
  assert.equal((await A.req("POST", `/npc-lists/${list.id}/map-jobs`, { json: { description: "A smugglers' dock" } })).status, 403, "admins only");
  makeAdmin(author.id);
  assert.equal((await A.req("POST", `/npc-lists/${list.id}/map-jobs`, { json: { description: " " } })).status, 400, "needs a description");
  const queued = await A.req("POST", `/npc-lists/${list.id}/map-jobs`, { json: { description: "A smugglers' dock with crates and a crane", squares: 99, aspect: "square", title: "The Dock" } });
  assert.equal(queued.status, 202, JSON.stringify(queued.data));
  assert.deepEqual([queued.data.job.status, queued.data.job.squares], ["queued", 60], "squares capped");
  const W = new Client({ Authorization: `Bearer ${workerKey}` });
  assert.equal((await new Client().req("POST", "/module-map-jobs/claim")).status, 401, "worker key needed");
  const claimed = await W.req("POST", "/module-map-jobs/claim");
  assert.equal(claimed.data.job.id, queued.data.job.id);
  assert.match(claimed.data.job.prompt, /top-down battle map/);
  assert.match(claimed.data.job.prompt, /60 squares across/);
  assert.match(claimed.data.job.prompt, /smugglers' dock/);
  assert.match(claimed.data.job.prompt, /square image/);
  const mapJob = (await A.req("GET", `/npc-lists/${list.id}/map-jobs/${queued.data.job.id}`)).data.job;
  assert.equal(mapJob.status, "running");
  assert.equal((await G.req("GET", `/npc-lists/${list.id}/map-jobs/${queued.data.job.id}`)).status, 404, "owner only");
  const drawnPath = join(work, "drawn.png");
  php('$i=imagecreatetruecolor(1200,1200); imagepng($i,$argv[1]);', drawnPath);
  const posted = await W.req("POST", `/module-map-jobs/${queued.data.job.id}/result`, { body: readFileSync(drawnPath), contentType: "image/png" });
  assert.equal(posted.data.status, "done");
  const drawn = (await A.req("GET", `/npc-lists/${list.id}/map-jobs/${queued.data.job.id}`)).data.job;
  assert.deepEqual([drawn.status, drawn.file.name, drawn.file.width, drawn.file.status], ["done", "the-dock.png", 1200, "ready"]);
  const withMap = await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { files: [{ id: drawn.file.id, kind: "map", gridSize: 20 }], sections: [] } });
  assert.equal(withMap.data.list.module.files[0].kind, "map", "it joins the module like an upload");
  assert.equal(withMap.data.list.module.files[0].ai, true, "marked as drawn by AI");
  assert.equal((await A.req("GET", `/npc-lists/${list.id}/files`)).data.items.find((f) => f.id === drawn.file.id).ai, true);
  // "Made without AI" is refused beside it (also as a map's players' version), allowed once it's gone.
  const noAi = await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { aiUse: "none", files: [{ id: drawn.file.id, kind: "map" }], sections: [] } });
  assert.deepEqual([noAi.status, noAi.data.error, noAi.data.details?.files], [400, "ai_content", ["the-dock.png"]], JSON.stringify(noAi.data));
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { aiUse: "none", files: [{ id: map.id, kind: "map", playerFileId: drawn.file.id }], sections: [] } })).status, 400, "players' version too");
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { aiUse: "maybe", sections: [] } })).status, 400, "only none or some");
  const some = (await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { aiUse: "some", aiNote: "  Two battle maps are AI-generated.  ", files: [{ id: drawn.file.id, kind: "map" }], sections: [] } })).data.list.module;
  assert.equal(some.aiUse, "some");
  assert.equal(some.aiNote, "Two battle maps are AI-generated.", "the note is kept, trimmed");
  const long = (await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { aiUse: "some", aiNote: "x".repeat(500), files: [{ id: drawn.file.id, kind: "map" }], sections: [] } })).data.list.module;
  assert.ok(long.aiNote.length <= 200, "the note is capped");
  const none = (await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { aiUse: "none", aiNote: "stray note", files: [{ id: book.id }], sections: [] } })).data.list.module;
  assert.equal(none.aiUse, "none");
  assert.equal(none.aiNote, undefined, "no note without AI content");
  // Map keys: pins on maps, numbered by order, pointing at sections the module has; the tool comes on by itself.
  const keyed = await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { sections: [{ id: "s1", title: "Dock", blocks: [] }], files: [
    { id: map.id, kind: "map", pins: [{ id: "p1", x: 0.2, y: 0.3, label: "Crane", sectionId: "s1" }, { id: "p2", x: 2, y: -1, sectionId: "nope" }, { id: "p1", x: 0.5, y: 0.5 }] },
    { id: book.id, pins: [{ x: 0.1, y: 0.1 }] },
  ] } });
  assert.equal(keyed.status, 200, JSON.stringify(keyed.data));
  const pins = keyed.data.list.module.files[0].pins;
  assert.deepEqual(pins.slice(0, 2), [{ id: "p1", x: 0.2, y: 0.3, label: "Crane", sectionId: "s1" }, { id: "p2", x: 1, y: 0 }], "clamped; unknown section dropped");
  assert.notEqual(pins[2].id, "p1", "ids unique");
  assert.equal(keyed.data.list.module.files[1].pins, undefined, "only maps have keys");
  assert.ok(keyed.data.list.module.tools.includes("mapkey"));
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { sections: [], files: [{ id: map.id, kind: "map", pins: [{ x: "a" }] }] } })).status, 400, "a pin needs x and y");
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { sections: [], files: [{ id: map.id, kind: "map", pins: Array.from({ length: 101 }, () => ({ x: 0, y: 0 })) }] } })).status, 400, "up to 100 pins");

  // Fonts for the print style: uploads of their own kind; a style may use them.
  const woff2 = Buffer.concat([Buffer.from("wOF2"), Buffer.alloc(200, 1)]);
  const font = await upload(A, list.id, "Brand.woff2", "font/woff2", woff2);
  assert.equal(font.done.status, 200, JSON.stringify(font.done.data));
  assert.equal((await upload(A, list.id, "fake.ttf", "font/ttf", Buffer.from("not a font"))).done.status, 400, "a font's contents are checked");
  assert.equal((await A.req("POST", `/npc-lists/${list.id}/files`, { json: { name: "big.otf", mime: "font/otf", bytes: 6 * 1024 * 1024 } })).status, 413, "fonts up to 5 MB");
  const styled = await A.req("PUT", `/npc-lists/${list.id}/module`, {
    json: {
      sections: [],
      files: [{ id: font.id, kind: "map" }],
      style: {
        name: " Mine ", page: { size: "letter", margin: 99, columns: 3, footer: false, badge: "no" }, accent: "#ABCDEF", junk: 1,
        roles: {
          body: { font: `file:${font.id}`, size: 9.25, color: "red", weight: 650, italic: true, lineHeight: 1.4, background: null },
          heading1: { font: "file:not-a-file-here", size: 300, uppercase: "yes" },
          caption: { font: "<script>" },
          nonsense: { size: 10 },
        },
      },
    },
  });
  assert.equal(styled.status, 200, JSON.stringify(styled.data));
  const savedStyle = styled.data.list.module.style;
  assert.equal(styled.data.list.module.files[0].kind, "font", "a font file is a font, whatever it's called");
  assert.deepEqual(savedStyle, {
    name: "Mine", page: { size: "letter", margin: 40, footer: false }, accent: "#abcdef",
    roles: { body: { font: `file:${font.id}`, size: 9.25, weight: 700, italic: true, lineHeight: 1.4, background: null }, heading1: { size: 72 } },
  }, "checked: ranges, colours, fonts that exist, known roles only");
  // Page art, box borders and border pictures; pictures are the module's images or official art.
  const art = await A.req("PUT", `/npc-lists/${list.id}/module`, {
    json: {
      sections: [{ id: "s1", title: "Docks", blocks: [
        { id: "b1", type: "file", fileId: map.id, display: "banner" },
        { id: "b2", type: "file", fileId: font.id, display: "sideways" },
      ] }],
      files: [{ id: map.id, kind: "map" }, { id: font.id, kind: "font" }],
      style: {
        page: {
          color: "#FDF6E3", image: { fileId: map.id, fit: "tile", strength: 140 }, firstPageImage: { fileId: font.id, fit: "cover" },
          frame: { fileId: "official:steel-bezel" }, coverPage: true, sectionBreak: "page",
        },
        roles: {
          sidebar: { border: { style: "cut", width: 9, color: null, radius: 6, extra: 1 }, borderImage: { fileId: map.id, slice: 99 } },
          readAloud: { border: { style: "wavy", color: "#123456" }, borderImage: { fileId: "official:../etc" } },
          table: { border: "line" },
        },
      },
    },
  });
  assert.equal(art.status, 200, JSON.stringify(art.data));
  assert.deepEqual(art.data.list.module.sections[0].blocks.map((b) => b.display ?? "inline"), ["banner", "inline"], "picture display: banner or page, else inline");
  assert.deepEqual(art.data.list.module.style, {
    page: {
      color: "#fdf6e3", image: { fileId: map.id, fit: "tile", strength: 100 }, firstPageImage: null,
      frame: { fileId: "official:steel-bezel" }, coverPage: true, sectionBreak: "page",
    },
    roles: {
      sidebar: { border: { style: "cut", width: 6, color: null, radius: 6 }, borderImage: { fileId: map.id, slice: 50, width: 12 } },
      readAloud: { border: { color: "#123456" }, borderImage: null },
    },
  }, "page art and borders checked: pictures must be the module's images (not fonts) or official art; ranges kept");
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { sections: [], style: "big" } })).status, 400, "a style is an object");
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { sections: [] } })).data.list.module.style, undefined, "left out: the house style");

  // A picture that isn't one fails the job.
  const bad = await A.req("POST", `/npc-lists/${list.id}/map-jobs`, { json: { description: "Somewhere" } });
  await W.req("POST", "/module-map-jobs/claim");
  assert.equal((await W.req("POST", `/module-map-jobs/${bad.data.job.id}/result`, { body: Buffer.from("not a picture"), contentType: "image/png" })).data.status, "failed");
  assert.equal((await A.req("GET", `/npc-lists/${list.id}/map-jobs/${bad.data.job.id}`)).data.job.status, "failed");
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { files: [{ id: book.id }, { id: map.id, kind: "map", gridSize: 70, playerFileId: playerMap.id }], sections: [] } })).status, 200, "back to the files the version test expects");

  // Versions keep their files; the sweep removes what nothing refers to once it's a day old.
  const published = await A.req("POST", `/npc-lists/${list.id}/versions`, { json: { label: "1", changelog: "First." } });
  assert.equal(published.status, 201, JSON.stringify(published.data));
  // Browsing: a module of files alone is listed; "made without AI" is a filter.
  const browse = async (query = "") => (await new Client().req("GET", `/community/lists?type=module${query}`)).data.items.map((l) => l.id);
  assert.ok((await browse()).includes(list.id), "a module of files alone is listed");
  assert.ok(!(await browse("&ai=none")).includes(list.id), "not said: not under made without AI");
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { aiUse: "none", files: [{ id: book.id }, { id: map.id, kind: "map", gridSize: 70, playerFileId: playerMap.id }], sections: [] } })).status, 200);
  assert.ok(!(await browse("&ai=none")).includes(list.id), "browsing shows the published version's details");
  assert.equal((await A.req("POST", `/npc-lists/${list.id}/versions`, { json: { label: "2" } })).status, 201);
  assert.ok((await browse("&ai=none")).includes(list.id), "said in a version: listed under made without AI");
  // Mature: kept only as true; browsing can hide it.
  const keep = { aiUse: "none", files: [{ id: book.id }, { id: map.id, kind: "map", gridSize: 70, playerFileId: playerMap.id }], sections: [] };
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { ...keep, mature: "yes" } })).data.list.module.mature, undefined, "only true counts");
  assert.ok((await browse("&mature=hide")).includes(list.id), "not mature: listed when mature is hidden");
  assert.equal((await A.req("PUT", `/npc-lists/${list.id}/module`, { json: { ...keep, mature: true } })).data.list.module.mature, true);
  assert.equal((await A.req("POST", `/npc-lists/${list.id}/versions`, { json: { label: "3" } })).status, 201);
  assert.ok((await browse()).includes(list.id), "mature modules are listed by default");
  assert.ok(!(await browse("&mature=hide")).includes(list.id), "hidden when mature is hidden");
  const cards = (await new Client().req("GET", `/community/lists?type=module`)).data.items;
  assert.equal(cards.find((l) => l.id === list.id).card.mature, true, "the card says mature");
  // Duplicate: a private copy with the same members, its own copies of the files the module uses
  // (new ids, the module pointing at them), no versions; only your own, and not a hidden one.
  const at = new Date().toISOString();
  sql("INSERT INTO module_map_jobs (id, list_id, title, prompt, squares, file_id, status, attempts, requested_by, not_before, created_at, updated_at, finished_at) VALUES ('job-1', ?, 'Docks', 'docks', 20, ?, 'done', 1, ?, ?, ?, ?, ?)", list.id, map.id, author.id, at, at, at, at);
  const dup = await A.req("POST", `/npc-lists/${list.id}/duplicate`);
  assert.equal(dup.status, 201, JSON.stringify(dup.data));
  const copy = dup.data.list;
  assert.equal(copy.name, "Dock Job (copy)");
  assert.equal(copy.visibility, "private");
  const copyIds = [copy.module.files[0].id, copy.module.files[1].id, copy.module.files[1].playerFileId];
  assert.ok(copyIds.every((id) => id && ![book.id, map.id, playerMap.id].includes(id)), "new file ids");
  assert.deepEqual(sql("SELECT id FROM module_files WHERE list_id = ? AND status = 'ready'", copy.id).map((r) => r.id).sort(), [...copyIds].sort());
  assert.equal(readFileSync(join(filesDir, `${copyIds[1]}.png`)).length, png.length, "the bytes came along");
  const copyFiles = (await A.req("GET", `/npc-lists/${copy.id}/files`)).data.items;
  assert.equal(copyFiles.find((f) => f.id === copyIds[1]).ai, true, "a map our AI drew is still marked AI in the copy");
  assert.equal(copyFiles.find((f) => f.id === copyIds[0]).ai, undefined);
  sql("DELETE FROM module_map_jobs WHERE id = 'job-1'");
  assert.equal((await A.req("GET", `/npc-lists/${copy.id}/versions`)).data.items.length, 0, "no versions");
  assert.equal((await G.req("POST", `/npc-lists/${list.id}/duplicate`)).status, 404, "only your own");
  sql("UPDATE npc_lists SET hidden_at = ? WHERE id = ?", new Date().toISOString(), list.id);
  assert.equal((await A.req("POST", `/npc-lists/${list.id}/duplicate`)).data.error, "hidden");
  sql("UPDATE npc_lists SET hidden_at = NULL WHERE id = ?", list.id);
  assert.equal((await A.req("DELETE", `/npc-lists/${copy.id}`)).status, 200);
  assert.ok(existsSync(join(filesDir, `${map.id}.png`)), "deleting the copy leaves the original's files");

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
