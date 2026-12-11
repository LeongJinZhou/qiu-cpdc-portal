// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me } from '../auth';
import { JobView } from './JobView';

const { apiGet } = vi.hoisted(() => ({ apiGet: vi.fn() }));
vi.mock('../api', async () => ({ ...(await vi.importActual<object>('../api')), apiGet }));

const job = {
  id: 9, title: 'Data Intern', job_type: 'internship', location: 'Ipoh', closing_date: '2030-12-31', open: true,
  description: 'D', employer: { id: 1, name: 'Fake Co', industry: null, website: null, location: null, about: null },
  skills: [], my_application: null, specializations: [], vacancy_count: null, duration_months: null,
  salary_min: null, salary_max: null, pay_frequency: null, min_qualification: null, work_experience: null,
  other_requirements: null, benefits: null, country: null, state: null, contact_email: null, attachment_name: null,
};
const me = { csrf_token: 't', permissions: [], user: { id: 1, role: 'student' } } as unknown as Me;

function show(savedAt: string | null) {
  apiGet.mockImplementation((path: string) => Promise.resolve(path === '/api/cv' ? { saved_at: savedAt } : job));
  return render(<JobView id={9} me={me} onBack={() => undefined} onApplied={() => undefined} go={() => undefined} />);
}

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

describe('applying with the CV builder CV', () => {
  it('is switched off with a hint and a new-tab link when no CV was saved, and the note stays', async () => {
    show(null);
    const portal = (await screen.findByLabelText(/Use my CV from the CV builder/)) as HTMLInputElement;
    await screen.findByText(/You have not saved a CV yet/);
    expect(portal.disabled).toBe(true);
    expect(portal.checked).toBe(false);
    const link = screen.getByRole('link', { name: /Open the CV builder in a new tab/ });
    expect(link.getAttribute('target')).toBe('_blank');
    expect(link.getAttribute('rel')).toContain('noopener');
    const note = screen.getByLabelText('Note to CPDC') as HTMLTextAreaElement;
    fireEvent.change(note, { target: { value: 'I can start in March.' } });
    expect(note.value).toBe('I can start in March.');
  });

  it('is the default when a CV was saved', async () => {
    show('2026-12-01T00:00:00Z');
    const portal = (await screen.findByLabelText(/Use my CV from the CV builder/)) as HTMLInputElement;
    await vi.waitFor(() => expect(portal.checked).toBe(true));
    expect(portal.disabled).toBe(false);
  });
});
