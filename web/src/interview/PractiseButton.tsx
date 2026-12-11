// "Practise for this interview": starts an interview session for a job the person applied for. The server checks the
// application is theirs and sets the session's field to the job's title and type, then the Interview page opens it.
import { MessagesSquare } from 'lucide-react';
import { useState } from 'react';
import { apiWrite } from '../api';
import { Notice, Spinner, errorText } from '../ui/parts';
import type { Session } from './types';

export function PractiseButton({
  applicationId,
  jobTitle,
  csrf,
  go,
  small = true,
}: {
  applicationId: number;
  jobTitle: string;
  csrf: string;
  go: (to: string) => void;
  small?: boolean;
}) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function start() {
    setBusy(true);
    setError(null);
    try {
      const session = await apiWrite<Session>('POST', `/api/applications/${applicationId}/practise`, {}, csrf);
      go(`/interview?session=${session.id}`);
    } catch (failure) {
      setError(errorText(failure));
      setBusy(false);
    }
  }

  return (
    <span className="stack" style={{ gap: 6, alignItems: 'flex-start' }}>
      <button type="button" className={`btn${small ? ' btn-small' : ''}`} disabled={busy} onClick={() => void start()} aria-label={`Practise for this interview: ${jobTitle}`}>
        {busy ? <Spinner size={14} /> : <MessagesSquare size={15} aria-hidden="true" />} Practise for this interview
      </button>
      {error && <Notice tone="error">{error}</Notice>}
    </span>
  );
}
