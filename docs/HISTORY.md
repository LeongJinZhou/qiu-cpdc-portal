# HISTORY

Older rounds of work, moved here unchanged from docs/STATUS.md.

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

## Done: slices 2 and 3, 2026-11-26 (four parallel sessions, merged into main)
- 2a: internship logbook with supervisor approval by single-use emailed link (no login), CPDC intern progress; FYP
  showcase and talent feed; self-assessments with server scoring.
- 2b: employers and jobs with applications and CV PDF; skills self-rating with job gap view; learning records with
  CPDC verification.
- 3a: workshops with RSVP, waitlist under a row lock, check-in code and attendance CSV; CV builder saved on the
  server (A4 print); career paths per programme.
- 3b: opt-in alumni directory, mentoring requests and matches; interview practice with AI feedback (server only,
  fake driver locally, daily cap).
- Merge: grouped side menu (My career / Opportunities / CPDC; drawer under 960px with Escape and focus handling);
  seed clears every person-owned table; e2e specs share `e2e/onboarding.ts`; local seed raises the sign-in limit.
- Release review (code, security, UX) fixed: assessment attempt locks against edits; supervisor decision audited
  (link id only) and the student notice sent after the commit; personal supervisor email flag; duplicate-key check
  on job applications; AI answer cannot break its fence; render.yaml mail and AI settings; employer and job lists as
  cards on phones; page headings kept on load errors; exact current-menu match; "Assessment builder" label.
- Checks: 272 PHPUnit tests, PHPStan level 8, ESLint, PHPCS, TypeScript, build, 5 Playwright specs, gitleaks.

## Done: slice 1, 2026-11-25 (foundation)
- Rebuild as React + TypeScript (Vite) + plain PHP 8.3 + MySQL 8, structure of sld-orientation. Firebase removed.
- Google sign-in (server side, PKCE, `google_hosted_domains`, directory profile: matric/staff no, faculty, title).
- LinkedIn: compulsory link for students and staff (onboarding gate), follow-QIU tick, profile URL, PDPA consent;
  alumni-only LinkedIn sign-in; "Register as a QIU graduate" with CPDC approval and merge by matric number.
- Career profile with LinkedIn PDF import; optional GitHub link; People, person detail, Alumni tracker (employment
  rate, CSV, "make alumni" by matric list), Graduate sign-ups, Audit log; alumni job confirmation every 180 days.
- Hosting files: `Dockerfile` + `render.yaml` (Render test copy), `deploy/exabytes/` and `docs/RELEASE.md`.
