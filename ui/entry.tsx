// ESM single-bundle UI for the extracted vb-looker-studio plugin.
//
// Runtime model: React / ReactDOM / the host UI kit are injected via `host` at mount —
// this file NEVER `import`s react. The only things bundled into dist/entry.js are this
// code, the vendored @vctrs/plugin-ui client kit, and axios (pulled in by the kit).
// All chrome (DashboardLayout / PageContainer / Head) is dropped; the host provides it.
//
// Data layer: the vendored kit at ./plugin-ui/client.ts. `apiGet` unwraps the canonical
// {traceId,data,status} envelope; mutations use the axios instance directly so axios
// auto-attaches X-XSRF-TOKEN from the session cookie. The two source Inertia pages
// (LookerStudio/Index — tabbed iframe viewer; LookerStudio/Manage — CRUD) collapse into
// one SPA with list ↔ manage as component state (no URL router).
import { apiGet, createApiClient, ApiClientError } from './plugin-ui/client';

type Host = {
  React: typeof import('react');
  ReactDOM: typeof import('react-dom/client');
  ui: Record<string, any>;
};

type PluginModule = {
  mount(el: HTMLElement, host: Host, props: any): (() => void) | void;
};

interface Report {
  id: string;
  name: string;
  description: string | null;
  category: string | null;
  embed_url: string;
  display_order: number;
}

type View = { name: 'list' } | { name: 'manage' };

// One session-cookie-authed client for the whole plugin surface.
const api = createApiClient('/api/v1/looker-studio');

