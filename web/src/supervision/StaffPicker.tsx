// Search QIU staff who have signed in to the portal and pick one as university supervisor. Names come from the
// Google directory at sign-in, so they match the university's records.
import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { apiGet, useLoad } from '../api';
import { Avatar, LoadError, Spinner } from '../ui/parts';
import type { StaffMember } from './types';

export function StaffPicker({ value, onPick }: { value: StaffMember | null; onPick: (s: StaffMember) => void }) {
  const [typed, setTyped] = useState('');
  const [q, setQ] = useState('');
  // Ask the server once typing pauses, not on every key.
  useEffect(() => {
    const t = window.setTimeout(() => setQ(typed.trim()), 250);
    return () => window.clearTimeout(t);
  }, [typed]);
  const list = useLoad(`staff:${q}`, () => apiGet<{ items: StaffMember[] }>('/api/supervision/staff', { q }), 'staff');

  return (
    <div className="sp stack">
      <div className="field">
        <label htmlFor="sp-q">Find a university supervisor</label>
        <div className="sp-search">
          <Search size={16} aria-hidden="true" />
          <input
            id="sp-q"
            className="input"
            placeholder="Name, email or department"
            value={typed}
            autoComplete="off"
            aria-controls="sp-list"
            onChange={(e) => setTyped(e.target.value)}
          />
          {list.loading && <Spinner />}
        </div>
        <span className="hint">Only staff who have signed in to the portal at least once are listed.</span>
      </div>
      {list.error && <LoadError error={list.error} onRetry={list.reload} />}
      <ul id="sp-list" className="sp-list" aria-label="Staff" aria-busy={list.loading}>
        {list.data?.items.length === 0 && <li className="small muted sp-none">No staff match. Ask them to sign in to the portal once.</li>}
        {list.data?.items.map((s) => (
          <li key={s.id}>
            <button type="button" className="sp-item" aria-pressed={value?.id === s.id} onClick={() => onPick(s)}>
              <Avatar name={s.display_name} src={s.picture_url} size={32} />
              <span className="sp-who">
                <strong>{s.display_name}</strong>
                <span className="small muted">{[s.job_title, s.department].filter(Boolean).join(', ') || s.email}</span>
              </span>
              <span className="small muted num sp-count">
                {s.supervising} {s.supervising === 1 ? 'intern' : 'interns'}
              </span>
            </button>
          </li>
        ))}
      </ul>
    </div>
  );
}
