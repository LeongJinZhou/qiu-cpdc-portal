// Small status pieces shared by the staff page and CPDC's tracker: report duty and visit chips.
import { CalendarClock, CalendarCheck2, FileCheck2, FileClock } from 'lucide-react';
import { dayLabel } from '../logbook/types';
import { dateLabel } from '../profile/types';
import { visitTone, type ReportDutyState, type VisitState } from './types';

const TONE_CLASS = { ok: 'badge badge-ok', warn: 'badge badge-warn', red: 'badge badge-red', plain: 'badge' } as const;

export function ReportDutyChip({ state }: { state: ReportDutyState }) {
  if (state.signed_at && state.reported_on) {
    return (
      <span className={TONE_CLASS.ok}>
        <FileCheck2 size={14} aria-hidden="true" /> Reported {dayLabel(state.reported_on)}
      </span>
    );
  }
  return (
    <span className={state.emails > 0 ? TONE_CLASS.warn : TONE_CLASS.plain}>
      <FileClock size={14} aria-hidden="true" />{' '}
      {state.emails > 0 ? `Report duty not signed, ${state.emails} ${state.emails === 1 ? 'email' : 'emails'} sent` : 'Report duty not sent yet'}
    </span>
  );
}

export function VisitChip({ state, dueOn, visitedAt }: { state: VisitState; dueOn: string; visitedAt?: string | null }) {
  const Icon = state === 'done' ? CalendarCheck2 : CalendarClock;
  const text =
    state === 'done'
      ? `Visited${visitedAt ? ` ${dateLabel(visitedAt)}` : ''}`
      : state === 'overdue'
        ? `Visit overdue since ${dayLabel(dueOn)}`
        : `Visit by ${dayLabel(dueOn)}`;
  return (
    <span className={TONE_CLASS[visitTone(state)]}>
      <Icon size={14} aria-hidden="true" /> {text}
    </span>
  );
}
