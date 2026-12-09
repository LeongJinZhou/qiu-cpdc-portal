// CPDC: every intern across faculties with their university supervisor, report duty form and visit. Pick interns
// and assign them a supervisor in one go; correct an industry supervisor; send a report duty link now.
import { FileText, MailPlus, PencilLine, Search, UserMinus, UserPlus, UsersRound, X } from 'lucide-react';
import { useState, type FormEvent, type MouseEvent } from 'react';
import { apiGet, apiWrite, useLoad, type Paged } from '../api';
import { Pager } from '../admin/Pager';
import type { Me } from '../auth';
import { dayLabel } from '../logbook/types';
import { batchLabel, type PlacementFilterChoices } from '../placement/types';
import { Empty, errorText, LoadError, Notice, PersonName, SkeletonLines, Spinner } from '../ui/parts';
import { ReportDutyChip, VisitChip } from './chips';
import { IndustryEdit } from './IndustryEdit';
import { SettingsPanel } from './SettingsPanel';
import { StaffPicker } from './StaffPicker';
import { STAGE_LABEL, STUDENT_STATUS_LABEL, VISIT_MODE_LABEL, type Stage, type StaffMember, type SupervisedIntern } from './types';
import './supervision.css';

interface Filters {
  q: string;
  faculty: string;
  batch: string;
  stage: '' | Stage;
}
const NONE: Filters = { q: '', faculty: '', batch: '', stage: '' };

