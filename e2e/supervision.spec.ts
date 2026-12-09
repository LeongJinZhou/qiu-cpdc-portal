// Main path of the report duty and supervision round, on a desk and on a 390px phone: a student has a placement;
// CPDC corrects the industry supervisor, sends the report duty link and assigns a university supervisor; the industry
// supervisor signs the form on screen from the emailed link (no account); the university supervisor records the
// visit and opens the signed form to print; the student sees it all. Fake people only (api/bin/seed.php and the
// fake Google personas); mail goes to storage/logs/mail.log (log driver).
import { expect, test, type Browser, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { onboardIfAsked } from './onboarding';
import { dayFromToday, submitPlacement } from './placement';

const MAIL_LOG = fileURLToPath(new URL('../storage/logs/mail.log', import.meta.url));
const run = Date.now().toString(36);
const VIEWPORTS = [
  { name: 'desktop', size: { width: 1280, height: 900 }, persona: 'graduate', student: 'Fake Graduate', linkedin: 'student' },
  { name: 'phone', size: { width: 390, height: 844 }, persona: 'student-b', student: 'Fake Other Student', linkedin: 'staff' },
];

async function signIn(page: Page, persona: string) {
  await page.goto('/api/auth/google/start');
  await page.getByRole('link', { name: new RegExp(`\\(${persona}\\)$`) }).click();
  await page.waitForURL(/\/(onboarding|profile|home|logbook)$/);
}

async function signOut(page: Page) {
  await page.getByRole('button', { name: 'Sign out' }).click();
  await expect(page).toHaveURL(/\/login$/);
}

/** No sideways scroll, none of the layout check's defects, and a picture to look at in test-results/layout. */
async function noSidewaysScroll(page: Page, where: string) {
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow, `${where} scrolls sideways`).toBeLessThanOrEqual(0);
  const { layoutProblems } = await import('./support/layout-check.mjs');
  const width = page.viewportSize()?.width ?? 0;
  await page.screenshot({ path: `test-results/layout/${where.replace(/\W+/g, '-')}-${width}.png`, fullPage: true });
  expect(await layoutProblems(page), `${where} at ${width}px`).toEqual([]);
}

/** The report duty link from the last email to this address, as a path on this site. */
function reportDutyPath(to: string): string {
  const lines = readFileSync(MAIL_LOG, 'utf8').trim().split('\n').map((l) => JSON.parse(l) as { to: string; text: string });
  const mail = lines.filter((m) => m.to === to).pop();
  const url = /https?:\/\/\S+\/report-duty\/[A-Za-z0-9_-]{43}/.exec(mail?.text ?? '')?.[0];
  if (!url) throw new Error('no report duty link mailed');
  return new URL(url).pathname;
}

async function industrySupervisorSigns(browser: Browser, path: string, size: { width: number; height: number }, draw: boolean) {
  const context = await browser.newContext({ viewport: size }); // no session: the supervisor has no account
  const page = await context.newPage();
  await page.goto(path);
  await expect(page.getByRole('heading', { name: 'Report duty notification' })).toBeVisible();
  await noSidewaysScroll(page, 'report duty form');
  // Sign without the details first: the form says what is missing.
  await page.getByRole('button', { name: 'Sign the form' }).click();
  await expect(page.getByText('Write your designation.')).toBeVisible();
  await expect(page.getByLabel('Your designation')).toBeFocused(); // the first thing to fix
  await page.getByLabel('Your designation').fill('Fake Engineering Lead');
  if (draw) {
    // A failed "Sign the form" moved the focus up to the first wrong field: bring the box back into view.
    const pad = page.getByRole('img', { name: 'Empty signature box' });
    await pad.scrollIntoViewIfNeeded();
    const box = await pad.boundingBox();
    if (!box) throw new Error('no signature box');
    await page.mouse.move(box.x + box.width * 0.1, box.y + box.height * 0.6);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width * 0.3, box.y + box.height * 0.3, { steps: 8 });
    await page.mouse.move(box.x + box.width * 0.5, box.y + box.height * 0.7, { steps: 8 });
    await page.mouse.move(box.x + box.width * 0.8, box.y + box.height * 0.4, { steps: 8 });
    await page.mouse.up();
  } else {
    await page.getByRole('button', { name: 'Type my name' }).click();
    // The typed signature starts from the name on the form and takes the focus.
    const typed = page.getByLabel('Your name, as your signature');
    await expect(typed).toBeFocused();
    await expect(typed).toHaveValue('Fake New Supervisor');
  }
  await expect(page.getByRole('img', { name: 'Your signature' })).toBeVisible();
  await page.getByLabel(/^I confirm that/).check();
  await page.getByRole('button', { name: 'Sign the form' }).click();
  await expect(page.getByRole('heading', { name: 'Form signed' })).toBeVisible();
  await page.reload();
  await expect(page.getByRole('heading', { name: 'This form is already signed' })).toBeVisible();
  await context.close();
}

