// @vitest-environment jsdom
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me } from '../auth';
import { MyApplications } from './MyApplications';

const { apiGet } = vi.hoisted(() => ({ apiGet: vi.fn() }));
vi.mock('../api', async () => ({ ...(await vi.importActual<object>('../api')), apiGet }));

const me = { csrf_token: 't', permissions: [], user: { id: 1, role: 'student' } } as unknown as Me;
const item = {
  id: 3, job_id: 9, title: 'Data Intern', employer_name: 'Fake Co', job_type: 'internship', status: 'submitted',
  status_changed_at: '2026-12-11T01:00:00Z', created_at: '2026-12-11T01:00:00Z', closing_date: '2030-12-31',
  has_portal_cv: true, cv_name: null, note: null,
};

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

describe('My applications', () => {
  it('names the CV button after the job and keeps its visible text inside the name', async () => {
    apiGet.mockResolvedValue({ items: [item] });
    render(<MyApplications me={me} onOpen={() => undefined} go={() => undefined} />);
    const button = await screen.findByRole('button', { name: 'View CV for Data Intern' });
    expect(button.textContent).toContain('View CV');
  });

  it('drops "since <date>" when the status never moved after the application day', async () => {
    apiGet.mockResolvedValue({ items: [item, { ...item, id: 4, title: 'Later', status: 'reviewing', status_changed_at: '2026-12-20T01:00:00Z' }] });
    render(<MyApplications me={me} onOpen={() => undefined} go={() => undefined} />);
    await screen.findByText('Later');
    expect(screen.getAllByText(/^since /)).toHaveLength(1);
  });
});
