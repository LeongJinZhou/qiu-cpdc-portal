# HISTORY

Older rounds of work, moved here unchanged from docs/STATUS.md.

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