for (const vp of VIEWPORTS) {
  test(`report duty form and supervisor visit (${vp.name})`, async ({ page, browser }) => {
    test.setTimeout(120_000);
    await page.setViewportSize(vp.size);
    const industryEmail = `fake.lead.${run}.${vp.name}@company.example`;

    // The university supervisor signs in once, so CPDC can pick them.
    await signIn(page, 'staff');
    await signOut(page);

    // Student: a placement that started two weeks ago (sent now if an earlier spec did not).
    await signIn(page, vp.persona);
    await onboardIfAsked(page, vp.linkedin, `linkedin.com/in/fake-${vp.persona}`);
    await page.goto('/logbook');
    const submit = page.getByRole('button', { name: 'Submit placement' });
    await expect(submit.or(page.getByRole('button', { name: 'Log a week' }))).toBeVisible();
    if (await submit.isVisible()) {
      await submitPlacement(page, { company: 'Fake Supervision Sdn Bhd', supervisorEmail: `first.${industryEmail}`, start: dayFromToday(-14), end: dayFromToday(70) });
      await expect(page.getByRole('button', { name: 'Log a week' })).toBeVisible();
    }
    await signOut(page);

    // CPDC: find the intern, correct the industry supervisor, send the link, assign a university supervisor.
    await signIn(page, 'superadmin');
    await page.goto('/internships');
    await page.getByRole('tab', { name: 'Supervision' }).click();
    await page.getByLabel('Search').fill(vp.student);
    await page.getByRole('button', { name: 'Show' }).click();
    const row = page.locator('.su-row', { hasText: vp.student });
    await expect(row).toHaveCount(1);
    await noSidewaysScroll(page, 'CPDC supervision');
    await row.getByRole('button', { name: 'Edit industry supervisor' }).click();
    await row.getByLabel('Industry supervisor', { exact: true }).fill('Fake New Supervisor');
    await row.getByLabel('Email', { exact: true }).fill(industryEmail);
    await row.getByLabel('Why (optional)').fill('Supervisor changed.');
    await row.getByRole('button', { name: 'Save industry supervisor' }).click();
    await expect(page.getByText(`Industry supervisor of ${vp.student} saved.`)).toBeVisible();
    await expect(row.getByText('Industry: Fake New Supervisor')).toBeVisible();
    await row.getByRole('button', { name: 'Send report duty link' }).click();
    await expect(page.getByText(`Report duty link sent to Fake New Supervisor for ${vp.student}.`)).toBeVisible();

    await row.getByRole('checkbox', { name: `Select ${vp.student}` }).check();
    await page.getByRole('button', { name: 'Assign university supervisor' }).click();
    await page.getByLabel('Find a university supervisor').fill('Fake Staff');
    await page.getByRole('button', { name: /Fake Staff/ }).click();
    await page.getByRole('button', { name: 'Assign Fake Staff' }).click();
    await expect(page.getByText(/Fake Staff now supervises/)).toBeVisible();
    await expect(row.getByText('Fake Staff', { exact: true })).toBeVisible();
    await noSidewaysScroll(page, 'CPDC supervision after assigning');
    await signOut(page);

    // The industry supervisor signs from the emailed link, without an account.
    await industrySupervisorSigns(browser, reportDutyPath(industryEmail), vp.size, vp.name === 'desktop');

    // The university supervisor records the visit and opens the signed form.
    await signIn(page, 'staff');
    await page.goto('/supervision');
    await expect(page.getByRole('heading', { name: 'My interns' })).toBeVisible();
    const card = page.locator('.su-card', { hasText: vp.student });
    await expect(card.getByText(/Reported \d/)).toBeVisible();
    await card.getByRole('button', { name: /Record the visit|Edit visit record/ }).click();
    await card.getByLabel('How you met').selectOption('online');
    await card.getByLabel('What the industry supervisor said').fill('Settled in well and asks good questions.');
    await card.getByRole('button', { name: 'Save visit' }).click();
    await expect(card.getByText('Visit saved. CPDC can see it now.')).toBeVisible();
    await noSidewaysScroll(page, 'my interns');
    await card.getByRole('link', { name: 'Report duty form' }).click();
    await expect(page.getByRole('heading', { name: 'Report duty notification' })).toBeVisible();
    await expect(page.getByRole('img', { name: 'Signature of Fake New Supervisor' })).toBeVisible();
    await expect(page.getByRole('cell', { name: 'Fake Engineering Lead' })).toBeVisible();
    await noSidewaysScroll(page, 'report duty sheet');
    await signOut(page);

    // The student sees their supervisor, the signed form and the visit.
    await signIn(page, vp.persona);
    await page.goto('/logbook');
    await page.getByRole('tab', { name: 'Placement' }).click();
    const mine = page.getByRole('region', { name: 'Supervision' });
    await expect(mine.getByText('Fake Staff')).toBeVisible();
    await expect(mine.getByRole('link', { name: 'View or print the form' })).toBeVisible();
    await expect(mine.getByText(/Visited \d/)).toBeVisible();
    await noSidewaysScroll(page, 'student supervision');
  });
}