export function SupervisionAdmin({ me, go }: { me: Me; go: (to: string) => void }) {
  const [filters, setFilters] = useState<Filters>(NONE);
  const [page, setPage] = useState(1);
  const [picked, setPicked] = useState<Set<number>>(new Set());
  const [assigning, setAssigning] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const [year, month] = filters.batch.split('-');
  const query = { q: filters.q.trim(), faculty: filters.faculty, batch_year: year, batch_month: month, stage: filters.stage, page, per_page: 25 };
  const list = useLoad(`supervision:${JSON.stringify(query)}`, () => apiGet<Paged<SupervisedIntern> & { today: string }>('/api/supervision', query), 'supervision');
  const filtered = JSON.stringify(filters) !== JSON.stringify(NONE);
  const items = list.data?.items ?? [];
  const allPicked = items.length > 0 && items.every((i) => picked.has(i.internship_id));

  const toggle = (id: number) =>
    setPicked((p) => {
      const next = new Set(p);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  const toggleAll = () =>
    setPicked((p) => {
      const next = new Set(p);
      for (const i of items) {
        if (allPicked) next.delete(i.internship_id);
        else next.add(i.internship_id);
      }
      return next;
    });
  const changed = (text: string) => {
    setMessage(text);
    list.reload();
  };

  return (
    <div className="stack">
      <SettingsPanel csrf={me.csrf_token} onSent={list.reload} />
      <section className="panel panel-pad stack" aria-label="Interns and their supervisors">
        <FilterBar
          value={filters}
          onApply={(f) => {
            setPage(1);
            setPicked(new Set());
            setFilters(f);
          }}
        />
        {message && (
          <div className="su-message" role="status">
            <Notice tone="ok">{message}</Notice>
            <button type="button" className="btn btn-quiet btn-small" onClick={() => setMessage(null)} aria-label="Close message">
              <X size={15} aria-hidden="true" />
            </button>
          </div>
        )}
        {picked.size > 0 && (
          <div className="su-bulk" role="region" aria-label="Selected interns">
            <span className="num">
              <strong>{picked.size}</strong> {picked.size === 1 ? 'intern' : 'interns'} selected
            </span>
            <div className="row">
              <button type="button" className="btn btn-primary btn-small" onClick={() => setAssigning(true)}>
                <UserPlus size={15} aria-hidden="true" /> Assign university supervisor
              </button>
              <button type="button" className="btn btn-quiet btn-small" onClick={() => setPicked(new Set())}>
                Clear selection
              </button>
            </div>
          </div>
        )}
        {assigning && picked.size > 0 && (
          <AssignPanel
            ids={[...picked]}
            csrf={me.csrf_token}
            onClose={() => setAssigning(false)}
            onDone={(text) => {
              setAssigning(false);
              setPicked(new Set());
              changed(text);
            }}
          />
        )}
        {list.error && <LoadError error={list.error} onRetry={list.reload} />}
        {list.loading && !list.data && <SkeletonLines lines={6} />}
        {list.data && items.length === 0 && (
          <Empty icon={UsersRound} title={filtered ? 'No interns match' : 'No interns yet'}>
            {filtered ? 'Try other filters.' : 'Interns appear here once they start their internship in the logbook.'}
          </Empty>
        )}
        {items.length > 0 && (
          <>
            <label className="check su-all">
              <input type="checkbox" checked={allPicked} onChange={toggleAll} />
              Select all on this page
            </label>
            <ul className="su-rows" aria-busy={list.loading}>
              {items.map((i) => (
                <Row key={i.internship_id} intern={i} me={me} go={go} picked={picked.has(i.internship_id)} onToggle={() => toggle(i.internship_id)} onChanged={changed} />
              ))}
            </ul>
          </>
        )}
        {list.data && <Pager page={page} perPage={list.data.per_page} total={list.data.total} onPage={setPage} />}
      </section>
    </div>
  );
}

function FilterBar({ value, onApply }: { value: Filters; onApply: (f: Filters) => void }) {
  const [draft, setDraft] = useState(value);
  const choices = useLoad('placement-filters', () => apiGet<PlacementFilterChoices>('/api/placements/filters'));
  const submit = (event: FormEvent) => {
    event.preventDefault();
    onApply(draft);
  };
  return (
    <form className="toolbar" onSubmit={submit}>
      <div className="field" style={{ flex: '2 1 220px' }}>
        <label htmlFor="svf-q">Search</label>
        <input id="svf-q" className="input" placeholder="Student, matric number, company or supervisor" value={draft.q} onChange={(e) => setDraft({ ...draft, q: e.target.value })} />
      </div>
      <div className="field">
        <label htmlFor="svf-faculty">Faculty</label>
        <select id="svf-faculty" className="select" value={draft.faculty} onChange={(e) => setDraft({ ...draft, faculty: e.target.value })}>
          <option value="">All</option>
          {(choices.data?.faculties ?? []).map((f) => (
            <option key={f} value={f}>
              {f}
            </option>
          ))}
        </select>
      </div>
      <div className="field">
        <label htmlFor="svf-batch">Batch</label>
        <select id="svf-batch" className="select" value={draft.batch} onChange={(e) => setDraft({ ...draft, batch: e.target.value })}>
          <option value="">All</option>
          {(choices.data?.batches ?? []).map((b) => (
            <option key={`${b.year}-${b.month}`} value={`${b.year}-${b.month}`}>
              {batchLabel(b.month, b.year)}
            </option>
          ))}
        </select>
      </div>
      <div className="field">
        <label htmlFor="svf-stage">Where they are</label>
        <select id="svf-stage" className="select" value={draft.stage} onChange={(e) => setDraft({ ...draft, stage: e.target.value as Filters['stage'] })}>
          <option value="">All</option>
          {(Object.keys(STAGE_LABEL) as Stage[]).map((s) => (
            <option key={s} value={s}>
              {STAGE_LABEL[s]}
            </option>
          ))}
        </select>
      </div>
      <button type="submit" className="btn btn-primary">
        <Search size={16} aria-hidden="true" /> Show
      </button>
    </form>
  );
}

function Row({
  intern: i,
  me,
  go,
  picked,
  onToggle,
  onChanged,
}: {
  intern: SupervisedIntern;
  me: Me;
  go: (to: string) => void;
  picked: boolean;
  onToggle: () => void;
  onChanged: (text: string) => void;
}) {
  const [editing, setEditing] = useState(false);
  const [showVisit, setShowVisit] = useState(false);
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<unknown>(null);
  const openForm = (event: MouseEvent<HTMLAnchorElement>) => {
    event.preventDefault();
    go(`/report-duty-form/${i.internship_id}`);
  };
  const sendLink = () => {
    setSending(true);
    setError(null);
    apiWrite('POST', `/api/supervision/${i.internship_id}/report-duty`, undefined, me.csrf_token)
      .then(() => onChanged(`Report duty link sent to ${i.industry_supervisor.name} for ${i.student_name}.`), setError)
      .finally(() => setSending(false));
  };

  return (
    <li className={`su-row${picked ? ' su-row-picked' : ''}`}>
      <label className="su-pick">
        <input type="checkbox" checked={picked} onChange={onToggle} />
        <span className="visually-hidden">Select {i.student_name}</span>
      </label>
      <div className="su-row-who">
        <PersonName name={i.student_name} linkedinUrl={i.linkedin_url} photo={i.picture_url} />
        <span className="small muted num">{[i.matric_no, i.programme ?? i.faculty].filter(Boolean).join(', ')}</span>
      </div>
      <div className="su-row-where small">
        <strong>{i.company}</strong>
        <span className="muted num">
          {dayLabel(i.start_date)} to {dayLabel(i.end_date)}
        </span>
        <span className="muted">Industry: {i.industry_supervisor.name}</span>
      </div>
      <div className="su-row-uni small">
        <span className="su-label">University supervisor</span>
        {i.uni_supervisor ? <strong>{i.uni_supervisor.name}</strong> : <span className="badge badge-warn">None yet</span>}
      </div>
      <div className="su-row-state">
        <ReportDutyChip state={i.report_duty} />
        {i.uni_supervisor && <VisitChip state={i.visit_state} dueOn={i.visit_due_on} visitedAt={i.visit?.visited_at} />}
      </div>
      <div className="su-row-actions">
        {i.report_duty.signed_at ? (
          <a className="btn btn-small" href={`/report-duty-form/${i.internship_id}`} onClick={openForm}>
            <FileText size={15} aria-hidden="true" /> Report duty form
          </a>
        ) : (
          <button type="button" className="btn btn-small" onClick={sendLink} disabled={sending || !i.placement_submitted} title={i.placement_submitted ? undefined : 'The student has not sent the placement form yet'}>
            {sending ? <Spinner /> : <MailPlus size={15} aria-hidden="true" />} Send report duty link
          </button>
        )}
        {i.visit && (
          <button type="button" className="btn btn-quiet btn-small" aria-expanded={showVisit} onClick={() => setShowVisit((v) => !v)}>
            Visit record
          </button>
        )}
        <button type="button" className="btn btn-quiet btn-small" aria-expanded={editing} onClick={() => setEditing((e) => !e)}>
          <PencilLine size={15} aria-hidden="true" /> Edit industry supervisor
        </button>
      </div>
      {error !== null && (
        <div className="su-row-wide">
          <Notice tone="error">{errorText(error)}</Notice>
        </div>
      )}
      {showVisit && i.visit && (
        <div className="su-row-wide su-visit">
          <p className="small muted">
            {VISIT_MODE_LABEL[i.visit.visit_mode]} with {i.visit.met_with}, by {i.visit.visitor_name}.
          </p>
          <p>
            <span className={i.visit.student_status === 'on_track' ? 'badge badge-ok' : i.visit.student_status === 'at_risk' ? 'badge badge-red' : 'badge badge-warn'}>
              {STUDENT_STATUS_LABEL[i.visit.student_status]}
            </span>
            {i.visit.follow_up && <span className="badge badge-warn">Follow-up needed</span>}
          </p>
          <p className="su-text">{i.visit.industry_feedback}</p>
          {i.visit.notes && <p className="su-text muted">{i.visit.notes}</p>}
        </div>
      )}
      {editing && (
        <div className="su-row-wide">
          <IndustryEdit
            intern={i}
            csrf={me.csrf_token}
            onCancel={() => setEditing(false)}
            onDone={() => {
              setEditing(false);
              onChanged(`Industry supervisor of ${i.student_name} saved.`);
            }}
          />
        </div>
      )}
    </li>
  );
}

function AssignPanel({ ids, csrf, onClose, onDone }: { ids: number[]; csrf: string; onClose: () => void; onDone: (text: string) => void }) {
  const [staff, setStaff] = useState<StaffMember | null>(null);
  const [busy, setBusy] = useState<'assign' | 'remove' | null>(null);
  const [error, setError] = useState<unknown>(null);
  const many = `${ids.length} ${ids.length === 1 ? 'intern' : 'interns'}`;

  const save = (supervisorId: number | null) => {
    setBusy(supervisorId === null ? 'remove' : 'assign');
    setError(null);
    apiWrite<{ changed: number }>('POST', '/api/supervision/assign', { internship_ids: ids, supervisor_id: supervisorId }, csrf)
      .then(
        (r) =>
          onDone(
            supervisorId === null
              ? `University supervisor removed from ${r.changed} ${r.changed === 1 ? 'intern' : 'interns'}.`
              : `${staff?.display_name ?? 'The supervisor'} now supervises ${r.changed} more ${r.changed === 1 ? 'intern' : 'interns'}. They get an email now, each student soon after.`,
          ),
        setError,
      )
      .finally(() => setBusy(null));
  };

  return (
    <div className="su-assign stack" role="dialog" aria-label={`Assign a university supervisor to ${many}`}>
      <div className="su-head">
        <h2 className="su-h2">University supervisor for {many}</h2>
        <button type="button" className="btn btn-quiet btn-small" onClick={onClose} aria-label="Close">
          <X size={15} aria-hidden="true" />
        </button>
      </div>
      <StaffPicker value={staff} onPick={setStaff} />
      {error !== null && <Notice tone="error">{errorText(error)}</Notice>}
      <div className="row">
        <button type="button" className="btn btn-primary" disabled={!staff || busy !== null} onClick={() => staff && save(staff.id)}>
          {busy === 'assign' ? <Spinner /> : <UserPlus size={16} aria-hidden="true" />}
          {staff ? `Assign ${staff.display_name}` : 'Pick a supervisor first'}
        </button>
        <button type="button" className="btn btn-quiet" disabled={busy !== null} onClick={() => save(null)}>
          {busy === 'remove' ? <Spinner /> : <UserMinus size={16} aria-hidden="true" />} Remove supervisor
        </button>
      </div>
    </div>
  );
}
