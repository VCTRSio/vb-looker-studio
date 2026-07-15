# Looker Studio

**Embed Looker Studio reports directly in your VCTRbase dashboard.** A tenant-scoped
library of Looker Studio / Data Studio report embeds, rendered in a sandboxed iframe
viewer with a category-tabbed switcher and a management surface for adding, editing,
and removing reports.

**Verified · by Carmelo Santana.** First-party, signed, PHP-native plugin.
Slug `vb-looker-studio` · namespace `Vctrs\Plugins\VbLookerStudio`. Ships from outside
the monorepo and is autoloaded by `App\Plugins\RuntimeAutoloader`. Its release ZIP is
signed with the VCTRS Ed25519 key (`keyId vctrs-ed25519-2026`), so it installs as
**Verified** and its server code boots under the `signed_first_party` trust tier.
**Touches no core files.**

## What it does (v1.0)

- **Report viewer** — a category-tabbed switcher over the rooftop's Looker Studio
  reports, each rendered in a hardened sandboxed `<iframe>` (`allow-scripts
  allow-popups allow-popups-to-escape-sandbox allow-forms`, `referrerPolicy
  no-referrer`) with an "Open in Looker Studio" deep link.
- **Report management** — add / edit / soft-delete reports with name, embed URL,
  category, display order, and description (`ReportController`).
- **Admin lifecycle** — audited edit / soft-delete / restore
  (`ReportAdminController`).
- **Widget** — a `looker-studio.reportCount` dashboard metric.

## Notable divergences from the in-monorepo plugin

Extracting Looker Studio out of the monorepo forces three deliberate divergences from
the in-tree `plugins/looker-studio`. Each is faithful to the platform contract but must
be reproduced standalone.

1. **Migrations reproduce fail-closed tenant RLS.** As an extracted plugin, Looker
   Studio owns its own schema. The in-tree `looker_studio_reports` table carries
   `ENABLE ROW LEVEL SECURITY` in the core init SQL but **no baseline policy** — its
   real fail-closed isolation comes from the core `enforce_real_rls` sweep, which never
   travels with the extracted plugin. The genesis migration therefore reproduces the
   verbatim posture: `ENABLE` + a fail-closed `looker_studio_reports_tenant_isolation`
   policy + `FORCE ROW LEVEL SECURITY` + the guarded `app_user` grant, so a query
   without a tenant GUC set returns nothing rather than everything.

2. **`/api/v1/looker-studio/*` returns the canonical ApiResponse envelope,
   session-authed via the `session-api` group.** The former Inertia
   `LookerStudio/Index` + `LookerStudio/Manage` pages are retired; the plugin ships an
   ESM module UI (`uiMode: "module"`) that fetches enveloped JSON through the host's
   `session-api` middleware group (Sanctum SPA-cookie + tenant context + the RLS tenant
   GUC) via the vendored `@vctrs/plugin-ui` client kit.

3. **Own JSON admin base.** Core `PluginAdminController` returns `back()` redirects
   (built for in-tree Inertia form posts); an extracted plugin has no `back()` target.
   The plugin ships its own ~85-line abstract `Admin\AdminController` that reuses the
   core `AdminManageable` trait methods but returns `ApiResponse::success(...)` so the
   client-fetch admin actions receive the `{traceId,data,status}` envelope.

## Usage

Once enabled, the UI lives at `/dashboard/plugins/vb-looker-studio/view` and is
tenant-scoped and permission-gated. The JSON surface lives under
`/api/v1/looker-studio`.

Permissions: `looker-studio.view.rooftop`, `looker-studio.manage.rooftop`,
`looker-studio.admin.manage.rooftop`.

## Migrations & upgrades

The genesis migration opens with an adopt-existing guard
(`if (! Schema::hasTable('looker_studio_reports'))`) so first-install is idempotent and
a host that already owns the table (e.g. one that previously ran the in-monorepo
`plugins/looker-studio`) **adopts** it — data preserved — rather than dropping and
recreating. The fail-closed RLS block is re-applied unconditionally on every substrate.

**Upgrade policy:** never mutate a genesis migration to evolve the schema — a host that
already has the table would skip the change entirely. Ship every future schema change
as a **new, additive, dated migration**, each independently idempotent.

## License

AGPLv3 with a plugin-API exception, mirroring the VCTRbase platform license — see
[`LICENSE`](LICENSE). Copyright (C) 2026 VCTRS LLC; author Carmelo Santana.
