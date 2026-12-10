// The heading of a printed report: shown only on paper (print.css). The date is the Malaysia date.
import './print.css';

export function printedOn(now: Date = new Date()): string {
  return now.toLocaleDateString('en-MY', { timeZone: 'Asia/Kuala_Lumpur', day: 'numeric', month: 'long', year: 'numeric' });
}

export function PrintHeader({ title, detail }: { title: string; detail?: string }) {
  return (
    <div className="print-only">
      <strong>QIU Career Portal</strong>
      <h1>{title}</h1>
      <p>{detail ? `${detail}. ` : ''}Printed {printedOn()}. For CPDC use only.</p>
    </div>
  );
}

export function PrintButton({ label }: { label: string }) {
  return (
    <button type="button" className="btn no-print" onClick={() => window.print()}>
      {label}
    </button>
  );
}
