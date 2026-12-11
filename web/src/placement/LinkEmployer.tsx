// CPDC: merge the company names students typed into an employer of the list. Satisfaction results and the CSV
// exports then count every spelling together. Nothing a student typed is changed.
import { Link2 } from 'lucide-react';
import { useEffect, useState, type FormEvent, type KeyboardEvent } from 'react';
import { apiGet, apiWrite, useLoad } from '../api';
import { Empty, errorText, LoadError, Notice, SkeletonLines, Spinner } from '../ui/parts';
import type { EmployerChoice, UnlinkedCompany } from './types';

/** The server accepts at most this many names in one go. */
const MAX_NAMES = 100;

/** The key the server groups by: lowercased and trimmed. */
const keyOf = (name: string) => name.trim().toLowerCase();

/** Enter in a filter (or a tick box) must not link anything: only the button does. */
function noEnterSubmit(event: KeyboardEvent<HTMLFormElement>) {
  if (event.key === 'Enter' && event.target instanceof HTMLInputElement) event.preventDefault();
}

function useDebounced(value: string): string {
  const [out, setOut] = useState(value);
  useEffect(() => {
    const t = window.setTimeout(() => setOut(value.trim()), 300);
    return () => window.clearTimeout(t);
  }, [value]);
  return out;
}

export function LinkEmployer({ csrf, onLinked }: { csrf: string; onLinked: () => void }) {
  const [nameQ, setNameQ] = useState('');
  const [employerQ, setEmployerQ] = useState('');
  const [selected, setSelected] = useState<Map<string, string>>(new Map());
  const [employer, setEmployer] = useState<EmployerChoice | null>(null);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<{ tone: 'ok' | 'error'; text: string } | null>(null);
  const names = useDebounced(nameQ);
  const employers = useDebounced(employerQ);
  const unlinked = useLoad(`unlinked:${names}`, () => apiGet<{ items: UnlinkedCompany[] }>('/api/placements/unlinked', names ? { q: names } : {}));
  const choices = useLoad(`link-employers:${employers}`, () => apiGet<{ items: EmployerChoice[] }>('/api/placements/employers', employers ? { q: employers } : {}));

  const items = unlinked.data?.items ?? [];
  const toggle = (c: UnlinkedCompany) =>
    setSelected((s) => {
      const next = new Map(s);
      if (!next.delete(keyOf(c.company))) next.set(keyOf(c.company), c.company);
      return next;
    });

  async function link(event: FormEvent) {
    event.preventDefault();
    if (!employer || selected.size === 0) return;
    setBusy(true);
    setMessage(null);
    try {
      const done = await apiWrite<{ linked: number }>('POST', '/api/placements/link-employer', { employer_id: employer.id, companies: [...selected.values()] }, csrf);
      setMessage({ tone: 'ok', text: `${done.linked} ${done.linked === 1 ? 'placement is' : 'placements are'} now linked to ${employer.name}.` });
      setSelected(new Map());
      setEmployer(null);
      unlinked.reload();
      onLinked();
    } catch (failure) {
      setMessage({ tone: 'error', text: errorText(failure) });
    } finally {
      setBusy(false);
    }
  }

  return (
    <form className="pl-link stack" onSubmit={link} onKeyDown={noEnterSubmit} aria-labelledby="pl-link-h">
      <div>
        <h2 id="pl-link-h" className="pl-history-title">
          <Link2 size={17} aria-hidden="true" /> Link to employer
        </h2>
        <p className="small muted">
          Students type their company by hand, so one company has many spellings. Tick the names that are the same company, then
          choose its employer. Results and exports then count them together; what each student typed stays as it is.
        </p>
      </div>
      <div className="pl-link-grid">
        <fieldset className="pl-link-col">
          <legend>1. Names students typed</legend>
          <div className="field">
            <label htmlFor="pl-link-names">Find a name</label>
            <input id="pl-link-names" className="input" value={nameQ} onChange={(e) => setNameQ(e.target.value)} maxLength={100} autoComplete="off" />
          </div>
          {unlinked.error && <LoadError error={unlinked.error} onRetry={unlinked.reload} />}
          {unlinked.loading && !unlinked.data && <SkeletonLines lines={4} />}
          {unlinked.data && items.length === 0 && (
            <Empty icon={Link2} title={names ? 'No typed name matches' : 'Every company is linked'}>
              {names ? 'Try another spelling.' : 'New names show here when students send their placement.'}
            </Empty>
          )}
          {items.length > 0 && (
            <ul className="pl-link-list" aria-busy={unlinked.loading}>
              {items.map((c) => (
                <li key={keyOf(c.company)}>
                  <label className="pl-link-item">
                    <input type="checkbox" checked={selected.has(keyOf(c.company))} disabled={!selected.has(keyOf(c.company)) && selected.size >= MAX_NAMES} onChange={() => toggle(c)} />
                    <span>
                      <strong>{c.company}</strong>
                      <span className="muted num"> {c.internships} {c.internships === 1 ? 'placement' : 'placements'}</span>
                    </span>
                  </label>
                </li>
              ))}
            </ul>
          )}
        </fieldset>
        <fieldset className="pl-link-col">
          <legend>2. The employer</legend>
          <div className="field">
            <label htmlFor="pl-link-employer">Find an employer</label>
            <input id="pl-link-employer" className="input" value={employerQ} onChange={(e) => setEmployerQ(e.target.value)} maxLength={100} autoComplete="off" />
          </div>
          {choices.error && <LoadError error={choices.error} onRetry={choices.reload} />}
          {choices.loading && !choices.data && <SkeletonLines lines={3} />}
          {choices.data && choices.data.items.length === 0 && (
            <p className="small muted">No employer matches. Add it under Employers first, then come back.</p>
          )}
          {choices.data && choices.data.items.length > 0 && (
            <ul className="pl-link-list" aria-busy={choices.loading}>
              {choices.data.items.map((e) => (
                <li key={e.id}>
                  <label className="pl-link-item">
                    <input type="radio" name="pl-link-employer-pick" checked={employer?.id === e.id} onChange={() => setEmployer(e)} />
                    <span>
                      <strong>{e.name}</strong>
                      <span className="muted"> {[e.industry, e.location].filter(Boolean).join(', ')}</span>
                    </span>
                  </label>
                </li>
              ))}
            </ul>
          )}
        </fieldset>
      </div>
      {message && <Notice tone={message.tone}>{message.text}</Notice>}
      <div className="row">
        <button type="submit" className="btn btn-primary" disabled={busy || !employer || selected.size === 0}>
          {busy && <Spinner />} Link {selected.size > 0 ? `${selected.size} ${selected.size === 1 ? 'name' : 'names'}` : 'names'}
          {employer ? ` to ${employer.name}` : ''}
        </button>
        {selected.size >= MAX_NAMES && <span className="small muted">That is the most names for one go.</span>}
      </div>
    </form>
  );
}
