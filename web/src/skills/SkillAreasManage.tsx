// CPDC keeps the skill areas: add, rename, reorder, retire. A retired area leaves the rating form and the pickers
// but keeps every old rating. Every change is in the audit log (the server writes it).
import { ArrowDown, ArrowUp, Pencil, Plus, RotateCcw, Archive } from 'lucide-react';
import { useState, type FormEvent } from 'react';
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
    void run('PUT', '/api/skills/manage/order', { ids }, 'Order saved.');
  };

  return (
    <>
      <PageHead title="Skill areas">
        The areas students rate themselves in, that jobs ask for and that workshops and career-path steps build.
        Retire an area instead of deleting it: old ratings stay. Every change is in the audit log.
      </PageHead>
      <div className="sk-manage">
        <section className="panel panel-pad stack" aria-labelledby="areas-h">
          <h2 id="areas-h">In use <span className="small muted num">({active.length})</span></h2>
          {message && <Notice tone={message.tone}>{message.text}</Notice>}
          <ul className="sk-area-list" aria-busy={busy}>
            {active.map((area, i) => (
              <li key={area.id} className="sk-area-row">
                {editing === area.id ? (
                  <AreaForm
                    area={area}
                    busy={busy}
                    onCancel={() => setEditing(null)}
                    onSave={(name, description) => run('PUT', `/api/skills/manage/${area.id}`, { name, description }, `Renamed to ${name}.`)}
                  />
                ) : (
                  <>
                    <div>
                      <strong>{area.name}</strong>
                      {area.description && <div className="small muted">{area.description}</div>}
                      <Usage area={area} />
                    </div>
                    <div className="sk-tools">
                      <button type="button" className="btn btn-quiet btn-small" disabled={busy || i === 0} onClick={() => move(i, -1)} aria-label={`Move ${area.name} up`}>
                        <ArrowUp size={15} aria-hidden="true" />
                      </button>
                      <button type="button" className="btn btn-quiet btn-small" disabled={busy || i === active.length - 1} onClick={() => move(i, 1)} aria-label={`Move ${area.name} down`}>
                        <ArrowDown size={15} aria-hidden="true" />
                      </button>
                      <button type="button" className="btn btn-quiet btn-small" disabled={busy} onClick={() => setEditing(area.id)} aria-label={`Edit ${area.name}`}>
                        <Pencil size={15} aria-hidden="true" />
                      </button>
                      <button
                        type="button"
                        className="btn btn-small"
                        disabled={busy || active.length <= 1}
                        onClick={() => void run('PATCH', `/api/skills/manage/${area.id}`, { retired: true }, `${area.name} is retired. Its old ratings stay.`)}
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
                        className="btn btn-small"
                        disabled={busy}
                        onClick={() => void run('PATCH', `/api/skills/manage/${area.id}`, { retired: false }, `${area.name} is back in use.`)}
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
        <AddForm busy={busy} onAdd={(name, description) => run('POST', '/api/skills/manage', { name, description }, `${name} is added at the end of the list.`)} />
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
