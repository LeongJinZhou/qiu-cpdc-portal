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

describe('the survey panel', () => {
  it('asks for the placement first when there is none, and shows no form', () => {
    render(<SurveyPanel me={me} mine={mine(null)} onSaved={() => undefined} />);
    expect(screen.getByText(/Send your placement details first/)).toBeTruthy();
    expect(screen.queryByRole('button', { name: /save|send|submit/i })).toBeNull();
    expect(document.querySelector('form')).toBeNull();
  });
});
