# Changelog

All notable changes to Looker Studio are documented here.

## [1.1.3] - 2026-08-17

Source-hygiene release. No behaviour change, no schema change, no stored-data change.

### Changed

- **Entity-type constants now alias core.** `LookerRelation::INVENTORY_TARGET_TYPE` and
  `::STAFF_TARGET_TYPE` reference `App\Support\EntityType`'s constants instead of
  redeclaring their string literals. The values are byte-identical to what is already
  stored in `entity_references`, so this is a no-op on disk — no migration required.
  `SOURCE_TYPE` remains a literal: plugin-owned source types are namespaced to this
  plugin and have no core registry entry, since `EntityType` catalogs the shared
  cross-plugin nouns rather than each plugin's own row types.

### Fixed

- **Corrects an inaccurate note shipped in 1.1.2.** That release stated the entity-type
  constants were left plugin-local because "core has no registry for them". That was
  wrong: `App\Support\EntityType` already existed and simply had no adopters. The note
  is corrected in `LookerRelation`'s docblock and the constants are now aliased to the
  registry as they should have been. Documentation only — the 1.1.2 code was correct
  and no stored data was ever affected.

### Added

- `LookerStudioRelationVocabTest` gains coverage pinning the literal on-disk entity-type
  strings, asserting the `EntityType` aliasing, and asserting the plugin-owned source
  type is correctly *absent* from the core registry.

## [1.1.2] - 2026-08-17

Source-hygiene release. No behaviour change, no schema change, no stored-data change.

### Changed

- **Relation vocabulary now aliases core.** `LookerRelation::ABOUT` and `::STEWARDED_BY`
  reference `App\Support\EntityRelation`'s constants instead of redeclaring their string
  literals. Track-B S1 promoted this vocabulary into core with byte-identical values, so
  this is a no-op on disk — every existing `entity_references.relation` row is unaffected
  and no migration is required. `SOURCE_TYPE` / `*_TARGET_TYPE` stay plugin-local: they
  are entity-type identifiers, not relations, and core has no registry for them.
  `EntityReferenceService::link()` still does not validate against the registry, so this
  remains a canonical vocabulary rather than a gate.

### Fixed

- **Test mocks track the current core `StaffDirectory` seam.** Track-B S4 added a fourth
  `bool $includePii = false` parameter to `StaffDirectory::lookup()`. The three anonymous
  `StaffDirectory` subclasses in `LookerStudioLinkingTest` and `LookerStudioLinkReadTest`
  still declared the old 3-argument signature, which raised a fatal
  "declaration must be compatible" error against core ≥ `3eaaca0`. Signatures updated.
  Test-only — no shipped source was affected.

### Added

- `LookerStudioRelationVocabTest` pins the literal on-disk relation strings, so a future
  change to a core constant's value cannot silently rewrite the edges this plugin writes.

## [1.1.1] - 2026-08-05

### Fixed
- Contextual deep-link now only applies to the inventory (`about`) relation. The
  `filter_param` is a vehicle-dimension filter, so a report's `deepLinkUrl` is
  emitted only for linked inventory vehicles (pre-filtered by VIN). Staff
  (`stewarded_by`) edges are ownership tags and now carry a null `deepLinkUrl`
  rather than a semantically-wrong URL that stuffed an employee id into the
  vehicle filter.
- Attaching a link (`POST /reports/{id}/links`) now verifies the target actually
  exists in its sibling directory before creating the edge — an inventory VIN
  must resolve via `InventoryDirectory::lookupByVin`, a staff id via
  `StaffDirectory::lookup` — and returns 422 otherwise. If the required sibling
  directory seam is unavailable the request also 422s, so a manage-gated direct
  API call can no longer create an edge to a bogus / unresolvable id.

### Notes
- Restoring a soft-deleted report does not re-create its inventory/staff links.
  A looker report retains no per-link source column (unlike spreadsheets'
  `vault_document_id`); the `entity_references` edges were the only store of the
  tags, so once soft-delete removes them they are unrecoverable in-plugin and a
  restored report comes back untagged. This matches the spreadsheets precedent.

