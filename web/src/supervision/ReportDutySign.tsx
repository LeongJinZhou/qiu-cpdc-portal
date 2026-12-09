// The industry supervisor's report duty notification, opened from the emailed link: check the student's details,
// fill in their own, and sign on screen. No sign-in: the link's secret is the permission, and it works once.
// Dates are not typed: the server stamps the day the student reported and the time of signing.
import { CheckCircle2, PenLine } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { flushSync } from 'react-dom';
import { ApiFailure, useLoad } from '../api';
import { dayLabel } from '../logbook/types';
import { errorText, Notice, SkeletonLines, Spinner } from '../ui/parts';
import { SignaturePad } from './SignaturePad';
import { stampLabel, type ReportDutyView } from './types';
import '../auth/auth.css';
import './supervision.css';

// At least six digits, so "------" is not a phone number (the server's schema says the same).
const PHONE = /^(?=(?:[^0-9]*[0-9]){6})[0-9+() -]{6,40}$/;

interface Signed {
  student_name: string;
  company: string;
  reported_on: string;
  signed_at: string;
}

async function call<T>(token: string, init?: RequestInit): Promise<T> {
  const res = await fetch(`/api/report-duty/${encodeURIComponent(token)}`, {
    credentials: 'omit',
    headers: { Accept: 'application/json', ...(init?.body ? { 'Content-Type': 'application/json' } : {}) },
    ...init,
  });
  const body = (await res.json().catch(() => null)) as { error?: { code?: string; message?: string } } | null;
  if (!res.ok) throw new ApiFailure(res.status, body?.error?.code ?? 'UNKNOWN', body?.error?.message ?? '');
  return body as T;
}

export function ReportDutySign({ token }: { token: string }) {
  const load = useLoad(`report-duty:${token}`, () => call<ReportDutyView>(token));
  const [done, setDone] = useState<Signed | null>(null);

  return (
    <main className="auth">
      <article className="auth-card wide stack">
        <img className="auth-logo" src="/brand/qiu-logo-horizontal-dark.png" alt="Quest International University" />
        {load.loading && !load.data && <SkeletonLines lines={6} />}
        {load.error !== null && !load.data && <LinkProblem error={load.error} />}
        {done && <SignedNote signed={done} />}
        {load.data && !done && <SignForm token={token} form={load.data} onSigned={setDone} />}
      </article>
    </main>
  );
}

