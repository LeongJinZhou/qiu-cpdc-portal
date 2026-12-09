// Layout check: finds the layout defects a person sees at once and a model overlooks.
// It measures the rendered page, so it needs no opinion: a part that sticks out, a covered
// button, cut-off text, a too-small tap target, edges that miss each other by a few pixels.
//
// Copy this file into the project (e2e/support/layout-check.mjs). Three ways to use it:
//   in a Playwright test:  const { layoutProblems } = await import('./support/layout-check.mjs');
//                          expect(await layoutProblems(page)).toEqual([]);
//   from the shell:        node e2e/support/layout-check.mjs <url> [<url> ...] [--out dir] [--storage state.json]
//   new spacing values:    node e2e/support/layout-check.mjs --tokens [base]     (default base: HEAD)
// The shell form opens each address at phone and laptop width, saves a picture of each with the
// defects outlined, and exits 1 when it found a defect. A clean result does not prove the screen
// looks good: it only proves these mechanical faults are absent. Look at the pictures too.
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, realpathSync } from 'node:fs';
import { createRequire } from 'node:module';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

// The narrowest phone the layout rules name, a common phone, and a laptop.
export const WIDTHS = [320, 390, 1280];
const NEAR = 4; // edges up to this many px apart are a near miss; more is taken as meant
const EPS = 0.75; // below this the difference is sub-pixel rounding

