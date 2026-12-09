// What a student sees of their own supervision: their university supervisor, the report duty form their industry
// supervisor signs on the first day, and the supervisors' meeting about two weeks in.
import { FileText, GraduationCap } from 'lucide-react';
import type { MouseEvent } from 'react';
import { dayLabel } from '../logbook/types';
import { ReportDutyChip, VisitChip } from './chips';
import { stampLabel, type MySupervision } from './types';
import './supervision.css';

export function StudentSupervision({ supervision: s, internshipId, startDate, go }: { supervision: MySupervision; internshipId: number; startDate: string; go?: (to: string) => void }) {
  const open = (event: MouseEvent<HTMLAnchorElement>) => {
    if (!go) return;
    event.preventDefault();
    go(`/report-duty-form/${internshipId}`);
  };
  const rd = s.report_duty;
  return (
    <section className="panel panel-pad stack" aria-labelledby="su-mine">
      <h2 id="su-mine" className="su-h2">Supervision</h2>
      <dl className="su-facts small">
        <div>
          <dt>University supervisor</dt>
          <dd>
            {s.uni_supervisor ? (
              <span className="su-contact">
                <strong>
                  <GraduationCap size={14} aria-hidden="true" /> {s.uni_supervisor.name}
                </strong>
                {s.uni_supervisor.email && <a href={`mailto:${s.uni_supervisor.email}`}>{s.uni_supervisor.email}</a>}
              </span>
            ) : (
              <span className="muted">CPDC assigns one soon. You get an email.</span>
            )}
          </dd>
        </div>
        <div>
          <dt>Report duty form</dt>
          <dd className="su-contact">
            <ReportDutyChip state={rd} />
            <span className="muted">
              {rd.signed_at
                ? `Signed by your industry supervisor ${stampLabel(rd.signed_at)}.`
                : rd.last_sent
                  ? `Sent to your industry supervisor ${stampLabel(rd.last_sent)}. Remind them to sign it.`
                  : `Goes to your industry supervisor by email on ${dayLabel(startDate)}.`}
            </span>
            {rd.signed_at && (
              <a href={`/report-duty-form/${internshipId}`} onClick={open}>
                <FileText size={14} aria-hidden="true" /> View or print the form
              </a>
            )}
          </dd>
        </div>
        <div>
          <dt>Supervisors meet</dt>
          <dd className="su-contact">
            {s.uni_supervisor ? <VisitChip state={s.visit_state} dueOn={s.visit_due_on} visitedAt={s.visited_at} /> : <span className="muted">After a supervisor is assigned.</span>}
            <span className="muted">Your university supervisor talks with your industry supervisor about how you are doing.</span>
          </dd>
        </div>
      </dl>
    </section>
  );
}
