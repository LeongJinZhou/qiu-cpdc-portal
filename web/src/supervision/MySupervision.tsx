// A university supervisor's interns: who they are, where they work, whether the industry supervisor signed the
// report duty form, and the visit record (meeting the industry supervisor about two weeks in).
import { FileText, Mail, Phone, UsersRound } from 'lucide-react';
import { useState, type FormEvent, type MouseEvent } from 'react';
import { apiGet, apiWrite, useLoad } from '../api';
import type { Me } from '../auth';
import { dayLabel } from '../logbook/types';
import { PageHead } from '../shell/Shell';
import { Empty, errorText, LoadError, Notice, PersonName, SkeletonLines, Spinner } from '../ui/parts';
import { ReportDutyChip, VisitChip } from './chips';
import { STUDENT_STATUS_LABEL, VISIT_MODE_LABEL, stampLabel, type StudentStatus, type SupervisedIntern, type VisitMode } from './types';
import './supervision.css';

interface Mine {
  interns: SupervisedIntern[];
  today: string;
}

export function MySupervision({ me, go }: { me: Me; go: (to: string) => void }) {
  return (
    <>
      <PageHead title="My interns">
        Meet each intern's industry supervisor by the date shown, in person, by video or by phone, then record the visit
        here. You get an email a few days before.
      </PageHead>
      <InternList me={me} go={go} />
    </>
  );
}

function InternList({ me, go }: { me: Me; go: (to: string) => void }) {
  const load = useLoad('supervision:mine', () => apiGet<Mine>('/api/supervision/mine'));
  const [editing, setEditing] = useState<number | null>(null);
  const [saved, setSaved] = useState<number | null>(null);
  const [fresh, setFresh] = useState<Mine | null>(null);
  const data = fresh ?? load.data;

  if (load.error && !data) return <LoadError error={load.error} onRetry={load.reload} />;
  if (!data) return <SkeletonLines lines={6} />;
  if (data.interns.length === 0) {
    return (
      <Empty icon={UsersRound} title="No interns assigned to you yet">
        CPDC assigns interns to university supervisors. They appear here with their company and report duty form.
      </Empty>
    );
  }

  const open = (event: MouseEvent<HTMLAnchorElement>, to: string) => {
    event.preventDefault();
    go(to);
  };

  return (
    <div className="stack">
      <ul className="su-cards">
        {data.interns.map((i) => (
          <li key={i.internship_id} className="panel panel-pad stack su-card">
            <div className="su-card-head">
              <div>
                <PersonName name={i.student_name} linkedinUrl={i.linkedin_url} photo={i.picture_url} />
                <p className="small muted num">{[i.matric_no, i.programme ?? i.faculty].filter(Boolean).join(', ')}</p>
              </div>
              <div className="su-chips">
                <ReportDutyChip state={i.report_duty} />
                <VisitChip state={i.visit_state} dueOn={i.visit_due_on} visitedAt={i.visit?.visited_at} />
              </div>
            </div>
            <dl className="su-facts small">
              <div>
                <dt>Company</dt>
                <dd>
                  <strong>{i.company}</strong>
                  {i.company_address && <span className="muted"> {i.company_address}</span>}
                </dd>
              </div>
              <div>
                <dt>Internship</dt>
                <dd className="num">
                  {dayLabel(i.start_date)} to {dayLabel(i.end_date)}
                </dd>
              </div>
              <div>
                <dt>Industry supervisor</dt>
                <dd className="su-contact">
                  <span>{i.industry_supervisor.name}</span>
                  <a href={`mailto:${i.industry_supervisor.email}`}>
                    <Mail size={14} aria-hidden="true" /> {i.industry_supervisor.email}
                  </a>
                  {i.industry_supervisor.phone && (
                    <a href={`tel:${i.industry_supervisor.phone.replace(/[^0-9+]/g, '')}`}>
                      <Phone size={14} aria-hidden="true" /> {i.industry_supervisor.phone}
                    </a>
                  )}
                </dd>
              </div>
            </dl>
            {saved === i.internship_id && <Notice tone="ok">Visit saved. CPDC can see it now.</Notice>}
            {editing === i.internship_id ? (
              <VisitForm
                intern={i}
                csrf={me.csrf_token}
                onCancel={() => setEditing(null)}
                onSaved={(next) => {
                  setFresh(next);
                  setEditing(null);
                  setSaved(i.internship_id);
                }}
              />
            ) : (
              <>
                {i.visit && <VisitSummary intern={i} />}
                <div className="row">
                  {i.start_date <= data.today ? (
                    <button
                      type="button"
                      className={i.visit ? 'btn btn-small' : 'btn btn-primary btn-small'}
                      onClick={() => {
                        setSaved(null);
                        setEditing(i.internship_id);
                      }}
                    >
                      {i.visit ? 'Edit visit record' : 'Record the visit'}
                    </button>
                  ) : (
                    <span className="small muted">You can record the visit once the internship starts.</span>
                  )}
                  {i.report_duty.signed_at && (
                    <a className="btn btn-quiet btn-small" href={`/report-duty-form/${i.internship_id}`} onClick={(e) => open(e, `/report-duty-form/${i.internship_id}`)}>
                      <FileText size={15} aria-hidden="true" /> Report duty form
                    </a>
                  )}
                </div>
              </>
            )}
          </li>
        ))}
      </ul>
    </div>
  );
}

