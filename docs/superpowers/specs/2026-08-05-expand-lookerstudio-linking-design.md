# vb-looker-studio Expand (Contextual Linking + Guided Capture) — Design

**Date:** 2026-08-05
**Plugin:** `vb-looker-studio` (`Vctrs\Plugins\VbLookerStudio`), extracted / signed first-party, `enabledByDefault: true`.
**Version:** 1.0.0 → 1.1.0. **Branch:** `feat/expand-linking` (base `main` `521b3a1`).
**Owner-approved scope (2026-08-05):** *Contextual deep-link* linking + *guided embed capture*. Fully zero-core.

---

## Goal

Turn the report registry from an isolated RLS island into a contextual-BI surface:
reports carry entity links, a linked report can open **pre-filtered** by the entity it
is about, and reports are far easier to add. Every capability is additive and **zero-core**
— the plugin owns `looker_studio_reports`, and every host capability is consumed by class
import + `app()` against seams that already exist at core `dda744c` (local master).

## Firewall (binding)

ZERO edits to the core repo `/home/carmelo/Work/VCTRS/vctrbase-php`. Audit after every
task: `git -C ../../vctrbase-php status --porcelain` must be empty. Host seams consumed
(never edited): `App\Support\EntityReferenceService` (link / unlink / forSource /
resolveManyForSources), `App\Support\TenantContext`, `App\Support\ApiResponse`,
`App\Events\FeedEventRequested`, and the OPTIONAL sibling directories
`Vctrs\Plugins\InventoryHub\InventoryDirectory`, `Vctrs\Plugins\StaffHub\StaffDirectory`.
The additive `filter_param` column lands via a NEW migration inside the plugin repo
(the plugin owns its schema) — not a core change.

## Non-goals / deferred (end-of-phase backlog)

- Per-target-type deep-link parameter mapping (distinct inventory-vs-staff param names).
  This pass uses a single `filter_param` applied to whichever linked entity the report is
  opened for. Passing an unrecognized param to Looker is harmless (ignored).
- Multi-rooftop group roll-up (needs a core RBAC/TenantContext group scope — owner allowlist).
- Broken-embed / liveness health check (unreliable behind Google auth).
- A "VCTRS-as-a-BI-data-source" seam (core / shared-package, explicitly out of firewall).
- Vault linking — N/A: looker-studio has no document concept (no `vault_document_id`).

---

## Components

### A — Linking foundation (mirrors the proven spreadsheets pattern; no vault)

- **`src/Support/LookerRelation.php`** — plugin-local relation vocabulary. `link()` does
  NOT validate the relation string against core `App\Support\EntityRelation`, so the
  vocab is redeclared here to keep the pass self-contained:
  - `SOURCE_TYPE = 'vb-looker-studio.report'`
  - `ABOUT = 'about'`, `INVENTORY_TARGET_TYPE = 'inventory.vehicle'`
  - `STEWARDED_BY = 'stewarded_by'`, `STAFF_TARGET_TYPE = 'staff.employee'`
- **`src/Http/Controllers/Concerns/LinksReports.php`** — trait: `unlinkAllEdges(ctx, reportId)`,
  `fireReportFeed(report, eventType, summary, ctx)`, `resolveLinkLabel(edge, ctx, &cache)`,
  `buildDeepLink(embedUrl, paramName, value)`.
- **`src/Http/Controllers/LinkTargetController.php`** — guarded pickers + assign/unassign:
  - `GET /link-targets/inventory?q=` → `{vehicles:[{vin,label}]}` (empty when the sibling
    seam is unavailable), `GET /link-targets/staff?q=` → `{employees:[{id,display_name}]}`.
  - `POST /reports/{id}/links` `{targetType,targetId}` and `DELETE /reports/{id}/links`
    `{targetType,targetId}`. The server maps `targetType → relation`
    (`inventory.vehicle → about`, `staff.employee → stewarded_by`); the client never
    picks the relation. Only those two target types are accepted (`in:`), anything else 422s.
    Inventory `targetId` is normalized to UPPERCASE (the VIN) on both attach and detach so
    link/unlink/lookup agree; staff `targetId` is the employee id. All four routes gated
    `can:looker-studio.manage.rooftop`.
- **Feed events** — `FeedEventRequested` (best-effort, try/catch + `report($e)`) on report
  connect (`looker-studio.report.connected`) and update (`looker-studio.report.updated`).
  The plugin fires none today. `unlinkAllEdges` runs inside the soft-delete transaction so
  a deleted report leaves no dangling edges in other plugins' `forTarget` reads.

### B — Contextual deep-link (Looker-specific)

- **Additive column `filter_param`** (NEW plugin migration, nullable text) — the Looker
  Studio URL-parameter *name* the report author configured. Validated on write as
  `nullable|string|max:64|regex:/^[A-Za-z0-9_]+$/`. Model casts unchanged (string).
