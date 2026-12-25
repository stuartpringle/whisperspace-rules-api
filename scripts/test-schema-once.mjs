#!/usr/bin/env node
// The database is set up once per version of the API's code, not on every request (index.php set_up_schema_once): first on an
// empty database, with requests arriving together; again when the code changes; and in full when the last try stopped halfway.
import assert from "node:assert/strict";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { Client, signup, finish, sql } = startCharacterApi("schema-once");
const version = () => sql("SELECT version FROM schema_state")[0]?.version;

async function run() {
  const anon = new Client();
  // Together, on whatever state it's in.
  sql("DELETE FROM schema_state");
  const all = await Promise.all(Array.from({ length: 8 }, () => anon.req("GET", "/community/lists")));
  assert.deepEqual([...new Set(all.map((r) => r.status))], [200], JSON.stringify(all.map((r) => r.data)));
  const first = version();
  assert.match(first, /^[0-9a-f]{40}$/);

  // Set up: a later request leaves the tables alone (this one stays gone)...
  sql("DROP TABLE user_supporters");
  const ada = await signup("ada@example.com");
  assert.equal(version(), first);
  const gone = () => { try { sql("SELECT COUNT(*) AS n FROM user_supporters"); return false; } catch { return true; } };
  assert.ok(gone(), "nothing was created again");
  // ...until the code is another version.
  sql("UPDATE schema_state SET version = 'older'");
  assert.equal((await ada.client.req("GET", "/auth/session")).status, 200);
  assert.deepEqual([gone(), version()], [false, first]);
}

finish(run, "Schema set up once regression test passed");
