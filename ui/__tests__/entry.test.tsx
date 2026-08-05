// @vitest-environment jsdom
import { describe, it, expect, vi, beforeEach } from 'vitest';
import * as React from 'react';
import * as ReactDOMClient from 'react-dom/client';

// The vendored kit builds its client with axios.create() and reads the {traceId,data,status}
// envelope off response.data. Mock axios so createApiClient('/api/v1/looker-studio') returns a
// stub whose .get resolves enveloped payloads — no real network, session-authed shape preserved.
const envelope = (data: unknown) => ({ data: { traceId: 't-1', status: 'success', data } });

const REPORT = {
  id: '11111111-1111-1111-1111-111111111111',
  name: 'Monthly Sales Summary',
  description: 'Rooftop sales dashboard',
  category: 'Sales',
  embed_url: 'https://lookerstudio.google.com/embed/reporting/abcdefabcdefabcdefab/page/p1',
  display_order: 0,
  filter_param: null as string | null,
  links: [] as Array<Record<string, unknown>>,
};

const DEEP_LINK =
  'https://lookerstudio.google.com/embed/reporting/xyz/page/p1?params=%7B%22vin%22%3A%221HGCM82633A004352%22%7D';

const REPORT_LINKED = {
  id: '22222222-2222-2222-2222-222222222222',
  name: 'Inventory Health',
  description: null,
  category: null,
  embed_url: 'https://lookerstudio.google.com/embed/reporting/xyz/page/p1',
  display_order: 1,
  filter_param: 'vin',
  links: [
    {
      targetType: 'inventory.vehicle',
      targetId: '1HGCM82633A004352',
      relation: 'about',
      label: '2021 Honda Accord EX',
      deepLinkUrl: DEEP_LINK,
    },
    {
      targetType: 'staff.employee',
      targetId: 'emp-1',
      relation: 'stewarded_by',
      label: 'Sam Steward',
      deepLinkUrl: null,
    },
  ],
};

const defaultGet = async (path: string) => {
  if (path === '/reports') return envelope({ reports: [REPORT, REPORT_LINKED] });
  if (path === '/link-targets/inventory')
    return envelope({ vehicles: [{ vin: '1HGCM82633A004352', label: '2021 Honda Accord EX' }] });
  if (path === '/link-targets/staff')
    return envelope({ employees: [{ id: 'emp-1', display_name: 'Sam Steward' }] });
  return envelope({});
};

const get = vi.fn(defaultGet);
const post = vi.fn(async () => envelope({}));
const del = vi.fn(async () => envelope({}));

vi.mock('axios', () => {
  const client = { get, post, put: vi.fn(async () => envelope({})), delete: del };
  return { default: { create: () => client } };
});

// Import AFTER the mock is registered so the vendored kit picks up the stub.
const plugin = (await import('../entry')).default;

const host = {
  React,
  ReactDOM: ReactDOMClient,
  ui: {
    Card: ({ children }: any) => React.createElement('div', null, children),
    CardHeader: ({ children }: any) => React.createElement('div', null, children),
    CardContent: ({ children }: any) => React.createElement('div', null, children),
    CardTitle: ({ children }: any) => React.createElement('div', null, children),
    Badge: ({ children }: any) => React.createElement('span', null, children),
    // Passthrough props (title/aria-label/data-testid) are forwarded so tests can find
    // specific controls. This widening is confined to the test mock; production stays lean.
    Button: ({ children, onClick, disabled, type, title, 'aria-label': ariaLabel, 'data-testid': testid }: any) =>
      React.createElement('button', { onClick, disabled, type, title, 'aria-label': ariaLabel, 'data-testid': testid }, children),
  },
};

const flush = () => new Promise((r) => setTimeout(r, 0));

async function waitFor<T>(check: () => T | null | undefined, tries = 50): Promise<T> {
  for (let i = 0; i < tries; i++) {
    const v = check();
    if (v) return v;
    await flush();
  }
  throw new Error('waitFor: condition never met');
}

const clickEvt = () => new window.MouseEvent('click', { bubbles: true });

async function gotoManage(el: HTMLElement) {
  const manageBtn = await waitFor(() =>
    Array.from(el.querySelectorAll('button')).find((b) => b.textContent === 'Manage'),
  );
  (manageBtn as HTMLButtonElement).dispatchEvent(clickEvt());
  return waitFor(() => el.querySelector('[data-testid="ls-manage-row"]'));
}

async function editFirstRow(el: HTMLElement) {
  const row = await gotoManage(el);
  // First ghost button in a manage row is the pencil (edit) control.
  const pencil = (row as HTMLElement).querySelectorAll('button')[0];
  pencil.dispatchEvent(clickEvt());
  await waitFor(() => Array.from(el.querySelectorAll('button')).find((b) => b.textContent === 'Cancel'));
}

async function activateLinkedTab(el: HTMLElement) {
  const tab = await waitFor(() =>
    Array.from(el.querySelectorAll('[data-testid="ls-report-tab"]')).find(
      (t) => t.textContent === 'Inventory Health',
    ),
  );
  (tab as HTMLElement).dispatchEvent(clickEvt());
}

