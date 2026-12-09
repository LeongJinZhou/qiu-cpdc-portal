// CPDC corrects an intern's industry supervisor. A new email address voids the old report duty and logbook links;
// the next email goes to the new address.
import { useState, type FormEvent } from 'react';
import { apiWrite } from '../api';
import { errorText, Notice, Spinner } from '../ui/parts';
import type { SupervisedIntern } from './types';

// At least six digits, so "------" is not a phone number (the server's schema says the same).
const PHONE = /^(?=(?:[^0-9]*[0-9]){6})[0-9+() -]{6,40}$/;

export function IndustryEdit({ intern, csrf, onDone, onCancel }: { intern: SupervisedIntern; csrf: string; onDone: () => void; onCancel: () => void }) {
  const s = intern.industry_supervisor;
  const [name, setName] = useState(s.name);
  const [email, setEmail] = useState(s.email);
  const [phone, setPhone] = useState(s.phone ?? '');
  const [remarks, setRemarks] = useState('');
  const [tried, setTried] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const id = `ie-${intern.internship_id}`;
  const wrong = { name: name.trim().length < 2, email: !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.trim()), phone: !PHONE.test(phone.trim()) };
  const bad = (k: keyof typeof wrong) => (tried && wrong[k]) || undefined;

  const submit = (event: FormEvent) => {
    event.preventDefault();
    setTried(true);
    if (Object.values(wrong).some(Boolean)) return;
    setBusy(true);
    setError(null);
    apiWrite(
      'PATCH',
      `/api/supervision/${intern.internship_id}/industry-supervisor`,
      { supervisor_name: name.trim(), supervisor_email: email.trim(), supervisor_phone: phone.trim(), remarks: remarks.trim() },
      csrf,
    )
      .then(onDone, setError)
      .finally(() => setBusy(false));
  };

  return (
    <form className="stack su-form" onSubmit={submit} noValidate aria-label={`Industry supervisor of ${intern.student_name}`}>
      <div className="su-form-grid">
        <div className="field">
          <label htmlFor={`${id}-name`}>Industry supervisor</label>
          <input id={`${id}-name`} className="input" value={name} maxLength={200} aria-invalid={bad('name')} onChange={(e) => setName(e.target.value)} />
          {bad('name') && <span className="error">Write the name.</span>}
        </div>
        <div className="field">
          <label htmlFor={`${id}-email`}>Email</label>
          <input id={`${id}-email`} className="input" type="email" value={email} maxLength={254} aria-invalid={bad('email')} onChange={(e) => setEmail(e.target.value)} />
          {bad('email') && <span className="error">Write a full email address.</span>}
        </div>
        <div className="field">
          <label htmlFor={`${id}-phone`}>Phone</label>
          <input id={`${id}-phone`} className="input" type="tel" value={phone} maxLength={40} aria-invalid={bad('phone')} onChange={(e) => setPhone(e.target.value)} />
          {bad('phone') && <span className="error">Use digits, spaces, +, - or brackets.</span>}
        </div>
        <div className="field">
          <label htmlFor={`${id}-remarks`}>Why (optional)</label>
          <input id={`${id}-remarks`} className="input" value={remarks} maxLength={500} placeholder="For example: supervisor left the company" onChange={(e) => setRemarks(e.target.value)} />
        </div>
      </div>
      {email.trim().toLowerCase() !== s.email.toLowerCase() && (
        <p className="small muted">A new email address cancels the links already sent. The student sees this change in their history.</p>
      )}
      {error !== null && <Notice tone="error">{errorText(error)}</Notice>}
      <div className="row">
        <button type="submit" className="btn btn-primary btn-small" disabled={busy}>
          {busy && <Spinner />} Save industry supervisor
        </button>
        <button type="button" className="btn btn-quiet btn-small" onClick={onCancel} disabled={busy}>
          Cancel
        </button>
      </div>
    </form>
  );
}