// Runs inside the page. Returns plain numbers and words only, so the rules below can be tested without a browser.
export function collect() {
  const SKIP = new Set(['SCRIPT', 'STYLE', 'HEAD', 'META', 'LINK', 'TITLE', 'BR', 'WBR', 'OPTION', 'OPTGROUP', 'NOSCRIPT', 'TEMPLATE', 'SOURCE', 'TRACK']);
  const CONTROL = 'button, a[href], input:not([type=hidden]), select, textarea, summary, [role=button], [role=link], [role=tab], [role=checkbox], [role=switch]';
  const FIELD = new Set(['INPUT', 'TEXTAREA', 'SELECT']);
  const label = (el) => {
    // A part is named by what the page says about it, never by what was typed into it: what a
    // person typed can be a password or their own data, and these names end up in test reports.
    // textContent, not innerText: innerText lays the page out again for every part, which is slow on a big page.
    const said = FIELD.has(el.tagName)
      ? el.getAttribute('aria-label') || el.labels?.[0]?.textContent || el.getAttribute('placeholder') || el.getAttribute('name') || el.getAttribute('type')
      : el.getAttribute('aria-label') || el.textContent || el.getAttribute('alt');
    const text = String(said || '').trim().replace(/\s+/g, ' ').slice(0, 32);
    const id = el.id ? `#${el.id}` : '';
    const cls = !id && typeof el.className === 'string' && el.className.trim() ? `.${el.className.trim().split(/\s+/).slice(0, 2).join('.')}` : '';
    return `${el.tagName.toLowerCase()}${id}${cls}${text ? ` "${text}"` : ''}`;
  };
  const all = [];
  const index = new Map();
  // `clip` is the part of the page that the containers around `el` let through: a container that
  // hides or scrolls its overflow cuts its content at its own edges, so what lies beyond is not seen.
  // `frame` is the same for containers that hide their overflow for good (no scrolling): text that
  // crosses its edge is cut off and cannot be reached.
  const walk = (el, parent, scrollsX, floating, inSvg, clip, frame) => {
    if (SKIP.has(el.tagName) || inSvg || all.length >= 5000) return;
    const cs = getComputedStyle(el);
    if (cs.display === 'none') return;
    const rect = el.getBoundingClientRect();
    const floats = floating || cs.position === 'fixed' || cs.position === 'sticky';
    let me = parent;
    const visible = rect.width >= 4 && rect.height >= 4 && (!el.checkVisibility || el.checkVisibility({ checkOpacity: true, checkVisibilityCSS: true }));
    if (visible && cs.display !== 'contents') {
      const hasText = [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim());
      const clipsX = ['hidden', 'clip'].includes(cs.overflowX) && el.scrollWidth > el.clientWidth + 1;
      const clipsY = ['hidden', 'clip'].includes(cs.overflowY) && el.scrollHeight > el.clientHeight + 2;
      const shortened = cs.textOverflow === 'ellipsis' || (cs.webkitLineClamp && cs.webkitLineClamp !== 'none');
      // Partly inside a frame and partly beyond it: cut. Fully outside is hidden on purpose (a closed panel, the next slide).
      const inFrame = rect.right > frame.left && rect.left < frame.right && rect.bottom > frame.top && rect.top < frame.bottom;
      const cutByFrame = hasText && inFrame && (rect.right > frame.right + 2 || rect.bottom > frame.bottom + 2 || rect.left < frame.left - 2 || rect.top < frame.top - 2);
      const border = ['Top', 'Right', 'Bottom', 'Left'].some((side) => parseFloat(cs[`border${side}Width`]) > 0 && cs[`border${side}Style`] !== 'none');
      const background = cs.backgroundColor !== 'rgba(0, 0, 0, 0)' && cs.backgroundColor !== 'transparent';
      me = all.length;
      index.set(el, me);
      all.push({
        i: me, parent, name: label(el), sig: el.tagName,
        x: rect.left + scrollX, y: rect.top + scrollY, w: rect.width, h: rect.height,
        seenLeft: Math.max(rect.left, clip.left) + scrollX, seenRight: Math.min(rect.right, clip.right) + scrollX,
        flow: cs.position === 'static' || cs.position === 'relative', floats, scrollsX,
        hidesX: cs.overflowX !== 'visible', hidesY: cs.overflowY !== 'visible',
        control: el.matches(CONTROL), inline: cs.display === 'inline', text: hasText,
        painted: border || background, clipped: cutByFrame ? 'cut' : hasText && (clipsX || clipsY) ? (shortened ? 'shortened' : 'cut') : '', coveredBy: '',
      });
    }
    const scroller = scrollsX || ['auto', 'scroll'].includes(cs.overflowX);
    // The page itself does not count: `overflow-x: hidden` on the body hides a real overflow, it does not fix it.
    const here = el !== document.body;
    const inner = here && cs.overflowX !== 'visible' ? { left: Math.max(clip.left, rect.left), right: Math.min(clip.right, rect.right) } : clip;
    const hidesX = here && ['hidden', 'clip'].includes(cs.overflowX); const hidesY = here && ['hidden', 'clip'].includes(cs.overflowY);
    const within = hidesX || hidesY ? {
      left: hidesX ? Math.max(frame.left, rect.left) : frame.left, right: hidesX ? Math.min(frame.right, rect.right) : frame.right,
      top: hidesY ? Math.max(frame.top, rect.top) : frame.top, bottom: hidesY ? Math.min(frame.bottom, rect.bottom) : frame.bottom,
    } : frame;
    for (const child of el.children) walk(child, me, scroller, floats, el.tagName === 'svg', inner, within);
  };
  walk(document.body, -1, false, false, false, { left: -Infinity, right: Infinity }, { left: -Infinity, right: Infinity, top: -Infinity, bottom: Infinity });
  // Is something lying on top of a control or a piece of text? Ask the browser what is at its centre.
  const floatsOver = (el) => { for (let e = el; e && e !== document.body; e = e.parentElement) { const p = getComputedStyle(e).position; if (p === 'fixed' || p === 'sticky') return true; } return false; };
  const hides = (el) => {
    const cs = getComputedStyle(el);
    // "rgb(r, g, b)" has no alpha and is solid; "rgba(r, g, b, a)" and "... / a)" carry one.
    const bg = cs.backgroundColor;
    const part = bg.match(/^rgba\((?:[^,]+,){3}\s*([\d.]+)()\s*\)$/) || bg.match(/\/\s*([\d.]+)(%?)\s*\)$/);
    const alpha = part ? Number(part[1]) / (part[2] ? 100 : 1) : bg === 'transparent' ? 0 : 1;
    return alpha > 0.5 || cs.backgroundImage !== 'none' || ['IMG', 'VIDEO', 'CANVAS', 'IFRAME', 'PICTURE'].includes(el.tagName) || el.tagName.toLowerCase() === 'svg';
  };
  // Asking moves the page and every scrolling panel around a part. Remember where each was and put
  // it back, so a picture taken afterwards shows what was measured.
  const start = [scrollX, scrollY];
  const moved = new Map();
  const remember = (el) => { for (let e = el.parentElement; e; e = e.parentElement) if (!moved.has(e)) moved.set(e, [e.scrollLeft, e.scrollTop]); };
  let asked = 0;
  for (const [el, i] of index) {
    const box = all[i];
    if (!(box.control || box.text) || box.floats || asked >= 800) continue;
    asked++;
    remember(el);
    el.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' });
    const r = el.getBoundingClientRect();
    const top = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
    if (!top || top === el || el.contains(top) || top.contains(el) || floatsOver(top)) continue;
    if (el.closest('label') && el.closest('label') === top.closest('label')) continue;
    // A control is covered when anything takes its click. Text is covered only when the thing on
    // top hides it: a whole card that is one see-through link lies over its own text on purpose.
    if (box.control || hides(top)) box.coveredBy = label(top);
  }
  for (const [el, [left, top]] of moved) { el.scrollLeft = left; el.scrollTop = top; }
  scrollTo(start[0], start[1]);
  return { width: document.documentElement.clientWidth, scrollWidth: document.documentElement.scrollWidth, boxes: all };
}

