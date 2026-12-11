import { describe, expect, it } from 'vitest';
import { sessionFromSearch } from './types';

describe('the ?session= of the interview page', () => {
  it('takes a positive whole number', () => {
    expect(sessionFromSearch('?session=12')).toBe(12);
    expect(sessionFromSearch('?x=1&session=3')).toBe(3);
  });

  it('ignores everything else', () => {
    for (const bad of ['', '?session=', '?session=0', '?session=-4', '?session=1.5', '?session=1e3', '?session=0x10', '?session=%2012', '?session=12abc', '?session=abc', '?session=99999999999999999999']) {
      expect(sessionFromSearch(bad), bad).toBeNull();
    }
  });
});
