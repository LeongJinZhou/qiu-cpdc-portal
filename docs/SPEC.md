# SPEC: QIU CPDC Career Portal (rebuild)

Status: approved by the founder 2026-11-25 (plan B: full rebuild in React + PHP + MySQL).
The old Next.js portal (repo `qiu-cpdc-career-portal`) is the reference for modules and look; it stays on Render
until this rebuild replaces it.

## 1. What it is
One career portal for Quest International University's Career and Professional Development Centre (CPDC).
Students, staff and alumni sign in; CPDC tracks every student's professional profile from the first day to years
after graduation, using LinkedIn as the long-lived link to the person.

Who uses it:
- Students (all faculties): sign in with Google, link LinkedIn, keep a career profile, use the career modules.
- Staff (all faculties): sign in with Google, link LinkedIn, supervise and review in the modules.
- Alumni: sign in with LinkedIn only (their QIU Google account closes at graduation).
- CPDC admins: track students and alumni, export, run the modules.
- Super admin (`SUPERADMIN_EMAIL`, today ai@qiu.edu.my): everything, including roles and settings.

Problem it solves: after graduation the university loses contact with its students. Tracer studies chase people by
email that no longer works. Here, every student links LinkedIn while still enrolled; after graduation the same
LinkedIn account signs them in, and CPDC sees each graduate's current job, company and LinkedIn profile in one list.

Success:
- 90%+ of active students have a linked LinkedIn account within one semester of launch.
- 70%+ of each graduating cohort sign in as alumni at least once in their first year.
- CPDC can answer "employment rate per faculty and graduation year" from the alumni tracker, without a survey.

## 2. Rules (the server enforces every one)
1. Google sign-in is the only sign-in for students and staff. Accepted: a verified Google account whose `hd`
   claim and email domain are in setting `google_hosted_domains` (default `["qiu.edu.my"]`). Everyone else is
   refused with a generic message and a `login_log` row.
2. On every Google sign-in the directory profile is read (same scopes and mapping as sld-orientation): name,
   photo, matric number or employee ID, employee type, department (faculty), job title. Non-empty directory values
   overwrite stored ones. Tokens are never stored.
3. Role on first sign-in: `SUPERADMIN_EMAIL` -> superadmin (forced at every sign-in, one per organisation);
   employee type in setting `student_employee_types` -> student; anyone else -> staff. Admins change roles later.
4. LinkedIn is compulsory for students and staff: until a LinkedIn account is linked by LinkedIn sign-in
   (OpenID Connect), the only screens open are onboarding and sign-out. Pasting a URL alone never counts.
5. One LinkedIn account belongs to one portal user (unique LinkedIn `sub`). Linking an account that another user
   holds is refused.
