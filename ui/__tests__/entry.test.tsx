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
};

const get = vi.fn(async (path: string) => {
  if (path === '/reports') return envelope({ reports: [REPORT] });
  return envelope({});
});

vi.mock('axios', () => {
  const client = { get, post: vi.fn(), put: vi.fn(), delete: vi.fn() };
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
    Button: ({ children, onClick, disabled, type }: any) =>
      React.createElement('button', { onClick, disabled, type }, children),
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

beforeEach(() => {
  get.mockClear();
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
});
