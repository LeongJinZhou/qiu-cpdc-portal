// @vitest-environment jsdom
import { cleanup, render, screen } from '@testing-library/react';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { PersonDetail } from '../admin/PersonDetail';
import type { Me } from '../auth';
import { PageHead } from '../shell/Shell';

const { apiGet } = vi.hoisted(() => ({ apiGet: vi.fn() }));
vi.mock('../api', async () => ({ ...(await vi.importActual<object>('../api')), apiGet }));

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

describe('print rules', () => {
  it('scope every print rule to the print-report page root', () => {
    const css = readFileSync(join(import.meta.dirname, 'print.css'), 'utf8');
    const code = css.replace(/\/\*[\s\S]*?\*\//g, '');
    const print = code.slice(code.indexOf('@media print'));
    const selectors = [...print.matchAll(/([^{}]+)\{/g)].map((m) => m[1].trim()).filter((s) => !s.startsWith('@'));
    expect(selectors.length).toBeGreaterThan(5);
    for (const group of selectors) {
      for (const selector of group.split(',').map((s) => s.trim())) {
        expect(selector, selector).toMatch(/^(\.print-report\b|body:has\(\.print-report\))/);
      }
    }
  });
});

describe('the page rules of print.css', () => {
  const code = readFileSync(join(import.meta.dirname, 'print.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');

  it('has no global @page, which would resize every page that prints', () => {
    expect(code).not.toMatch(/@page\s*\{/);
    expect(code).not.toMatch(/@page\s*:/);
  });

  it('sets its sheet on a named page that only the print-report pages use', () => {
    expect(code).toMatch(/@page\s+report\s*\{[^}]*size:\s*A4/);
    expect(code).toMatch(/\.print-report\s*\{[^}]*page:\s*report/);
  });
});

describe('the printed heading', () => {
  it('can leave the page head off paper so a printout has one h1', () => {
    const { container } = render(<PageHead title="Analytics" noPrint />);
    expect(container.querySelector('.page-head')?.classList.contains('no-print')).toBe(true);
    cleanup();
    const plain = render(<PageHead title="Analytics" />);
    expect(plain.container.querySelector('.page-head')?.classList.contains('no-print')).toBe(false);
  });

  it('keeps the normal name heading and adds no print header when there is no 360 view (staff)', async () => {
    apiGet.mockResolvedValue({ id: 6, display_name: 'Fake Staff', role: 'staff', picture_url: null, experience: [], education: [], skills: [] });
    const me = { user: { id: 1, role: 'admin' }, permissions: ['analytics.view', 'people.view'], csrf_token: 't' } as unknown as Me;
    const { container } = render(<PersonDetail me={me} id={6} go={() => undefined} />);
    const name = await screen.findByRole('heading', { level: 1, name: 'Fake Staff' });
    expect(name.classList.contains('no-print')).toBe(false);
    expect(container.querySelector('.print-only')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Print' })).toBeNull();
  });

  it('opens a person page with the print header carrying the name, inside the print-report root', async () => {
    const profile = { id: 5, display_name: 'Fake Student', role: 'student', picture_url: null, experience: [], education: [], skills: [] };
    // The 360 numbers are not under test here: let that request fail, the page still shows its print header.
    apiGet.mockImplementation((path: string) => (path.endsWith('/analytics') ? Promise.reject(new Error('no 360')) : Promise.resolve(profile)));
    const me = { user: { id: 1, role: 'admin' }, permissions: ['analytics.view', 'people.view'], csrf_token: 't' } as unknown as Me;
    const { container } = render(<PersonDetail me={me} id={5} go={() => undefined} />);
    const header = await screen.findByText(/360 view: Fake Student/);
    const root = container.querySelector('.print-report');
    expect(root).not.toBeNull();
    expect(root?.firstElementChild?.classList.contains('print-only')).toBe(true);
    expect(header.closest('.print-only')).not.toBeNull();
    // On paper only the print header is an h1: the name on screen is marked no-print.
    const printed = [...container.querySelectorAll('h1')].filter((h) => !h.classList.contains('no-print'));
    expect(printed).toHaveLength(1);
  });
});