6. Onboarding also asks for: the public LinkedIn profile URL (`https://www.linkedin.com/in/<name>`; LinkedIn's
   sign-in does not supply it), a tick "I follow Quest International University on LinkedIn" after the button
   that opens the university page (LinkedIn offers no way to check a follow: the tick is the person's word), and
   consent to CPDC keeping and using the career profile (PDPA notice). GitHub linking is optional.
7. Career details come from the person's own LinkedIn PDF ("Save to PDF" on their LinkedIn profile): headline,
   about, location, every job (title, company, dates, location, description), education, skills, and the profile
   URL. The import fills a preview; nothing is saved until the person confirms. Manual entry and editing are
   always possible. The portal never fetches LinkedIn pages and never asks for a LinkedIn password.
8. Alumni sign in with LinkedIn only, and only when the LinkedIn `sub` is linked to a portal user whose role is
   alumni. A LinkedIn session ends at once if the role stops being alumni.
9. A LinkedIn sign-in that matches no user offers "Register as a QIU graduate": name and LinkedIn data from
   LinkedIn, plus matric number, programme and graduation year typed by the person. The account is `pending`
   until a CPDC admin approves it as alumni (graduates from before this portal).
10. Admins turn students into alumni one by one or by uploading a list of matric numbers with graduation year.
    The change keeps everything the student entered.
11. Alumni are asked to confirm or update their job on sign-in when it was last confirmed more than
    setting `alumni_job_confirm_days` (default 180) ago.
12. Anyone can change their LinkedIn later: sign in to LinkedIn again (same or a different account), change the
    profile URL, or import a new PDF. Every change is in the audit log with old and new value.
13. Everywhere a person's name is listed for staff or admins, the name links to their LinkedIn profile URL
    (opens in a new tab). No URL yet: plain name with a "no LinkedIn link" mark.
14. Only the person, CPDC admins and the super admin see a full career profile. Staff see name, faculty and
    LinkedIn link. The alumni tracker and its CSV are admin-only and every view and export is audited.
15. The personal (non-QIU) email comes only from LinkedIn's verified email, or typed by the person; a
    `*qiu.edu.my` address is never stored as the personal email.

## 3. Roles
| Role | Who | Sees |
|---|---|---|
| superadmin | `SUPERADMIN_EMAIL` | everything; roles, settings, audit |
| admin | CPDC officers (set by superadmin) | all profiles, alumni tracker, exports, approvals |
| staff | QIU staff not students | own profile; names + LinkedIn links of students in modules they serve |
| student | directory employee type in `student_employee_types` | own profile and modules |
| alumni | set by admin, or approved registration | own profile, job confirmation, alumni modules |
| pending | unapproved graduate registration | a "waiting for CPDC" page only |
Finer staff roles of the old portal (coordinator, supervisor, placement officer, counsellor, registrar, employer)
come back with the slice whose module needs them, as permissions in `role_permission`.

## 4. Look
The old portal's light "Apple-style" theme: canvas #f5f5f7, white surfaces, ink #1d1d1f, QIU crimson #e50914
only for the primary button and the active state. Inter body, Outfit headings, drawn icons (lucide), never emoji.
Motion only for feedback (saved, linked, approved) and the alumni confirmation moment; none on sign-in, forms and
settings. Every screen works on a phone first.

## 5. Stack and hosting
React + TypeScript (Vite) SPA; plain PHP 8.3 API (front controller, PDO, no framework), MySQL 8. Same structure
and libraries as sld-orientation (`api/`, `web/`, `shared/`). Production: Exabytes cPanel (`api/public` as web
root, built SPA copied there, `.env` and `storage/` above `public_html`). Test copy: Render Docker web service +
an external MySQL over TLS.

## 6. Data model (slice 1, after the architect review of 2026-11-25)
All tables: InnoDB, utf8mb4, `organisation_id` on owned rows with a FK, UTC `DATETIME(3)`, FKs on every
`user_id`, indexes on foreign keys and filter columns.
- `organisation`, `setting`, `rate_limit`, `audit_log`: as sld-orientation.
- `login_log`: as sld-orientation plus `provider` ENUM(google, linkedin) and `linkedin_sub` NULL.
- `role_permission`: as sld-orientation but `role` is VARCHAR(40), so slice 2 can add roles without a migration
  of every ENUM. `user_role_grant` (organisation_id, user_id, role_key VARCHAR(40), PK user_id + role_key):
  extra roles on top of the base role (a staff member who is supervisor and coordinator).
- `user`: id, organisation_id, google_sub (unique per org, NULL allowed), email (QIU email, unique per org),
  display_name, picture_url, matric_no (UNIQUE per org, NULL allowed), employee_id, employee_type, department,
  job_title, role ENUM(superadmin, admin, staff, student, alumni, pending) = base role, active, onboarded_at,
  consent_at, consent_version, alumni_since, last_sign_in_at, superadmin_guard (generated, unique),
  created_at, updated_at. CHECK (email IS NOT NULL OR role IN ('pending', 'alumni')).
- `linkedin_account`: user_id (PK, FK), organisation_id, linkedin_sub (UNIQUE per org), name, profile_url,
  follow_confirmed_at, linked_at, last_sign_in_at, updated_at. (LinkedIn's email goes to
  `career_profile.personal_email`, its photo to `user.picture_url`; not stored twice.)
- `github_account`: user_id (PK), organisation_id, github_id (UNIQUE per org), login, profile_url, linked_at.
- `career_profile`: user_id (PK), organisation_id, headline, about, location, industry, personal_email
  (CHECK not like '%qiu.edu.my'), faculty, programme, graduation_year SMALLINT (CHECK 1990-2100),
  employment_status ENUM(employed, self_employed, further_study, seeking, not_seeking, unknown), current_title,
  current_company, current_since (DATE), job_confirmed_at, last_pdf_import_at, updated_at.
  Indexes (organisation_id, faculty, graduation_year, employment_status), (organisation_id, job_confirmed_at).
  `faculty` is copied from `user.department` when a student becomes alumni, or picked at registration approval.
- `job_confirmation`: id, organisation_id, user_id, employment_status, title, company, confirmed_at. One row per
  confirmation, so "employment rate at 6 / 12 months after graduation" can be answered later. Index
  (organisation_id, confirmed_at), (user_id, confirmed_at).
- `career_experience`: id, organisation_id, user_id, title, company, location, start_month (DATE, day 1),
  end_month (DATE NULL = current), description, source ENUM(pdf, manual), position, created_at.
  Index (user_id, position).
- `career_education`: id, organisation_id, user_id, school, degree, field, start_year, end_year, source, position.
  Index (user_id, position).
- `career_skill`: organisation_id, user_id, skill (VARCHAR 80), PRIMARY KEY (user_id, skill).
- `graduate_registration`: id, organisation_id, user_id (FK ON DELETE SET NULL), matric_no (index, not unique),
  name, programme, faculty, graduation_year, matched_user_id (FK NULL), status ENUM(waiting, approved, refused),
  decided_by (FK user), decided_at, created_at, waiting_guard (generated, UNIQUE with user_id: one waiting row
  per user).
  - Approve with a matching student row (same matric_no): one transaction moves `linkedin_account` to the
    student row, makes it alumni, deletes the pending user.
  - Approve without a match: the pending user becomes alumni with its own career_profile.
  - Refuse: the pending user and its `linkedin_account` are deleted (the LinkedIn account is free again); the
    registration row stays with user_id NULL for the audit trail.

Definitions:
- Employment rate = (employed + self_employed + further_study) / (alumni whose status is not `unknown`).
  `unknown` is shown as its own count next to the rate.
- An alumnus whose QIU Google account still works may also sign in with Google.
- Converting a student without a linked LinkedIn to alumni warns the admin ("cannot sign in after graduation")
  and the tracker flags them.
- Changing `SUPERADMIN_EMAIL` demotes the old holder to admin in the same transaction as the new one's sign-in.

## 7. Slices
1. Foundation: sign-in (Google, LinkedIn link, alumni LinkedIn sign-in, graduate registration), onboarding,
   career profile with LinkedIn PDF import, admin people and roles, alumni tracker with CSV and employment rate,
   audit log, settings. Render test copy.
2. Modules that save data in the old portal: logbook with supervisor email approval, employers (jobs,
   applications), skills diagnostics, learning certificates, FYP showcase and talent feed, assessments.
3. Modules that were sample-only: workshops with RSVP and check-in, CV builder saved on the server, alumni
   network and mentors (built on the alumni data of slice 1), career path, AI interview practice.
Each slice is shown to the founder before the next starts.

## 8. Decisions
- 2026-11-25: Firebase removed. Google sign-in is server side (authorization code + PKCE), as in sld-orientation.
- 2026-11-25: plain PHP, not Laravel: same structure as the founder's sld-orientation project, which already runs
  on Exabytes-style hosting and Render; one way of working across projects.
- 2026-11-25: no "Verified on LinkedIn" partner tier (founder). Job history comes from the LinkedIn PDF only.
  The portal never scrapes LinkedIn (account-ban risk, against LinkedIn's terms).
- 2026-11-25: "follow the QIU LinkedIn page" is a required tick, not a check: LinkedIn's API cannot tell.

<!-- ---- slice 2a (logbook, showcase, assessments): begin ---- -->
## 9. Slice 2a: internship logbook, FYP showcase, self-assessments
Permissions (migration 0103): `logbook.own`, `showcase.own` (student); `assessment.take` (student, alumni);
`logbook.track`, `assessment.manage` (admin, superadmin); `showcase.browse` (staff, admin, superadmin).

Internship logbook
- A student records one internship (company, supervisor name and work email, start and end date) and one entry per
  week (Monday of the week, hours 0-80, what they did, what they learned). Only started weeks inside the internship.
- Draft or returned weeks can be changed; "send" emails the supervisor a link and locks the week.
- The supervisor has no account. The link holds a 256-bit random secret (43 characters); only its SHA-256 is stored
  (`logbook_review_link`). It works once, for `logbook_review_link_days` (14), only while the week waits. Sending
  again or changing the supervisor's email voids the old links. Returning a week needs a comment. The student gets
  an email with the decision. The review page shows the student's name and company, never email or matric number.
- Email: `Mailer` interface; `MAIL_DRIVER=log` writes to `STORAGE_DIR/logs/mail.log` (local, tests, Render test copy),
  `MAIL_DRIVER=mail` uses the host's PHP mail() with `MAIL_FROM` (Exabytes). No paid service.
- CPDC (`/internships`) sees every intern: weeks approved over weeks started, waiting, returned, approved hours; one
  intern's weeks read-only (each view audited `logbook.view`).

FYP showcase and talent feed
- One project per student: title, summary, technologies (up to 12), year, https code and demo links, published flag.
  Faculty comes from the directory. Picture: PNG, JPEG or WebP by its bytes (getimagesize), at most
  `showcase_image_max_bytes` (2 MB) and 6000 px a side, stored under a random name in `STORAGE_DIR/showcase`, served
  only through the API to its student or (when published) to `showcase.browse`.
- Staff and CPDC (`/showcase`) browse published projects, filter by technology, faculty, year and text. Names link
  to LinkedIn (rule 13).

Self-assessments
- CPDC writes an assessment: single-choice questions (2-6 answers, 0-10 points each) and result bands (start % and
  name; one starts at 0). Draft, published, archived. Questions freeze once anyone has taken it (archive instead).
- Students and alumni take published ones; the server checks every question is answered once and scores it
  (score, best possible, percent, band). Points never reach the taker. The latest result per assessment shows on
  the person's profile. CPDC sees attempts, people and average per assessment.

Data (migrations 0100-0102): `internship` (unique student), `logbook_entry` (unique internship + week),
`logbook_review_link`, `showcase_project` (unique student), `showcase_tech`, `assessment` (bands as JSON),
`assessment_question`, `assessment_option`, `assessment_attempt`, `assessment_answer`.
<!-- ---- slice 2a: end ---- -->

<!-- slice 2b (start) -->
## 10. Slice 2b: employers and jobs, skills diagnostics, learning (2026-11-26)
Rules (the server enforces every one):
1. CPDC (`jobs.manage`: admin, superadmin) keeps the employer directory and posts jobs and internships: title,
   employer, type (full-time, part-time, internship, contract), location, closing date, description, status
   (draft, open, closed) and optionally the level 1-5 each skill area needs. Every change is audited.
2. Students and alumni (`jobs.browse`) see a job only while it is open: status open, active employer, closing date
   today or later in `display_timezone`. A job they applied to stays visible to them after it closes.
3. One application per person per job: a note (max 2000) and an optional CV PDF. CPDC sees the note, the CV and the
   person's full career profile (rule 14); opening an application and downloading a CV are audited.
4. CPDC moves an application between: submitted, reviewing, shortlisted, interview, offered, hired, rejected
   (audited). Only the applicant withdraws, until CPDC decides (hired or rejected); a withdrawal is final.
   Applicants see only their own applications and status.
5. Uploads (CV, learning proof): PDF only, checked by content (`%PDF-`), max `upload_pdf_max_bytes` (5 MB),
   `rate_upload_per_user_per_min` (10). Kept under `STORAGE_DIR/uploads/<cv|learning>/` with a random name, outside
   the web root; served only as a download to the owner or CPDC. The client's file name is display-only.
6. Skills (`skills.own`: students, alumni): a self-rating 1-5 per skill area (CPDC's list, `skill_area`), saved
   whole each time so growth shows over time. The gap view compares the latest rating with an open job's levels;
   an unrated area counts as 0. Ratings are private to the person.
7. Learning (`learning.own`: students, alumni): course or certificate, provider, completion date (not in the
   future), a link (http/https) or a PDF proof or both. CPDC (`learning.verify`) verifies or declines with a note
   the person reads; audited; nobody decides on their own record. A verified record cannot be deleted.

Data model (migrations 0200, 0201): `employer` (unique name per organisation, active), `job_posting`, `job_skill`
(job, area, level), `job_application` (unique job + user, status, cv_file random key), `skill_area`,
`skill_assessment` + `skill_rating` (one row per area per rating), `learning_record` (status submitted, verified,
rejected; CHECK link or proof).

Decisions:
- 2026-11-26: employers do not sign in yet; CPDC enters jobs for them (the old portal's employer role returns
  later, as a permission, if the founder wants employers to post themselves).
- 2026-11-26: skill areas are a fixed list per organisation in the database (8 to start); no edit screen yet.
<!-- slice 2b (end) -->

<!-- slice 3a (workshops, CV, career path): begin -->
## 11. Slice 3a: workshops, CV builder, career path
Permissions (migration 0303): workshops.view, workshops.rsvp and cv.own, careerpath.view for student, staff,
alumni, admin, superadmin; workshops.manage and careerpath.manage for admin and superadmin. Pending: none.
- Workshops (`workshop`, `workshop_rsvp`): title, description, start and end (typed in Malaysia time, stored UTC),
  in person (venue) or online (https link, shown only to people with a seat and to CPDC), seats 1-5000, audience
  any of students / staff / alumni (admins count as staff). RSVP gives a seat while there is one, else the
  waitlist; capacity is checked under a row lock on the workshop. A freed seat (cancel, or a raised capacity) goes
  to the first on the waitlist. Capacity cannot drop below the number going. No RSVP and no cancel once the
  workshop has started (server clock). Cancelled workshops vanish for people and take no RSVP.
- Check-in: each workshop has a 6-character code (no look-alike characters) that CPDC shows at the venue; a person
  with a seat types it from `workshop_checkin_opens_minutes` (30) before the start to the end, rate-limited by
  `rate_checkin_per_user_per_min`. CPDC can also tick anyone with a seat or on the waitlist. Attendance CSV
  (formula-escaped, times in Malaysia time) and every create, edit, cancel, tick and export are audited.
- CV builder (`cv_document`, one per person): jobs, education and skills are read live from the career profile;
  the CV adds contact line, headline, summary, extra titled sections, and which profile entries to leave out.
  Stored as schema-validated JSON, shown as text only. Print or "Save as PDF" through the browser (A4 print styles);
  no paid service. Only the person reads or writes their CV.
- Career path (`career_path`, `career_path_step`, `career_path_progress`): CPDC writes target roles per programme
  with skills and ordered steps; editing keeps step ids, so ticks survive. A person sees their own programme first
  (any case), can look at others, sees which path skills their profile lists, and ticks steps (own progress only).
<!-- slice 3a: end -->

<!-- slice 3b (begin) -->
## 12. Slice 3b: alumni network, mentoring, interview practice (2026-11-26)
Rules (server enforced):
1. The alumni directory is opt-in. An alumnus appears only after ticking "Show me" (`network_profile.visible`),
   and then shows only the name (linked to LinkedIn, rule 13) plus each field they ticked: job title, company,
   faculty, graduation year. Search and filters match only shown fields. Only active alumni are listed.
2. Alumni may offer mentoring: up to 6 topics and 1-10 students per month (`mentor_offer`). Paused or hidden
   mentors cannot be asked.
3. A student asks a mentor with a 20-600 character message. One open request per student and mentor; at most
   `mentor_open_requests_max` (3) open requests per student; `rate_mentor_request_per_user_per_hour` (5).
4. The mentor accepts (only while accepted requests this UTC month < slots) or declines, with an optional reply;
   the student may withdraw a waiting request. Emails are shared only inside an accepted match: the mentor sees
   the student's QIU email, the student sees the mentor's personal email if set.
5. CPDC (`mentoring.activity`) sees counts and recent matches (names, LinkedIn, date), never messages or replies.
   Each view is audited.
6. Interview practice: CPDC keeps a question bank by field (`interview.bank`; switch off, never delete; audited).
   A student or alumnus starts a session of up to `interview_questions_per_session` (5) random questions of one
   field, answers each once in text (20 to `interview_answer_max_chars` (2000) characters) and gets AI feedback:
   score 1-5, summary, strengths, things to improve.
7. AI runs only on the server behind `Interview\Ai\Coach`: `AI_DRIVER=fake` (dev and tests, refused in
   production) or `anthropic` with `ANTHROPIC_API_KEY` (Claude Messages API, structured output, model `AI_MODEL`,
   default claude-opus-5-5). No key: the screen says "not set up yet" and answering returns 503.
8. AI feedback is capped at `interview_ai_per_user_per_day` (20, rolling 24 hours) and `rate_ai_per_user_per_min`
   (6). A failed AI call frees the question and does not count. Sessions and feedback are the owner's only.

Permissions: network.view (everyone except pending), network.own (alumni), mentoring.request (students),
mentoring.activity and interview.bank (admin, superadmin), interview.practice (students, alumni).
Tables: network_profile, mentor_offer, mentor_request, interview_question, interview_session, interview_item
(migrations 0400-0402).
<!-- slice 3b (end) -->

<!-- slice A (ACMS port: placement, satisfaction, jobs upgrades): begin -->
## 13. Slice A: placement form, satisfaction survey, CPDC placements, jobs upgrades (2026-11-26)
Ported from the legacy ACMS portal, modernised: no NRIC or passport, no public student lookup.
Rules (server enforced):
1. The student's internship (slice 2a) becomes a placement: company, nature of business (21 MSIC 2008 sections +
   Other, list in `Cpdc\Placement\BusinessNature`), address 1-3, postcode, state, country, start and end, batch
   month and year, roles, monthly allowance in RM (0 = unpaid), HR name, phone and email or "No HR personnel" (then
   none stored), industry supervisor name, work email and phone. `PUT /api/placement` (logbook.own).
2. The first full save marks it submitted. After that every change needs a reason (company change, date change,
   supervisor or HR update, allowance or role update, correction) and optional remarks; `internship_change_log`
   keeps the old and new snapshot. Saving the same values again adds no row. The short slice 2a form refuses a
   submitted placement (409). A new supervisor email voids unused review links, as in the logbook.
3. Satisfaction survey, one per internship, the owner's to change: recommend QIU juniors (yes/no), overall rating
   1-5 (Poor, Fair, Good, Very good, Excellent), offered a job (yes/no), optional feedback (2000).
4. CPDC (`placement.manage`: admin, superadmin) on `/internships`: every placement filtered by search, faculty,
   batch, nature of business and allowance range; change history per placement (audited `placement.changes_view`);
   satisfaction per company (answers, average rating, recommend %, internship-to-job-offer %) filtered by company,
   faculty, batch and nature. CSV exports Industry Visit and Industry Satisfaction use the same filters, are
   formula-escaped (also full-width ＠ ＝ ＋ －), show times in `display_timezone` and are audited with the row count.
5. Jobs: optional specializations, vacancies, duration, salary range and pay frequency (unpaid has no salary; a
   salary needs a frequency; max >= min), minimum qualification, work experience, other requirements, benefits,
   state, country, contact email, and a PDF brochure (`%PDF-` check, `upload_pdf_max_bytes`, upload rate limit,
   random name under `STORAGE_DIR/uploads/job/`, served only through `/api/jobs/{id}/brochure` to CPDC or to people
   who may see the job; audited). Students filter by search (also place), job type, state and specialization.

Data (migrations 0500, 0502, 0503): new `internship` columns, `internship_change_log`, `internship_satisfaction`
(unique internship), new `job_posting` columns; permission `placement.manage`.
Decision: 2026-11-26, the ACMS industry list is taken as MSIC 2008's 21 sections (assumption: ACMS's own list was not
available here); the list lives in PHP so CPDC can change it without a migration.
<!-- slice A: end -->

<!-- slice B (begin) -->
## 14. Slice B (ACMS port): yearly survey, self-assessment upgrade, CV upgrades, home (2026-11-26)
Permissions (migration 0505): home.view (everyone except pending), survey.take (students), survey.manage (admin,
superadmin). The server enforces every rule below.

Home (`/home`, the first menu page, so everyone lands there after sign-in): one call (`GET /api/home`) gives the next
5 workshops with the person's RSVP, a to-do list (LinkedIn linked, profile filled or PDF imported, CV with a summary,
logbook weeks not yet sent, self-assessments not taken, open yearly survey not sent; the post-internship
satisfaction survey of slice A once it is wired), and job applications (active count, latest 3 with status). Each
part shows only with its module's permission, so staff and alumni get the parts that fit them.