const px = (n) => `${Math.round(n * 10) / 10} px`;
const miss = (d) => Math.abs(d) > EPS && Math.abs(d) <= NEAR;

// The rules. `snapshot` is what collect() returned. Returns [{ rule, level, i, text }]; level is "defect" or "note".
export function analyse(snapshot) {
  const { width, scrollWidth, boxes } = snapshot;
  const out = [];
  const add = (rule, level, box, text) => out.push({ rule, level, i: box ? box.i : -1, text: box ? `${box.name}: ${text}` : text });
  const byParent = new Map();
  for (const box of boxes) { if (!byParent.has(box.parent)) byParent.set(box.parent, []); byParent.get(box.parent).push(box); }

  if (scrollWidth > width + 1) add('sideways-scroll', 'defect', null, `the page scrolls sideways by ${px(scrollWidth - width)} at ${width} px wide`);

  const sticksOut = new Set();
  for (const box of boxes) {
    if (box.scrollsX || box.floats) continue;
    // Only the part that is seen counts: what a container cuts off does not stick out, and a part
    // parked fully off the screen (a closed side menu) is hidden on purpose.
    const seenLeft = box.seenLeft ?? box.x; const seenRight = box.seenRight ?? box.x + box.w;
    if (seenRight <= 0 || seenLeft >= width || seenRight <= seenLeft) continue;
    const right = seenRight - width; const left = -seenLeft;
    if (right > 1 || left > 1) {
      sticksOut.add(box.i);
      if (!sticksOut.has(box.parent)) add('sticks-out', 'defect', box, `sticks out ${px(Math.max(right, left))} past the ${right > left ? 'right' : 'left'} edge of the screen`);
    }
  }
  const outOfBox = new Set();
  for (const box of boxes) {
    const parent = boxes[box.parent];
    if (!parent || !parent.painted || !box.flow || box.scrollsX || sticksOut.has(box.i)) continue;
    // A box that hides or scrolls its overflow crops what is inside on purpose (a wide picture in
    // a frame): nothing escapes it, so nothing sticks out in that direction.
    const sideways = parent.hidesX ? 0 : Math.max(box.x + box.w - (parent.x + parent.w), parent.x - box.x);
    const down = parent.hidesY ? 0 : box.y + box.h - (parent.y + parent.h);
    const over = Math.max(sideways, down);
    if (over > 2) { outOfBox.add(box.i); if (!outOfBox.has(box.parent)) add('out-of-box', 'defect', box, `sticks out ${px(over)} beyond its box (${parent.name})`); }
  }
  for (const box of boxes) {
    if (box.coveredBy) add('covered', 'defect', box, `is covered by ${box.coveredBy}`);
    if (box.clipped === 'cut') add('cut-text', 'defect', box, 'its text is cut off');
    if (box.clipped === 'shortened') add('cut-text', 'note', box, 'its text is shortened with "..."');
    if (width <= 480 && box.control && !box.inline) {
      const side = Math.min(box.w, box.h);
      if (side < 24) add('small-target', 'defect', box, `tap target is ${px(box.w)} by ${px(box.h)}; 24 px is the minimum (WCAG 2.2 AA)`);
      else if (side < 44) add('small-target', 'note', box, `tap target is ${px(box.w)} by ${px(box.h)}; 44 px is comfortable on a phone`);
    }
  }
  // Neighbours in one container: edges that are almost, but not quite, in line. Each part is
  // compared with the line most of its neighbours share, so one part that is off is reported once.
  for (const siblings of byParent.values()) {
    for (const { column, run } of runs(siblings.filter((box) => box.flow && !box.inline))) {
      if (column) {
        const left = rail(run.map((box) => box.x));
        const onLeft = run.filter((box) => Math.abs(box.x - left) <= EPS);
        for (const box of run) if (miss(box.x - left)) add('near-miss-edge', 'defect', box, `left edge is ${px(Math.abs(box.x - left))} off from ${onLeft[0].name} in the same column`);
        const boxes = onLeft.filter((box) => box.painted);
        const right = rail(boxes.map((box) => box.x + box.w));
        for (const box of boxes) if (miss(box.x + box.w - right)) add('near-miss-edge', 'defect', box, `right edge is ${px(Math.abs(box.x + box.w - right))} off from the other boxes in the same column`);
      } else {
        const boxes = run.filter((box) => box.painted);
        const height = rail(boxes.map((box) => box.h));
        const sameHeight = boxes.filter((box) => Math.abs(box.h - height) <= EPS);
        for (const box of boxes) if (miss(box.h - height)) add('near-miss-edge', 'defect', box, `is ${px(Math.abs(box.h - height))} ${box.h > height ? 'taller' : 'shorter'} than ${sameHeight[0].name} beside it`);
        const top = rail(sameHeight.map((box) => box.y));
        for (const box of sameHeight) if (miss(box.y - top)) add('near-miss-edge', 'defect', box, `top is ${px(Math.abs(box.y - top))} off from the others in the same row`);
      }
      // Three or more of the same kind: the gaps between them should be equal.
      if (run.length >= 3 && run.every((box) => box.sig === run[0].sig)) {
        const gaps = run.slice(1).map((box, n) => (column ? box.y - run[n].y - run[n].h : box.x - run[n].x - run[n].w));
        const usual = rail(gaps);
        const odd = gaps.findIndex((gap) => miss(gap - usual));
        if (odd >= 0) add('uneven-gap', 'defect', run[odd + 1], `the gap before it is ${px(gaps[odd])}; the others in this ${column ? 'column' : 'row'} are ${px(usual)}`);
      }
    }
  }
  return out;
}

