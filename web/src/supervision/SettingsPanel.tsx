// CPDC's timing for report duty and visit emails, and the button that sends whatever is due now. Emails also go
// out by themselves when people use the portal; this button is for "right now".
import { Send, Settings2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { apiGet, apiWrite, useLoad } from '../api';
import { errorText, LoadError, Notice, SkeletonLines, Spinner } from '../ui/parts';
import { SETTING_TEXT, type SupervisionSettings } from './types';

const KEYS = Object.keys(SETTING_TEXT) as (keyof SupervisionSettings)[];

export function SettingsPanel({ csrf, onSent }: { csrf: string; onSent: () => void }) {
  const load = useLoad('supervision:settings', () => apiGet<SupervisionSettings>('/api/supervision/settings'));
  const [open, setOpen] = useState(false);
  const [sending, setSending] = useState(false);
  const [sent, setSent] = useState<{ sent: number; failed: number } | null>(null);
  const [sendError, setSendError] = useState<unknown>(null);

  const sendDue = () => {
    setSending(true);
    setSent(null);
    setSendError(null);
    apiWrite<{ sent: number; failed: number }>('POST', '/api/supervision/send-due', undefined, csrf)
      .then((r) => {
        setSent(r);
        onSent();
      }, setSendError)
      .finally(() => setSending(false));
  };

  return (
    <section className="panel panel-pad stack" aria-labelledby="su-settings-title">
      <div className="su-head">
        <h2 id="su-settings-title" className="su-h2">Emails</h2>
        <div className="row">
          <button type="button" className="btn btn-small" onClick={sendDue} disabled={sending}>
            {sending ? <Spinner /> : <Send size={15} aria-hidden="true" />} Send due emails now
          </button>
          <button type="button" className="btn btn-quiet btn-small" aria-expanded={open} aria-controls="su-settings" onClick={() => setOpen((o) => !o)}>
            <Settings2 size={15} aria-hidden="true" /> Timing
          </button>
        </div>
      </div>
      <p className="small muted">
        Report duty links, reminders and visit emails go out by themselves while people use the portal, a few at a time.
      </p>
      {sent && (
        <Notice tone={sent.failed > 0 ? 'warn' : 'ok'}>
          {sent.sent === 0 && sent.failed === 0
            ? 'Nothing is due right now.'
            : `${sent.sent} ${sent.sent === 1 ? 'email' : 'emails'} sent${sent.failed > 0 ? `, ${sent.failed} failed. The next run tries again.` : '.'}`}
        </Notice>
      )}
      {sendError !== null && <Notice tone="error">{errorText(sendError)}</Notice>}
      {/* Hidden, not removed, when closed: the form keeps the values just saved. */}
      {(open || load.data) && (
        <div id="su-settings" hidden={!open}>
          {load.error && <LoadError error={load.error} onRetry={load.reload} />}
          {!load.data && !load.error && <SkeletonLines lines={4} />}
          {/* The form keeps what was saved; the intern list reloads, as its visit dates follow the timing. */}
          {load.data && (
            <TimingForm
              initial={load.data}
              csrf={csrf}
              onSaved={() => {
                load.reload(); // fresh for the next visit to this tab; the open form keeps its own values
                onSent();
              }}
            />
          )}
        </div>
      )}
    </section>
  );
}

function TimingForm({ initial, csrf, onSaved }: { initial: SupervisionSettings; csrf: string; onSaved: () => void }) {
  const [draft, setDraft] = useState<Record<keyof SupervisionSettings, string>>(
    () => Object.fromEntries(KEYS.map((k) => [k, String(initial[k])])) as Record<keyof SupervisionSettings, string>,
  );
  const [busy, setBusy] = useState(false);
  const [saved, setSaved] = useState(false);
  const [error, setError] = useState<unknown>(null);

  const submit = (event: FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setSaved(false);
    setError(null);
    const body = Object.fromEntries(KEYS.map((k) => [k, Number(draft[k])]));
    apiWrite<SupervisionSettings>('PUT', '/api/supervision/settings', body, csrf)
      .then(() => {
        setSaved(true);
        onSaved();
      }, setError)
      .finally(() => setBusy(false));
  };

  return (
    <form className="stack" onSubmit={submit}>
      <div className="su-settings-grid">
        {KEYS.map((k) => (
          <div key={k} className="field">
            <label htmlFor={`svs-${k}`}>{SETTING_TEXT[k].label}</label>
            <input
              id={`svs-${k}`}
              className="input num"
              type="number"
              inputMode="numeric"
              step={1}
              required
              value={draft[k]}
              aria-describedby={`svs-${k}-hint`}
              onChange={(e) => setDraft((d) => ({ ...d, [k]: e.target.value }))}
            />
            <span id={`svs-${k}-hint`} className="hint">
              {SETTING_TEXT[k].hint}
            </span>
          </div>
        ))}
      </div>
      {error !== null && <Notice tone="error">{errorText(error)}</Notice>}
      {saved && <Notice tone="ok">Timing saved. It applies to the next emails.</Notice>}
      <div className="row">
        <button type="submit" className="btn btn-primary" disabled={busy}>
          {busy && <Spinner />} Save timing
        </button>
      </div>
    </form>
  );
}
