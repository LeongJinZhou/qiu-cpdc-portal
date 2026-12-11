// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { PlacementForm } from './PlacementForm';
import type { Placement } from './types';

const { apiGet } = vi.hoisted(() => ({ apiGet: vi.fn() }));
vi.mock('../api', async () => ({ ...(await vi.importActual<object>('../api')), apiGet }));

// The student's company was stored with the list's spelling at the time; CPDC has since renamed the employer.
const placement = {
  id: 1, company: 'Fake Acme Berhad', employer_id: 7, employer_name: 'Fake Acme Group', supervisor_name: 'S',
  supervisor_email: 's@company.example', start_date: '2027-01-04', end_date: '2027-03-26', has_hr_contact: false,
  placement_submitted_at: null, company_address_1: '', business_nature: 'Information and communication',
} as unknown as Placement;
const known = (company: string) => ({
  company, business_nature: null, company_address_1: '1 Jalan Fake', company_address_2: null, company_address_3: null,
  company_postcode: '30000', company_state: 'Perak', company_country: 'Malaysia',
});

beforeEach(() => {
  apiGet.mockImplementation((path: string) =>
    Promise.resolve({ items: path === '/api/placement/companies' ? [known('Fake Acme Group'), known('Fake Acme Berhad'), known('Fake Other Co')] : [] }),
  );
});
afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

const render_ = () =>
  render(<PlacementForm placement={placement} student={{ programme: 'Bachelor of Fake Studies' }} businessNatures={['Information and communication']} csrf="t" onSaved={() => undefined} />);

describe('using a company earlier interns sent', () => {
  it('keeps the employer link when that company is the linked employer\'s own current name', async () => {
    render_();
    fireEvent.click(await screen.findByRole('button', { name: /Fake Acme Group/ }, { timeout: 2000 }));
    expect((screen.getByLabelText('Company') as HTMLInputElement).value).toBe('Fake Acme Group');
    expect(screen.getByText(/On CPDC's employer list/)).toBeTruthy();
  });

  it('keeps the employer link when that company is the placement\'s own stored company text', async () => {
    render_();
    fireEvent.click(await screen.findByRole('button', { name: /Fake Acme Berhad/ }, { timeout: 2000 }));
    expect((screen.getByLabelText('Company') as HTMLInputElement).value).toBe('Fake Acme Berhad');
    expect(screen.getByText(/On CPDC's employer list/)).toBeTruthy();
  });

  it('drops the link for a different company', async () => {
    render_();
    fireEvent.click(await screen.findByRole('button', { name: /Fake Other Co/ }, { timeout: 2000 }));
    expect((screen.getByLabelText('Company') as HTMLInputElement).value).toBe('Fake Other Co');
    expect(screen.queryByText(/On CPDC's employer list/)).toBeNull();
  });
});