const plugin: PluginModule = {
  mount(el, host, _props) {
    const R = host.React;
    const { Card, CardHeader, CardContent, CardTitle, Badge, Button } = host.ui;
    const root = host.ReactDOM.createRoot(el);

    // ── Inline SVG icons (self-bundled; no icon package) ─────────────────────────
    function svg(children: any, size = 16) {
      return R.createElement(
        'svg',
        { width: size, height: size, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 2, strokeLinecap: 'round', strokeLinejoin: 'round' },
        children,
      );
    }
    const IconChartBar = () => svg([
      R.createElement('line', { key: 'a', x1: 12, y1: 20, x2: 12, y2: 10 }),
      R.createElement('line', { key: 'b', x1: 18, y1: 20, x2: 18, y2: 4 }),
      R.createElement('line', { key: 'c', x1: 6, y1: 20, x2: 6, y2: 16 }),
    ], 20);
    const IconExternalLink = () => svg([
      R.createElement('path', { key: 'a', d: 'M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6' }),
      R.createElement('polyline', { key: 'b', points: '15 3 21 3 21 9' }),
      R.createElement('line', { key: 'c', x1: 10, y1: 14, x2: 21, y2: 3 }),
    ]);
    const IconSettings = () => svg([
      R.createElement('circle', { key: 'a', cx: 12, cy: 12, r: 3 }),
      R.createElement('path', { key: 'b', d: 'M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z' }),
    ]);
    const IconArrowLeft = () => svg(R.createElement('path', { d: 'M19 12H5M12 19l-7-7 7-7' }));
    const IconPlus = () => svg([
      R.createElement('line', { key: 'a', x1: 12, y1: 5, x2: 12, y2: 19 }),
      R.createElement('line', { key: 'b', x1: 5, y1: 12, x2: 19, y2: 12 }),
    ]);
    const IconPencil = () => svg(R.createElement('path', { d: 'M12 20h9M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z' }));
    const IconTrash = () => svg([
      R.createElement('polyline', { key: 'a', points: '3 6 5 6 21 6' }),
      R.createElement('path', { key: 'b', d: 'M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2' }),
    ]);

    // ── Tiny query hook: apiGet over host.React ──────────────────────────────────
    function useReports() {
      const [reports, setReports] = R.useState<Report[]>([]);
      const [error, setError] = R.useState<string | null>(null);
      const [loading, setLoading] = R.useState<boolean>(true);
      const [tick, setTick] = R.useState(0);

      R.useEffect(() => {
        let alive = true;
        setLoading(true);
        apiGet<{ reports: Report[] }>('/reports', api)
          .then((d) => {
            if (alive) {
              setReports(d.reports ?? []);
              setError(null);
            }
          })
          .catch((e) => alive && setError(e instanceof ApiClientError ? e.message : String(e)))
          .finally(() => alive && setLoading(false));
        return () => {
          alive = false;
        };
      }, [tick]);

      return { reports, error, loading, reload: () => setTick((n) => n + 1) };
    }

    // ── Shared presentational bits ───────────────────────────────────────────────
    function Loading() {
      return R.createElement('div', { style: { padding: 32, textAlign: 'center', fontSize: 14, opacity: 0.7 } }, 'Loading…');
    }
    function ErrorBanner({ error }: { error: string | null }) {
      if (!error) return null;
      return R.createElement('div', { 'data-testid': 'ls-error', style: { color: 'crimson', fontSize: 14, padding: '8px 0' } }, error);
    }
    function labelStyle() {
      return { fontSize: 13, fontWeight: 500 as const, display: 'block', marginBottom: 4 };
    }
    function inputStyle() {
      return { width: '100%', padding: '8px 10px', border: '1px solid rgba(128,128,128,0.4)', borderRadius: 6, fontSize: 14, boxSizing: 'border-box' as const };
    }

    // ── List view (was LookerStudio/Index — tabbed iframe viewer) ────────────────
    function ListView({ nav }: { nav: (v: View) => void }) {
      const { reports, error, loading } = useReports();
      const [activeId, setActiveId] = R.useState<string>('');
      const effectiveId = activeId || reports[0]?.id || '';
      const active = reports.find((r) => r.id === effectiveId);

      if (loading) return R.createElement(Loading, null);

      if (!error && reports.length === 0) {
        return R.createElement(
          'div',
          { 'data-testid': 'ls-list', style: { display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center', gap: 16, padding: 64, textAlign: 'center' } },
          R.createElement('div', { style: { opacity: 0.4 } }, R.createElement(IconChartBar, null)),
          R.createElement('div', null,
            R.createElement('p', { style: { fontSize: 18, fontWeight: 500 } }, 'No reports yet'),
            R.createElement('p', { style: { fontSize: 14, opacity: 0.7, marginTop: 4 } }, 'Add your first Looker Studio report to get started.'),
          ),
          R.createElement(Button, { onClick: () => nav({ name: 'manage' }) }, 'Add Report'),
        );
      }

      return R.createElement(
        'div',
        { 'data-testid': 'ls-list', style: { display: 'flex', flexDirection: 'column', gap: 12 } },
        R.createElement(ErrorBanner, { error }),
        // Header bar
        R.createElement(
          'div',
          { style: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap' } },
          R.createElement(
            'div',
            { style: { display: 'flex', alignItems: 'center', gap: 8 } },
            R.createElement(IconChartBar, null),
            R.createElement('h1', { style: { fontSize: 18, fontWeight: 600 } }, 'Looker Studio'),
            R.createElement(Badge, { variant: 'secondary' }, `${reports.length} report${reports.length !== 1 ? 's' : ''}`),
          ),
          R.createElement(
            'div',
            { style: { display: 'flex', alignItems: 'center', gap: 8 } },
            active && R.createElement(
              Button,
              {
                variant: 'ghost', size: 'sm',
                onClick: () => window.open(active.embed_url.replace('/embed/reporting/', '/reporting/'), '_blank', 'noopener,noreferrer'),
                style: { display: 'inline-flex', alignItems: 'center', gap: 6 },
              },
              R.createElement(IconExternalLink, null), 'Open in Looker Studio',
            ),
            R.createElement(
              Button,
              { variant: 'outline', size: 'sm', onClick: () => nav({ name: 'manage' }), style: { display: 'inline-flex', alignItems: 'center', gap: 6 } },
              R.createElement(IconSettings, null), 'Manage',
            ),
          ),
        ),
        // Tab strip
        R.createElement(
          'div',
          { style: { display: 'flex', gap: 4, overflowX: 'auto', borderBottom: '1px solid rgba(128,128,128,0.25)', paddingBottom: 0 } },
          reports.map((r) =>
            R.createElement(
              'button',
              {
                key: r.id,
                'data-testid': 'ls-report-tab',
                onClick: () => setActiveId(r.id),
                style: {
                  padding: '8px 14px', fontSize: 14, background: 'transparent', border: 'none', cursor: 'pointer',
                  borderBottom: r.id === effectiveId ? '2px solid currentColor' : '2px solid transparent',
                  fontWeight: r.id === effectiveId ? 600 : 400, opacity: r.id === effectiveId ? 1 : 0.7, whiteSpace: 'nowrap',
                },
              },
              r.name,
            ),
          ),
        ),
        // Active report description + iframe
        active && R.createElement(
          R.Fragment,
          null,
          active.description && R.createElement('p', { style: { fontSize: 14, opacity: 0.7 } }, active.description),
          // Sandbox the embed so a malicious URL cannot navigate the parent or read its cookies.
          R.createElement('iframe', {
            src: active.embed_url,
            title: active.name,
            allowFullScreen: true,
            sandbox: 'allow-scripts allow-popups allow-popups-to-escape-sandbox allow-forms',
            referrerPolicy: 'no-referrer',
            style: { width: '100%', height: '70vh', border: 0, borderRadius: 8 },
          }),
        ),
      );
    }

    // ── Manage view (was LookerStudio/Manage — CRUD) ─────────────────────────────
    function ManageView({ nav }: { nav: (v: View) => void }) {
      const { reports, error, loading, reload } = useReports();
      const [editing, setEditing] = R.useState<Report | null>(null);
      const [form, setForm] = R.useState({ name: '', embedUrl: '', category: '', description: '', displayOrder: 0 });
      const [busy, setBusy] = R.useState(false);
      const [formError, setFormError] = R.useState<string | null>(null);

      function startEdit(r: Report) {
        setEditing(r);
        setForm({ name: r.name, embedUrl: r.embed_url, category: r.category ?? '', description: r.description ?? '', displayOrder: r.display_order });
        setFormError(null);
      }
      function resetForm() {
        setEditing(null);
        setForm({ name: '', embedUrl: '', category: '', description: '', displayOrder: 0 });
        setFormError(null);
      }
      function set<K extends keyof typeof form>(k: K, v: (typeof form)[K]) {
        setForm((f) => ({ ...f, [k]: v }));
      }

      function submit(e: any) {
        e.preventDefault();
        if (busy) return;
        setBusy(true);
        setFormError(null);
        const payload = {
          name: form.name,
          embedUrl: form.embedUrl,
          description: form.description || null,
          category: form.category || null,
          displayOrder: Number(form.displayOrder) || 0,
        };
        const req = editing ? api.put(`/reports/${editing.id}`, payload) : api.post('/reports', payload);
        req
          .then(() => {
            resetForm();
            reload();
          })
          .catch((err: any) => setFormError(err?.response?.data?.error ?? String(err)))
          .finally(() => setBusy(false));
      }

      function destroy(r: Report) {
        if (!window.confirm(`Remove "${r.name}"?`)) return;
        api.delete(`/reports/${r.id}`).then(() => {
          if (editing?.id === r.id) resetForm();
          reload();
        }).catch((err: any) => setFormError(err?.response?.data?.error ?? String(err)));
      }

      return R.createElement(
        'div',
        { 'data-testid': 'ls-manage', style: { display: 'flex', flexDirection: 'column', gap: 16 } },
        R.createElement(
          'div',
          { style: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap' } },
          R.createElement('div', null,
            R.createElement('h1', { style: { fontSize: 20, fontWeight: 600 } }, 'Manage reports'),
            R.createElement('p', { style: { fontSize: 14, opacity: 0.7, marginTop: 2 } }, 'Add, edit, and remove Looker Studio reports for this rooftop.'),
          ),
          R.createElement(
            Button,
            { variant: 'outline', size: 'sm', onClick: () => nav({ name: 'list' }), style: { display: 'inline-flex', alignItems: 'center', gap: 6 } },
            R.createElement(IconArrowLeft, null), 'Back to reports',
          ),
        ),
        R.createElement(ErrorBanner, { error }),
        R.createElement(
          'div',
          { style: { display: 'grid', gap: 16, gridTemplateColumns: 'repeat(auto-fit,minmax(300px,1fr))' } },
          // Reports list card
          R.createElement(
            Card,
            null,
            R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 15, display: 'inline-flex', alignItems: 'center', gap: 6 } }, R.createElement(IconChartBar, null), `Reports (${reports.length})`)),
            R.createElement(
              CardContent,
              { style: { display: 'flex', flexDirection: 'column', gap: 12 } },
              loading
                ? R.createElement(Loading, null)
                : reports.length === 0
                  ? R.createElement('p', { style: { fontSize: 14, opacity: 0.7 } }, 'No reports yet. Add one with the form.')
                  : reports.map((r) =>
                      R.createElement(
                        'div',
                        { key: r.id, 'data-testid': 'ls-manage-row', style: { display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', gap: 8, border: '1px solid rgba(128,128,128,0.25)', borderRadius: 8, padding: 12 } },
                        R.createElement(
                          'div',
                          { style: { minWidth: 0, flex: 1 } },
                          R.createElement(
                            'div',
                            { style: { display: 'flex', alignItems: 'center', gap: 8 } },
                            R.createElement('span', { style: { fontWeight: 600, fontSize: 14, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' } }, r.name),
                            r.category && R.createElement(Badge, { variant: 'outline' }, r.category),
                          ),
                          r.description && R.createElement('p', { style: { fontSize: 12, opacity: 0.7, marginTop: 4 } }, r.description),
                          R.createElement('p', { style: { fontSize: 12, opacity: 0.6, marginTop: 4, fontFamily: 'monospace', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' } }, r.embed_url),
                        ),
                        R.createElement(
                          'div',
                          { style: { display: 'flex', gap: 4, flexShrink: 0 } },
                          R.createElement(Button, { variant: 'ghost', size: 'sm', onClick: () => startEdit(r) }, R.createElement(IconPencil, null)),
                          R.createElement(Button, { variant: 'ghost', size: 'sm', onClick: () => destroy(r) }, R.createElement(IconTrash, null)),
                        ),
                      ),
                    ),
            ),
          ),
          // Add / edit form card
          R.createElement(
            Card,
            null,
            R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 15, display: 'inline-flex', alignItems: 'center', gap: 6 } }, R.createElement(IconPlus, null), editing ? 'Edit report' : 'Add report')),
            R.createElement(
              CardContent,
              null,
              R.createElement(
                'form',
                { onSubmit: submit, style: { display: 'flex', flexDirection: 'column', gap: 12 } },
                R.createElement('div', null,
                  R.createElement('label', { style: labelStyle() }, 'Report Name *'),
                  R.createElement('input', { value: form.name, onChange: (e: any) => set('name', e.target.value), placeholder: 'e.g. Monthly Sales Summary', required: true, style: inputStyle() }),
                ),
                R.createElement('div', null,
                  R.createElement('label', { style: labelStyle() }, 'Embed URL *'),
                  R.createElement('input', { value: form.embedUrl, onChange: (e: any) => set('embedUrl', e.target.value), placeholder: 'https://lookerstudio.google.com/embed/reporting/…', required: true, style: inputStyle() }),
                  R.createElement('p', { style: { fontSize: 12, opacity: 0.7, marginTop: 4 } }, 'In Looker Studio: Share → Embed report → copy the src URL from the iframe code.'),
                ),
                R.createElement(
                  'div',
                  { style: { display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 12 } },
                  R.createElement('div', null,
                    R.createElement('label', { style: labelStyle() }, 'Category'),
                    R.createElement('input', { value: form.category, onChange: (e: any) => set('category', e.target.value), placeholder: 'e.g. Sales, Fixed Ops', style: inputStyle() }),
                  ),
                  R.createElement('div', null,
                    R.createElement('label', { style: labelStyle() }, 'Display Order'),
                    R.createElement('input', { type: 'number', min: 0, value: form.displayOrder, onChange: (e: any) => set('displayOrder', Number(e.target.value)), style: inputStyle() }),
                  ),
                ),
                R.createElement('div', null,
                  R.createElement('label', { style: labelStyle() }, 'Description'),
                  R.createElement('textarea', { rows: 3, value: form.description, onChange: (e: any) => set('description', e.target.value), style: inputStyle() }),
                ),
                formError && R.createElement('p', { style: { fontSize: 13, color: 'crimson' } }, formError),
                R.createElement(
                  'div',
                  { style: { display: 'flex', gap: 8 } },
                  R.createElement(Button, { type: 'submit', disabled: busy }, busy ? 'Saving…' : editing ? 'Save changes' : 'Add report'),
                  editing && R.createElement(Button, { type: 'button', variant: 'ghost', onClick: resetForm }, 'Cancel'),
                ),
              ),
            ),
          ),
        ),
      );
    }

    function App() {
      const [view, setView] = R.useState<View>({ name: 'list' });
      const nav = (v: View) => setView(v);
      return view.name === 'manage'
        ? R.createElement(ManageView, { nav })
        : R.createElement(ListView, { nav });
    }

    root.render(R.createElement(App));
    return () => root.unmount();
  },
};

export default plugin;
