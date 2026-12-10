import { describe, expect, it } from 'vitest';
import { statusOutcome } from './types';

describe('what CPDC is told after a status change', () => {
  it('names the new status and the email', () => {
    expect(statusOutcome('shortlisted', { changed: true, placement: 'none', emailed: true })).toBe(
      'Status set to Shortlisted. The applicant was emailed.',
    );
  });

  it('says plainly when the email could not go', () => {
    const text = statusOutcome('reviewing', { changed: true, placement: 'none', emailed: false });
    expect(text).toContain('could not be emailed');
  });

  it('says nothing about email when the status did not change', () => {
    expect(statusOutcome('reviewing', { changed: false, placement: 'none', emailed: false })).toBe('Status set to Being reviewed.');
  });

  it('tells CPDC about the draft placement a hire made, or why none was made', () => {
    expect(statusOutcome('hired', { changed: true, placement: 'created', emailed: true })).toContain('draft placement was started');
    expect(statusOutcome('hired', { changed: true, placement: 'exists', emailed: true })).toContain('already has an internship');
  });
});