// The value most of the numbers share (to half a pixel); the first one when there is no majority.
function rail(values) {
  const count = new Map();
  for (const value of values) { const key = Math.round(value * 2) / 2; count.set(key, (count.get(key) || 0) + 1); }
  let best; let most = 0;
  for (const [key, n] of count) if (n > most) { best = key; most = n; }
  return best;
}

// Splits neighbours into columns (each part below the one before) and rows (each part beside the
// one before). A wrap or a change of direction starts a new run, so parts are only compared with
// neighbours that are laid out the same way.
function runs(parts) {
  const out = [];
  let run = []; let column = null;
  const close = () => { if (run.length >= 2) out.push({ column, run }); };
  for (const part of parts) {
    const before = run.at(-1);
    const below = before && part.y >= before.y + before.h - 1;
    const beside = before && !below && part.x >= before.x + before.w - 1 && part.y < before.y + before.h && before.y < part.y + part.h;
    const fits = before && (below || beside) && (column === null || column === below);
    if (fits) { column = below; run.push(part); } else { close(); run = [part]; column = null; }
  }
  close();
  return out;
}

// For a Playwright test. Returns one line per defect; an empty list means none of these faults.
export async function layoutProblems(page, { notes = false } = {}) {
  const found = analyse(await page.evaluate(collect));
  return found.filter((f) => notes || f.level === 'defect').map((f) => `${f.level}: ${f.text}`);
}