function SignForm({ token, form, onSigned }: { token: string; form: ReportDutyView; onSigned: (s: Signed) => void }) {
  const [name, setName] = useState(form.supervisor_name);
  const [designation, setDesignation] = useState('');
  const [phone, setPhone] = useState(form.supervisor_phone ?? '');
  const [fax, setFax] = useState('');
  const [duties, setDuties] = useState(form.duties ?? '');
  const startsLater = form.today < form.start_date;
  const startToday = form.today === form.start_date;
  const [onStart, setOnStart] = useState(true);
  const [confirm, setConfirm] = useState(false);
  const [signature, setSignature] = useState<string | null>(null);
  const [tried, setTried] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);

  const wrong = {
    name: name.trim().length < 2,
    designation: designation.trim().length < 2,
    phone: !PHONE.test(phone.trim()),
    fax: fax.trim() !== '' && !PHONE.test(fax.trim()),
    duties: duties.trim().length < 10,
  };
  const missing = Object.values(wrong).some(Boolean) || !confirm || !signature;
  const bad = (field: keyof typeof wrong) => (tried && wrong[field]) || undefined;
  // A screen reader hears the hint and, once the field is wrong, why.
  const describe = (field: keyof typeof wrong, hint = false) =>
    [hint ? `rd-${field}-hint` : '', bad(field) ? `rd-${field}-error` : ''].filter(Boolean).join(' ') || undefined;

  const submit = (event: FormEvent) => {
    event.preventDefault();
    // Render the error texts first, so the field that takes focus already says why it is wrong.
    flushSync(() => setTried(true));
    if (missing) {
      // Take the signer to the first thing to fix.
      const field = (Object.keys(wrong) as (keyof typeof wrong)[]).find((key) => wrong[key]);
      const target = field ? `rd-${field}` : !signature ? (document.getElementById('sig-typed') ? 'sig-typed' : 'sig-draw') : 'rd-confirm';
      document.getElementById(target)?.focus();
      return;
    }
    if (startsLater) return;
    setBusy(true);
    setError(null);
    const body = {
      supervisor_name: name.trim(),
      supervisor_designation: designation.trim(),
      supervisor_phone: phone.trim(),
      supervisor_fax: fax.trim(),
      duties: duties.trim(),
      reported_on_start: startToday || onStart,
      confirm: true,
      signature,
    };
    call<Signed>(token, { method: 'POST', body: JSON.stringify(body) })
      .then(onSigned, setError)
      .finally(() => setBusy(false));
  };

  return (
    <form className="stack rd-form" onSubmit={submit} noValidate>
      <div>
        <h1>Report duty notification</h1>
        <p className="muted">
          {form.student_name} starts the internship at {form.company} on {dayLabel(form.start_date)}. Please confirm the day
          they reported for duty and sign. It takes about two minutes.
        </p>
      </div>

      <section className="rd-part" aria-labelledby="rd-a">
        <h2 id="rd-a">Student</h2>
        <dl className="rd-facts">
          <Fact label="Name" value={form.student_name} />
          <Fact label="Student number" value={form.student_matric ?? 'Not on record'} />
          <Fact label="Programme" value={form.programme ?? 'Not given'} />
          <Fact label="Faculty" value={form.faculty ?? 'Not on record'} />
        </dl>
      </section>

      <section className="rd-part stack" aria-labelledby="rd-b">
        <h2 id="rd-b">Organisation and supervisor</h2>
        <dl className="rd-facts">
          <Fact label="Organisation" value={form.company} />
          <Fact label="Address" value={form.organisation_address || 'Not given'} />
          <Fact label="Email" value={form.supervisor_email} />
        </dl>
        <div className="rd-grid">
          <Field id="rd-name" label="Your name" error={bad('name') && 'Write your name.'}>
            <input id="rd-name" className="input" value={name} maxLength={200} autoComplete="name" aria-invalid={bad('name')} aria-describedby={describe('name')} onChange={(e) => setName(e.target.value)} />
          </Field>
          <Field id="rd-designation" label="Your designation" hint="For example HR Manager or Senior Engineer." error={bad('designation') && 'Write your designation.'}>
            <input id="rd-designation" className="input" value={designation} maxLength={200} autoComplete="organization-title" aria-invalid={bad('designation')} aria-describedby={describe('designation', true)} onChange={(e) => setDesignation(e.target.value)} />
          </Field>
          <Field id="rd-phone" label="Phone" error={bad('phone') && 'Use digits, spaces, +, - or brackets.'}>
            <input id="rd-phone" className="input" type="tel" value={phone} maxLength={40} autoComplete="tel" aria-invalid={bad('phone')} aria-describedby={describe('phone')} onChange={(e) => setPhone(e.target.value)} />
          </Field>
          <Field id="rd-fax" label="Fax (if any)" error={bad('fax') && 'Use digits, spaces, +, - or brackets, or leave it empty.'}>
            <input id="rd-fax" className="input" type="tel" value={fax} maxLength={40} autoComplete="off" aria-invalid={bad('fax')} aria-describedby={describe('fax')} onChange={(e) => setFax(e.target.value)} />
          </Field>
        </div>
        <Field id="rd-duties" label="The student's duties" hint="Filled in from the student's placement form. Correct it if needed." error={bad('duties') && 'Describe the duties in a sentence or more.'}>
          <textarea id="rd-duties" className="textarea" rows={5} maxLength={5000} value={duties} aria-invalid={bad('duties')} aria-describedby={describe('duties', true)} onChange={(e) => setDuties(e.target.value)} />
        </Field>
      </section>

      <section className="rd-part stack" aria-labelledby="rd-c">
        <h2 id="rd-c">Reporting for duty</h2>
        {startsLater ? (
          <Notice tone="warn">
            The internship starts on {dayLabel(form.start_date)}. Please open this link again on the day the student reports.
          </Notice>
        ) : startToday ? (
          <p>The student reported for duty today, {dayLabel(form.today)}.</p>
        ) : (
          <fieldset className="rd-choice">
            <legend>When did the student report for duty?</legend>
            <label className="check">
              <input type="radio" name="rd-day" checked={onStart} onChange={() => setOnStart(true)} />
              On the start date, {dayLabel(form.start_date)}
            </label>
            <label className="check">
              <input type="radio" name="rd-day" checked={!onStart} onChange={() => setOnStart(false)} />
              Today, {dayLabel(form.today)}
            </label>
          </fieldset>
        )}
      </section>

      <section className="rd-part stack" aria-labelledby="rd-d">
        <h2 id="rd-d">Signature</h2>
        <SignaturePad onChange={setSignature} invalid={tried && !signature} suggested={name.trim()} errorId="rd-sig-error" />
        {tried && !signature && <p id="rd-sig-error" className="rd-error">Draw your signature, or type your name.</p>}
        <label className="check">
          <input
            id="rd-confirm"
            type="checkbox"
            checked={confirm}
            onChange={(e) => setConfirm(e.target.checked)}
            aria-invalid={(tried && !confirm) || undefined}
            aria-describedby={tried && !confirm ? 'rd-confirm-error' : undefined}
          />
          I confirm that {form.student_name} has reported for duty at {form.company}, and that the details above are correct.
        </label>
        {tried && !confirm && <p id="rd-confirm-error" className="rd-error">Tick the box to confirm.</p>}
      </section>

      {error !== null && <Notice tone="error">{errorText(error)}</Notice>}
      {tried && missing && <Notice tone="warn">Some details are missing. The marked fields say what to fill in.</Notice>}
      <div className="row">
        <button type="submit" className="btn btn-primary" disabled={busy || startsLater}>
          {busy ? <Spinner /> : <PenLine size={16} aria-hidden="true" />} Sign the form
        </button>
      </div>
      <p className="small muted">
        The date and time of signing are recorded when you sign. This link works once and until {stampLabel(form.expires_at)}.
      </p>
    </form>
  );
}