Self-assessments
1. An assessment is `choice` (own answers with points) or `likert` (every question rated 1-5, Very Poor to
   Excellent; the server writes those five answers). It may have up to 5 reflection prompts; each needs a written
   answer (1-2000 characters) saved with the attempt. Scoring stays on the server, unchanged.
2. The attempt keeps the person's faculty (directory department at that time) and the semester they give (1-12).
3. The taker opens a printable A4 report of their own attempt (name, matric, faculty, programme, semester, ratings,
   total and band, commitments). Nobody else reaches it there.
4. CPDC sees trait averages per faculty and semester (each person once, latest attempt), the list of takers, and one
   person's reflections; every reading of reflections is written to the audit log.
5. Seeded: "Student Characteristics Self-Assessment", 9 traits and 2 required reflections (from ACMS).

Yearly University and Programme Survey (`/surveys`, CPDC `/surveys/manage`)
1. All 7 ACMS sections and data points live in one definition (`Cpdc\Survey\SurveyForm`) the screen reads from the
   API: Programme and Curriculum (10), Teaching Staff (10), Assessment (5), Skills (11 + future skills wanted),
   Support Services and Facilities (17 units), Overall Experience (7), Future Implication and Recommendation (2);
   a comment per section. Items are rated 1-5; only Support Services offers N/A.