// Draws a frame around each finding (red: defect, dashed amber: note), so a picture taken next
// shows where to look. The frames lie on top of the page and move nothing.
export async function outline(page, snapshot, found) {
  const frames = found.filter((f) => f.i >= 0).map((f) => { const { x, y, w, h } = snapshot.boxes[f.i]; return { x, y, w, h, defect: f.level === 'defect' }; });
  await page.evaluate((list) => {
    for (const { x, y, w, h, defect } of list) {
      const frame = document.createElement('div');
      frame.style.cssText = `position:absolute;left:${x}px;top:${y}px;width:${w}px;height:${h}px;outline:2px ${defect ? 'solid #e11d48' : 'dashed #d97706'};outline-offset:1px;pointer-events:none;z-index:2147483647`;
      document.body.append(frame);
    }
  }, frames);
}

// Spacing written as a raw number in a line of the diff, in a project that has spacing tokens.
// `diff` is the output of `git diff -U0`. Returns [{ file, line, text }].
const SCREEN_TYPES = ['css', 'scss', 'sass', 'less', 'vue', 'svelte'];
const SCREEN_FILE = new RegExp(`\\.(${SCREEN_TYPES.join('|')})$`, 'i');
const SPACING = /(?:^|[;{\s])((?:margin|padding|gap|row-gap|column-gap|inset|top|right|bottom|left)(?:-[a-z]+)*)\s*:\s*([^;{}]+)/gi;
export function rawSpacing(diff) {
  const out = [];
  let file = ''; let line = 0;
  for (const row of diff.split(/\r?\n/)) {
    if (row.startsWith('+++ ')) { file = row.slice(4).replace(/^b\//, '').trim(); continue; }
    const hunk = row.match(/^@@ -\d+(?:,\d+)? \+(\d+)/);
    if (hunk) { line = Number(hunk[1]); continue; }
    if (!row.startsWith('+') || row.startsWith('+++')) continue;
    const text = row.slice(1);
    if (SCREEN_FILE.test(file) && !/^\s*--[\w-]+\s*:/.test(text)) {
      for (const [, property, value] of text.matchAll(SPACING)) {
        // Each length is read whole, so "2.0rem" is 2 and not "2." plus a zero. Zero and a 1px hairline are no spacing choice.
        const raw = value.replace(/var\([^)]*\)/g, ' ').split(/[\s,()+*/]+/).some((part) => {
          const length = part.match(/^-?(\d*\.?\d+)(px|rem|em)$/);
          return length && Number(length[1]) !== 0 && !(Number(length[1]) === 1 && length[2] === 'px');
        });
        if (raw) out.push({ file, line, text: `${property}: ${value.trim()}` });
      }
    }
    line++;
  }
  return out;
}
export const hasSpacingTokens = (css) => /--(?:space|spacing|gap)-[\w-]+\s*:/.test(css);

async function checkPages(urls, { out, storage }) {
  let chromium;
  try { ({ chromium } = createRequire(join(process.cwd(), 'package.json'))('@playwright/test')); } catch {
    console.error('layout check: @playwright/test is not installed in this folder. Run it from the project that has the browser tests.');
    return 2;
  }
  mkdirSync(out, { recursive: true });
  const browser = await chromium.launch();
  let defects = 0;
  for (const [at, url] of urls.entries()) {
    for (const width of WIDTHS) {
      const context = await browser.newContext({ viewport: { width, height: width < 500 ? 812 : 800 }, ...(storage ? { storageState: storage } : {}) });
      const page = await context.newPage();
      // A screen that did not load is not a clean screen: an error page has no layout defects either.
      let failed = '';
      try {
        const response = await page.goto(url, { waitUntil: 'load', timeout: 45000 });
        if (response && response.status() >= 400) failed = `the server answered HTTP ${response.status()}`;
        await page.waitForLoadState('networkidle', { timeout: 10000 }).catch(() => {});
      } catch (error) { failed = String(error.message).split('\n')[0]; }
      const snapshot = failed ? null : await page.evaluate(collect);
      if (snapshot && snapshot.boxes.length === 0) failed = 'the page shows nothing';
      if (failed) {
        defects++;
        console.log(`\n${url} at ${width} px: NOT CHECKED, ${failed}`);
        await context.close();
        continue;
      }
      const found = analyse(snapshot);
      const bad = found.filter((f) => f.level === 'defect');
      defects += bad.length;
      await outline(page, snapshot, found);
      // The number keeps two addresses apart that differ only in their query or their end.
      const name = `${at + 1}-${url.replace(/^[a-z]+:\/+/i, '').replace(/[^\w.-]+/g, '_').slice(-60)}-${width}.png`;
      await page.screenshot({ path: join(out, name), fullPage: true });
      console.log(`\n${url} at ${width} px: ${bad.length} defects, ${found.length - bad.length} notes  ->  ${join(out, name)}`);
      for (const f of found) console.log(`  ${f.level}: ${f.text}`);
      await context.close();
    }
  }
  await browser.close();
  return defects ? 1 : 0;
}

function checkTokens(base) {
  const git = (...args) => execFileSync('git', args, { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
  const styles = git('ls-files', ...SCREEN_TYPES.map((type) => `*.${type}`)).split(/\r?\n/).filter(Boolean);
  if (!styles.some((file) => existsSync(file) && hasSpacingTokens(readFileSync(file, 'utf8')))) {
    console.log('layout check: this project defines no spacing tokens (--space-*), so raw spacing is not checked.');
    return 0;
  }
  const found = rawSpacing(git('diff', '-U0', base));
  for (const f of found) console.log(`${f.file}:${f.line}  ${f.text}`);
  console.log(found.length ? `\n${found.length} new spacing values are raw numbers. Use the spacing tokens, so edges stay in line.` : 'No new raw spacing values.');
  return found.length ? 1 : 0;
}

// Was this file started from the shell? Both paths are followed to the real file first: started
// through a linked folder, the two differ, and the file would end without doing anything.
export function startedDirectly(script, moduleUrl) {
  try { return Boolean(script) && realpathSync(script) === realpathSync(fileURLToPath(moduleUrl)); } catch { return false; }
}

if (startedDirectly(process.argv[1], import.meta.url)) {
  const args = process.argv.slice(2);
  const option = (name, fallback) => { const at = args.indexOf(name); if (at < 0) return fallback; const [, value] = args.splice(at, 2); return value; };
  if (args[0] === '--tokens') process.exit(checkTokens(args[1] || 'HEAD'));
  const out = option('--out', '.layout-check');
  const storage = option('--storage', '');
  if (!args.length) { console.error('usage: node layout-check.mjs <url> [<url> ...] [--out dir] [--storage state.json]   |   node layout-check.mjs --tokens [base]'); process.exit(2); }
  process.exit(await checkPages(args, { out, storage }));
}
