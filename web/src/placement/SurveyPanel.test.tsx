// @vitest-environment jsdom
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import type { Me } from '../auth';
import { SurveyPanel } from './PlacementPanels';
import type { MyPlacement } from './types';

afterEach(cleanup);

const me = { csrf_token: 't' } as Me;
const mine = (placement: MyPlacement['placement']): MyPlacement => ({
  student: {},
  placement,
  satisfaction: null,
  changes: [],
  business_natures: [],
  survey: { open: true, opens_on: null },
});

describe('the survey panel when the survey is closed', () => {
  const placement = { id: 1, company: 'Fake Co' } as unknown as MyPlacement['placement'];
  const closed = (opensOn: string | null): MyPlacement => ({ ...mine(placement), survey: { open: false, opens_on: opensOn } });

  it('shows the notice alone, with the date when it is known', () => {
    render(<SurveyPanel me={me} mine={closed('2027-01-16')} onSaved={() => undefined} />);
    expect(screen.getByText(/The survey opens on .*16 Jan 2027/)).toBeTruthy();
    expect(document.querySelector('form')).toBeNull();
  });

  it('shows the notice without a date, and no form, when the date is not known', () => {
    render(<SurveyPanel me={me} mine={closed(null)} onSaved={() => undefined} />);
    expect(screen.getByText(/The survey is not open yet/)).toBeTruthy();
    expect(document.querySelector('form')).toBeNull();
  });
});

describe('the survey panel', () => {
  it('asks for the placement first when there is none, and shows no form', () => {
    render(<SurveyPanel me={me} mine={mine(null)} onSaved={() => undefined} />);
    expect(screen.getByText(/Send your placement details first/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: /save|send|submit/i })).toBeNull();
    expect(document.querySelector('form')).toBeNull();
  });
});
