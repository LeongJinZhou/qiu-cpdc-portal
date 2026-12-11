import { describe, expect, it } from 'vitest';
import { workshopFromSearch } from './types';

describe('?open= of the workshops page', () => {
  it('takes a positive whole number only', () => {
    expect(workshopFromSearch('?open=7')).toBe(7);
    for (const bad of ['', '?open=', '?open=0', '?open=-1', '?open=2.5', '?open=abc', '?open=1e2', '?open=99999999999999999999']) {
      expect(workshopFromSearch(bad), bad).toBeNull();
    }
  });
});
