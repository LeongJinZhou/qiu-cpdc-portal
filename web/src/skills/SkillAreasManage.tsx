// CPDC keeps the skill areas: add, rename, reorder, retire. A retired area leaves the rating form and the pickers
// but keeps every old rating. Every change is in the audit log (the server writes it).
import { ArrowDown, ArrowUp, Pencil, Plus, RotateCcw, Archive } from 'lucide-react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { apiGet, apiWrite, useLoad } from '../api';
import type { Me } from '../auth';
import { PageHead } from '../shell/Shell';
import { LoadError, Notice, SkeletonLines, Spinner, errorText } from '../ui/parts';
import type { ManagedArea } from './types';
import './skills.css';

type Items = { items: ManagedArea[] };

export function SkillAreasManage({ me }: { me: Me }) {
  const load = useLoad('skill-areas-manage', () => apiGet<Items>('/api/skills/manage'));
  const [fresh, setFresh] = useState<ManagedArea[] | null>(null);
  const [editing, setEditing] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<{ tone: 'ok' | 'error'; text: string } | null>(null);
  const items = fresh ?? load.data?.items ?? null;
  // The control that gets keyboard focus back once the change is saved (the controls are disabled while it runs).
  const focusAfter = useRef<string | null>(null);
  // Where it goes instead when the change fails: the control that started it. Never left on the page itself.
  const failFocus = useRef<string | null>(null);
  useEffect(() => {
    if (!busy && focusAfter.current) {
      const target = document.getElementById(focusAfter.current);
      const usable = target !== null && !(target as HTMLButtonElement).disabled;
      // Last resort: the list heading (it takes focus without being a tab stop), so focus never falls to the page.
      (usable ? target : document.getElementById('areas-h'))?.focus({ preventScroll: true });
      focusAfter.current = null;
    }
  });

  async function run(method: 'POST' | 'PUT' | 'PATCH', path: string, body: unknown, done: string) {
    setBusy(true);
    setMessage(null);
    try {
      const next = await apiWrite<Items>(method, path, body, me.csrf_token);
      setFresh(next.items);
      setEditing(null);
      setMessage({ tone: 'ok', text: done });
      return true;
    } catch (failure) {
      setMessage({ tone: 'error', text: errorText(failure) });
      focusAfter.current = failFocus.current ?? 'areas-h';
      return false;
    } finally {
      setBusy(false);
    }
  }

  if (load.error && !items) {
    return (
      <>
        <PageHead title="Skill areas" />
        <LoadError error={load.error} onRetry={load.reload} />
      </>
    );
  }
  if (!items) return <SkeletonLines lines={6} />;

  const active = items.filter((a) => !a.retired);
  const retired = items.filter((a) => a.retired);
  const move = (index: number, by: number) => {
    const ids = active.map((a) => a.id);
    const [id] = ids.splice(index, 1);
    ids.splice(index + by, 0, id);
    // Focus stays on the arrow just used; at the end of the list that arrow is off, so the other one takes it.
    const target = index + by;
    const atEnd = by < 0 ? target === 0 : target === active.length - 1;
    focusAfter.current = `sk-${(by < 0) !== atEnd ? 'up' : 'down'}-${id}`;
    failFocus.current = `sk-${by < 0 ? 'up' : 'down'}-${id}`;
    void run('PUT', '/api/skills/manage/order', { ids }, `${active[index].name} moved ${by < 0 ? 'up' : 'down'}.`);
  };
  const act = (focusId: string, startId: string, method: 'POST' | 'PUT' | 'PATCH', path: string, body: unknown, done: string) => {
    focusAfter.current = focusId;
    failFocus.current = startId;
    void run(method, path, body, done);
  };

  return (
    <>
      <PageHead title="Skill areas">
        The areas students rate themselves in, that jobs ask for and that workshops and career-path steps build.
        Retire an area instead of deleting it: old ratings stay. Every change is in the audit log.
      </PageHead>
      <div className="sk-manage">
        <section className="panel panel-pad stack" aria-labelledby="areas-h">
          <h2 id="areas-h" tabIndex={-1}>In use <span className="small muted num">({active.length})</span></h2>
          {/* A polite live region of fixed height: the confirmation is spoken without moving the page or the rows. */}
          <div className="sk-status small" role="status" aria-live="polite">{message?.tone === 'ok' ? message.text : ''}</div>
          {message?.tone === 'error' && <Notice tone="error">{message.text}</Notice>}
          <ul className="sk-area-list" aria-busy={busy}>
            {active.map((area, i) => (
              <li key={area.id} className="sk-area-row">
                {editing === area.id ? (
                  <AreaForm
                    area={area}
                    busy={busy}
                    onCancel={() => {
                      focusAfter.current = `sk-edit-${area.id}`;
                      setEditing(null);
                    }}
                    onSave={(name, description) => {
                      focusAfter.current = `sk-edit-${area.id}`;
                      failFocus.current = `sk-name-${area.id}`;
                      return run('PUT', `/api/skills/manage/${area.id}`, { name, description }, `Renamed to ${name}.`);
                    }}
                  />
                ) : (
                  <>
                    <div>
                      <strong>{area.name}</strong>
                      {area.description && <div className="small muted">{area.description}</div>}
                      <Usage area={area} />
                    </div>
                    <div className="sk-tools">
                      <button type="button" className="btn btn-quiet btn-small" id={`sk-up-${area.id}`} disabled={busy || i === 0} onClick={() => move(i, -1)} aria-label={`Move ${area.name} up`}>
                        <ArrowUp size={15} aria-hidden="true" />
                      </button>
                      <button type="button" className="btn btn-quiet btn-small" id={`sk-down-${area.id}`} disabled={busy || i === active.length - 1} onClick={() => move(i, 1)} aria-label={`Move ${area.name} down`}>
                        <ArrowDown size={15} aria-hidden="true" />
                      </button>
                      <button type="button" className="btn btn-quiet btn-small" id={`sk-edit-${area.id}`} disabled={busy} onClick={() => setEditing(area.id)} aria-label={`Edit ${area.name}`}>
                        <Pencil size={15} aria-hidden="true" />
                      </button>
                      <button
                        type="button"
                        id={`sk-retire-${area.id}`}
                        className="btn btn-small"
                        disabled={busy || active.length <= 1}
                        onClick={() => act(`sk-restore-${area.id}`, `sk-retire-${area.id}`, 'PATCH', `/api/skills/manage/${area.id}`, { retired: true }, `${area.name} is retired. Its old ratings stay.`)}
                        aria-label={`Retire ${area.name}`}
                      >
                        <Archive size={15} aria-hidden="true" /> Retire
                      </button>
                    </div>
                  </>
                )}
              </li>
            ))}
          </ul>
          {retired.length > 0 && (
            <>
              <h2 id="retired-h">Retired <span className="small muted num">({retired.length})</span></h2>
              <ul className="sk-area-list" aria-labelledby="retired-h">
                {retired.map((area) => (
                  <li key={area.id} className="sk-area-row is-retired">
                    <div>
                      <strong>{area.name}</strong>
                      <Usage area={area} />
                    </div>
                    <div className="sk-tools">
                      <button
                        type="button"
                        id={`sk-restore-${area.id}`}
                        className="btn btn-small"
                        disabled={busy}
                        onClick={() => act(`sk-retire-${area.id}`, `sk-restore-${area.id}`, 'PATCH', `/api/skills/manage/${area.id}`, { retired: false }, `${area.name} is back in use.`)}
                        aria-label={`Bring back ${area.name}`}
                      >
                        <RotateCcw size={15} aria-hidden="true" /> Bring back
                      </button>
                    </div>
                  </li>
                ))}
              </ul>
            </>
          )}
        </section>
        <AddForm
          busy={busy}
          onAdd={(name, description) => {
            focusAfter.current = 'sk-new-name';
            failFocus.current = 'sk-new-name';
            return run('POST', '/api/skills/manage', { name, description }, `${name} is added at the end of the list.`);
          }}
        />
      </div>
    </>
  );
}

