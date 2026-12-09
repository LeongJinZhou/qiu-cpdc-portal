// Report duty form, university supervisor visits and CPDC's supervision tracker, as api/src/Supervision returns them.

export type VisitState = 'done' | 'overdue' | 'due' | 'later';
export type VisitMode = 'in_person' | 'online' | 'phone';
export type StudentStatus = 'on_track' | 'needs_support' | 'at_risk';
export type Stage = 'no_supervisor' | 'report_waiting' | 'report_signed' | 'visit_due' | 'visit_overdue' | 'visit_done';

export interface ReportDutyState {
  signed_at: string | null;
  reported_on: string | null;
  /** How many report duty emails went to the industry supervisor. */
  emails: number;
  last_sent: string | null;
}

export interface Visit {
  visit_mode: VisitMode;
  met_with: string;
  student_status: StudentStatus;
  industry_feedback: string;
  notes: string | null;
  follow_up: boolean;
  visited_at: string;
  visitor_name: string;
}

/** One intern as CPDC and their university supervisor see them. */
export interface SupervisedIntern {
  internship_id: number;
  student_id: number;
  student_name: string;
  matric_no: string | null;
  faculty: string | null;
  programme: string | null;
  picture_url: string | null;
  linkedin_url: string | null;
  company: string;
  company_address: string;
  start_date: string;
  end_date: string;
  batch_month: number | null;
  batch_year: number | null;
  placement_submitted: boolean;
  industry_supervisor: { name: string; email: string; phone: string | null };
  uni_supervisor: { id: number; name: string; email: string | null; department: string | null } | null;
  report_duty: ReportDutyState;
  visit_due_on: string;
  visit_state: VisitState;
  visit: Visit | null;
}

/** What a student sees of their own supervision (GET /api/placement, "supervision"). */
export interface MySupervision {
  uni_supervisor: { name: string; email: string | null; department: string | null } | null;
  report_duty: ReportDutyState;
  visit_due_on: string;
  visit_state: VisitState;
  visited_at: string | null;
}

/** The industry supervisor's page before signing (GET /api/report-duty/{token}). */
export interface ReportDutyView {
  student_name: string;
  student_matric: string | null;
  programme: string | null;
  faculty: string | null;
  company: string;
  organisation_address: string;
  supervisor_name: string;
  supervisor_email: string;
  supervisor_phone: string | null;
  duties: string | null;
  start_date: string;
  today: string;
  expires_at: string;
}

/** The signed form (GET /api/internships/{id}/report-duty). */
export interface SignedReportDuty {
  internship_id: number;
  student_name: string;
  student_matric: string | null;
  programme: string | null;
  supervisor_name: string;
  supervisor_designation: string;
  supervisor_phone: string;
  supervisor_fax: string | null;
  supervisor_email: string;
  organisation_name: string;
  organisation_address: string;
  duties: string;
  reported_on: string;
  signed_at: string;
  signature: string;
  signature_sha256: string;
}

export interface StaffMember {
  id: number;
  display_name: string;
  email: string | null;
  department: string | null;
  job_title: string | null;
  picture_url: string | null;
  supervising: number;
}

export interface SupervisionSettings {
  report_duty_offset_days: number;
  report_duty_link_days: number;
  report_duty_resend_days: number;
  report_duty_max_emails: number;
  visit_offset_days: number;
  visit_reminder_days_before: number;
}

export const VISIT_MODE_LABEL: Record<VisitMode, string> = {
  in_person: 'In person, at the company',
  online: 'Video call',
  phone: 'Phone call',
};

export const STUDENT_STATUS_LABEL: Record<StudentStatus, string> = {
  on_track: 'On track',
  needs_support: 'Needs some support',
  at_risk: 'At risk',
};

export const STAGE_LABEL: Record<Stage, string> = {
  no_supervisor: 'No university supervisor',
  report_waiting: 'Report duty not signed',
  report_signed: 'Report duty signed',
  visit_due: 'Visit due soon',
  visit_overdue: 'Visit overdue',
  visit_done: 'Visit done',
};

/** CPDC's adjustable days, with the words around each number. */
export const SETTING_TEXT: Record<keyof SupervisionSettings, { label: string; hint: string }> = {
  report_duty_offset_days: {
    label: 'Report duty email, days after the start date',
    hint: '0 sends it on the first day at work, when the supervisor can sign.',
  },
  report_duty_link_days: { label: 'Report duty link works for (days)', hint: 'Each new email has a new link.' },
  report_duty_resend_days: { label: 'Remind the industry supervisor every (days)', hint: 'Until the form is signed.' },
  report_duty_max_emails: { label: 'Report duty emails at most', hint: 'Per industry supervisor, reminders included.' },
  visit_offset_days: { label: 'Visit due, days after the start date', hint: 'The university supervisor meets the industry supervisor by then.' },
  visit_reminder_days_before: { label: 'Remind the university supervisor (days before)', hint: 'One more reminder goes if the visit is late.' },
};

/** A server time (UTC "YYYY-MM-DD HH:MM:SS") as Malaysia date and time: "15 Jan 2027, 4:05 pm". */
export function stampLabel(value: string): string {
  const date = new Date(value.replace(' ', 'T') + 'Z');
  return Number.isNaN(date.getTime())
    ? value
    : date.toLocaleString('en-MY', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
        timeZone: 'Asia/Kuala_Lumpur',
      });
}

/** "Visit by 18 Jan 2027" and its tone, for a chip. */
export function visitTone(state: VisitState): 'ok' | 'warn' | 'red' | 'plain' {
  return state === 'done' ? 'ok' : state === 'overdue' ? 'red' : state === 'due' ? 'warn' : 'plain';
}