function SignedNote({ signed }: { signed: Signed }) {
  return (
    <div className="rd-done" role="status">
      <CheckCircle2 size={40} aria-hidden="true" />
      <h1>Form signed</h1>
      <p className="muted">
        Thank you. {signed.student_name} reported for duty at {signed.company} on {dayLabel(signed.reported_on)}; you signed on{' '}
        {stampLabel(signed.signed_at)}. The student and the university get a copy by email. You can close this page.
      </p>
    </div>
  );
}

function Fact({ label, value }: { label: string; value: string }) {
  return (
    <div>
      <dt>{label}</dt>
      <dd>{value}</dd>
    </div>
  );
}

function Field({ id, label, hint, error, children }: { id: string; label: string; hint?: string; error?: string | false; children: ReactNode }) {
  return (
    <div className="field">
      <label htmlFor={id}>{label}</label>
      {children}
      {hint && <span id={`${id}-hint`} className="hint">{hint}</span>}
      {error && <span id={`${id}-error`} className="error">{error}</span>}
    </div>
  );
}

function LinkProblem({ error }: { error: unknown }) {
  const code = error instanceof ApiFailure ? error.code : '';
  const title =
    code === 'LINK_USED' ? 'This form is already signed' : code === 'LINK_EXPIRED' ? 'This link has expired' : 'This link does not work';
  return (
    <div className="stack">
      <h1>{title}</h1>
      <Notice tone={code === 'LINK_USED' ? 'info' : 'warn'}>{errorText(error)}</Notice>
    </div>
  );
}
