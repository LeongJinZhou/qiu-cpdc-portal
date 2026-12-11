// Main path of part C, on a desk and on a 390px phone: CPDC adds a skill area and tags a new workshop with it; the
// student sees the workshop under that area on Skills, applies for a job and practises for that interview; CPDC
// downloads the jobs funnel CSV. Fake people only ("superadmin" and the onboarded student "graduate", api/bin/seed.php).
import { readFile } from 'node:fs/promises';
import { expect, test, type Page } from '@playwright/test';

const run = Date.now().toString(36);
const VIEWPORTS = [
  { name: 'desktop', size: { width: 1280, height: 900 } },
  { name: 'phone', size: { width: 390, height: 844 } },
];

async function signIn(page: Page, persona: string) {
  await page.goto('/api/auth/google/start');
  await page.getByRole('link', { name: new RegExp(`\\(${persona}\\)$`) }).click();
  await expect(page).toHaveURL(/\/home$/);
}

async function signOut(page: Page) {
  await page.getByRole('button', { name: 'Sign out' }).click();
  await expect(page).toHaveURL(/\/login$/);
}

async function noSidewaysScroll(page: Page, where: string) {
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow, `${where} scrolls sideways`).toBeLessThanOrEqual(0);
}

/** A local date-time ("2031-03-04T10:00") some months ahead, so the workshop has not started whenever this runs. */
function later(days: number, hour: number): string {
  const d = new Date(Date.now() + days * 86_400_000);
  return `${d.toISOString().slice(0, 10)}T${String(hour).padStart(2, '0')}:00`;
}

for (const viewport of VIEWPORTS) {
  test(`skill areas, workshops, interview practice and the jobs funnel (${viewport.name})`, async ({ page }) => {
    test.setTimeout(150_000);
    await page.setViewportSize(viewport.size);
    const area = `Creative thinking ${run} ${viewport.name}`;
    const workshop = `Idea sprint ${run} ${viewport.name}`;
    const employer = `Fake Growth Co ${run} ${viewport.name}`;
    const job = `Fake Growth Intern ${run} ${viewport.name}`;

    // CPDC: a new skill area, then a workshop tagged with it, then a job for the student to apply for.
    await signIn(page, 'superadmin');
    await page.goto('/skill-areas');
    await expect(page.getByRole('heading', { name: 'Skill areas', level: 1 })).toBeVisible();
    await page.getByLabel('Name', { exact: true }).fill(area);
    await page.getByLabel('What it means').fill('Coming up with new ideas.');
    await page.getByRole('button', { name: 'Add skill area' }).click();
    await expect(page.getByText(`${area} is added at the end of the list.`)).toBeVisible();
    await expect(page.getByRole('button', { name: `Retire ${area}` })).toBeVisible();
    await noSidewaysScroll(page, 'skill areas');

    await page.goto('/workshops');
    await page.getByRole('button', { name: 'New workshop' }).click();
    await page.getByLabel('Title').fill(workshop);
    await page.getByLabel('Starts (Malaysia time)').fill(later(40, 10));
    await page.getByLabel('Ends (Malaysia time)').fill(later(40, 12));
    await page.getByLabel('Venue', { exact: true }).fill('Fake Hall 1');
    await page.getByRole('group', { name: 'Skills it builds' }).getByText(area).click();
    await page.getByRole('button', { name: 'Publish workshop' }).click();
    await expect(page.getByRole('heading', { name: workshop })).toBeVisible();
    await expect(page.getByRole('list', { name: 'Builds these skills' }).getByText(area)).toBeVisible();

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
    await page.getByLabel('City or Remote').fill('Ipoh');
    await page.getByLabel('Closing date').fill('2030-12-31');
    await page.getByLabel('Description').fill('Help the team test new ideas.');
    await page.getByRole('button', { name: 'Post job' }).click();
    await expect(page.getByText(`${job} is saved.`)).toBeVisible();
    await signOut(page);

    // Student: the workshop shows under the skill area; apply, then practise for that interview.
    await signIn(page, 'graduate');
    await page.goto('/skills');
    const build = page.getByRole('region', { name: 'Build your skills' });
    await expect(build.getByRole('heading', { name: area })).toBeVisible();
    await expect(build.getByRole('link', { name: workshop })).toBeVisible();
    await noSidewaysScroll(page, 'skills');

    await page.goto('/jobs');
    // Search first, as a student would: jobs from earlier runs can push this one off the first page.
    await page.getByLabel('Search').fill(job);
    await page.getByRole('button', { name: 'Show' }).click();
    await page.getByRole('button', { name: new RegExp(job) }).click();
    await page.getByRole('link', { name: 'Apply', exact: true }).click();
    await page.getByRole('button', { name: 'Send application' }).click();
    await expect(page.getByRole('heading', { name: /Your application: Sent/ })).toBeVisible();
    await page.getByRole('tab', { name: 'My applications' }).click();
    await page.getByRole('button', { name: `Practise for this interview: ${job}` }).click();
    await expect(page).toHaveURL(/\/interview\?session=\d+$/);
    await expect(page.getByRole('heading', { name: `${job} (Internship) practice` })).toBeVisible();
    await page.getByLabel('Your answer').first().fill(
      'The situation was a group project with a late dataset. My task was cleaning it; my action was writing scripts, and as a result we finished 2 weeks early.',
    );
    await page.getByRole('button', { name: 'Get feedback' }).first().click();
    await expect(page.getByLabel(/^Score \d out of 5$/)).toBeVisible();
    await noSidewaysScroll(page, 'interview practice');
    await signOut(page);

    // CPDC: the jobs funnel CSV, one row for the job with the application in "Submitted".
    await signIn(page, 'superadmin');
    await page.goto('/analytics');
    await expect(page.getByRole('heading', { name: 'Analytics', level: 1 })).toBeVisible();
    await noSidewaysScroll(page, 'analytics');
    const download = page.waitForEvent('download');
    await page.getByRole('link', { name: 'Jobs funnel' }).click();
    const file = await download;
    expect(file.suggestedFilename()).toMatch(/^jobs-funnel-\d{4}-\d{2}-\d{2}\.csv$/);
    const csv = await readFile((await file.path()) ?? '', 'utf8');
    expect(csv).toContain('"Job","Employer","Type","Status","Closing date","Posted (Malaysia time)","Applications","Submitted"');
    const row = csv.split('\r\n').find((line) => line.includes(job));
    expect(row, 'the job has a row').toBeDefined();
    expect(row).toContain(`"${employer}","Internship","Open"`);
    expect(row).toMatch(/,"1","1","0","0","0","0","0","0","0"$/);
  });
}
