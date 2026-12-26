# Whisperspace Rules API

This repo hosts the shared rules API, calc endpoints, and core module used by Whisperspace clients.

Quick publish:
```bash
npm run rules:publish
```
`rules:publish` now resolves through the root workspace publish flow when run inside the workspace, while `rules-api` keeps explicit repo-local internals such as `core:build`, `rules:sync`, and `publish:runtime`.
It also publishes Character API runtime files (`public/character-api/index.php`, `.htaccess`, `.env.example`) into `dist/character-api`, so new Character API routes are deployed alongside rules/calc updates.
It now also runs a compatibility gate (`npm run compat:check`) using `compatibility/matrix.json` + `compatibility/manifests/*.json` before publish continues.
After publish, it runs contract smoke verification (`npm run contract:smoke`) against critical rules/calc/character-api endpoints.
If needed for constrained environments where local port binding is unavailable, you can bypass this gate explicitly:
```bash
WS_SKIP_CHARACTER_AUTH_TEST=1 npm run rules:publish
```
To skip post-publish contract smoke checks explicitly:
```bash
WS_SKIP_CONTRACT_SMOKE=1 npm run rules:publish
```

Character API ownership regression:
```bash
npm run test:character-auth
npm run publish:runtime
```

Compatibility gate:
```bash
npm run compat:check
```
ECO readiness inventory scan:
```bash
npm run eco:readiness:scan
```

Contract smoke checks:
```bash
npm run contract:smoke
```

Ecosystem smoke checks:
```bash
npm run ecosystem:smoke
```

Single release orchestrator:
```bash
npm run ecosystem:release
```
On success this writes `dist/ecosystem-release-summary.json` with publish metadata and gate status.
It runs these gates in-order: `rules:publish`, `ecosystem:smoke`, `compat:check`, `sdk:readiness`, `platform:readiness`.
It also writes structured observability artifacts:
- `dist/ecosystem-observability.json` (step durations/status + failure signal)
- `dist/telemetry/ecosystem-release.ndjson` (run/step events for ingestion)

Batch guardrail audit (Codex CLI subprocess):
```bash
npm run codex:audit:batch
```
Manual post-commit audit for a specific commit:
```bash
npm run codex:audit:post-commit -- HEAD
```
CI merge gate (strict unresolved high/critical check on post-commit reports):
```bash
npm run codex:audit:ci:post-commit-gate
```
Codex multi-agent orchestrator (fan-out task list, default max 4):
```bash
npm run codex:orchestrate -- --tasks .codex/tasks.txt --max-agents 4
```
Repository-level scheduled audit:
```bash
npm run codex:audit:repo -- 7
```
Claude scheduled ecosystem audit (path-based context):
```bash
npm run claude:audit:repo -- 7
```
Install/update daily Claude scheduled audit via user crontab (setup or drift repair):
```bash
npm run claude:audit:cron:install -- 7
```
Verify scheduled Claude cron wiring:
```bash
npm run claude:audit:cron:check
```
Runtime controls:
- `WS_CLAUDE_AUDIT_TIMEOUT_SEC` (optional; unset means no timeout)
- `WS_CLAUDE_AUDIT_REPOS` (optional comma-separated override for targeted runs)
- `WS_CLAUDE_AUDIT_CRON_SCHEDULE` (optional cron expression override for installer; default `17 3 * * *`)
- `WS_CLAUDE_AUDIT_DAYS` (optional default day window for cron installer when CLI arg is omitted)
- `WS_POST_COMMIT_AUDIT_TIMEOUT_SEC` (optional; timeout for async Codex post-commit review, default `900`)
Documentation drift audit:
```bash
npm run codex:audit:docs
```
Install/update pre-commit audit hooks across Whisperspace repos:
```bash
npm run codex:hooks:install
```
Shared helper root (canonical target):
- `/hdd/sites/whisperspace/codex-shared/`
Migration note:
- While the ecosystem-root move is in progress, scripts should resolve shared helpers through `WS_SHARED_ROOT` / `WS_ECOSYSTEM_ROOT` and fall back to the current repo-local `codex-shared/`.

Observability baseline config:
- `/hdd/sites/whisperspace/observability/baseline.json` defines ecosystem-level SLO targets, alert thresholds, and standard log fields consumed by the root release observability flow.

Primary workspace:
- Prefer opening Codex from `/hdd/sites/whisperspace` once the move is complete; that root will be the ecosystem control plane.

Related repos:
- `whisperspace-obr-extension`
- `whisperspace-obr-rules-extension`
- `whisperspace-sdk`
- `whisperspace-character-builder`

## Rules Data Workflow

Rules data comes from the **Whisperspace Rules Parser**.
Parser README: `/hdd/sites/stuartpringle/whisperspace-rules-parser/README.md`

### Update Rules

1. Run the parser:
   ```bash
   PYTHONPATH=src python3 -m whisperspace_rules_parser.cli --out out --validate --diff
   ```
2. Sync rules into this repo:
   ```bash
   npm run rules:sync
   ```
3. Publish:
   ```bash
   npm run rules:publish
   ```

## HTTP Rules API

Published at:
- `https://rules-api.whisperspace.com/rules-api/latest/`

