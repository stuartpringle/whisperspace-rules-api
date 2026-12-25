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
  const none = { light: 0, moderate: 0, heavy: 0 };
  const damage = (incomingDamage, more = {}) => calc("/damage", { incomingDamage, wounds: none, stress: { current: 1 }, ...more });
  const wounds = async (n, more) => { const w = (await damage(n, more)).wounds; return [w.light, w.moderate, w.heavy].join(""); };
  const each = (list, f) => Promise.all(list.map((x) => f(x)));
  // "Two light wound circles and one moderate... another light wound circle, and so on", the heavy one last.
  assert.deepEqual(await each([1, 2, 3, 4, 5, 6, 7, 9], (n) => wounds(n)), ["100", "200", "210", "310", "410", "420", "421", "421"]);
  assert.equal(await wounds(2, { wounds: { light: 2, moderate: 0, heavy: 0 } }), "310", "a second hit goes on where the track was");
  assert.equal(await wounds(2, { wounds: { light: 0, moderate: 1, heavy: 0 } }), "210", "healed light wounds fill first");
  const guard = { woundCaps: { light: 3, moderate: 1, heavy: 0 } };
  assert.deepEqual(await each([3, 4, 6], (n) => wounds(n, guard)), ["210", "310", "310"], "an NPC's own track");
  assert.deepEqual(await each([8, 9], (n) => wounds(n, { woundCaps: { light: 5, moderate: 3, heavy: 1 } })), ["530", "531"]);
  const stress = async (n, more) => (await damage(n, more)).stressDelta;
  assert.deepEqual([await stress(2), await stress(5), await stress(7)], [0, 1, 3], "light 0, moderate 1, heavy 3: the worst wound made");
  assert.equal(await stress(2, { stressDelta: 1 }), 1, "a critical hit adds its own");

  // Armour: the Protection the caller worked out, durability and Shredding, Nonlethal.
  const vest = { armour: { protection: 2, durability: { current: 5, max: 5 } } };
  const worn = async (n, more = {}) => { const o = await damage(n, { ...vest, ...more }); return [o.wounds.light + o.wounds.moderate, o.armour.durability.current, o.armour.protection]; };
  assert.deepEqual(await worn(3), [1, 4, 2]);
  assert.deepEqual(await worn(3, { protection: 1 }), [2, 4, 2], "its Protection on this hit; its own number stays");
  assert.deepEqual(await worn(3, { shredding: 3 }), [1, 1, 2], "damage got through: X more on top of the usual 1");
  assert.deepEqual(await worn(2, { shredding: 3 }), [0, 4, 2], "stopped: still 1");
  assert.deepEqual(await worn(2), [0, 5, 2]);
  assert.deepEqual(await worn(3, { unmitigated: true, shredding: 3 }), [3, 5, 2]);
  assert.equal(await wounds(5, { nonlethal: true }), "200", "no moderate or heavy wounds");
  const burst = await calc("/attack", { total: 13, useDC: 8, weaponDamage: 4, critDamage: false });
  assert.deepEqual([burst.isCrit, burst.totalDamage, burst.stressDelta], [true, 4, 1], "a burst's critical hit adds no damage");
}

finish(run, "Calculations regression test passed");
