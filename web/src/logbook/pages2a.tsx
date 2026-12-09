// Pages of slice 2a by path, so App.tsx needs only two marked lines. Permission checks here are for looks; the API
// refuses on its own.
import type { ReactNode } from 'react';
import { can, type Me } from '../auth';
import { AssessmentAdminList, AssessmentEditorPage } from '../assessment/AssessmentBuilder';
import { AssessmentList, TakeAssessment } from '../assessment/AssessmentsPage';
import { AssessmentInsightsPage } from '../assessment/AssessmentInsights'; // slice B
import { OwnReportPage } from '../assessment/AttemptReport'; // slice B
import { MyProject } from '../showcase/MyProject';
import { ProjectPage, TalentFeed } from '../showcase/TalentFeed';
import { InternDetailPage, InternTracker } from './InternTracker';
import { LogbookPage } from './LogbookPage';
import { MySupervision } from '../supervision/MySupervision';
import { ReportDutyPrint } from '../supervision/ReportDutyPrint';
import { ReportDutySign } from '../supervision/ReportDutySign';
import { SupervisorReview } from './SupervisorReview';

/** The supervisor's review page: open to anyone holding a link. */
export function publicPage2a(path: string): ReactNode | null {
  const token = /^\/review\/([A-Za-z0-9_-]{43})$/.exec(path)?.[1];
  if (token) return <SupervisorReview token={token} />;
  const signToken = /^\/report-duty\/([A-Za-z0-9_-]{43})$/.exec(path)?.[1];
  return signToken ? <ReportDutySign token={signToken} /> : null;
}

/** A signed-in page of slice 2a and the nav item it belongs to, or null for any other path. */
export function signedInPage2a(path: string, me: Me, go: (to: string) => void): { nav: string; element: ReactNode } | null {
  const [, base = '', rest] = /^\/([a-z-]+)(?:\/([0-9]+|new))?$/.exec(path) ?? [];
  const id = rest && rest !== 'new' ? Number(rest) : null;
  const page = (permission: string, element: ReactNode) => (can(me, permission) ? { nav: `/${base}`, element } : null);

  switch (base) {
    case 'logbook':
      return rest ? null : page('logbook.own', <LogbookPage me={me} />);
    case 'internships':
      return page('logbook.track', id ? <InternDetailPage key={id} id={id} go={go} /> : rest ? null : <InternTracker me={me} go={go} />);
    case 'my-project':
      return rest ? null : page('showcase.own', <MyProject me={me} />);
    case 'showcase':
      return page('showcase.browse', id ? <ProjectPage key={id} id={id} go={go} /> : rest ? null : <TalentFeed go={go} />);
    case 'assessments':
      return page('assessment.take', id ? <TakeAssessment key={id} id={id} me={me} go={go} /> : rest ? null : <AssessmentList go={go} />);
    // slice B: a taker's printable report, and CPDC's results and reflections of one assessment
    case 'assessment-report':
      return id && can(me, 'assessment.take') ? { nav: '/assessments', element: <OwnReportPage key={id} id={id} go={go} /> } : null;
    case 'assessment-insights':
      return id && can(me, 'assessment.manage') ? { nav: '/assessment-builder', element: <AssessmentInsightsPage key={id} id={id} go={go} /> } : null;
    // A university supervisor's interns, and the signed report duty form (the API decides who may read it).
    case 'supervision':
      return rest ? null : page('placement.supervise', <MySupervision me={me} go={go} />);
    case 'report-duty-form': {
      if (!id) return null;
      const nav = can(me, 'placement.manage') ? '/internships' : can(me, 'placement.supervise') ? '/supervision' : '/logbook';
      return { nav, element: <ReportDutyPrint key={id} id={id} /> };
    }
    case 'assessment-builder':
      return page(
        'assessment.manage',
        rest ? <AssessmentEditorPage key={rest} id={id} me={me} go={go} /> : <AssessmentAdminList go={go} />,
      );
    default:
      return null;
  }
}
