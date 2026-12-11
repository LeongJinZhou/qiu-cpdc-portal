// Shapes of the interview practice API (api/src/Interview).

export interface Feedback {
  score: number;
  summary: string;
  strengths: string[];
  improve: string[];
}

export interface Item {
  id: number;
  position: number;
  question: string;
  tip: string | null;
  answer: string | null;
  feedback: Feedback | null;
  answered_at: string | null;
}

export interface Session {
  id: number;
  field: string;
  started_at: string;
  items: Item[];
}

export interface SessionSummary {
  id: number;
  field: string;
  started_at: string;
  questions: number;
  answered: number;
  average: number | null;
}

/** The session id of "?session=<id>": only a positive whole number (digits only, within a safe integer). */
export function sessionFromSearch(search: string): number | null {
  const raw = new URLSearchParams(search).get('session');
  if (raw === null || !/^[0-9]+$/.test(raw)) return null;
  const id = Number(raw);
  return Number.isSafeInteger(id) && id > 0 ? id : null;
}

export interface Status {
  ready: boolean;
  used_today: number;
  daily_limit: number;
  max_chars: number;
  min_chars: number;
  fields: { field: string; questions: number }[];
}

export interface Question {
  id: number;
  field: string;
  question: string;
  tip: string | null;
  active: boolean;
  updated_at: string;
}