- **`buildDeepLink(embedUrl, paramName, value): string`** — appends Looker's documented
  report-parameter mechanism: a `params` query holding a URL-encoded JSON object
  `{"<paramName>":"<value>"}`. Query-merge-safe: `$sep = str_contains($embedUrl,'?') ? '&' : '?'`.
  `value` = the linked entity's id (uppercased VIN or employee id). `json_encode` escapes
  the value; the paramName is token-validated at write time.
- The deep-link is a **read-time computed field** (component C) — no per-link value is
  stored; the value is the edge's `target_id`.

### C — Read exposure + widget drill-through

- **`ReportController::list()`** rewritten to attach `links` to each report row: one
  batched `EntityReferenceService::resolveManyForSources(...)` over all report ids, then a
  per-request-cached guarded `resolveLinkLabel` (inventory → `year make model trim`
  fallback VIN via `InventoryDirectory::lookupByVin`; staff → `display_name` via
  `StaffDirectory::lookup`). Each link:
  `{targetType, targetId, relation, label|null, deepLinkUrl|null}`. `deepLinkUrl` is
  non-null only when the report has a `filter_param` (built via `buildDeepLink`). Records
  with no edges get an empty `links` array. The existing `present()` fields are unchanged
  (purely additive) and `present()` now also returns `filter_param`.
- **Widget drill-through** — `manifest.json` widget entry gains
  `"route": "/dashboard/plugins/vb-looker-studio/view"` (confirmed consumed by the host
  renderer — in-tree inventory-hub / partner-hub widgets use `route`). No core edit.

### D — Guided embed capture (data-entry QoL)

- **`prepareForValidation()`** in `StoreReportRequest` + `UpdateReportRequest` normalizes
  `embedUrl` BEFORE the existing strict regex runs. A shared normalizer (small static
  helper) accepts:
  - an `<iframe … src="…">` snippet → extract the `src` attribute;
  - a Looker share/report link `https://{lookerstudio|datastudio}.google.com/reporting/<id>/page/<pid>`
    (no `/embed/`) → rewrite to `/embed/reporting/<id>/page/<pid>`;
  - an already-embed URL → pass through.
- The strict host/shape regex (`StoreReportRequest::EMBED_URL_PATTERN`) stays the FINAL
  security gate. Normalization widens accepted *input*, never accepted *output* — a foreign
  host or a malformed shape still fails validation.

### E — UI (`ui/entry.tsx`)

- **ReportForm** — a guided-capture hint on the embed field ("paste the iframe snippet or
  a share link"); an optional `filterParam` text field; inventory + staff tag sections
  (shown only when editing an existing report, hidden when a picker returns empty) with
  removable chips → `POST`/`DELETE /reports/{id}/links`; re-fetch the reports query after a
  change so `links` refresh.
- **Viewer** — render each report's `links` as badges (skip null-label links); when a link
  has a `deepLinkUrl`, an "Open pre-filtered by \<label\>" affordance swaps the rendered
  iframe `src` to the deep-link URL.
- `R.createElement` idiom (no JSX), `useQuery` for reads, `api.post`/`api.delete` for
  mutations (X-XSRF auto). No new dependencies.

---

## Testing

Standalone harness `bash scripts/test-in-app.sh [path]` mounts a throwaway app worktree on
core `dda744c` (seams present). The sibling inventory-hub / staff-hub plugins are NOT
enabled standalone, so `InventoryDirectory` / `StaffDirectory` are unbound by default —
tests bind FAKE directory seams via `app()->instance(...)` (the same pattern proven in the
spreadsheets pass). Feed assertions use `Event::fake([FeedEventRequested::class])` (the
feed listener is absent standalone → the event is a no-op). looker-studio has no vault
dependency, so — unlike spreadsheets — no fake vault resolver is needed and no vault-gated
skips arise.

## Task decomposition (4-task Opus SDD)

1. **T1** — `LookerRelation` + `LinksReports` trait + `LinkTargetController` (pickers +
   assign/unassign edges) + feed events on connect/update + `unlinkAllEdges` on destroy.
2. **T2** — additive `filter_param` migration + `present()`/model wiring + store/update
   persist & validate `filterParam` + guided embed-capture normalization.
3. **T3** — read exposure (`links[]` + `deepLinkUrl`) + widget `route` drill-through.
4. **T4** — UI (capture hint + filter field + tag pickers/chips + Viewer badges +
   pre-filtered open) + vitest + `npm run build` (dist NOT committed).

**Final gate:** manifest 1.0.0 → 1.1.0 + CHANGELOG `[1.1.0]` + full suite + re-run signing
tests + `npm test`/`npm run build` + whole-branch Opus review (`main..HEAD`), then STOP for
the batched owner Touchpoint 5 (build-zip + sign angusfox + publish). Do NOT merge/push/release.
