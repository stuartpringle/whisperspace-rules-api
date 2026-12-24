#!/usr/bin/env node
// The calculations the sheets use (public/rules-api/calc): critical hits and stress from damage, against the
// published rules (Combat > Critical Hits; Stress > Stress From Damage; PTSD Range).
import assert from "node:assert/strict";
import { startCharacterApi } from "./lib/character-api-test.mjs";

const { base, finish } = startCharacterApi("calc");
const calc = async (path, body) => (await fetch(`${base.replace("/character-api", "/rules-api/calc")}${path}`, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body) })).json();

async function run() {
  const hit = async (margin, extremeBy) => { const o = await calc("/attack", { total: 8 + margin, useDC: 8, weaponDamage: 3, ...(extremeBy ? { extremeBy } : {}) }); return [o.hit, o.isCrit, o.totalDamage, o.stressDelta]; };
  assert.deepEqual(await Promise.all([-1, 0, 3, 4, 6, 7, 8, 9].map((m) => hit(m))), [[false, false, 0, 0], [true, false, 3, 0], [true, false, 3, 0], [true, true, 5, 1], [true, true, 5, 1], [true, true, 6, 1], [true, true, 6, 1], [true, true, 7, 1]]);
  assert.deepEqual(await Promise.all([4, 5, 6, 7].map((m) => hit(m, 6))), [[true, false, 3, 0], [true, false, 3, 0], [true, true, 5, 1], [true, true, 6, 1]], "stress 6-8: 6 over the DC");
  const stress = async (incomingDamage, more = {}) => (await calc("/damage", { incomingDamage, wounds: { light: 0, moderate: 0, heavy: 0 }, stress: { current: 1 }, ...more })).stressDelta;
  assert.deepEqual([await stress(3), await stress(5), await stress(7)], [0, 1, 3], "light 0, moderate 1, heavy 3: the worst wound made");
  assert.equal(await stress(3, { stressDelta: 1 }), 1, "a critical hit adds its own");
}

finish(run, "Calculations regression test passed");
