// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest';
import { regionLabel, syncScrollRegions } from './scrollRegions';

afterEach(() => {
  document.body.innerHTML = '';
});

function page(html: string): HTMLElement {
  document.body.innerHTML = `<main>${html}</main>`;
  return document.querySelector('main') as HTMLElement;
}

/** jsdom has no layout: say how wide the box and its content are. */
function measure(el: HTMLElement, content: number, box: number): void {
  Object.defineProperty(el, 'scrollWidth', { configurable: true, value: content });
  Object.defineProperty(el, 'clientWidth', { configurable: true, value: box });
}

describe('scrolling tables', () => {
  it('names a table by the heading its section points to', () => {
    const main = page('<section aria-labelledby="h"><h2 id="h">By faculty</h2><div class="table-wrap"></div></section>');
    expect(regionLabel(main.querySelector('.table-wrap') as Element)).toBe('By faculty, table');
  });

  it('falls back to the nearest heading above, then to a plain name', () => {
    const above = page('<h2>Recent matches</h2><div><div class="table-wrap"></div></div>');
    expect(regionLabel(above.querySelector('.table-wrap') as Element)).toBe('Recent matches, table');
    const none = page('<div class="table-wrap"></div>');
    expect(regionLabel(none.querySelector('.table-wrap') as Element)).toBe('Table');
  });

  it('adds a focus stop and a name only while the table overflows', () => {
    const main = page('<h2>Audit log</h2><div class="table-wrap"></div>');
    const wrap = main.querySelector('.table-wrap') as HTMLElement;
    measure(wrap, 900, 400);
    syncScrollRegions(main);
    expect([wrap.tabIndex, wrap.getAttribute('role'), wrap.getAttribute('aria-label')]).toEqual([0, 'region', 'Audit log, table']);

    measure(wrap, 400, 400);
    syncScrollRegions(main);
    expect(wrap.hasAttribute('tabindex')).toBe(false);
    expect(wrap.hasAttribute('role')).toBe(false);
    expect(wrap.hasAttribute('aria-label')).toBe(false);
  });

  it('keeps a label a developer wrote', () => {
    const main = page('<h2>Audit log</h2><div class="table-wrap" aria-label="Every change"></div>');
    const wrap = main.querySelector('.table-wrap') as HTMLElement;
    measure(wrap, 900, 400);
    syncScrollRegions(main);
    expect(wrap.getAttribute('aria-label')).toBe('Every change');
  });

  it('keeps a label a developer wrote after the table is resized to fit', () => {
    const main = page('<h2>Audit log</h2><div class="table-wrap" aria-label="Every change"></div>');
    const wrap = main.querySelector('.table-wrap') as HTMLElement;
    measure(wrap, 900, 400);
    syncScrollRegions(main);
    measure(wrap, 400, 400);
    syncScrollRegions(main);
    expect(wrap.getAttribute('aria-label')).toBe('Every change');
    expect(wrap.hasAttribute('tabindex')).toBe(false);
    expect(wrap.hasAttribute('role')).toBe(false);
    expect(wrap.hasAttribute('data-scroll-label')).toBe(false);
  });
});