## [1.1.0] - 2026-08-05

### Added
- Contextual entity linking — reports can be linked to inventory vehicles
  (`about`) and staff stewards (`stewarded_by`) via the host
  `EntityReferenceService`, through guarded optional sibling directory seams
  (`InventoryDirectory` / `StaffDirectory`); links are attached / detached from
  the report management view (`POST`/`DELETE /reports/{id}/links`), gated
  `looker-studio.manage.rooftop`.
- `FeedEventRequested` activity-feed events fired best-effort on report connect
  (`looker-studio.report.connected`) and update (`looker-studio.report.updated`).
- Contextual deep-link — an optional `filter_param` (the Looker report
  URL-parameter name) lets a linked report open pre-filtered by the entity it is
  about, via Looker's `params={...}` mechanism (the linked entity's id — VIN or
  employee id — is injected at read time).
- Guided embed capture — the embed field now accepts a pasted `<iframe>` snippet
  or a Looker/Data Studio share link, normalized to the canonical embed URL
  before the unchanged strict validation.
- Widget drill-through — the `looker-studio.reportCount` widget gains a `route`
  so it links through to the report view.

### Changed
- The reports read (`GET /reports`) now carries a `links` array
  (`{targetType, targetId, relation, label, deepLinkUrl}`) and `filter_param`
  per report; `label` and `deepLinkUrl` are resolved at read time (a single
  batched edge lookup) and are null when unresolved / no filter param.
- The embed URL field accepts an iframe snippet or share link, normalized to the
  canonical embed URL before the (unchanged) strict host/shape validation — a
  foreign host or malformed shape still fails validation.

## [1.0.0] - 2026-07-15

### Added
- First-party PHP-native plugin scaffold extracted from the VCTRbase monorepo
  (`plugins/looker-studio`), reshaped as a standalone signed release repo in the
  `Vctrs\Plugins\VbLookerStudio` namespace (kebab-cases to the install slug
  `vb-looker-studio`, which the host's `RuntimeAutoloader` maps for autoloading).
- Report viewer — category-tabbed switcher over the rooftop's Looker Studio reports,
  each in a hardened sandboxed iframe with an "Open in Looker Studio" deep link
  (was `LookerStudio/Index`).
- Report management — add / edit / soft-delete with name, embed URL, category,
  display order, description (`ReportController`; was `LookerStudio/Manage`).
- Admin lifecycle — audited edit / soft-delete / restore (`ReportAdminController`).
- `looker-studio.reportCount` dashboard widget.
- ESM module UI (`uiMode: "module"`, `dist/entry.js`) delivered via client-fetch —
  the former Inertia pages are retired.
- Release tooling copied from the vb-prana-buzz skeleton: signed release artifact via
  `tools/sign.php` + `tools/verify.php`.

### Divergences from the in-monorepo plugin
- Migrations reproduce the platform's fail-closed tenant row-level-security posture.
  The in-tree `looker_studio_reports` had `ENABLE ROW LEVEL SECURITY` but no baseline
  policy (its isolation came from the core `enforce_real_rls` sweep, which does not
  travel); the genesis migration reproduces `ENABLE` + the verbatim
  `looker_studio_reports_tenant_isolation` fail-closed policy + `FORCE ROW LEVEL
  SECURITY` + the guarded `app_user` grant.
- `/api/v1/looker-studio/*` returns the canonical `ApiResponse` envelope and is
  session-authed through the host `session-api` group (Sanctum SPA cookie + tenant
  context + RLS GUC), not Bearer tokens.
- The plugin ships its own JSON admin base (`Admin\AdminController`) that returns the
  `ApiResponse` envelope instead of core `PluginAdminController`'s `back()` redirect
  (extraction playbook Gotcha #17).
- Retained sanctioned schema divergence: `tenant_type` native pg enum → `string` (the
  RLS predicate casts `(tenant_type)::text`, so it is enum/string agnostic).