function Usage({ area }: { area: ManagedArea }) {
  const parts = [
    `${area.ratings} rating${area.ratings === 1 ? '' : 's'}`,
    `${area.jobs} job${area.jobs === 1 ? '' : 's'}`,
    `${area.workshops} workshop${area.workshops === 1 ? '' : 's'}`,
    `${area.steps} path step${area.steps === 1 ? '' : 's'}`,
  ];
  return <div className="small muted num">{parts.join(' · ')}</div>;
}

function AreaForm({ area, busy, onSave, onCancel }: { area: ManagedArea; busy: boolean; onSave: (name: string, description: string) => Promise<boolean>; onCancel: () => void }) {
  const [name, setName] = useState(area.name);
  const [description, setDescription] = useState(area.description);
  const submit = (event: FormEvent) => {
    event.preventDefault();
    if (name.trim()) void onSave(name.trim(), description.trim());
  };
  return (
    <form className="stack" onSubmit={submit} style={{ gridColumn: '1 / -1' }}>
      <div className="field">
        <label htmlFor={`sk-name-${area.id}`}>Name</label>
        <input id={`sk-name-${area.id}`} className="input" value={name} maxLength={80} onChange={(e) => setName(e.target.value)} autoFocus />
      </div>
      <div className="field">
        <label htmlFor={`sk-desc-${area.id}`}>What it means</label>
        <input id={`sk-desc-${area.id}`} className="input" value={description} maxLength={300} onChange={(e) => setDescription(e.target.value)} />
      </div>
      <div className="row">
        <button type="submit" className="btn btn-primary btn-small" disabled={busy || !name.trim()}>{busy && <Spinner size={14} />}Save</button>
        <button type="button" className="btn btn-quiet btn-small" onClick={onCancel}>Cancel</button>
      </div>
    </form>
  );
}

function AddForm({ busy, onAdd }: { busy: boolean; onAdd: (name: string, description: string) => Promise<boolean> }) {
  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const submit = async (event: FormEvent) => {
    event.preventDefault();
    if (!name.trim()) return;
    if (await onAdd(name.trim(), description.trim())) {
      setName('');
      setDescription('');
    }
  };
  return (
    <form className="panel panel-pad stack" onSubmit={(e) => void submit(e)} aria-labelledby="add-h">
      <h2 id="add-h">Add a skill area</h2>
      <div className="field">
        <label htmlFor="sk-new-name">Name</label>
        <input id="sk-new-name" className="input" value={name} maxLength={80} onChange={(e) => setName(e.target.value)} placeholder="Creative thinking" />
      </div>
      <div className="field">
        <label htmlFor="sk-new-desc">What it means</label>
        <input id="sk-new-desc" className="input" value={description} maxLength={300} onChange={(e) => setDescription(e.target.value)} placeholder="Coming up with new ideas and trying them." />
        <span className="hint">Students see this under the name when they rate themselves.</span>
      </div>
      <div>
        <button type="submit" className="btn btn-primary" disabled={busy || !name.trim()}>
          {busy ? <Spinner size={14} /> : <Plus size={16} aria-hidden="true" />} Add skill area
        </button>
      </div>
    </form>
  );
}
