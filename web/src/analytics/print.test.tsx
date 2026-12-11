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

describe('the printed heading', () => {
  it('can leave the page head off paper so a printout has one h1', () => {
    const { container } = render(<PageHead title="Analytics" noPrint />);
    expect(container.querySelector('.page-head')?.classList.contains('no-print')).toBe(true);
    cleanup();
    const plain = render(<PageHead title="Analytics" />);
    expect(plain.container.querySelector('.page-head')?.classList.contains('no-print')).toBe(false);
  });

  it('opens a person page with the print header carrying the name, inside the print-report root', async () => {
    apiGet.mockResolvedValue({ id: 5, display_name: 'Fake Student', role: 'staff', picture_url: null, experience: [], education: [], skills: [] });
    const me = { user: { id: 1, role: 'admin' }, permissions: [], csrf_token: 't' } as unknown as Me;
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
