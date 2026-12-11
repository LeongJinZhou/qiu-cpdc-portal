// The CV sent with one application: a read-only copy as it was when the student applied, in the CV builder's own
// print layout. The student opens it from My applications, CPDC from the applicant. Print or save as PDF.
import { ArrowLeft, Printer } from 'lucide-react';
import { useEffect } from 'react';
import { apiGet, useLoad } from '../api';
import { CvPreview } from '../cv/CvPreview';
import { withDefaults, type CvContent, type CvProfile } from '../cv/types';
import { dateLabel } from '../profile/types';
import { PageHead } from '../shell/Shell';
import { LoadError, SkeletonLines } from '../ui/parts';
import '../cv/cv.css';
import './jobs.css';

interface CvView {
  application_id: number;
  job_title: string;
  captured_at: string;
  profile: CvProfile;
  cv: CvContent;
}

export function ApplicationCv({ id, back, go }: { id: number; back: string; go: (to: string) => void }) {
  const load = useLoad(`application-cv:${id}`, () => apiGet<CvView>(`/api/applications/${id}/cv-view`));
  // The print styles of the CV builder show only the sheet while this class is on the page.
  useEffect(() => {
    document.body.classList.add('cv-page');
    return () => document.body.classList.remove('cv-page');
  }, []);

  const backButton = (
    <button type="button" className="btn btn-quiet" onClick={() => go(back)}>
      <ArrowLeft size={16} aria-hidden="true" /> Back
    </button>
  );
  if (load.error && !load.data) {
    return (
      <>
        <PageHead title="CV sent with an application" actions={backButton} />
        <LoadError error={load.error} onRetry={load.reload} />
      </>
    );
  }
  if (!load.data) return <SkeletonLines lines={6} />;
  const { profile, cv, captured_at: capturedAt } = load.data;
  return (
    <div className="application-cv">
      <PageHead
        title={`CV sent for ${load.data.job_title}`}
        actions={
          <>
            {backButton}
            <button type="button" className="btn" onClick={() => window.print()}>
              <Printer size={17} aria-hidden="true" /> Print or save as PDF
            </button>
          </>
        }
      >
        A read-only copy of the CV builder CV as it was on {dateLabel(capturedAt.slice(0, 19).replace('T', ' '))}, when the application was sent.
      </PageHead>
      <div className="cv-paper">
        <CvPreview profile={profile} cv={withDefaults(cv)} />
      </div>
    </div>
  );
}
