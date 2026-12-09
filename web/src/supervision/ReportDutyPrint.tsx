// The signed report duty notification as an A4 sheet, laid out like the paper form: for the student, their
// university supervisor and CPDC to read, print or save as PDF. Text only: nothing typed is rendered as HTML.
import { ArrowLeft, Printer } from 'lucide-react';
import { useEffect } from 'react';
import { apiGet, useLoad } from '../api';
import { dayLabel } from '../logbook/types';
import { LoadError, SkeletonLines } from '../ui/parts';
import { stampLabel, type SignedReportDuty } from './types';
import './supervision.css';

export function ReportDutyPrint({ id }: { id: number }) {
  const load = useLoad(`report-duty-form:${id}`, () => apiGet<SignedReportDuty>(`/api/internships/${id}/report-duty`));
  useEffect(() => {
    document.body.classList.add('rd-print-page');
    return () => document.body.classList.remove('rd-print-page');
  }, []);

  return (
    <div className="rd-print">
      <div className="rd-print-bar">
        <button type="button" className="btn btn-quiet btn-small" onClick={() => window.history.back()}>
          <ArrowLeft size={16} aria-hidden="true" /> Back
        </button>
        <button type="button" className="btn btn-primary" onClick={() => window.print()} disabled={!load.data}>
          <Printer size={17} aria-hidden="true" /> Print or save as PDF
        </button>
      </div>
      {load.error && (
        <>
          <h1 className="visually-hidden">Report duty notification</h1>
          <LoadError error={load.error} onRetry={load.reload} />
        </>
      )}
      {!load.data && !load.error && <SkeletonLines lines={10} />}
      {load.data && <Sheet form={load.data} />}
    </div>
  );
}

function Sheet({ form }: { form: SignedReportDuty }) {
  return (
    <article className="rd-sheet">
      <header className="rd-sheet-head">
        <img src="/brand/qiu-logo-horizontal-dark.png" alt="Quest International University" />
        <div>
          <h1>Report duty notification</h1>
          <p>Career and Professional Development Centre, industrial training</p>
        </div>
      </header>

      <section aria-labelledby="rds-a">
        <h2 id="rds-a">Part A. Student</h2>
        <table className="rd-sheet-table">
          <tbody>
            <Row label="Name of student" value={form.student_name} />
            <Row label="Student number" value={form.student_matric ?? 'Not on record'} />
            <Row label="Programme" value={form.programme ?? 'Not given'} />
          </tbody>
        </table>
      </section>

      <section aria-labelledby="rds-b">
        <h2 id="rds-b">Part B. Organisation and industry supervisor</h2>
        <table className="rd-sheet-table">
          <tbody>
            <Row label="Name of organisation" value={form.organisation_name} />
            <Row label="Address" value={form.organisation_address || 'Not given'} />
            <Row label="Name of supervisor" value={form.supervisor_name} />
            <Row label="Designation" value={form.supervisor_designation} />
            <Row label="Telephone" value={form.supervisor_phone} />
            <Row label="Fax" value={form.supervisor_fax ?? '-'} />
            <Row label="Email" value={form.supervisor_email} />
            <Row label="Duties of the student" value={form.duties} />
          </tbody>
        </table>
      </section>

      <section aria-labelledby="rds-c" className="rd-sheet-confirm">
        <h2 id="rds-c">Part C. Confirmation</h2>
        <p>
          This is to confirm that the student named above reported for duty at {form.organisation_name} on{' '}
          <strong>{dayLabel(form.reported_on)}</strong>.
        </p>
        <div className="rd-sheet-sign">
          <div>
            <img src={form.signature} alt={`Signature of ${form.supervisor_name}`} />
            <p className="rd-sheet-signer">
              {form.supervisor_name}
              <br />
              {form.supervisor_designation}, {form.organisation_name}
            </p>
          </div>
          <dl>
            <div>
              <dt>Signed</dt>
              <dd>{stampLabel(form.signed_at)}</dd>
            </div>
            <div>
              <dt>Reported for duty</dt>
              <dd>{dayLabel(form.reported_on)}</dd>
            </div>
          </dl>
        </div>
      </section>

      <footer className="rd-sheet-foot">
        Signed online through the QIU career portal from a single-use link sent to {form.supervisor_email}. The date
        and time were recorded by the portal. Signature fingerprint {form.signature_sha256.slice(0, 16)}.
      </footer>
    </article>
  );
}

function Row({ label, value }: { label: string; value: string }) {
  return (
    <tr>
      <th scope="row">{label}</th>
      <td>{value}</td>
    </tr>
  );
}
