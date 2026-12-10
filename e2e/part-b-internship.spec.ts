// Main path of fix round part B, on a desk and on a 390px phone: CPDC adds an employer; a student changes their
// placement by picking that employer from the list on the placement form; CPDC links a company name students typed
// to the employer from /internships, and the satisfaction results count it under the employer.
// Fake people only (api/bin/seed.php and the fake Google personas).
import { expect, test, type Page } from '@playwright/test';
import { onboardIfAsked } from './onboarding';
import { dayFromToday, submitPlacement } from './placement';

const run = Date.now().toString(36);
const VIEWPORTS = [
  // The seeded interns One and Two typed "Fake Data Sdn Bhd"; Three typed "Fake Clinic".
  { name: 'desktop', size: { width: 1280, height: 900 }, typed: 'Fake Data Sdn Bhd' },
  { name: 'phone', size: { width: 390, height: 844 }, typed: 'Fake Clinic' },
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
async function looksRight(page: Page, where: string) {
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow, `${where} scrolls sideways`).toBeLessThanOrEqual(0);
  const { layoutProblems } = await import('./support/layout-check.mjs');
  const width = page.viewportSize()?.width ?? 0;
  await page.screenshot({ path: `test-results/layout/${where.replace(/\W+/g, '-')}-${width}.png`, fullPage: true });
  expect(await layoutProblems(page), `${where} at ${width}px`).toEqual([]);
}

for (const viewport of VIEWPORTS) {
  test(`pick an employer on the placement form, CPDC links a typed name (${viewport.name})`, async ({ page }) => {
    test.setTimeout(120_000);
    await page.setViewportSize(viewport.size);
    const employer = `Fake Employer PB ${run} ${viewport.name}`;

    // CPDC adds an employer to the list.
    await signIn(page, 'superadmin');
    await page.goto('/employers');
    await page.getByRole('tab', { name: 'Employers' }).click();
    await page.getByRole('button', { name: 'Add employer' }).click();
    await page.getByLabel('Name', { exact: true }).fill(employer);
    await page.getByRole('button', { name: 'Add employer' }).click();
    await expect(page.getByText(`${employer} is saved.`)).toBeVisible();
    await signOut(page);

    // The student changes the company by picking the employer from the list.
    await signIn(page, 'student-b');
    await onboardIfAsked(page, 'staff', 'linkedin.com/in/fake-student-b');
    await page.goto('/logbook');
    const submit = page.getByRole('button', { name: 'Submit placement' });
    await expect(submit.or(page.getByRole('button', { name: 'Log a week' }))).toBeVisible();
    if (await submit.isVisible()) {
      await submitPlacement(page, {
        company: 'Fake Typed Sdn Bhd',
        supervisorEmail: `fake.supervisor.pb.${run}@company.example`,
        start: dayFromToday(-14),
        end: dayFromToday(60),
      });
      await expect(page.getByRole('button', { name: 'Log a week' })).toBeVisible();
    }
    await page.getByRole('tab', { name: 'Placement' }).click();
    await page.getByLabel('Company', { exact: true }).fill(employer);
    await page.getByRole('button', { name: new RegExp(employer) }).click();
    await expect(page.getByText("On CPDC's employer list.")).toBeVisible();
    await expect(page.getByLabel('Company', { exact: true })).toHaveValue(employer);
    await page.getByLabel('Reason').selectOption('company_change');
    await page.getByRole('button', { name: 'Save changes' }).click();
    const changes = page.getByRole('region', { name: 'Changes you made' });
    await expect(changes.getByText('Changed company').first()).toBeVisible();
    await expect(changes.getByText(employer).first()).toBeVisible();
    await looksRight(page, `part B placement form ${viewport.name}`);
    // The survey is not open yet: the internship ends in two months.
    await page.getByRole('tab', { name: 'Survey' }).click();
    await expect(page.getByText(/The survey opens on .*, the last day of your internship/)).toBeVisible();
    await expect(page.getByRole('button', { name: /(Send|Save) my answers/ })).toHaveCount(0);
    await signOut(page);

    // CPDC links a typed company name to the employer.
    await signIn(page, 'superadmin');
    await page.goto('/internships');
    await page.getByRole('tab', { name: 'Placements' }).click();
    await page.getByRole('button', { name: 'Link to employer' }).click();
    await page.getByLabel('Find a name').fill(viewport.typed);
    await page.getByRole('checkbox', { name: new RegExp(viewport.typed) }).check();
    await page.getByLabel('Find an employer').fill(employer);
    await page.getByRole('radio', { name: new RegExp(employer) }).check();
    await looksRight(page, `part B link to employer ${viewport.name}`);
    await page.getByRole('button', { name: `Link 1 name to ${employer}` }).click();
    await expect(page.getByText(new RegExp(`placements? (is|are) now linked to ${employer}`))).toBeVisible();
    await expect(page.getByRole('checkbox', { name: new RegExp(viewport.typed) })).toHaveCount(0);

    // The list shows the employer; the satisfaction results count it as one company.
    await page.getByLabel('Search', { exact: true }).fill('Fake Other Student');
    await page.getByRole('button', { name: 'Show' }).click();
    await expect(page.locator('.pl-row', { hasText: 'Fake Other Student' }).locator('.pl-linked', { hasText: employer })).toBeVisible();
    await page.getByRole('tab', { name: 'Satisfaction' }).click();
    await expect(page.getByRole('row', { name: new RegExp(employer) })).toBeVisible();
    await looksRight(page, `part B satisfaction ${viewport.name}`);
  });
}
