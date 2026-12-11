// CPDC ticks the skill areas a workshop or a career-path step builds. Areas in use come from the server; one the item
// already has but CPDC has since retired stays in the list (marked), so saving does not drop it by accident.
import { apiGet, useLoad } from '../api';
import type { SkillArea } from './types';
import './skills.css';

/** The most skill areas one workshop or career-path step may have (the server refuses more). */
export const MAX_AREAS = 50;

export function SkillAreaPicker({
  idPrefix,
  legend,
  selected,
  current = [],
  onChange,
}: {
  idPrefix: string;
  legend: string;
  selected: number[];
  /** The areas the item has now (from the server), so a retired one can still be shown. */
  current?: { id: number; name: string }[];
  onChange: (ids: number[]) => void;
}) {
  const load = useLoad('skill-areas', () => apiGet<{ areas: SkillArea[] }>('/api/skills/areas'));
  const active = load.data?.areas ?? [];
  const retired = current.filter((c) => !active.some((a) => a.id === c.id));
  const full = selected.length >= MAX_AREAS;

  if (load.error) {
    return <p className="small muted" role="alert">The skill areas could not load. {' '}<button type="button" className="link-button" onClick={load.reload}>Try again</button></p>;
  }
  return (
    <fieldset className="sk-picker">
      <legend className="label">{legend}</legend>
      {!load.data ? <span className="small muted">Loading skill areas...</span> : (
        <ul className="sk-chips">
          {[...active.map((a) => ({ ...a, retired: false })), ...retired.map((r) => ({ ...r, description: '', retired: true }))].map((area) => (
            <li key={area.id}>
              <label className="sk-chip" htmlFor={`${idPrefix}-${area.id}`}>
                <input
                  id={`${idPrefix}-${area.id}`}
                  type="checkbox"
                  checked={selected.includes(area.id)}
                  disabled={full && !selected.includes(area.id)}
                  onChange={(e) => onChange(e.target.checked ? [...selected, area.id] : selected.filter((id) => id !== area.id))}
                />
                <span>{area.name}{area.retired ? ' (retired)' : ''}</span>
              </label>
            </li>
          ))}
        </ul>
      )}
      {full && <p className="small muted">You can choose at most {MAX_AREAS} skill areas. Untick one to choose another.</p>}
    </fieldset>
  );
}

/** Small read-only list of the areas an item builds. */
export function SkillAreaTags({ areas }: { areas: { id: number; name: string }[] }) {
  if (areas.length === 0) return null;
  return (
    <ul className="sk-tags" aria-label="Builds these skills">
      {areas.map((a) => <li key={a.id}>{a.name}</li>)}
    </ul>
  );
}
