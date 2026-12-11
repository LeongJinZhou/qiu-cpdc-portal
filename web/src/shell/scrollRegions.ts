// A table that scrolls sideways must be reachable and named for keyboard and screen-reader users: it gets tabindex 0,
// role "region" and an aria-label while (and only while) it really overflows. Tables are marked `.table-wrap`; the
// label is the table's own aria-label, else the heading of its section, else the nearest heading above it.
// Marks an aria-label this file wrote, so only that label is taken off again; a label a developer wrote stays.
const LABEL_MARK = 'data-scroll-label';

/** The name for a scrolling table wrapper. */
export function regionLabel(el: Element): string {
  const heading = headingOf(el);
  return heading ? `${heading}, table` : 'Table';
}

function headingOf(el: Element): string {
  const labelled = el.closest('[aria-labelledby]')?.getAttribute('aria-labelledby');
  const named = labelled ? el.ownerDocument.getElementById(labelled)?.textContent?.trim() : '';
  if (named) return named;
  for (let node: Element | null = el; node && node.tagName !== 'MAIN'; node = node.parentElement) {
    for (let prev = node.previousElementSibling; prev; prev = prev.previousElementSibling) {
      const found = /^H[1-3]$/.test(prev.tagName) ? prev : prev.querySelector('h1, h2, h3');
      const text = found?.textContent?.trim();
      if (text) return text;
    }
  }
  return '';
}

/** Gives every overflowing `.table-wrap` under $root its focus stop and name; takes them off the ones that fit. */
export function syncScrollRegions(root: ParentNode): void {
  root.querySelectorAll<HTMLElement>('.table-wrap').forEach((el) => {
    const scrolls = el.scrollWidth > el.clientWidth + 1;
    if (scrolls) {
      el.tabIndex = 0;
      el.setAttribute('role', 'region');
      if (!el.hasAttribute('aria-label') || el.hasAttribute(LABEL_MARK)) {
        el.setAttribute('aria-label', regionLabel(el));
        el.setAttribute(LABEL_MARK, '');
      }
    } else {
      if (el.hasAttribute(LABEL_MARK)) {
        el.removeAttribute('aria-label');
        el.removeAttribute(LABEL_MARK);
      }
      if (el.getAttribute('tabindex') === '0') {
        el.removeAttribute('tabindex');
        el.removeAttribute('role');
      }
    }
  });
}

/** Keeps the regions in step with the page: after content changes and when the window is resized. */
export function watchScrollRegions(root: HTMLElement): () => void {
  let frame = 0;
  const schedule = () => {
    cancelAnimationFrame(frame);
    frame = requestAnimationFrame(() => syncScrollRegions(root));
  };
  schedule();
  const observer = new MutationObserver(schedule);
  observer.observe(root, { childList: true, subtree: true });
  window.addEventListener('resize', schedule);
  return () => {
    cancelAnimationFrame(frame);
    observer.disconnect();
    window.removeEventListener('resize', schedule);
  };
}