beforeEach(() => {
  get.mockReset();
  get.mockImplementation(defaultGet);
  post.mockClear();
  del.mockClear();
});

describe('looker-studio esm entry', () => {
  it('exports a mount function that renders and returns cleanup', async () => {
    const el = document.createElement('div');
    expect(typeof plugin.mount).toBe('function');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-looker-studio', route: '' });
    await flush();
    expect(typeof cleanup).toBe('function');
    cleanup?.();
  });

  it('renders the list with a report tab from the mocked /reports envelope', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-looker-studio', route: '' });

    await waitFor(() => (el.querySelector('[data-testid="ls-list"]') && el.textContent?.includes('Monthly Sales Summary') ? true : null));
    expect(el.querySelector('[data-testid="ls-report-tab"]')).not.toBeNull();
    expect(el.textContent).toContain('Looker Studio');
    cleanup?.();
  });

  it('navigates to Manage and renders a manage row', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-looker-studio', route: '' });

    const btn = await waitFor(() =>
      Array.from(el.querySelectorAll('button')).find((b) => b.textContent === 'Manage'),
    );
    (btn as HTMLButtonElement).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

    await waitFor(() => el.querySelector('[data-testid="ls-manage-row"]'));
    expect(el.querySelector('[data-testid="ls-manage"]')).not.toBeNull();
    expect(el.textContent).toContain('Manage reports');
    cleanup?.();
  });

  it('cleanup unmounts the tree', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-looker-studio', route: '' });
    await waitFor(() => (el.textContent?.includes('Looker Studio') ? true : null));
    cleanup?.();
    await flush();
    expect(el.textContent).toBe('');
  });

  it('(a) renders link labels as badges in the active panel', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-looker-studio', route: '' });

    await activateLinkedTab(el);
    await waitFor(() => (el.textContent?.includes('2021 Honda Accord EX') ? true : null));
    expect(el.textContent).toContain('2021 Honda Accord EX');
    expect(el.textContent).toContain('Sam Steward');
    cleanup?.();
  });

  it('(b) choosing an inventory vehicle POSTs an inventory.vehicle link', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-looker-studio', route: '' });

    await editFirstRow(el);
    const select = (await waitFor(() =>
      el.querySelector('[data-testid="link-select-inventory"]'),
    )) as HTMLSelectElement;
    select.value = '1HGCM82633A004352';
    select.dispatchEvent(new window.Event('change', { bubbles: true }));
    await flush();

    expect(post).toHaveBeenCalledWith(
      `/reports/${REPORT.id}/links`,
      { targetType: 'inventory.vehicle', targetId: '1HGCM82633A004352' },
    );
    cleanup?.();
  });

  it('(c) choosing a staff steward POSTs a staff.employee link', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-looker-studio', route: '' });

    await editFirstRow(el);
    const select = (await waitFor(() =>
      el.querySelector('[data-testid="link-select-staff"]'),
    )) as HTMLSelectElement;
    select.value = 'emp-1';
    select.dispatchEvent(new window.Event('change', { bubbles: true }));
    await flush();

    expect(post).toHaveBeenCalledWith(
      `/reports/${REPORT.id}/links`,
      { targetType: 'staff.employee', targetId: 'emp-1' },
    );
    cleanup?.();
  });

  it('(d) hides a tag section when its picker endpoint returns an empty list', async () => {
    get.mockImplementation(async (path: string) => {
      if (path === '/reports') return envelope({ reports: [REPORT] });
      if (path === '/link-targets/inventory') return envelope({ vehicles: [] });
      if (path === '/link-targets/staff') return envelope({ employees: [] });
      return envelope({});
    });

    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-looker-studio', route: '' });

    await editFirstRow(el);
    // Give the section fetches a couple of ticks to resolve to empty.
    await flush();
    await flush();
    expect(el.querySelector('[data-testid="link-select-inventory"]')).toBeNull();
    expect(el.querySelector('[data-testid="link-select-staff"]')).toBeNull();
    cleanup?.();
  });

  it('(e) the View-for control sets the iframe src to the deep-link URL', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-looker-studio', route: '' });

    await activateLinkedTab(el);
    const viewBtn = await waitFor(() =>
      Array.from(el.querySelectorAll('button')).find((b) =>
        b.textContent?.includes('View for 2021 Honda Accord EX'),
      ),
    );
    const iframe = await waitFor(() => el.querySelector('iframe'));
    expect((iframe as HTMLIFrameElement).getAttribute('src')).toBe(REPORT_LINKED.embed_url);

    (viewBtn as HTMLButtonElement).dispatchEvent(clickEvt());
    await waitFor(() =>
      el.querySelector('iframe')?.getAttribute('src') === DEEP_LINK ? true : null,
    );
    expect(el.querySelector('iframe')?.getAttribute('src')).toBe(DEEP_LINK);
    cleanup?.();
  });
});