2. CPDC creates a round (draft), opens it, closes it, may reopen it; optional open and close times (Malaysia time).
   Students answer only while it is open. One response per student per round: drafts as often as they like (saved
   on every step change and by hand), then submit, which needs every item, the programme and the semester. A sent
   response never changes. Faculty comes from the directory, never from the browser.
3. CPDC sees the response rate per faculty (invited = active students of that department) and per programme
   (invited = active students whose profile names it), section and item means without N/A (N/A counted apart),
   comments without names (each reading audited) and a CSV of sent responses without names or emails (formula
   cells escaped, times in Malaysia time, audited).

CV builder additions: CGPA (shown only when ticked) and intake, up to 10 courses taken, awards (Dean's List,
competitions, professional certificates; one click adds a CPDC-verified learning record, linked only if it is the
person's own verified record), co-curricular activities, 1-2 references, and the PDPA consent to share the CV with
QIU partner employers (`cv_document.employer_sharing_consent_at`, kept from the first tick until unticked). The
JSON schema rejects unknown keys and long values.

Data (migrations 0501, 0504, 0505): `assessment.answer_style`, `assessment.reflection_prompts`,
`assessment_attempt.reflection_answers/faculty/semester`, `survey_cycle`, `survey_response` (unique cycle + user),
`cv_document.employer_sharing_consent_at`. JSON columns are validated in PHP (MariaDB keeps them as text).
Home after the merge: the to-do asks for the post-internship satisfaction survey once the internship's end date has
passed and until it is answered (`PlacementService::satisfactionDue`).
<!-- slice B (end) -->

## 15. Slice C: CPDC analytics and the 360 view (2026-11-26)
Permissions (migration 0510): `analytics.view` and `analytics.export`, admin and superadmin only. Every number is
computed on the server from the stored rows; nothing comes from the browser.

1. `/analytics` (`GET /api/analytics/overview`). Filters: faculty (career profile, else directory department),
   programme, people (everyone, students, alumni), graduation year, and a date range in Malaysia days (both ends
   included) that narrows activity (applications, internships by start date, workshops, learning records, attempts,
   interview sessions). Unknown filters are refused.
2. KPI strip: active students and alumni, LinkedIn link rate of each, student onboarding rate, alumni employment rate
   ((employed + self-employed + further study) / known status; unknown shown apart), internship placement rate
   (students with an internship / students), job-offer rate (offered / satisfaction answers).
3. Sections: career readiness (PDF import, CV built, CV sharing consent, skills rated); internships (placed, nature
   of business, top companies, average and median allowance, unpaid, logbook on track = approved weeks out of weeks
   due so far, waiting and returned weeks, satisfaction average, recommend rate); jobs (open jobs, applications per
   stage, top employers with hires); skills, learning and activity (average per skill area from each person's latest
   rating, certificates verified and waiting, self-assessment completion and trait averages, yearly survey response
   rate and section means without N/A, interview sessions and score out of 5, published FYP projects, workshop
   check-in rate for past workshops); a table per faculty; alumni outcomes (status totals, status per faculty and
   graduation year, confirmation within `alumni_job_confirm_days` / overdue / never, alumni without LinkedIn with
   links to their 360 view, network opt-ins, active mentors, mentor requests by status).
4. Downloads (`GET /api/analytics/export?report=readiness|outcomes`, analytics.export): student readiness and alumni
   outcomes with the same filters; the page also links the existing Industry Visit, Industry Satisfaction
   (placement.manage) and yearly survey (survey.manage) CSVs. All CSVs escape formula cells, show Malaysia time and
   are written to the audit log with the row count.
5. 360 view (`GET /api/people/{id}/analytics`, analytics.view) under the profile on `/people/:id` for students and
   alumni: readiness checklist, CV and sharing consent, internship and industry visit with logbook progress and
   satisfaction, job applications, skills with the previous rating, self-assessments with written reflections,
   learning records, career path steps, interview practice, FYP projects, workshops, yearly survey status; for alumni
   the job confirmation history (overdue badge), network visibility, mentor status and matches. Private mentoring
   messages are never read. Every opening is audited (`person.analytics_view`). The alumni tracker rows open it.

No new tables; queries use the existing keys (`ix_career_profile_tracker` for the filters).

## 16. Report duty notification and university supervisor visits (2026-12-09)
Replaces the paper "Report Duty Notification Form" and the printed visit record. Nobody prints or signs on paper;
every date is set by the server (Malaysia days); emails go out without a cron job.

1. Placement form: the student's name, student number and faculty come from the Google directory (read only); the
   programme is typed (not in the directory) and saved to the career profile. Companies earlier interns sent are
   offered under the company field (one tap fills the address, `GET /api/placement/companies`); a Malaysian postcode
   fills the state. Everything else as section 13.
2. Report duty (migration 0520): `report_duty_offset_days` (default 0) after the start date the industry supervisor
   gets a single-use link (`report_duty_link`, SHA-256 of the token, `report_duty_link_days` valid). The page
   `/report-duty/{token}` needs no account: it shows Part A (student) and Part B (organisation), the supervisor types
   designation, phone, fax and checks the duties, chooses "reported on the start date" or "today" (never before the
   start date), confirms and signs by drawing or by typing their name. The server checks the PNG (type, size,
   dimensions) and stores a snapshot of every field, the signature, its SHA-256, the time and the IP; the student and
   the university supervisor get an email. Reminders every `report_duty_resend_days`, at most `report_duty_max_emails`.
   A new supervisor email voids the old links. The offset is never below 0 (nobody can sign before the start date).
   Against abuse: the supervisor email may not be the student's university or personal email, saving the placement
   is rate-limited per student, and one internship gets at most twice `report_duty_max_emails` links over all
   addresses. Each send re-checks "not signed, still due" under a row lock, so two runs never send the same email.
3. Printable sheet `/report-duty-form/{id}` (A4, "Print or save as PDF"): the student, their university supervisor
   and CPDC; anyone else gets 404.
4. University supervisor (`internship.uni_supervisor_id`, staff from the Google directory who signed in once): CPDC
   assigns one to many interns at a time on /internships, Supervision tab (filters: search, faculty, batch, stage),
   and may correct the industry supervisor (change log entry "Changed by CPDC"). The supervisor's page `/supervision`
   ("My interns", `placement.supervise`, scope assigned) lists their interns with contacts and status. The visit is
   due `visit_offset_days` (default 14) after the start; the supervisor gets a reminder `visit_reminder_days_before`
   and one more when late, the industry supervisor a notice. The visit record (`supervisor_visit`): how they met,
   with whom, how the student is doing, the industry supervisor's words, private notes (never shown to the student),
   follow-up flag; the first save stamps the time.
5. Emails without a schedule: a signed-in page load (`GET /api/me`) runs the due emails at most every
   `reminder_sweep_minutes` and at most `reminder_sweep_max_emails` per run (one `mail_sweep` row claimed by a single
   UPDATE), after the page already has its answer (the response is flushed first, so a slow mail server never holds
   up a page); CPDC's "Send due emails now" sends up to 10 per press. CPDC sets the six day values on the same tab
   (audited). Mail errors are logged without addresses.
6. Mail: `MAIL_DRIVER=smtp` (PHPMailer) with `SMTP_HOST`, `SMTP_PORT`, `SMTP_ENCRYPTION`, `SMTP_USERNAME`,
   `SMTP_PASSWORD`, `MAIL_FROM`, `MAIL_FROM_NAME`, set only on the server.

## 17. Fix round: the modules linked (2026-12-11)
Decisions: the parts of the portal now feed each other where a real link exists, so reports count one thing once.
1. Apply with the portal CV: the student picks "Use my CV from the CV builder" (default when one is saved; disabled
   with a link to the builder when none is) or a PDF. The application keeps a frozen copy (`cv_snapshot_json`);
   the student and CPDC open it at `/application-cv/:id` (CPDC views audited; a stranger gets 404).
2. Status email: every status change by CPDC except withdrawn emails the student after the commit; the audit row
   has no address. Hiring a student into an internship job creates a draft placement linked to the job's employer
   (end date clamped to the month's last day), or updates an unsent draft with no logbook weeks.
3. Placement and employer: `internship.employer_id`; the student picks from the employer list; CPDC links typed
   names to an employer (active employers only, audited). A save keeps the link while the typed name matches the
   old text or the employer's name, else drops it. Reports and analytics group by employer when linked.
4. Satisfaction survey opens on the internship's end date (Malaysia date). "Offered a job" becomes the graduate's
   first job record when a student becomes an alumnus (convert or approved registration), never over what they
   entered. Alumni job reminders: due 180 days (`alumni_job_confirm_days`) after the last confirmation or after
   `alumni_since`, repeated every `alumni_job_reminder_days` (30); marked under a row lock, sent after the commit, a
   refused address rests a day.
5. Skill areas: CPDC manages them on `/skill-areas` (`skills.manage`); retire keeps old ratings; names unique per
   organisation; the last active area cannot be retired. Workshops and career-path steps carry skill areas (up to
   50); /skills shows per area the workshops attended and coming. Interview practice can start from an
   application (the server checks it is the student's own).
6. Reports: jobs funnel CSV (`report=jobs`, analytics.export); print views (A4) for the 360 view and an analytics
   management report. Yearly survey: a group is faculty + programme + semester; a group under 5 shows "Small group"
   for programme and semester, and for faculty when that faculty's hidden rows are under 5; comments and CSV rows are
   shuffled, the CSV has a row number and the date only.
7. Project pictures are re-encoded with GD (no EXIF or location), at most 12 megapixels, refused with 413 when they
   would not fit in memory (two copies for a JPEG that must be turned upright).
Data: migrations 0530-0542.
