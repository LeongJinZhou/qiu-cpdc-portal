# STATUS

## Open
- Live on Render since 2026-11-26: https://qiu-cpdc-portal.onrender.com, Blueprint `qiu-cpdc` from repo
  qiu-cpdc-portal, branch `main` (every push deploys). Checked: health ok on the Aiven database, pages, headers,
  Google and LinkedIn redirects; the founder signed in and onboarded. Fixed live: Aiven's default SQL mode (ANSI)
  broke profile and workshop queries, so every connection now sets one SQL mode (CI runs MySQL in Aiven's mode);
  sessions moved to the database (table php_session), so a restart or sleep no longer signs people out; a save with
  an old CSRF token fetches the current one and retries once. Saved browser test e2e/every-page.spec.ts opens every
  menu page as superadmin, student and alumna. Not yet checked live: each module after these fixes (founder).
- The old Render service `qiu-cpdc-career-portal` (Next.js) is no longer used; its repo's master now holds this
  portal, the Next.js code is on branch `legacy-nextjs`. Removing that service is the founder's call.
- Security: an Aiven database password was pasted in chat on 2026-11-26. Reset it in Aiven and in Render.
- Exabytes upload when ready (docs/RELEASE.md section 4).
- Frontend unit tests (vitest, e.g. web/src/api.test.ts) do not run in CI yet.
- Founder, when wanted: `ANTHROPIC_API_KEY` in Render for interview feedback (paid; `AI_MODEL` claude-sonnet-5-5 in
  render.yaml). Without it the interview screen says "not set up yet".
- Email: Render still runs `MAIL_DRIVER=log` (links only logged, no email sent). To send real email the founder sets
  in Render: `MAIL_DRIVER=smtp`, `MAIL_FROM`, `SMTP_HOST`, `SMTP_USERNAME`, `SMTP_PASSWORD` (port 587/tls preset).
  Until then report duty links, reminders and visit emails reach nobody.
- Google directory: sign-in reads name, staff/matric number, department and title with the user's own token
  (`directory.readonly`). QIU's Google admin must allow the app (API Controls: trusted, or internal app), turn on
  directory contact sharing, and fill Employee ID, department and title. Staff appear in the supervisor picker only
  after their first sign-in; listing all staff up front needs a service account with domain-wide delegation.
- Render's free disk is lost on restart: uploaded CVs, certificate PDFs and project pictures vanish there. Before real
  users on Render: a persistent disk or object storage. Exabytes keeps files.
- Supervisor emails are flagged, not checked: CPDC sees a "Personal email: check" badge on free-mail or QIU addresses.
- Low findings left from the release review: project pictures keep EXIF data (re-encode with GD); no daily cap on
  assessment attempts or interview session starts; three route styles across slices (one routes file per module
  would be cleaner); duplicate date and test sign-in helpers; two h1 on /cv and /my-project; strike-through on done
  career-path steps; no hint on the disabled "Save my rating".
- Settings screen for `google_hosted_domains`, `student_employee_types`, `qiu_linkedin_page_url` (today in the DB).
- No screen to edit skill areas; no employer self-service; no email when an application status changes.
- LinkedIn photo links expire after weeks: refreshed at each LinkedIn sign-in; initials shown when broken.
- Local dev on Windows: `php -S` hangs; `tools/php-dev-server.mjs` replaces it. PHPStan's parallel workers can hang:
  `--debug` runs it serially.
- No production sweep yet ("production" before real students use it).
- ACMS port: migrations 0500-0510 ran on MySQL 8.4 here; CI runs them on MariaDB 10.11 too. The industry list is
  MSIC 2008's 21 sections, an assumption until CPDC sends the ACMS list. Survey support units are named as in ACMS
  (SARD, SRD, SLD, FAD, ISO): CPDC may want full names on screen.
- Analytics reads every row on each load: fine for one university; add caching only if it gets slow.
- Low, from the release review: yearly survey comments and CSV show faculty, programme and semester beside free
  text, so a small programme can point to one student (hide them under 5 answers, or tell students the survey is
  not anonymous); two first placement saves at the same moment give a 500 instead of a clear answer; a student may
  answer the satisfaction survey before the internship ends (the home to-do only asks after).
- From the UX review, still open: survey support units show only ACMS short names (SARD, SRD, SLD, FAD, ISO), the
  full names are CPDC's to give; specializations stay free text (fields of study are open); low items: "Close"
  buttons on /surveys/manage and "Start" on /assessments without the item name for screen readers, focus not moved
  after "Send application" or a survey step, Likert labels at 10.5px, no "Clear filters" on an empty job search,
  placement supervisor inputs not aligned. Fixed: focus ring now solid crimson (WCAG 1.4.11), /assessments no
  longer scrolls sideways on phones, no empty Access panel for alumni, My applications as cards on phones, job
  State from a fixed list of Malaysian states (server checked), Location renamed "City or Remote".

## Next step
Founder checks the ACMS features live (as a student and as CPDC), then the "production" sweep before real students.

## Done: report duty form and supervisor visits, 2026-12-09 (SPEC section 16)
- Placement form: name, student number, faculty from the directory; programme typed; earlier companies offered;
  postcode fills the state. Report duty notification signed on screen by the industry supervisor from a single-use
  emailed link, server-stamped dates, A4 print/PDF sheet. CPDC Supervision tab: filters, assign a university
  supervisor to many interns, correct the industry supervisor, send a link, email timing, "Send due emails now".
  "My interns" page for university supervisors with the visit record. Emails run on page loads (no cron). SMTP driver.
- Migration 0520; new dependency phpmailer/phpmailer 7.5.0.
- Push-live check: code, UX, security and dependency reviews plus two Antigravity runs. Fixed: emails after the page
  is answered, no double sends (row lock, reminder rows), link cap per internship, supervisor email never the
  student's own, saves rate-limited, offset never before the start day, accessible sign form errors. Left (low):
  free-mail warning for CPDC, company suggestions from any student, faculty missing on the printed sheet.

## Done: ACMS port, 2026-11-26 (slices A and B in parallel sessions, merged; slice C by the lead)
- Slice C: `/analytics` for CPDC (KPI strip, readiness, internships, jobs funnel, skills/learning/survey/workshops,
  faculty table, alumni outcomes, filters by faculty, programme, people, graduation year and Malaysia date range);
  CSV reports Student readiness and Alumni outcomes plus links to the placement and survey CSVs, all audited; 360
  view under `/people/:id` for students and alumni (audited); alumni tracker rows open it. Migration 0510
  (`analytics.view`, `analytics.export`).
- Merge: seed numbers of slice B's fake students moved to FAKE-S-3001+ (slice A used 2001+); home to-do asks for
  the internship satisfaction survey after the internship ends; older e2e specs follow the /home landing page.
- Checks: 342 PHPUnit, PHPStan level 8, PHPCS, ESLint, TypeScript, 70 Vitest, build, 14 Playwright tests (new
  e2e/analytics.spec.ts at 1280px and 390px), gitleaks. Analytics and the 360 view looked at in a browser at both
  widths (no page overflow).

### Slice A (branch claude/slice-a-placement-e0dfb9)
- Placement form on /logbook (Placement tab), change reason + old/new snapshot after submission, satisfaction survey
  (Survey tab); CPDC /internships gets Placements (filters, change history, Industry Visit CSV) and Satisfaction
  (per company, Industry Satisfaction CSV) tabs; jobs: extra details, state and specialization filters, Apply button,
  Contact employer, PDF brochure, closing date in My applications.
- Migrations 0500, 0502, 0503 (`placement.manage`); seed adds fake interns and an onboarded "graduate" student.
- Checks: 300 PHPUnit tests, PHPStan 8, PHPCS, ESLint, tsc, build, vitest, 10 Playwright tests (new
  e2e/placement-jobs.spec.ts at 1280px and 390px), gitleaks.

### Slice B (branch claude/slice-b-surveys-5fc760)
- Home page for everyone (landing page): workshops with RSVP, to-do list, job applications, shortcuts.
- Self-assessments: 1-5 rating style, required written reflections, semester, printable A4 report; CPDC trait
  averages per faculty and semester and audited reading of reflections; seeded Student Characteristics assessment.
- Yearly University and Programme Survey: 7 ACMS sections in one PHP definition, wizard with server drafts, N/A on
  services, receipt; CPDC rounds, response rate per faculty and programme, means without N/A, comments, CSV.
- CV builder: folding sections, CGPA and intake, courses, awards (from verified learning), co-curricular,
  references, PDPA consent to share with partner employers; inline checks.
- CSV helper also escapes the full-width at sign. Seed: fake students, an open round, fake answers and results.
- Checks: 316 PHPUnit, PHPStan level 8, PHPCS, ESLint, TypeScript, 24 Vitest, build, all 7 Playwright specs incl.
  the new e2e/home-surveys-assessment.spec.ts at 1280px and 390px, gitleaks. Every new screen looked at in a
  browser at desktop and 390px (no horizontal overflow).

Older rounds: docs/HISTORY.md.
