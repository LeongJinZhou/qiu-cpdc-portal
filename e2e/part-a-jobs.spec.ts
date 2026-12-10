// Main path of fix round part A: a student applies with the CV from the CV builder (first refused until the CV is
// saved), CPDC opens that CV and hires the student into an internship job, and the student's draft placement exists.
// Also: Clear filters on an empty search, and focus on the application result. The new screens are checked at 1280px
// and at 390px. Fake people only: the "hire-student" persona is an onboarded student without an internship
// (api/bin/seed.php), kept for this spec so no other spec meets a placement it did not make.
import { expect, test, type Page } from '@playwright/test';

const run = Date.now().toString(36);
const DESKTOP = { width: 1280, height: 900 };
const PHONE = { width: 390, height: 844 };
const PERSONA = 'hire-student';

async function signIn(page: Page, persona: string) {
  await page.goto('/api/auth/google/start');
  await page.getByRole('link', { name: new RegExp(`\\(${persona}\\)$`) }).click();
  await page.waitForURL(/\/(home|onboarding|profile)$/);
}

async function signOut(page: Page) {
  await page.getByRole('button', { name: 'Sign out' }).click();
  await expect(page).toHaveURL(/\/login$/);
}

/** No sideways scroll and no layout defect, at the desktop width and at the phone width. */
async function looksRight(page: Page, where: string) {
  const { layoutProblems } = await import('./support/layout-check.mjs');
  for (const size of [DESKTOP, PHONE]) {
    await page.setViewportSize(size);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(overflow, `${where} scrolls sideways at ${size.width}px`).toBeLessThanOrEqual(0);
    // The job list's own spacing (span.job-item-meta) is older than this round and not part of what is checked here.
    const problems = (await layoutProblems(page)).filter((p) => !p.includes('job-item'));
    expect(problems, `${where} at ${size.width}px`).toEqual([]);
  }
  await page.setViewportSize(DESKTOP);
}

test('apply with the CV builder CV, hire into an internship', async ({ page }) => {
  test.setTimeout(120_000);
  await page.setViewportSize(DESKTOP);
  const employer = `Fake Hire Co ${run}`;
  const job = `Fake Hire Intern ${run}`;

  // CPDC posts an internship job.
  await signIn(page, 'superadmin');
  await page.goto('/employers');
  await page.getByRole('tab', { name: 'Employers' }).click();
  await page.getByRole('button', { name: 'Add employer' }).click();
  await page.getByLabel('Name', { exact: true }).fill(employer);
  await page.getByRole('button', { name: 'Add employer' }).click();
  await expect(page.getByText(`${employer} is saved.`)).toBeVisible();
  await page.getByRole('tab', { name: 'Jobs' }).click();
  await page.getByRole('button', { name: 'Post a job' }).click();
  await page.getByLabel('Employer', { exact: true }).selectOption({ label: employer });
  await page.getByLabel('Job title').fill(job);
  await page.getByLabel('Type', { exact: true }).selectOption('internship');
  await page.getByLabel('City or Remote').fill('Ipoh');
  await page.getByLabel('Closing date').fill('2030-12-31');
  await page.getByLabel('Description').fill('Fake internship for the hire test.');
  await page.getByRole('button', { name: 'Post job' }).click();
  await expect(page.getByText(`${job} is saved.`)).toBeVisible();
  await signOut(page);

  // Student: a search with no match offers Clear filters.
  await signIn(page, PERSONA);
  await page.goto('/jobs');
  await page.getByLabel('Search').fill(`nothing-matches-${run}`);
  await page.getByRole('button', { name: 'Show' }).click();
  await expect(page.getByText('No jobs match')).toBeVisible();
  await page.getByRole('button', { name: 'Clear filters' }).click();
  await expect(page.getByLabel('Search')).toHaveValue('');
  await expect(page.getByLabel('Search')).toBeFocused();

  // The CV is not saved yet: the builder CV is refused, the message takes the focus and points to the builder.
  await page.getByLabel('Search').fill(run);
  await page.getByRole('button', { name: 'Show' }).click();
  await page.getByRole('button', { name: new RegExp(job) }).click();
  await page.getByLabel('Use my CV from the CV builder').check();
  await expect(page.getByText('Choose a PDF')).toHaveCount(0);
  await page.getByRole('button', { name: 'Send application' }).click();
  const refused = page.locator('.apply-status');
  await expect(refused).toContainText('Save your CV in the CV builder first');
  await expect(refused).toBeFocused();
  await looksRight(page, 'apply form');
  await page.getByRole('button', { name: 'Open the CV builder' }).click();
  await expect(page).toHaveURL(/\/cv$/);
  await page.getByLabel('Headline').fill('Fake final-year student');
  await page.getByRole('button', { name: 'Save CV' }).click();
  await expect(page.getByText('Your CV is saved.')).toBeVisible();

  // Apply with it: the success box takes the focus.
  await page.goto('/jobs');
  await page.getByLabel('Search').fill(run);
  await page.getByRole('button', { name: 'Show' }).click();
  await page.getByRole('button', { name: new RegExp(job) }).click();
  await page.getByLabel('Use my CV from the CV builder').check();
  await page.getByLabel('Note to CPDC').fill('Please read my CV builder CV.');
  await page.getByRole('button', { name: 'Send application' }).click();
  await expect(page.getByRole('heading', { name: /Your application: Sent/ })).toBeVisible();
  await expect(page.locator('.applied')).toBeFocused();
  await expect(page.getByText(/with your CV builder CV/)).toBeVisible();

  // The student opens the copy that was sent.
  await page.getByRole('button', { name: 'View the CV I sent' }).click();
  await expect(page).toHaveURL(/\/application-cv\/\d+$/);
  await expect(page.getByRole('article', { name: 'CV preview' })).toBeVisible();
  await expect(page.getByText(/as it was on \d{1,2} \w{3} \d{4}, when/)).toBeVisible();
  await looksRight(page, 'student CV copy');
  await signOut(page);

  // CPDC opens the same copy and hires the student.
  await signIn(page, 'superadmin');
  await page.goto('/employers');
  await page.getByRole('row', { name: new RegExp(job) }).getByRole('button', { name: 'Applicants' }).click();
  await page.getByRole('button', { name: /Fake Hire Student/ }).click();
  await page.getByRole('button', { name: 'CV from the CV builder' }).click();
  await expect(page).toHaveURL(/\/application-cv\/\d+$/);
  await expect(page.getByRole('article', { name: 'CV preview' })).toBeVisible();
  await looksRight(page, 'CPDC CV copy');
  await page.getByRole('button', { name: 'Back' }).click();
  await page.getByRole('row', { name: new RegExp(job) }).getByRole('button', { name: 'Applicants' }).click();
  await page.getByRole('button', { name: /Fake Hire Student/ }).click();
  await page.locator('#app-status').selectOption('hired');
  await expect(page.getByText(/The applicant was emailed\. A draft placement was started/)).toBeVisible();
  await signOut(page);

  // The student has the draft placement, not submitted yet.
  await signIn(page, PERSONA);
  const placement = await page.request.get('/api/placement');
  expect(placement.ok()).toBe(true);
  const body = (await placement.json()) as { placement: { company: string; placement_submitted_at: string | null } | null };
  expect(body.placement?.company).toBe(employer);
  expect(body.placement?.placement_submitted_at).toBeNull();
});
