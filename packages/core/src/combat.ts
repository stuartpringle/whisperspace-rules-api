export type ArmourState = {
  protection?: number;
  durability?: { current?: number; max?: number };
};

export type WoundsState = {
  light?: number;
  moderate?: number;
  heavy?: number;
};

export type StressState = {
  current?: number;
  cuf?: number;
  cufLoss?: number;
};

export type AttackOutcome = {
  total: number;
  useDC: number;
  margin: number;
  hit: boolean;
  isCrit: boolean;
  critExtra: number;
  baseDamage: number;
  totalDamage: number;
  stressDelta: number;
  message: string;
};

export function critExtraForMargin(margin: number): number {
  if (margin >= 9) return 4;
  if (margin >= 7) return 3;
  if (margin >= 4) return 2;
  return 0;
}

export function buildAttackOutcome(opts: {
  total: number;
  useDC: number;
  weaponDamage: number;
  label?: string;
  /** How far over the DC a critical hit is: 4, or 6 for a character in the PTSD range (stress 6-8). */
  extremeBy?: number;
  /** false: a critical hit adds no damage (an Automatic weapon's burst); its other effects stay. */
  critDamage?: boolean;
}): AttackOutcome {
  const total = Math.trunc(opts.total ?? 0);
  const useDC = Math.trunc(opts.useDC ?? 0);
  const baseDamage = Math.trunc(opts.weaponDamage ?? 0);
  const label = opts.label || "Attack";

  const margin = total - useDC;
  const hit = total >= useDC;
  const crit = margin >= Math.max(4, Math.trunc(opts.extremeBy ?? 4)) ? critExtraForMargin(margin) : 0;
  const isCrit = hit && crit > 0;
  const critExtra = opts.critDamage === false ? 0 : crit;
  const totalDamage = hit ? baseDamage + critExtra : 0;
  const stressDelta = isCrit ? 1 : 0;

  let message: string;
  if (!hit) {
    message = `Miss. ${label} rolled ${total} vs DC ${useDC}.`;
  } else if (isCrit) {
    message = `Extreme success - crit! ${label} rolled ${total} vs DC ${useDC}. Damage: ${critExtra ? `${baseDamage}+${critExtra}=${totalDamage}` : totalDamage}. (+1 Stress)`;
  } else {
    message = `Hit. ${label} rolled ${total} vs DC ${useDC}. Damage: ${baseDamage}.`;
  }

  return {
    total,
    useDC,
    margin,
    hit,
    isCrit,
    critExtra,
    baseDamage,
    totalDamage,
    stressDelta,
    message,
  };
}

const PC_TRACK = { light: 4, moderate: 2, heavy: 1 };

/**
 * The next circle damage fills (rules, Taking Damage): two light wounds, then a moderate one, two more light, a
 * moderate one, and the heavy one last. Null: the track is full.
 */
export function nextWound(wounds: Required<WoundsState>, caps: Required<WoundsState> = PC_TRACK): keyof WoundsState | null {
  const lightLeft = wounds.light < caps.light;
  if (lightLeft && wounds.light < 2 * (wounds.moderate + 1)) return "light";
  if (wounds.moderate < caps.moderate) return "moderate";
  if (lightLeft) return "light";
  return wounds.heavy < caps.heavy ? "heavy" : null;
}

export function applyDamageAndStressCore(opts: {
  incomingDamage: number;
  stressDelta?: number;
  unmitigated?: boolean;
  /** The armour's Protection against this hit, already worked out (Resist, Vulnerable, Piercing); else the armour's own. */
  protection?: number;
  /** Shredding (X): durability lost on top. */
  shredding?: number;
  /** Causes light wounds only. */
  nonlethal?: boolean;
  /** An NPC's track. */
  woundCaps?: WoundsState;
  armour?: ArmourState;
  wounds?: WoundsState;
  stress?: StressState;
}): {
  wounds: WoundsState;
  armour?: ArmourState;
  stress: StressState;
  stressDelta: number;
} {
  const incoming = Number.isFinite(opts.incomingDamage) ? Math.max(0, Math.trunc(opts.incomingDamage)) : 0;
  if (incoming <= 0 && !(opts.stressDelta && opts.stressDelta > 0)) {
    return {
      wounds: opts.wounds ?? { light: 0, moderate: 0, heavy: 0 },
      armour: opts.armour,
      stress: opts.stress ?? { current: 0, cuf: 0, cufLoss: 0 },
      stressDelta: 0,
    };
  }

  const unmitigatedDamage = !!opts.unmitigated;
  const armour = opts.armour;
  const armourBroken = (armour?.durability?.current ?? 0) <= 0;
  const prot = (unmitigatedDamage || armourBroken) ? 0 : Math.max(0, Math.trunc(opts.protection ?? armour?.protection ?? 0));
  const afterArmour = Math.max(0, incoming - prot);

  const caps = { ...PC_TRACK, ...opts.woundCaps };
  const nextWounds = { light: opts.wounds?.light ?? 0, moderate: opts.wounds?.moderate ?? 0, heavy: opts.wounds?.heavy ?? 0 };
  const added = { light: 0, moderate: 0, heavy: 0 };
  for (let i = 0; i < afterArmour; i += 1) {
    const kind = nextWound(nextWounds, caps);
    // Nonlethal: "Any damage it may deal that would cause a moderate or heavy wound is ignored."
    if (!kind || (opts.nonlethal && kind !== "light")) break;
    nextWounds[kind] += 1;
    added[kind] += 1;
  }

  let stressInc = 0;
  // Rules, Stress From Damage: by the worst wound the hit made (light 0, moderate 1, heavy 3).
  if (added.heavy > 0) stressInc = 3;
  else if (added.moderate > 0) stressInc = 1;

  if (opts.stressDelta && opts.stressDelta > 0) {
    stressInc += Math.trunc(opts.stressDelta);
  }

  let nextArmour = armour;
  // Durability: 1 when damage gets through; Shredding (X) takes X more, or 1 when nothing got through.
  const shredding = Math.max(0, Math.trunc(opts.shredding ?? 0));
  const worn = afterArmour > 0 ? 1 + shredding : shredding > 0 && incoming > 0 ? 1 : 0;
  if (!unmitigatedDamage && !armourBroken && worn > 0 && armour?.durability) {
    nextArmour = {
      ...armour,
      durability: {
        ...armour.durability,
        current: Math.max(0, Math.trunc((armour.durability.current ?? 0) - worn)),
      },
    };
  }

  const nextStress = Math.max(0, Math.trunc((opts.stress?.current ?? 0) + stressInc));

  return {
    wounds: nextWounds,
    armour: nextArmour,
    stress: { ...(opts.stress ?? { current: 0, cuf: 0, cufLoss: 0 }), current: nextStress },
    stressDelta: stressInc,
  };
}
