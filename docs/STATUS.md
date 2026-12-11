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
- Low findings left from earlier reviews: no daily cap on assessment attempts or interview session starts; three
  route styles across slices (one routes file per module would be cleaner); duplicate date and test sign-in helpers;
  two h1 on /cv and /my-project; strike-through on done career-path steps; no hint on the disabled "Save my rating".
- Settings screen for `google_hosted_domains`, `student_employee_types`, `qiu_linkedin_page_url` (today in the DB).
- No employer self-service: CPDC enters jobs and statuses; the CV sharing consent is stored but no employer sees CVs.
- LinkedIn photo links expire after weeks: refreshed at each LinkedIn sign-in; initials shown when broken.
- Local dev on Windows: `php -S` hangs; `tools/php-dev-server.mjs` replaces it. PHPStan's parallel workers can hang:
  `--debug` runs it serially.
- No production sweep yet ("production" before real students use it).
- ACMS port: migrations 0500-0510 ran on MySQL 8.4 here; CI runs them on MariaDB 10.11 too. The industry list is
  MSIC 2008's 21 sections, an assumption until CPDC sends the ACMS list. Survey support units are named as in ACMS
  (SARD, SRD, SLD, FAD, ISO): CPDC may want full names on screen.
- Analytics reads every row on each load: fine for one university; add caching only if it gets slow.
- Survey support units show only ACMS short names (SARD, SRD, SLD, FAD, ISO): the founder sends the full names.
  Specializations stay free text (fields of study are an open set).
- Accepted low (fix round): with very detailed CPDC survey counts, a tiny group could still be narrowed down by
  subtraction; a JPEG whose EXIF sits past the first 64 KB is saved without being turned upright;
  `Profile/Onboarding::jobConfirmationDue` still asks a never-confirmed alumnus at once in the app (emails wait
  180 days from `alumni_since`). UX lows: the analytics printout has half-empty pages and "Alumni without LinkedIn"
  prints no names; emails break mid-word in the 360 Details; the survey step on a phone is long (one row per
  answer); the Skill areas status line sits above the list.

## Next step
Founder checks the ACMS features live (as a student and as CPDC), then the "production" sweep before real students.

## Done: fix round linking the modules, 2026-12-11 (SPEC section 17; three parallel parts, merged by the lead)
- Jobs: apply with a frozen copy of the CV builder CV (CPDC and the student open it at `/application-cv/:id`);
  email to the student on every status change except withdrawn; hiring a student into an internship job creates
  (or updates an unsent) draft placement linked to the job's employer; Clear filters; focus after sending.
- Internship and alumni: placement linked to the employer list (picker, CPDC "Link to employer", reports group by
  employer); satisfaction survey only from the internship's end date; double first save answers 409; "offered a
  job" becomes the graduate's first job record (on convert and on approved registration); alumni job-confirmation
  reminder emails 180 days after `alumni_since`, then every 30 days, through the due-email mechanism.
- Growth and reports: skill-area screen (`/skill-areas`, `skills.manage`); workshops and career-path steps tagged
  with skill areas, shown per area on /skills; interview practice from an application; jobs funnel CSV; print views
  for the 360 view and an analytics management report; survey small groups hide faculty, programme, semester, time
  and id; project pictures re-encoded without EXIF (12 MP cap, memory check); vitest in CI; 24px checkboxes.
- Migrations 0530-0542. Push-live check: code, security and UX reviews plus Antigravity on each part; every medium
  and higher finding fixed and checked by the reviewer that raised it.
- Checks: 475 PHPUnit, PHPStan level 8, PHPCS, ESLint, TypeScript, 104 Vitest, build, gitleaks, 21+ Playwright
  tests (new part-a-jobs, part-b-internship, part-c-growth at 1280px and 390px); layout check 0 defects at 320, 390
  and 1280px on the changed screens; both printouts looked at as PDF.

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

Older rounds: docs/HISTORY.md.