Key files:
- `rules.json` (full rules tree)
- `assets/images/*` (images referenced in rules content)
- `skills.json`, `weapons.json`, `armour.json`, `items.json`, `cyberware.json`, `narcotics.json`, `hacking_gear.json`
- `weapon_keywords.json`, `armour_keywords.json` (2026-12-09), `skill_tooltips.json`
- Gear data comes from the rulebook's Gear List tables (`scripts/parse-gear.mjs` → `src/data/*.yaml` → `generate:data`). Every entry has an `id` (slug of the name); weapons and armour carry `keywords` (armour only when all its traits are armour keywords; other text stays in `special`). Keyword lists split on commas outside brackets. `generate:data` publishes every file in its list, so a new data file needs only that one entry.
- (Not served here) `scripts/export-markdown.mjs <dir>` renders `rules.json` as one Markdown file per chapter plus a README index for the GitHub repo `stuartpringle/whisperspace-rules`; the root `rules:publish` runs it and pushes only when the output changes.
- `meta.json` (semver + hashes; `generatedAt` only changes when the version or a published file's hash changes, so hourly publish runs with no rule edits leave it untouched)
- `chapters/index.json` + `chapters/<slug>.json` (each chapter of `rules.json` as its own minified file, sized for AI tools/agents that can't take the full 760KB tree in one fetch; written by `generate:data`, not listed in `meta.json`). Each index entry has a content `sha256` and an `updatedAt` that only changes when that chapter's content changes (seeded from git history on first appearance); the docs sitemap uses it for `<lastmod>`.

### Skill Tooltips

Endpoint:
- `GET https://rules-api.whisperspace.com/rules-api/latest/skill_tooltips.json`

Payload shape:
- `attributes` / `attributesById`: keyed by attribute ids (`phys`, `ref`, `soc`, `ment`)
- `attributesByShort`: keyed by short labels (`PHYS`, `REF`, `SOC`, `MENT`)
- `skills` / `skillsById`: keyed by skill ids from `skills.json` (example: `stealth`, `weapons_light`)
- `skillsByLabel`: keyed by display labels (backward compatibility)

Integration note:
- New consumers should use `skills` and `attributes` (ID-based maps).
- `skillsByLabel` and `attributesByShort` are kept for compatibility with older clients.

### Core Module (HTTP)

```js
import { buildAttackOutcome, deriveAttributesFromSkills } from "https://rules-api.whisperspace.com/rules-api/latest/core/index.js";
```

Works in browsers and Node with no bundler: `npm run core:build` type-checks `packages/core`, then `scripts/core-bundle.mjs` (esbuild) writes one self-contained ES module per source file (zod bundled in), with shared code in `core/chunks/` (content-hashed names, imported by full relative paths, so the hook bus exists once). Entry files are cached 5 minutes at the origin (`public/.htaccess`; Cloudflare's browser TTL can still hold them up to 4 hours), chunks for a year. `contract:smoke` follows every import from `index.js` and fails on one a browser can't resolve.

### Calc Endpoints (PHP)

All endpoints are `POST` and accept JSON bodies. No auth required.
Rate limit: 120 requests per minute per IP (best-effort).
Schemas: `https://rules-api.whisperspace.com/rules-api/calc/schemas/index.json`

Endpoints:
- `/rules-api/calc/attack` (`extremeBy`: how far over the DC a critical hit is, 4 by default; 6 for a character at stress 6-8)
- `/rules-api/calc/crit-extra`
- `/rules-api/calc/damage` (wounds fill 2 light, 1 moderate, 2 light, 1 moderate, 1 heavy; stress by the worst wound made: light 0, moderate 1, heavy 3. Optional: `protection`, the armour's against this hit after Resist, Vulnerable, Frontal Shielding and Piercing; `shredding`; `nonlethal`; `woundCaps`. Test: `scripts/test-calc.mjs`)
- `/rules-api/calc/derive-attributes`
- `/rules-api/calc/derive-cuf`
- `/rules-api/calc/skill-notation`
- `/rules-api/calc/skill-mod`
- `/rules-api/calc/status-deltas`
- `/rules-api/calc/status-apply`
- `/rules-api/calc/ammo-max`
- `/rules-api/calc/point-budget`
- `/rules-api/calc/validate-sheet`

Gameplay effects contract (new):
- Supported on calc endpoints that derive attributes/stats: `/derive-attributes`, `/derive-cuf`, `/derive-speed`, `/derive-capacity`, `/skill-mod` (and accepted by `/validate-sheet` for shared payload shape).
- Field name on equipment/feat templates: `gameplayEffects` (string).
- Format: comma-separated deltas, e.g. `carrying_capacity+5, stealth-1, phys+1`.
- Effects are additive across all provided non-empty sources:
  - top-level `gameplayEffects: string[]`
  - equipment payloads containing `gameplayEffects`/`gameplayEffect` under `weapons`, `armour`, `items`, `feats`, `inventory`, or `sheet`.
  - snake_case variants are also accepted: `gameplay_effects`, `gameplay_effect`.
- Programmatic extraction:
  - During gear parsing (`scripts/parse-gear.mjs`), if the source table has no gameplay-effects column, a best-effort parser infers effects from plain-English text (for example, `+5 Inventory Slots when worn` -> `carrying_capacity+5`).
  - During calc requests, if a feat/item/armour/weapon object has no explicit `gameplayEffects`, the calc API also performs best-effort extraction from `effect`/`special`/`description`/`text` fields.
- Recommendation:
  - Treat explicit `gameplayEffects` in parser output as the canonical contract for clients.
  - Keep inference enabled as a safety net for upstream wording drift, but prefer explicit fields whenever available.
- Clamping rules:
  - Skill deltas never reduce a skill rank below `0`.
  - Derived values (`speed`, `carryingCapacity`, `cuf`) are clamped at minimum `0`.
- Response note:
  - These endpoints now include a `gameplayDeltas` object showing what was applied to `attributes`, `derived`, and `skills`.
Integration gotchas:
- Do not send a top-level `gameplayEffects` array that is built from the same gear/feat entries you also include in the request body. The calc API merges effects from both the top-level list and the gear payloads, so you will double-apply effects.
- When mapping rules catalog entries into a character sheet payload, include the rules data `gameplayEffects` field on items/weapons/armour/feats (or ensure the `effect`/`description` text is passed through so inference can work).

Common gameplay effect keys:
- Attributes: `phys`, `ref`, `soc`, `ment`
- Derived: `cool_under_fire`, `speed`, `carrying_capacity`
- Skills/stats: use the skill id (example: `stealth`)
- Aliases accepted: `cuf` -> `cool_under_fire`, `carryingCapacity`/`inventorySlots` -> `carrying_capacity`

Examples:

`POST /rules-api/calc/derive-capacity`
```json
{
  "phys": 2,
  "items": [
    { "name": "Compact Backpack", "gameplayEffects": "carrying_capacity+5" }
  ]
}
```
Response:
```json
{
  "carryingCapacity": 20,
  "gameplayDeltas": {
    "attributes": { "phys": 0, "ref": 0, "soc": 0, "ment": 0 },
    "derived": { "coolUnderFire": 0, "speed": 0, "carryingCapacity": 5 },
    "skills": {}
  }
}
```

`POST /rules-api/calc/skill-mod`
```json
{
  "learnedByFocus": { "combat": [{ "id": "stealth" }] },
  "skillId": "stealth",
  "learningFocus": "combat",
  "ranks": { "stealth": 1 },
  "skillMods": {},
  "gameplayEffects": ["stealth-1"]
}
```
Response:
```json
{
  "modifier": 0,
  "skillDelta": -1,
  "effectiveRank": 0,
  "gameplayDeltas": {
    "attributes": { "phys": 0, "ref": 0, "soc": 0, "ment": 0 },
    "derived": { "coolUnderFire": 0, "speed": 0, "carryingCapacity": 0 },
    "skills": { "stealth": -1 }
  }
}
```

`POST /rules-api/calc/derive-attributes`
```json
{
  "skills": { "athletics": 2, "stealth": 1 },
  "inherentSkills": [
    { "id": "athletics", "attribute": "phys" },
    { "id": "stealth", "attribute": "ref" }
  ],
  "gameplayEffects": ["stealth-1", "phys+1"]
}
```
Response includes final attributes plus `gameplayDeltas` so clients can show exactly which stat/attribute adjustments were applied.

Example feat text inference:
- Input feat object:
  ```json
  {
    "name": "Military Discipline",
    "description": "Increase Cool Under Fire by +1. Additionally, once per turn you may ignore penalty dice from Suppressing Fire."
  }
  ```
- Inferred gameplay effect: `cool_under_fire+1` (penalty-dice language is ignored by gameplay rank/derived parser).

## Character API (MySQL-backed)

Base URL:
- `https://rules-api.whisperspace.com/character-api`

Environment:
- The character API loads env files in this order (later files can override earlier values):
  - `/hdd/sites/stuartpringle/whisperspace-rules-api/.env`
  - `/hdd/sites/stuartpringle/whisperspace-rules-api/public/character-api/.env`
  - `/hdd/sites/stuartpringle/whisperspace-rules-api/dist/character-api/.env`
- Keep one authoritative env file updated (prefer `/hdd/sites/stuartpringle/whisperspace-rules-api/.env`) with:
  - `WS_CHARACTER_API_KEY` and optional overrides for `WS_CHARACTER_DB_PATH`/`WS_CHARACTER_SCHEMA_PATH`.
  - MySQL settings: `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_SOCKET` (if using UNIX socket), `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`.
  - `WS_COOKIE_DOMAIN` (e.g. `.whisperspace.com`) and `WS_BUILDER_URL` used in password-reset emails.
  - Mail/Postmark secrets: `POSTMARK_SERVER_TOKEN`, `MAIL_FROM`, `MAIL_REPLY_TO`, `MAIL_APP_NAME`.
  - Google OAuth hooks when enabled: `WS_OAUTH_GOOGLE_CLIENT_ID`, `WS_OAUTH_GOOGLE_CLIENT_SECRET`, `WS_OAUTH_GOOGLE_REDIRECT_URI`.
  - Keep Postmark/mail values in this file rather than exposing a public `.env`.
- Database boundary rule: character-api must use `DB_DATABASE=stuartpringle_whisperspace_character_builder`; do not point character-api to `stuartpringle_whisperspace` (Statamic website DB).

Auth (shared key):
- Set `WS_CHARACTER_API_KEY` inside `/hdd/sites/stuartpringle/whisperspace-rules-api/.env`.
- Clients authenticate with `Authorization: Bearer <key>` (not `?api_key=`: a key in the address ends up in logs).

Auth endpoints:
- `POST /character-api/auth/signup`
- `POST /character-api/auth/login`
- `POST /character-api/auth/logout`
- `GET /character-api/auth/session`
- `GET /character-api/auth/csrf`
- `POST /character-api/auth/obr-guest`
- `POST /character-api/auth/obr-room-capability`
- `POST /character-api/auth/password/request`
- `POST /character-api/auth/password/reset`
- `POST /character-api/auth/password/change`, `POST /character-api/auth/email/change`, `DELETE /character-api/auth/account` (the account itself, below)
- `GET /character-api/auth/oauth/google`
- `POST /character-api/auth/link/start`, `/auth/link/check`, `/auth/link/approve`, `/auth/link/poll` (session link, below)

Auth contract:
- **Request/response shapes:**
  - `POST /character-api/auth/signup` / `POST /character-api/auth/login`: body `{ "email": "...", "password": "..." }`. Successful responses return `201`/`200` with `{ "user": { "id": "<uuid>", "email": "<email>" } }`. Failures return `{ "error": "<code>" }` (e.g., `invalid_credentials`, `user_exists`, `validation_failed`).
  - `POST /character-api/auth/logout`: no body; responds `200` with `{ "ok": true }` and clears `ws_session`/`ws_csrf` cookies. Requires `X-CSRF-Token` header matching the `ws_csrf` cookie.
  - `GET /character-api/auth/session`: returns `200` with `{ "user": null, "csrfToken": "<token>" }` when no session or `{ "user": { "id": "<uuid>", "email": "<email>" }, "csrfToken": "<token>" }` when authenticated.
  - `GET /character-api/auth/csrf`: returns `200` with `{ "csrfToken": "<token>", "authenticated": <boolean> }` for clients that need an explicit CSRF read endpoint.
  - `POST /character-api/auth/obr-guest`: body `{ "roomId": "<obrRoomId>" }`; returns `200` with `{ "ok": true, "roomId": "...", "expiresAt": "...", "deprecated": true }`. This endpoint is retained only for compatibility and no longer grants canonical OBR room write authority.
  - `POST /character-api/auth/obr-room-capability`: body `{ "roomId": "<obrRoomId>" }`; requires authenticated session plus `X-CSRF-Token` and returns `200` with `{ "ok": true, "roomId": "...", "expiresAt": "...", "capability": "<token>" }`. The returned capability is the intended short-lived auth primitive for canonical OBR room sync.
  - `POST /character-api/auth/password/request`: body `{ "email": "..." }`; responds `200` with `{ "ok": true }` even if the email is not known (to avoid leaking accounts). Errors (e.g., `invalid_email`, `email_failure`) return `{ "error": "<code>" }`.
  - `POST /character-api/auth/password/reset`: body `{ "token": "...", "newPassword": "..." }`; on success responds `{ "ok": true }` and revokes existing sessions; errors include `missing_fields`, `invalid_token`, or `validation_failed`.
  - The account itself (`account.php`, test `scripts/test-account.mjs`). Each needs a cookie session (a session link gets `403 browser_session_required`) and CSRF; a wrong current password is `401 wrong_password` (10 tries per 15 minutes); the account's address gets a notice of each change.
    - `POST /auth/password/change { currentPassword?, newPassword }`: `currentPassword` unless the account has none (Google only, which sets one this way). Other sessions are revoked; this one stays. `{ ok: true }`.
    - `POST /auth/email/change { newEmail, password? }`: `400 invalid_email` / `same_email`, `409 user_exists`. Emails the new address a link (`<builder>/?verify=<token>`, a day; a newer request replaces it) and responds `{ ok: true, pendingEmail }`. `POST /auth/email/verify { token }` with that token moves the account and confirms the address: `{ ok: true, email }` (an ordinary confirmation token still answers `{ ok: true }`). Token rows are `password_resets` kind `email-change`, the address in `detail`.
    - `GET /account/preferences` → `{ preferences }`; `PATCH /account/preferences { preferences: { key: value | null } }` sets the keys given (null removes one), keeps the rest, and returns them all (an object, 8 KB at most: `413 preferences_too_large`; `400 invalid_preferences`). The builder keeps `builder.visibility`, `builder.landingPage` and `characterGroups` there. `/auth/session`'s user carries `preferences` and `hasPassword` too. These two need only the session (no CSRF for GET).
    - `DELETE /auth/account { password }` (or `{ confirmEmail }` for accounts without a password; `400 confirm_email`): deletes the account and everything it made: characters, NPCs, homebrew, lists and modules (versions, files, follows), campaigns it runs (each with a co-GM passes to the longest-standing co-GM who has room for another instead); it leaves others' campaigns (the seat stays open, its character unset), its campaign journal entries go, and its follows. Reports it made stay, with `reporter_user_id = 'deleted'`; copies others made are theirs. Admins get `409 admin_account`. Clears the cookies; `{ ok: true }`.
  - Session link (`session-link.php`, test `npm run test:session-link`): signing in where the cookie can't reach (Owlbear's third-party iframe, a Foundry server's own address). `POST /auth/link/start` → `201 { code, pollToken, expiresAt }` (code `ABCD-EFGH`, 10 minutes, rate-limited); `POST /auth/link/check { code }` (cookie session + CSRF) → `{ origin, app }`: where the link was started (its `Origin`; `app` is `owlbear` for our extension's origins, `foundry` when an unlisted origin's start said `{ app: "foundry" }`, else `other`), for the builder to show before confirming; `POST /auth/link/approve { code }` (cookie session + CSRF; `404 link_not_found` when expired or used); `POST /auth/link/poll { pollToken }` → `{ status: "pending" }`, `410 link_expired`, or once `{ status: "approved", token, user }` (a new `user_sessions` row, claimed once). Clients send the token as `X-WS-Session`: when present it is the only credential read (a bad one never falls back to the cookie) and CSRF is skipped for a valid one; `POST /auth/logout` with it revokes that session only.
  - `GET /character-api/auth/oauth/google`: without query params, redirects to Google OAuth when configured; if OAuth env keys are missing it returns `500` with `{ "error": "oauth_unconfigured" }`. With `?code=...` (callback) it exchanges tokens, finds/creates the linked user, issues a session (sets cookies), and then redirects back to the `state` URL if it matches `WS_BUILDER_URL`, otherwise falls back to `WS_BUILDER_URL`.
  - Legacy DB compatibility: if `users` is still a Laravel-style table (`id` bigint auto-increment, `password` column), signup/login/OAuth fallback paths now use that schema instead of requiring `password_hash` + UUID `id`.
- **Cookies / CSRF:** the API sets two cookies when a session exists: a **`ws_session`** http-only cookie containing a random 32-byte session token, and a non-HttpOnly **`ws_csrf`** cookie that mirrors the CSRF token. State-changing requests (`POST /auth/logout`, character `POST/PUT/DELETE`, etc.) require the `X-CSRF-Token` header to match the `ws_csrf` cookie. Cookies use `SameSite=Lax` and `Secure` when the request is over HTTPS, and `WS_COOKIE_DOMAIN` controls the domain scope.
- **Cookies / CSRF:** the API sets two cookies when a session exists: a **`ws_session`** http-only cookie containing a random 32-byte session token, and a non-HttpOnly **`ws_csrf`** cookie that mirrors the CSRF token. State-changing requests (`POST /auth/logout`, character `POST/PUT/DELETE`, etc.) require the `X-CSRF-Token` header to match the `ws_csrf` cookie. Cookies use `SameSite=None` with `Secure` on HTTPS so OBR embedded flows can include auth/CSRF cookies cross-site; on non-HTTPS local/test hosts they fall back to `SameSite=Lax` and omit forced cross-domain cookie scope so local auth regression tests remain valid.
- **Error responses:** all failures use `respond_error(...)` so the body is `{ "error": "<code>" }` with an optional `"details": [ ... ]` array for validation or conflict explanations; HTTP status codes reflect the failure (`400` for invalid inputs, `401`/`403` for auth issues, `409` for conflicts, `500` for server-side errors).

Canonical schema:
- `CharacterRecordV1` / `CharacterRecordV1Schema` in `@whisperspace/sdk` (source of truth).
- JSON schema file: `/hdd/sites/stuartpringle/whisperspace-sdk/schema/character-record.v1.json`
- Schema endpoint: `https://rules-api.whisperspace.com/character-api/schema.json`

Endpoints:
- `GET /character-api/health`
  - Returns `{ "ok": true }`.
- `GET /character-api/schema.json`
  - Returns JSON schema for `CharacterRecordV1`.
- `GET /character-api/characters`
  - Requires authenticated session (`ws_session` cookie).
  - Returns owner-scoped array of `{ id, name, updatedAt, visibility, tags }` for the current account only (admins too, since 2026-12-21: everyone's are under `GET /admin/characters`).
  - This endpoint does not include other users' public records; public sharing is handled by direct `GET /character-api/characters/:id`.
  - Enforcement is defense-in-depth: owner scoping is applied in query selection and re-checked before rows are emitted.
- `POST /character-api/characters`
  - Body: full character sheet. Generates `id` if missing.
  - Optional `?visibility=public|private` can override the default (body still accepts a `visibility` field; public visibility is persisted and returned on list/detail calls).
- `GET /character-api/characters/:id`
  - Returns full sheet.
  - Access policy: owner/admin always allowed; non-owners allowed only when character visibility is `public`.
- `POST /character-api/characters/media?kind=portrait|token[&frame=0]` (raw PNG/JPEG/WebP/GIF body, session + CSRF, 60/hour) → `201 { url }`
  - A character's picture, processed and stored as NPC pictures are (portrait up to 800px; token 512px square with the round frame unless `frame=0`). The sheet keeps them in `images: { portrait?, token? }`; only this API's media URLs are accepted (`400 validation_failed`). Replacing or removing one, or deleting the character, deletes pictures nothing else uses; the media sweep keeps files characters refer to.
- `PUT /character-api/characters/:id`
  - Body: full sheet. Uses `If-Unmodified-Since` to detect conflicts.
  - On conflict: `409` with `{ error: "conflict", current: <sheet> }`.
  - Visibility can also be forced via `?visibility=public|private`; this overrides both the saved value and any `visibility` field in the body.
- `DELETE /character-api/characters/:id`

OBR canonical instance endpoints (separate from Builder character records):
- `GET /character-api/obr-instance/:instanceId?roomId=:roomId`
  - Requires `X-WS-OBR-Room-Capability: <token>` for the matching room, or stronger server-side admin authorization.
  - Always returns `200` for a valid authorized request.
  - Returns `{ instanceId, roomId, updatedAt, found, sheet }`.
  - Misses return `{ found: false, updatedAt: null, sheet: null }` (no `404`), so OBR clients can treat missing canonical rows as normal cacheable misses without browser resource-error noise.
- `PUT /character-api/obr-instance/:instanceId?roomId=:roomId`
  - Body: `{ "sheet": <CharacterRecordV1-compatible object> }`
  - Upserts canonical OBR instance sheet for the room+instance key.
  - Write auth required: one of
    - valid `X-WS-OBR-Room-Capability: <token>` for the matching room, or
    - stronger server-side admin authorization.
- `DELETE /character-api/obr-instance/:instanceId?roomId=:roomId`
  - Removes canonical OBR instance sheet for the room+instance key.
  - Returns `{ ok: true }`.
  - Same auth requirement as `PUT`.

CORS for character-api:
- Listed origins (below) get credentialed CORS (`Access-Control-Allow-Credentials: true`): the builder's cookie session works there.
- Any other http(s) origin (a Foundry VTT server at its owner's own address; owlbear.rodeo too) gets credential-free CORS (decided 2026-12-22): the origin is echoed without `Allow-Credentials`, the request's cookies are dropped before anything reads them, and only an `X-WS-Session` header from a session link signs it in (`test-open-origin.mjs`). Other origins (`null`, extension schemes) get `403 origin_not_allowed`.
- Configure via `WS_CHARACTER_ALLOWED_ORIGINS` (comma-separated).
- Default allowlist: `https://whisperspace.com`, `https://www.whisperspace.com`, `https://builder.whisperspace.com`, `https://rules.whisperspace.com`, `https://docs.whisperspace.com`, `https://developer.whisperspace.com`, `https://gm.whisperspace.com`, `https://obr.whisperspace.com` (not owlbear.rodeo: the extension runs on its own origin).
- `Access-Control-Allow-Headers` now includes core headers plus requested preflight headers (normalized), so OBR-specific auth headers are consistently accepted when configured.

Auth/session hygiene:
- Expired/revoked `obr_guest_sessions`, `obr_room_capabilities`, `user_sessions`, and stale `password_resets` rows are opportunistically cleaned during normal API traffic.
- Lightweight observability counters/logs are emitted for OBR guest issuance, room-capability issuance, and OBR instance write/delete outcomes; counters persist in temp storage (`/tmp/whisperspace_character_api_observability.json`) and sampled events are logged with `[ws][character-api]`.

Admin endpoints:
- `GET /character-api/admin/characters[?q=&limit=&offset=]`
  - Returns `{ count, items: [{ id, name, visibility, created_at, updated_at, owner: { id, displayName } | null }] }`, newest first (limit up to 200, default 100; count = how many match). `q` matches the character's name or the owner's display name (part of either), or the owner's email exactly; emails are never returned. Admins remove one with `DELETE /character-api/characters/:id`.
- `DELETE /character-api/admin/characters?confirm=1`
  - Deletes all characters. Returns `{ ok: true, deleted }`.

Storage:
- MySQL is the default (via `DB_CONNECTION=mysql`). The API supports a UNIX socket via `DB_SOCKET`.
- SQLite support still exists for local/dev and always requires a valid `WS_CHARACTER_DB_PATH` that the PHP runtime can read/write.
- Keep character-API-specific settings in `/hdd/sites/stuartpringle/whisperspace-rules-api/.env` (copy the Postmark/mail fields from `/hdd/sites/stuartpringle/whisperspace/.env` instead of exposing a `/public/.env` file).

Schema override:
- `WS_CHARACTER_SCHEMA_PATH` (override schema file path).

Character sheet (v1) shape:
```json
{
  "id": "uuid",
  "name": "",
  "background": "",
  "motivation": "",
  "attributes": {
    "phys": 0,
    "ref": 0,
    "soc": 0,
    "ment": 0
  },
  "skills": {
    "athletics": 0
  },
  "stress": { "current": 0, "cuf": 0, "cufLoss": 0 },
  "wounds": { "light": 0, "moderate": 0, "heavy": 0 },
  "weapons": [],
  "armour": null,
  "inventory": [],
  "tags": ["npc", "campaign-alpha"],
  "notes": "",
  "createdAt": "",
  "updatedAt": "",
  "version": 1
}
```

Notes:
- Skill IDs are defined by `https://rules-api.whisperspace.com/rules-api/latest/skills.json`.
- Inventory item types: `item`, `cyberware`, `narcotics`, `hacker_gear`.

### NPCs / Bestiary

NPC stat blocks (Competency-based, per the rules chapter *Enemy NPCs, Villains, and Monsters*) are stored separately from characters, in the `npcs` table (implementation: `public/character-api/npcs.php`). Records follow `sdk/schema/npc-record.v1.json`, generated from the sdk's `NpcRecordV1Schema` and also served at `GET /character-api/npc-schema.json`.

Visibility:
- `private`: owner (and admins) only. Other users get `404`, never `403`.
- `public`: anyone can read and copy.
- `official`: the curated bestiary; only admins (session `is_admin` or the API key) can create or edit.

Endpoints (writes need a session plus `X-CSRF-Token`, or the API key):
- `GET /character-api/npcs?scope=default|official|public|mine|all`: summaries. `default` = official + mine; `all` is admin-only.
- `POST /character-api/npcs?visibility=private|module|public|official`
- `GET|PUT|DELETE /character-api/npcs/:id` (`PUT` honours `If-Unmodified-Since` like characters)
- `POST /character-api/npcs/:id/copy`: private copy for the caller; `meta.sourceNpcId` points back.
- `POST|DELETE /character-api/npcs/:id/images/portrait|token`: raw image body (PNG/JPEG/WebP/GIF, 7 MB, 16 MP max; 30 uploads/hour/IP). Portraits fit within 800px. Tokens become round tokens: the centre square, max 512px, masked to a circle with transparent corners and a gunmetal ring (`npc_frame_token`); `?frame=0` instead pads an already-finished token to a square. AI-generated tokens are always framed. Everything is re-encoded to WebP and never upscaled.
- `GET /character-api/npc-media/:file`: serves stored images (`Cache-Control: immutable`).

Responses are `{ "record": NpcRecordV1, "meta": { visibility, owned, editable, sourceNpcId, aiMade? } }`.

AI use (`public/character-api/content-ai.php`): a record's `aiUse: "some"` and `aiNote` (max 200) are its author's word that AI was used; homebrew takes the same two fields. `meta.aiMade` `{ statBlock?, pictures? }` is what the API itself knows: table `ai_made` records NPCs drafted by `POST /npcs/generate` (copies keep the mark) and picture files drawn by image jobs (backfilled once from the job tables when the table is created). Summaries carry both. Nothing with AI can be made official (`409 ai_content`, also on moderator promote), and a module whose `aiUse` is `none` can't be saved while its list holds AI content (`400 ai_content`, `details.names`) or have any added (`409 ai_content`).

Images only change through the image routes: `images` sent with a create/update is ignored, so records cannot point at external URLs. Files are content-addressed under `storage/npc-media/` (override with `WS_NPC_MEDIA_DIR`; gitignored, outside `dist/` so rebuilds keep them), shared between copies, and deleted once no NPC references them. Image URLs use `WS_CHARACTER_API_PUBLIC_URL` when set, otherwise the request host.

#### AI-generated images (admin only)

Admins can have a portrait or token drawn by Codex's image tool on the ChatGPT plan (no OpenAI API key). The API never runs the model: it queues a job (`npc_image_jobs` table, `public/character-api/npc-image-jobs.php`), and a worker on the host draws it and posts the bytes back, which then go through the same pipeline as an upload.

- `POST /character-api/npcs/:id/images/portrait|token/generate` `{ "prompt": "<subject>" }` → `202 { job }`. Admin + CSRF; 20/hour/IP; one pending job per NPC and kind (`409 job_pending`). The stored prompt is built as described below.
- `GET /character-api/npcs/:id/image-jobs` → `{ jobs: { portrait?, token? } }` (latest per kind; `status` queued|running|done|failed, `error`, `notBefore`). Admin.
- `GET /character-api/npcs/:id/image-jobs` also returns `factionLook`: the faction notes the saved NPC's faction matches, or `null`.
- `GET|PUT /character-api/npc-image-style` (admin): `{ style, setting, factions: [{ name, aliases, notes }] }` plus their built-in defaults (`default`, `defaultSetting`, `defaultFactions`), stored in the `app_settings` table. `PUT` takes any of the three; an empty `style`/`setting` or `factions: null` restores the default. The defaults are visual readings of the rules chapter *The World*.
- Prompt order: `Art style`, `Setting`, `Faction look (<name>)` when the NPC's saved faction contains a faction name or alias as whole words (case-insensitive, leading "the" ignored, longest match wins), `Subject`, then the framing for the kind. The builder's draft subject (sdk `buildNpcImagePrompt`) includes the NPC's Unsettling Manifestations (with their descriptions) and Lesser/Greater manifestation names.
- Worker only, `Authorization: Bearer $WS_NPC_IMAGE_WORKER_KEY`: `POST /character-api/npc-image-jobs/claim` (`{ job: { id, kind, prompt, reference } }`; `reference` is a base64 PNG of the subject to draw from, or null; the worker attaches it with `codex exec -i`), `POST /character-api/npc-image-jobs/:id/result` (raw image body), `POST /character-api/npc-image-jobs/:id/fail` `{ error, deferSeconds? }`. A failure is retried up to 3 attempts; `deferSeconds` (plan limit) re-queues without spending one, for up to 24 hours. A job claimed but not reported for 15 minutes is re-queued.
- Pictures for AI stat blocks: `autoImages: true` in a `POST /npcs/generate` input (the builder's "Also draw a portrait and token", always on for integrations) queues, for each saved NPC, a portrait job carrying the token prompt (`next_prompt`); when the portrait lands, a token job is queued with it as `reference`. With an integration's uploaded picture only the token job is queued. The subject comes from the worker's `imageSubject` per NPC (sdk `buildNpcImagePrompt`).
- `POST /character-api/npcs/:id/images/missing/generate { prompt }` (admin, CSRF; shares the 20/hour limit): queues what the NPC lacks, drawn to match what it has (none: portrait then a token from it; portrait only: token from it; token only: portrait from it); `409 nothing_missing`. The builder's bulk "Draw missing pictures" uses it.
- Unused media: every 6 hours (on the worker's image-job polling) files in the media folder older than a day that no NPC, unfinished image job (`reference`) or unfinished stat-block job (an integration's uploaded picture) uses are deleted.

Worker: `scripts/npc-image-worker.mjs`, run by `springle`'s crontab (the user whose `codex` is logged in), every minute under `flock`; each run polls for about 55 seconds. It runs `codex exec --ephemeral --ignore-user-config -s workspace-write` in an empty temp folder, without API keys in its environment (the same approach as the discord-transcribe-bot's `scribe/imagegen/codex.py`). About 45 seconds and 9k plan tokens per image. It reads `WS_NPC_IMAGE_WORKER_KEY` (and optionally `WS_NPC_IMAGE_API_URL`, `WS_CODEX_BIN`) from `rules-api/.env`; it drops asdf install folders from codex's PATH because rules-api pins an older Node whose `codex` is too old; the API reads the same key. `--once` handles at most one job, for testing.

```
* * * * * cd /hdd/sites/whisperspace/rules-api && PATH=$HOME/.asdf/shims:/usr/local/bin:/usr/bin:/bin flock -n /tmp/ws-npc-image-worker.lock node scripts/npc-image-worker.mjs >> storage/npc-image-worker.log 2>&1 # whisperspace npc image worker
```

Regression tests: `node scripts/test-npcs.mjs` and `node scripts/test-integrations.mjs` (also run by the root `rules:publish` via `scripts/test-character-auth.sh`). Both use `scripts/lib/character-api-test.mjs`: SQLite by default; `scripts/test-on-mysql.sh [names...]` runs them on a private throwaway MySQL and stops it after (use it rather than starting one by hand); underneath, `WS_TEST_DB_DRIVER=mysql` with `DB_SOCKET`/`DB_DATABASE`/`DB_USERNAME`/`DB_PASSWORD` runs them against a throwaway MySQL (point `WS_ECOSYSTEM_ROOT` at a directory with `sdk` linked in). The harness sets `WS_IGNORE_ENV_FILES=1`, which stops `index.php` loading any `.env` (its own `rules-api/.env` holds the production `DB_*` settings and would otherwise win over the test's).

#### NPC lists

A user's own groupings of NPCs, e.g. one per campaign (`public/character-api/npc-lists.php`, tables `npc_lists` and `npc_list_items`). Private to the owner; a list can hold any NPC the owner can see (their own, official, community), and an NPC that stops being visible to them drops out of the list's results and count. Deleting a list leaves its NPCs; deleting an NPC removes it from every list. An NPC can be in any number of lists; lists have no size cap (creating lists is limited to 60/hour). Session + CSRF:

- `GET /character-api/npc-lists[?npc=<id>]` → `{ items: [{ id, name, description, count, createdAt, updatedAt, contains? }] }` (with `npc`, `contains` says whether each list holds it).
- `POST /character-api/npc-lists { name, description? }` → `201 { list }`; `PUT /character-api/npc-lists/:id { name?, description? }` → `{ list }`; `DELETE /character-api/npc-lists/:id`.
- `POST /character-api/npc-lists/:id/duplicate` (owner) → `201 { list }`: a private copy named "<name> (copy)" with the same NPCs and homebrew (the entries, not copies), the module as it is now (no versions, unpublished), and copies of the files it uses under new ids (hard-linked on disk; counted against storage: `413 quota_exceeded`). Maps our AI drew stay marked AI. A list a moderator hid: `403 hidden`.
- `PUT|DELETE /character-api/npc-lists/:id/npcs/:npcId` → `{ list }` (add is idempotent).
- Lists hold official rules entries too (2026-12-21, table `npc_list_official`): `PUT|DELETE /character-api/npc-lists/:id/official/:key` → `{ list }`, key `<kind>:<id>` (kinds weapon, armour, item, cyberware, narcotic, rig, software, feat, nanomancy, empathy, loottable; the rules data's id; `400 invalid_official_key`; up to 500, `409 list_full`). `GET /npc-lists?official=<key>` sets `contains`; lists carry `official: [keys]` (a followed module's are its version's). Module sections use them as `{ type: "official", id: key }`; versions snapshot them and the changes list them. Lists of official entries alone are browsable.
- Lists hold homebrew too (2026-12-09, table `npc_list_homebrew`): `PUT|DELETE /character-api/npc-lists/:id/homebrew/:homebrewId` → `{ list }` (any entry the owner can see); `GET /npc-lists?homebrew=<id>` sets `contains`; lists carry `homebrewCount`, and `hiddenCount` counts private NPCs and homebrew. `GET /homebrew?list=<id>` reads a list's entries (others: shared ones only); `GET /homebrew?scope=lists` = entries in your own and followed lists, each with `lists: [{ id, name }]`. Public lists with only homebrew are browsable; deleting an entry removes it from every list.
- `POST /character-api/npc-lists/:id/npcs { add?: [ids], remove?: [ids] }` → `{ list, added, removed, skipped }` (bulk, up to 500 ids each; NPCs the user can't see are `skipped`).
- `GET /character-api/npcs?list=<id>` → the list's NPCs (same item shape as the other scopes).
- AI stat blocks: `listId` in a `POST /npcs/generate` input puts the saved drafts in that list (checked when queued and again when saved; a full list just doesn't get them).

Locked modules (`products.php`; the owner, admins only for now): `GET|PUT|DELETE /character-api/npc-lists/:id/product` (`{ offered?, sample?: [section ids] }`), `POST /npc-lists/:id/holders { displayName | email }`, `DELETE /npc-lists/:id/holders/:userId` → `{ product, holders, codes, public }`. Everyone else gets such a module's outside: `module` with its card, section titles and the sample's writing, `locked: { counts, sample }`, no changelogs; its members, files, changes and following are refused (`403 module_locked`). `product: { offered, have?: { how, since } }` marks one in lists and browsing. While people have it, it can't be deleted, made private or turned into a plain list (`409 module_held`). Copies made out of one can't be shared (`403 licensed_copy`). Every way in asks `module_open()`. Test: `node scripts/test-module-lock.mjs`.

Codes for locked modules (`product-codes.php`; tables `product_code_batches`, `product_codes`). A code is `XXXX-XXXX-XXXX-XXXX`, found by its hash and kept sealed (`WS_SECRETS_KEY`, `503` without it), so its owner can export it again.
- Owner (admins only for now), `{ product, holders, codes, public }` plus `made`: `POST /character-api/npc-lists/:id/codes` `{ kind: "single", count: 1-2000, label? }` or `{ kind: "shared", label? }` (one shared code at a time: a new one replaces the last); `GET …/codes/:batchId` -> `{ codes: [{ code, reference, status: unused|used|cancelled, usedAt, usedBy }] }`; `DELETE …/codes/:batchId` cancels the unused ones. Up to 20,000 unused codes a module. `holders` say the `code` (and `reference`) each person used, when it was their own. While codes are unused, the module can't be deleted or made private (`409 module_held`).
- Anyone: `POST /character-api/codes/check { code }` -> `{ module: { id, name, author, blurb, cover }, yours: new|have|own }`, spending nothing; `POST /codes/redeem { code }` signed in. Refusals: `404 invalid_code`, `409 code_used|already_have|own_list|module_unavailable` (the last three spend nothing), `410 code_cancelled`, `403 taken_back` (someone the module was taken back from can't use the shared code again). The builder's page is `/redeem#CODE`: after the `#`, so it's in no server's logs.
- A shop's key: `POST /character-api/integration-tokens { name, use: "codes" }` (admins) makes a token with the one scope `codes:write`; it can't read or make anything else, nor can other tokens make codes. `GET /character-api/integrations/modules` -> its owner's locked modules; `POST /integrations/modules/:id/codes { reference, count?: 1-100 }` -> `{ codes: [{ code, url, reference, status, usedAt }] }` (`201`; the same reference again: `200` and the same codes; another count: `409 reference_used`); `GET|DELETE …/codes?reference=` reads them, or cancels the unused ones (a refund). A key sees only the codes it made. 3,000 requests an hour.
- `sales`, `product.price`: see Buying, below.
- Test: `node scripts/test-module-codes.mjs` (on MySQL, `scripts/test-on-mysql.sh module-codes`, it also has a crowd redeem at once).

Buying (`purchases.php`; table `purchases`): a locked module with a price, or the supporter unlock (`user_supporters`, $15 USD / $20 CAD: 30 characters instead of 10, `user.characterLimit` in `GET /auth/session` and `409 character_limit` when full; more campaign seats and file storage), once, through Stripe Checkout inside the builder's `/buy/:id` page, with Managed Payments (Stripe is the seller and handles the sales tax).
- Keys in `.env`: `WS_STRIPE_SECRET_KEY`, `WS_STRIPE_PUBLISHABLE_KEY`, `WS_STRIPE_WEBHOOK_SECRET`, or the same with `WS_STRIPE_TEST_…`. The secret key may be a limited one (`rk_…`): Checkout Sessions, Charges and Refunds, and Webhook Endpoints write; PaymentIntents and Disputes read. Live ones win. With only test keys, no money moves and only admins see prices or can buy. With live keys the money is real, and still only admins can buy until `WS_STRIPE_OPEN=1`. Without any, nothing is for sale.
- Prices: `PUT /character-api/npc-lists/:id/product { price: { usd, cad } | null }`, in cents, both currencies: what the buyer pays, sales tax included (Stripe takes the tax out of it). `product.price` is on a list only for people who can buy it now.
- `GET /character-api/purchases` -> `{ mode: live|test|null, adminsOnly, publishableKey, currency, supporter: { price, have }, items }`; `POST /purchases { item: "module", listId, currency }` or `{ item: "supporter", currency }` -> `{ purchase, clientSecret }` (`403 payments_closed`, `409 already_have|own_list|not_for_sale|payment_pending`, `502 payments_unavailable`); `GET /purchases/:id` -> `{ purchase }`, status `open|paid|refunded|expired`.
- Refunds: `POST /character-api/purchases/:id/refund { note? }` (session + CSRF, 20/hour) -> `{ purchase }`: the buyer's own, all of it, within 14 days (`refundUntil` on a purchase, null when they can't), each purchase on its own; otherwise `409 refund_by_email` (support@whisperspace.com). `502 refund_failed|payments_unavailable`. What they said is emailed to `MODERATION_ALERT_EMAIL` and not kept; so is a refund the bank turned down (`refund.failed`).
- `POST /character-api/stripe/webhook`: Stripe's messages, signed; each only makes us ask Stripe how that purchase stands. Connect it with `scripts/make-stripe-webhook.sh test|live`. A full refund, or a dispute lost, takes back what that purchase gave.
- Test: `node scripts/test-purchases.mjs` (a stand-in for Stripe; `WS_STRIPE_API_BASE`).

Others' private lists answer `404 list_not_found`. Lists also carry `visibility`, `hiddenCount` (the owner's private NPCs, hidden from others) and `followers`; `GET /npc-lists` adds `following` (see Community). Test: `npm run test:npc-lists`.

#### Community (display names, public lists, following)

`public/character-api/community.php`. Emails are never shown: shared things are credited to the owner's display name, and sharing needs one (`409 display_name_required`).

- `PUT /character-api/account/display-name { displayName }` (session + CSRF, 20/day) → `{ displayName }`. 3–24 letters/numbers with `space . _ - '` between; unique ignoring case and those separators (`409 display_name_taken`); reserved words (admin, official, …, anything with "whisperspace") → `400 display_name_reserved`. `GET /auth/session` returns `user.displayName`.
- Visibility `module` ("modules only", NPCs and homebrew, `content.php`): not in the community, search or by its id, but in its owner's shared modules and places (live and in versions; not plain lists). In someone else's, `GET /npcs?list=`, `/homebrew?list=` and `/homebrew?scope=lists` leave them out and say how many (`gmHidden`) unless the request has `?gm=1`. Reading and copying one by id works with `?list=`, or for someone who follows a module or place it's in (or a module using that place). They get it as their version has it, never a draft. Nobody else can put it in a list. Needs a display name; can be reported; a moderator's hide remembers how it was shared (`hidden_from`) and restore gives that back.
- NPCs: making one `public` (create, or update from another visibility) needs a display name. NPC meta and list items carry `author` (display name) for public NPCs.
- Lists: `PUT /npc-lists/:id { visibility: "public" | "private" }` (public needs a display name; `published_at` set the first time). A public list can be read by anyone, logged in or not, via `GET /npcs?list=<id>`; others see only its public and official NPCs.
- `GET /character-api/community/lists[?q=&sort=popular|new&type=module|place|list&kind=&length=&ai=none&mature=hide&limit=&offset=]` → `{ items: [{ id, name, description, visibility, author, owned, count, followers, following, publishedAt, updatedAt }] }`: public lists with at least one NPC others can see; `q` matches name, description or author; modules only: `length`, `ai=none` (authors say made without AI), `mature=hide` (leaves out modules flagged mature); `limit` ≤ 100.
- `GET /character-api/community/lists/:id` → `{ list }` (public, or your own). Admins read any list or module, hidden and private ones too, with its NPCs, homebrew (`?list=`) and files, so moderators can see what was reported; `list.hidden` says a moderator hid it. NPCs and homebrew by id were already readable by admins.
- `PUT|DELETE /character-api/community/lists/:id/follow` (session + CSRF) → `{ list }`. Not your own list (`400 own_list`). A list made private drops out of followers' `following` (the follow is kept and returns if it is shared again); deleting a list removes its follows.

Homebrew gear (`homebrew.php`, 2026-12-09; access rules shared with NPCs in `content.php`): templates in the rules data's shape (`weapons.json` etc.), so clients merge them into the official lists.
- `GET /character-api/homebrew[?scope=default|mine|public|official&kind=&q=&sort=name|new&limit=&offset=]` → `{ items: [{ id, kind, name, entry, description, visibility, author, owned, editable, sourceId, createdAt, updatedAt, publishedAt }] }`. `default` = official + yours (guests: official); `mine` needs a session; `limit` ≤ 1000.
- `kind`: `weapon` | `armour` | `item` | `cyberware` | `narcotic` | `rig` | `software` | `feat` (feat: name, category, requirement, description, gameplayEffects — the rules' feat table plus effects). `entry` fields per kind are the gear data's (e.g. weapon: name, skillId, useDC, damage, range, ammo, bulk, cost, req, damageType, keywords, gameplayEffects); unknown fields, wrong types, negatives, text > 2000 or names > 80 → `400 validation_failed` with every problem. Blank text is dropped.
- `POST /character-api/homebrew[?visibility=]` `{ kind, entry, description? }` (session + CSRF, 120 writes/hour, 500 per user → `409 homebrew_limit`); `GET|PUT|DELETE /character-api/homebrew/:id` (owner, or admin; official only by admins); `POST /character-api/homebrew/:id/copy` → a private copy for the caller with `sourceId`. Public needs a display name (`409 display_name_required`); others' private entries are `404`.
- `POST /character-api/homebrew/media` (raw PNG/JPEG/WebP/GIF body, session + CSRF, 60/hour) → `201 { url }`: a handout picture (resized to 2048px, WebP, stored with the NPC media) for a `handout` entry's `image` (kind `handout`: `text` up to 8000 and/or `image`, optional `font` from the sdk list; only our media URLs). Deleting or updating an entry removes media no NPC or entry uses any more; the media sweep keeps files homebrew refers to.

Modules (`modules.php`, 2026-12-11): a list with module details and published versions.
- `PUT /character-api/npc-lists/:id/module` `{ cover?, blurb?, tierMin?, tierMax?, playersMin?, playersMax?, sections: [{ id?, title, notes?, items: [{ type: "npc"|"homebrew", id }] }] }` (owner; items must be members; `{ module: null }` makes it a plain list again). Lists carry `module`, `version` (the one the viewer sees) and `latestVersion`; browsing carries `isModule`.
- Places (`places.php`, 2026-12-24): a module with `place` `{ kind station|planet|city|town|whisperspace|site, parent?, parentName?, about?, merchants?, listOthers? }` is a place, not a module: lists carry `isPlace` when browsing (`type=place`, `kind=`), and `isModule` is false. `parent` is the id of the place it's inside: the author's own or a public one, up to 6 deep, never a loop (`400 invalid_place`); `parentName` is the server's, for when that one is gone or private. `GET /character-api/community/lists/:id/place` -> `{ path, inside }`: where it is (outermost first) and the places directly inside (`byAuthor` first; others' left out with `listOthers: false`). For anyone but its author, lists carry only what players may read (`gmHidden: true`: the description, shown lore and merchants, players' maps) unless the request has `?gm=1` (also on `GET /npc-lists`, for followed places); the author gets it all unless `?gm=0`. A place can be published with writing alone.
- Places in modules: `module.places` `[{ id }]` (up to 10; the author's own or public ones, `400 invalid_place`; names are the server's). Blocks with `place: <id>` show something of that place's: `member`, `file`, or `merchant` `{ merchantId }` (a place's own sections can hold its own merchants, without `place`). Nothing is copied: each reader gets them as they have the place, and loses the ones they can't open; the author keeps them. Publishing with a place others can't open is `400 private_places` (`details.names`); a version notes each place's version. `GET /character-api/community/lists/:id/setting[?gm=1]` -> `{ places: [{ kind, used, ...list }] }`: the places it uses, then what those are inside (for a place: what it's inside). `scope=lists` includes the homebrew of the places your modules use. A module can't say "made without AI" while a place it uses has AI content. With more writing around it than one answer should carry (4 MB), the outermost places are left out (`left`: how many). An author's save keeps blocks whose place no longer has the thing (hidden, taken out for a while).
- Places in campaigns: state `places` `[{ listId, added, shown }]`; a campaign comes with `places` `[{ listId, name, shown, added, from?, place, lore, cover?, blurb?, synopsis? }]`: its modules' places, ones its GMs added, and what those are inside. Players get the shown ones only, with what players may read. They aren't told of others: no `from`, and `place.parent`/`parentName` only when that place is shown too. Up to 30 added (`400`). What a moderator hid is its author's alone, in campaigns too. Test: `scripts/test-places-use.mjs`.
- `GET|POST /character-api/npc-lists/:id/versions` (owner) `{ label?, changelog }` → `201 { version, skipped }`: a snapshot of the module and the members others can see (private ones are skipped).
- Print style and page art (2026-12-21): `module.style` (sdk `moduleStyle.ts`, checked by `module_clean_style`; full shape in the `modules.php` header) carries, besides fonts and sizes per text role, each box role's `border { style none|line|double|dashed|bar|cut, width, color|null, radius }` and `borderImage { fileId, slice, width } | null`, and on `page`: `color`, `image { fileId, fit cover|contain|tile, strength 0-100 }`, `firstPageImage`, `frame { fileId }`, `coverPage`, `sectionBreak none|page`. Pictures must be the module's image or map files, or `official:<name>` (art the builder ships); others become `null`. File blocks take `display: banner|page` (how a picture prints; in the column when absent).
- `GET /character-api/community/lists/:id/versions` → `{ items, current }`; `GET .../changes?from=<vid>[&to=<vid>][&gm=1]` → `{ added, removed, changed, sectionsChanged, gmHidden? }` (modules-only entries are counted, not named, without `gm=1`); `PUT .../follow { versionId?, stay? }` follows or switches (default: the latest).
- Automatic updates (`follows.php`, 2026-12-24): a follower gets the latest version, unless the account preference `autoUpdate` is `false` (then each follow stays where it is until its next `PUT .../follow`; turning it off moves nothing) or they stay on one (`stay`: the default when `versionId` is an older one; `PUT .../follow {}` updates and ends it). A followed module or place carries `stay`, and after an update `updated` (the versions they've been given since they last read about it, newest first, with changelogs) and `updatedFrom` (the one they'd read up to), until `PUT /character-api/community/lists/:id/seen { versionId? }` -> `{ list }`. Places someone has only through a module they're keeping back stay as they were when they stopped (on an older version they went back to: as noted when it was published); a place they follow goes by its own follow. Withdrawing a version moves those on it to the latest. Test: `scripts/test-updates.mjs`.
- Once a module has a version, everyone but the owner reads a version (`/npcs?list=`, `/homebrew?list=`, `/homebrew?scope=lists`): followers the latest or the one they're kept on (Automatic updates), others the latest. `POST /homebrew/:id/copy?list=` and `POST /npcs/:id/copy?list=` copy the version's row (even if the author deleted it). Moderation-hidden members drop out of snapshots; media stays while a module or version refers to it (`NPC_MEDIA_REFERENCES`).

Usage counts (2026-12-09): homebrew items and NPC summaries carry `uses`, the number of other people who copied the entry or put it in one of their lists (`content_uses` in `content.php`); `GET /homebrew?sort=popular` orders by it.

Moderation (`moderation.php`, 2026-12-09): sharing is immediate; anyone signed in reports a shared entry, admins act on it.
- `POST /character-api/reports` `{ type: npc|homebrew|list, id, reason: offensive|spam|broken|stolen|ai|other, note? }` (session + CSRF, 30/day) → `201` (`200` when it updates your open report on that entry). Only public entries (others → `404`), not your own (`400 own_content`).
- `GET /character-api/admin/reports[?status=open|closed&limit=&offset=]` (admin) → `{ items: [{ type, id, target: { name, visibility, hidden, hiddenAt, author, updatedAt, kind? | tier?, npcType? | description? } | null, reports: [{ id, reason, note, reporter, createdAt, resolvedAt, resolution }] }], openCount }`; one item per entry, newest activity first; reporters by display name only.
- `POST /character-api/admin/reports/resolve` (admin) `{ type, id, action }`: `hide` (private + `hidden_at`; the owner keeps it but sharing it again → `403 hidden_by_moderator`, see `content_require_shareable`), `restore` (public again), `promote` (official; not lists), `dismiss`. Closes every open report on the entry (`resolution` hidden | restored | promoted | dismissed); works on unreported entries too. NPCs, homebrew and your lists carry `hidden` for their owner.

AI first look (`moderation-review.php`, 2026-12-20): every new or updated report, and every emailed report, queues a review of its subject (`report_review_jobs`, the shared `ai-jobs.php` queue; one waiting review per subject). The worker `scripts/moderation-worker.mjs` (Claude API, `claude-opus-5-5`, effort medium, structured output, server-side refusal fallbacks) reads the entry's own content (a list or module with its NPCs and homebrew in full) and the reports' reasons and notes (never who reported or who wrote it; an email's subject and text, never its sender, plus the content of up to 3 shared entries the email links or names by id; a linked entry that isn't shared is only marked `shared: false`) against the site's community guidelines and AI use policy pages, and posts `{ priority: low|normal|high|critical, suggestion: hide|dismiss|look_closer, summary, assessment, guidelines[] }`. A refusal by every model becomes a `high`/`look_closer` note. High and critical email `MODERATION_ALERT_EMAIL` once. A person decides; the review changes nothing.
- Worker only (`Bearer $WS_NPC_IMAGE_WORKER_KEY`): `POST /character-api/report-review-jobs/claim` → `{ job: { id, subject: { type, name, visibility, hidden, content (JSON text, cut at 200k characters), truncated } | { type: "email", subject, text, receivedAt, linked: [<entry subject> | { type, shared: false }] }, reports: [{ reason, note, createdAt }] } | null }`; `POST /report-review-jobs/:id/result` `{ result }`; `POST /report-review-jobs/:id/fail` `{ error, deferSeconds? }`.
- `GET /admin/reports` items carry `review: { status, error, result, createdAt, finishedAt } | null` and `target.authorId`; open items are sorted critical and high first within the page. It also returns `emails: [{ id, from, fromName, subject, text, createdAt, resolvedAt, resolution, review }]` (the newest 50 open or closed) and `emailOpenCount`.
- `POST /admin/reports/review` (admin) `{ type: npc|homebrew|list|email, id }` → `{ review }`: ask the AI again. `POST /admin/reports/email-resolve` (admin) `{ id, action: handled|dismissed }`.
- Worker: `* * * * * cd /hdd/sites/whisperspace/rules-api && PATH=$HOME/.asdf/shims:/usr/local/bin:/usr/bin:/bin flock -n /tmp/ws-moderation-worker.lock node scripts/moderation-worker.mjs >> storage/moderation-worker.log 2>&1 # whisperspace moderation worker` (reads `ANTHROPIC_API_KEY`, `WS_NPC_IMAGE_WORKER_KEY`, optional `WS_MODERATION_MODEL` from `rules-api/.env`; `--once`, `--dry-run` prints the prompt). Shared worker helpers: `scripts/lib/host-worker.mjs`.

Emailed reports (`report-email.php`): `reports@whisperspace.com` → Cloudflare Email Routing → the Worker in `workers/report-email` (its README: setup) → `POST /character-api/inbound/report-email` with `X-WS-Inbound-Key: $WS_REPORT_EMAIL_KEY` `{ from, fromName?, subject?, text, autoReplyOk? }` → `201 { id }`. Stored in `report_emails`; past 40 a day they're stored without an AI review. An email that names a shared entry by id (a link or the builder's `Reference:` line) is filed on it (`target_type`, `target_id`): it shows in that entry's `emails` in `GET /admin/reports` instead of the `emails` list, its text joins the entry's AI review as a report with reason `email` (never the sender), and resolving the entry closes it (dismiss: dismissed; otherwise handled). Open emails already naming a shared entry were filed once when the columns arrived. Emails in the `emails` list carry `about`: the entries they name (admins see private ones too), for links; list targets carry `isModule`.

Thank-you emails (`report_ack_send`): a new Report-button report from a confirmed address (not an update) gets "Thanks for your report" naming the entry; an emailed report gets one when the Worker sends `autoReplyOk: true` (the sender's domain passed DMARC, or DKIM for the From domain, and it isn't automated mail: Auto-Submitted, List-Id, Precedence bulk/list/junk, no-reply and bounce addresses), at most once a day per address (`report_emails.ack_sent_at`), never to our own MAIL_FROM. Tests set `WS_MAIL_CAPTURE_FILE`: `send_account_email` writes there instead of sending (`sentMail()` in scripts/lib/character-api-test.mjs).

Suspended accounts (community guidelines: up to a year, or closed): `users.suspended_at / suspended_until (null = no end date) / suspended_reason`. `GET /admin/users/suspended`, `POST /admin/users/suspend` `{ userId, days: 1-365 | null, reason?, hideShared? }` (`hideShared` hides everything the account shares now; admins can't be suspended), `POST /admin/users/unsuspend` `{ userId }`. While suspended, making anything public (`require_can_share`: NPCs, homebrew, lists) → `403 account_suspended` with `details.message`; private work, play and export go on. `GET /auth/session` returns `user.suspension: { since, until, reason } | null`.

Tests: `npm run test:community`, `npm run test:homebrew`, `npm run test:moderation`, `scripts/test-moderation-review.mjs`, `npm run test:list-homebrew` (all run by the publish checks).

#### Integrations (The Transcribinator)

Another app can use a user's bestiary with an integration token (`public/character-api/integrations.php`, table `integration_tokens`). Users make them in the builder (Settings → Connections). A token is `wsi_` + 48 hex characters, returned once and stored as a SHA-256 hash; scopes `npcs:read npcs:draft npcs:generate` (all three for now); max 20 live per user; revoking is immediate.

- Session + CSRF: `GET /character-api/integration-tokens` (`{ items: [{ id, name, scopes, createdAt, lastUsedAt }] }`), `POST /character-api/integration-tokens { name }` → `201 { token, item }`, `DELETE /character-api/integration-tokens/:id`.
- `Authorization: Bearer wsi_…` (no cookies or CSRF; 240 requests/hour per token):
  - `GET /character-api/integrations/me` → `{ name, scopes, canGenerate }` (`canGenerate`: the owner is an admin).
  - `GET /character-api/integrations/lists` → `{ items: [{ id, name, description, count, updatedAt }] }`: the owner's NPC lists (a campaign points at one).
  - `GET /character-api/integrations/npcs[?list=<id>]` → `{ items: [{ id, owned, name, faction, type, tier, description, whisperTouched, portraitUrl, tokenUrl, url, updatedAt }] }`: the owner's NPCs, newest first, or with `list` that list's NPCs (which can include official/community ones, `owned: false`; `404 list_not_found` for anyone else's list). `url` is the builder page; image URLs are public (unguessable) media URLs.
  - `POST /character-api/integrations/npcs/drafts { name, source?: { description, whereMet, session, campaign }, listId?, portrait? }` → `201 { id, url }`: a blank private Tier 1 human tagged `transcribinator`, the source in `notes` ("First met: …", same wording as the sdk's AI drafts), added to `listId`; `url` opens the editor. `portrait` (base64, a `data:` URL is fine; PNG/JPEG/WebP/GIF, max 7 MB) becomes the portrait, with a round token cropped from it.
  - `POST /character-api/integrations/npcs/:id/portrait { portrait }` → `200` (the NPC's summary, as in `GET /integrations/npcs`): gives one of the token owner's NPCs the bot's picture when it has no portrait yet (e.g. an NPC the bot linked to rather than created), plus a cropped token when it has no token. Never replaces a portrait: `409 has_portrait` (with `portraitUrl`). Not the owner's: `404`. Same image errors and rate limit as below.
  - `POST /character-api/integrations/npcs/generate { name?, prompt?, tier?, type?, source?, listId?, portrait? }` always draws pictures (`autoImages`): with `portrait` it is the portrait at once (plus a cropped token) and the AI draws a token from it as a reference; without one the AI draws a portrait, then a token from that portrait. `portrait` errors: `400 invalid_image`, `413 image_too_large`, `415 unsupported_image`; 30 uploads/hour per token. Returns `202 { job }` (admin owners only, else `403 admin_required`; never asks the AI's questions). `GET /character-api/integrations/npcs/generate/:id` → `{ job: { id, status, error, npcs: [{ id, name, url }], createdAt, finishedAt } }`.
- Builder URLs use `WS_BUILDER_URL` (default `https://builder.whisperspace.com`).

#### Session recaps (The Transcribinator)

Recaps live on the Transcribinator; a campaign page reads them live (`public/character-api/transcribinator.php`; test `scripts/test-transcribinator.mjs`).
- `PUT /character-api/integrations/transcribinator { readKey }` (integration token, `Authorization: Bearer wsi_…`): the Transcribinator's read-only key for the campaigns linked with that token (as players see them). Sent again on every relink, replacing the old one; `DELETE` on the same path forgets it. `400 invalid_read_key` (empty, spaces, over 200 characters); `503 secrets_not_configured` when the server has no `WS_SECRETS_KEY`. Kept per token in `integration_partner_keys`, sealed with libsodium secretbox (`secrets.php`); never returned. Revoking the `wsi_` token ends its use.
- `GET /character-api/campaigns/:id/transcribinator` (GM) → `{ connected, linked: { campaignId, name, url? } | null, campaigns?: [{ id, name, url? }], error? }`: every campaign the GM's keys list.
- `PUT /character-api/campaigns/:id/transcribinator { campaignId | null }` (GM) → `{ linked }`: links one of them (`409 transcribinator_not_connected`, `404 transcribinator_campaign_not_found`, `502 transcribinator_unavailable`) or unlinks. Kept in the campaign state as `transcribinator` (with the linking GM and token; only this route changes it; players don't see it).
- `GET /character-api/campaigns/:id/recaps` (any member) → `{ linked, campaign?: { name, url? }, sessions: [{ id, date, n?, title, summary, hasNotes, url?, thumb? }], status: ok | relink | unavailable }`, newest first, at most 50, cached 5 minutes. `relink`: the linking GM's key is gone or refused. Session `url` is the Transcribinator's page (needs a Discord sign-in).
- Their API: `WS_TRANSCRIBINATOR_API_URL` (default `https://discord-transcribe-bot.stuartpringle.dev`), `GET /api/v1/campaigns` and `GET /api/v1/campaigns/:id/sessions` with `Authorization: Bearer <readKey>`; only `https` links and images from it are passed on.
- Server setup: `bash scripts/make-secrets-key.sh` adds `WS_SECRETS_KEY` to `rules-api/.env` once (never replaces it: that would make every sealed key unreadable).

## Codex Audit Guardrails

Local operational files:
- `.codex/PROJECT-HISTORY.md` (gitignored): verbose milestone/task history.
- `.codex/AUDIT-LOG.md` (gitignored): local audit notes.
- `.codex/audits/*` (gitignored): raw batch/scheduled audit reports.

Workflow:
1. Make a change batch.
2. Review recent audit artifacts in `.codex/audits/` and `.codex/AUDIT-LOG.md`, then run `npm run codex:audit:status` for unresolved high/critical status.
3. Stage changes.
4. Commit (managed pre-commit runs fast checks; managed post-commit queues asynchronous Codex review for the new commit).
5. Run `npm run codex:audit:autoresolve` when explicitly resolving stale findings.
6. Resolve high/critical findings before merge.
7. Re-check with `npm run codex:audit:status` and log/report unresolved findings.

Script behavior:
- `codex-shared/pre-commit-managed.sh` runs fast checks only (`git diff --cached --check` + `audit-status`).
- `codex-shared/post-commit-managed.sh` queues asynchronous commit-scoped Codex audits after each commit.
- `codex-shared/post-commit-worker.sh` processes `.codex/audits/post-commit-queue.tsv` with a single lock-protected worker and validates lock ownership via PID plus `/proc` start-time checks before honoring an existing lock.
- `codex-shared/post-commit-review.sh <commit>` runs security/workflow/docs/contract review against a specific commit diff and writes report artifacts.
- `codex-shared/ci-post-commit-gate.sh` runs `post-commit-review.sh HEAD` and then enforces strict unresolved high/critical blocking for post-commit reports.
- `scripts/codex-batch-audit.sh --staged` audits staged diff and fails on high/critical findings.
- `scripts/codex-docs-audit.sh` audits staged diff specifically for required documentation updates (README/API/schema/auth/build docs).
- `scripts/codex-audit-status.sh` aggregates `.codex/audits/*` + `.codex/AUDIT-LOG.md` and fails when unresolved high/critical findings are older than one commit.
  - It also reports recent emergency bypass events from `.codex/BYPASS-LOG.tsv`.
- `scripts/codex-audit-autoresolve.sh` lists resolution candidates and writes `RESOLVED:` entries only for explicit `--resolve-key` values.
- `scripts/codex-orchestrate.sh` runs multiple Codex subprocess tasks from a tasks file with bounded concurrency and writes run artifacts to `.codex/orchestrator/run-<timestamp>/`.
- `scripts/codex-batch-audit.sh --working-tree --soft-fail` audits uncommitted edits without blocking.
- `scripts/codex-scheduled-audit.sh <days>` runs a periodic drift/security/docs audit over recent history.
- `scripts/claude-scheduled-audit.sh <days>` runs a scheduled ecosystem audit using Claude CLI and direct file-path context (AGENTS/README/PROJECT-OVERVIEW/PROJECT-SECURITY).
- `scripts/install-claude-audit-cron.sh <days>` installs/updates an idempotent user crontab entry for daily `claude:audit:repo` runs (logs to `.codex/audits/claude-scheduled-audit-cron.log`).
- `scripts/check-claude-audit-cron.sh` verifies the managed Claude audit cron block is present and correctly configured.
- `.github/workflows/codex-audit-status.yml` now runs the strict Codex post-commit gate in CI (required merge-time blocker when marked required).
- `scripts/install-codex-hooks-ecosystem.sh` installs a managed `.git/hooks/pre-commit` in each Whisperspace repo, preserving/chaining any existing hook as `pre-commit.user`; each managed hook calls the trusted root shared runtime in `/hdd/sites/whisperspace/codex-shared/pre-commit-managed.sh`.
- `scripts/sync-codex-ecosystem.sh` syncs AGENTS stubs + CI workflow + managed hooks across all Whisperspace repos, then verifies hook wiring.
- `WS_SKIP_POST_COMMIT_CODEX_AUDIT=1` skips queueing asynchronous Codex commit review (emergency-only).

Audit finding lifecycle note:
- `npm run codex:audit:autoresolve` lists candidate keys.
- Resolve explicitly with:
  - `bash scripts/codex-audit-autoresolve.sh --resolve-key '<severity|scope|issue>'`

## Current Status (2026-03-10)

Roadmap focus:
- `P0` release hardening complete in this repo: compatibility gate, contract smoke checks, and single-command orchestrator.
- `P1` shared-client convergence is complete for the primary active consumers; remaining work is normal maintenance to avoid reintroducing local shims.
- `P2` observability/docs normalization and codex-driven audit automation are in place; ongoing work is operational refinement rather than migration.

Progress on unfinished work:
- `ECO-004` (SDK-first contracts): complete at the ecosystem level; this repo now mainly needs to avoid reclaiming shared client behavior that belongs in `sdk`.
- `ECO-005` (platform client rollout): complete at the ecosystem level; readiness trackers remain useful as regression detectors, not migration trackers.
- `ECO-008` (codex/claude audit automation): complete at the ecosystem level; remaining work is operational polish and keeping ecosystem-wide policy sync current.
- Security audit coordination is in progress; high/critical findings from `PROJECT-SECURITY.md` should block promotion.

Operational notes:
- Google OAuth Redirect URI: `https://rules-api.whisperspace.com/character-api/auth/oauth/google`
- Suggested JS origins (if used): `https://builder.whisperspace.com`, `https://obr.whisperspace.com` (plus any local/dev origins in use).
- Use `.codex/PROJECT-HISTORY.md` for verbose local milestone history; keep this README integration-focused.

## Integration Checklist
- Public entrypoints (URLs) and environment variables.
- API endpoints or interfaces exposed to other repos.
- Schema/contract references and versions.
- Auth expectations (keys, cookies, tokens, headers).
- Build/publish commands and deployment steps.
- Local dev setup and dependencies.
- Known integration pitfalls or gotchas.

## Cross-Repo Improvement Backlog (2026-03-06)
This repo is the orchestration point for ecosystem releases. The following backlog is the active plan for improving whole-system manageability, maintainability, and efficiency.

Priority order:
1. `P0` enforce compatibility + contract verification + one release workflow.
2. `P1` move Builder/OBR/GM to shared SDK/platform client runtime paths.
3. `P2` standardize observability and keep overview docs concise/accurate.

### Epics Owned Or Coordinated Here
1. `ECO-001` compatibility matrix enforcement
   - Deliverables: machine-readable compatibility manifests + validator.
   - Acceptance: publish/release fails when declared versions are incompatible.
2. `ECO-002` contract smoke tests and post-deploy checks
   - Deliverables: automated endpoint/shape checks for rules/calc/character-api critical paths.
   - Acceptance: contract drift is detected automatically before/after deploy.
3. `ECO-003` single release orchestrator
   - Deliverables: one workflow (`ecosystem:release`) that runs parser sync, publish, and verification.
   - Acceptance: no manual multi-command release is required for standard updates.
4. `ECO-006` observability baseline
   - Deliverables: shared counters/log conventions + alerts for API/publish failures and retry storms.
   - Acceptance: root cause triage for ecosystem incidents is fast and repeatable.
5. `ECO-007` documentation normalization
   - Deliverables: concise `PROJECT-OVERVIEW.md` dashboard + per-repo detailed changelogs.
   - Acceptance: overview stays current, short, and operationally reliable.
6. `ECO-008` codex guardrail automation
   - Deliverables: per-batch codex subprocess audit + scheduled drift/security/docs audits.
   - Acceptance: high/critical audit findings block commit/release batches and drift signals are visible in local audit logs.

Coordination dependencies:
- `ECO-004` SDK-first contract adoption (owned by `whisperspace-sdk`, consumed by rules-api/builder/OBR).
- `ECO-005` shared platform client rollout (owned by `whisperspace-sdk`, integrated by builder/OBR/GM).

SDK readiness scaffold command:
```bash
npm run sdk:readiness
```
Uses `compatibility/sdk-readiness.json` plus repo manifests to validate SDK contract adoption progress markers.

Platform-client readiness scaffold command:
```bash
npm run platform:readiness
```
Uses `compatibility/platform-client-readiness.json` to track adoption status for `@whisperspace/sdk/platform-client`.

Execution note:
- Track progress in `PROJECT-OVERVIEW.md` under `Ecosystem Streamlining Backlog (2026-03-06)` and update status on every release batch.

## Codex MCP Prerequisites

Codex MCP servers are machine-level runtime config (`~/.codex`), not repo files.

Required MCPs for this repo:
- `playwright`

One-time install:
```bash
codex mcp add playwright -- npx -y @playwright/mcp@latest
```

Verify:
```bash
codex mcp list
codex mcp get playwright --json
```

Project check:
```bash
bash scripts/check-mcp.sh
```
