# Changelog

All notable changes to Looker Studio are documented here.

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