function VisitSummary({ intern }: { intern: SupervisedIntern }) {
  const v = intern.visit;
  if (!v) return null;
  return (
    <div className="su-visit">
      <p className="small muted">
        {VISIT_MODE_LABEL[v.visit_mode]} with {v.met_with}, recorded {stampLabel(v.visited_at)}.
      </p>
      <p>
        <span className={v.student_status === 'on_track' ? 'badge badge-ok' : v.student_status === 'at_risk' ? 'badge badge-red' : 'badge badge-warn'}>
          {STUDENT_STATUS_LABEL[v.student_status]}
        </span>
        {v.follow_up && <span className="badge badge-warn">Follow-up needed</span>}
      </p>
      <p className="su-text">{v.industry_feedback}</p>
      {v.notes && <p className="su-text muted">{v.notes}</p>}
    </div>
  );
}

function VisitForm({ intern, csrf, onCancel, onSaved }: { intern: SupervisedIntern; csrf: string; onCancel: () => void; onSaved: (m: Mine) => void }) {
  const v = intern.visit;
  const [mode, setMode] = useState<VisitMode>(v?.visit_mode ?? 'in_person');
  const [metWith, setMetWith] = useState(v?.met_with ?? intern.industry_supervisor.name);
  const [status, setStatus] = useState<StudentStatus>(v?.student_status ?? 'on_track');
  const [feedback, setFeedback] = useState(v?.industry_feedback ?? '');
  const [notes, setNotes] = useState(v?.notes ?? '');
  const [followUp, setFollowUp] = useState(v?.follow_up ?? false);
  const [tried, setTried] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const id = `su-${intern.internship_id}`;
  const badMet = tried && metWith.trim().length < 2;
  const badFeedback = tried && feedback.trim().length < 10;

  const submit = (event: FormEvent) => {
    event.preventDefault();
    setTried(true);
    if (metWith.trim().length < 2 || feedback.trim().length < 10) return;
    setBusy(true);
    setError(null);
    apiWrite<Mine>(
      'PUT',
      `/api/supervision/visits/${intern.internship_id}`,
      { visit_mode: mode, met_with: metWith.trim(), student_status: status, industry_feedback: feedback.trim(), notes: notes.trim(), follow_up: followUp },
      csrf,
    )
      .then(onSaved, setError)
      .finally(() => setBusy(false));
  };

  return (
    <form className="stack su-form" onSubmit={submit} noValidate>
      <div className="su-form-grid">
        <div className="field">
          <label htmlFor={`${id}-mode`}>How you met</label>
          <select id={`${id}-mode`} className="select" value={mode} onChange={(e) => setMode(e.target.value as VisitMode)}>
            {(Object.keys(VISIT_MODE_LABEL) as VisitMode[]).map((m) => (
              <option key={m} value={m}>
                {VISIT_MODE_LABEL[m]}
              </option>
            ))}
          </select>
        </div>
        <div className="field">
          <label htmlFor={`${id}-met`}>Who you met</label>
          <input id={`${id}-met`} className="input" value={metWith} maxLength={200} aria-invalid={badMet || undefined} onChange={(e) => setMetWith(e.target.value)} />
          {badMet && <span className="error">Write who you met.</span>}
        </div>
      </div>
      <fieldset className="su-status">
        <legend>How is the student doing?</legend>
        {(Object.keys(STUDENT_STATUS_LABEL) as StudentStatus[]).map((s) => (
          <label key={s} className="check">
            <input type="radio" name={`${id}-status`} checked={status === s} onChange={() => setStatus(s)} />
            {STUDENT_STATUS_LABEL[s]}
          </label>
        ))}
      </fieldset>
      <div className="field">
        <label htmlFor={`${id}-feedback`}>What the industry supervisor said</label>
        <textarea id={`${id}-feedback`} className="textarea" rows={4} maxLength={5000} value={feedback} aria-invalid={badFeedback || undefined} onChange={(e) => setFeedback(e.target.value)} />
        {badFeedback && <span className="error">Write a sentence or more.</span>}
      </div>
      <div className="field">
        <label htmlFor={`${id}-notes`}>Your notes (optional, not shown to the student)</label>
        <textarea id={`${id}-notes`} className="textarea" rows={3} maxLength={5000} value={notes} onChange={(e) => setNotes(e.target.value)} />
      </div>
      <label className="check">
        <input type="checkbox" checked={followUp} onChange={(e) => setFollowUp(e.target.checked)} />
        CPDC should follow up
      </label>
      {error !== null && <Notice tone="error">{errorText(error)}</Notice>}
      <div className="row">
        <button type="submit" className="btn btn-primary" disabled={busy}>
          {busy && <Spinner />} Save visit
        </button>
        <button type="button" className="btn btn-quiet" onClick={onCancel} disabled={busy}>
          Cancel
        </button>
      </div>
      <p className="small muted">The date and time are recorded when you first save.</p>
    </form>
  );
}
