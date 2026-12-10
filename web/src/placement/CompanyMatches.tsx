// Under the company field of the placement form: employers of CPDC's list (a pick links the placement to the
// employer) and companies earlier interns sent (a pick fills the address).
import { Building2, MapPin } from 'lucide-react';
import { useEffect, useState } from 'react';
import { apiGet, useLoad } from '../api';
import type { EmployerChoice, KnownCompany } from './types';

export function CompanyMatches({
  typed,
  current,
  linked,
  onUse,
  onPickEmployer,
}: {
  typed: string;
  current: string;
  /** The company is already a pick from the employer list. */
  linked: boolean;
  onUse: (c: KnownCompany) => void;
  onPickEmployer: (e: EmployerChoice) => void;
}) {
  const [q, setQ] = useState('');
  useEffect(() => {
    const t = window.setTimeout(() => setQ(typed.trim()), 300);
    return () => window.clearTimeout(t);
  }, [typed]);
  const search = q.length >= 2;
  const employers = useLoad(`placement-employers:${search ? q : ''}`, () =>
    search ? apiGet<{ items: EmployerChoice[] }>('/api/placement/employers', { q }) : Promise.resolve({ items: [] as EmployerChoice[] }),
  );
  const found = useLoad(`companies:${search ? q : ''}`, () =>
    search ? apiGet<{ items: KnownCompany[] }>('/api/placement/companies', { q }) : Promise.resolve({ items: [] as KnownCompany[] }),
  );
  const employerItems = linked ? [] : (employers.data?.items ?? []).slice(0, 4);
  const items = (found.data?.items ?? []).filter((c) => !(c.company === typed.trim() && (c.company_address_1 ?? '') === current)).slice(0, 4);
  if (!search || (employerItems.length === 0 && items.length === 0)) return null;
  return (
    <div className="pl-matches" aria-live="polite">
      {employerItems.length > 0 && (
        <>
          <span className="hint">On CPDC's employer list. Pick one to use its name:</span>
          <ul>
            {employerItems.map((e) => (
              <li key={e.id}>
                <button type="button" className="pl-match" onClick={() => onPickEmployer(e)}>
                  <Building2 size={14} aria-hidden="true" />
                  <span>
                    <strong>{e.name}</strong>
                    <span className="muted"> {[e.industry, e.location].filter(Boolean).join(', ')}</span>
                  </span>
                </button>
              </li>
            ))}
          </ul>
        </>
      )}
      {items.length > 0 && (
        <>
          <span className="hint">Other interns went here. Use one to fill in the address:</span>
          <ul>
            {items.map((c) => (
              <li key={c.company}>
                <button type="button" className="pl-match" onClick={() => onUse(c)}>
                  <MapPin size={14} aria-hidden="true" />
                  <span>
                    <strong>{c.company}</strong>
                    <span className="muted"> {[c.company_postcode, c.company_state, c.company_country].filter(Boolean).join(', ')}</span>
                  </span>
                </button>
              </li>
            ))}
          </ul>
        </>
      )}
    </div>
  );
}
