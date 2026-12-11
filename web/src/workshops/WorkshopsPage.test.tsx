// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me } from '../auth';
import type { Workshop } from './types';
import { WorkshopsPage } from './WorkshopsPage';

const { apiGet } = vi.hoisted(() => ({ apiGet: vi.fn() }));
vi.mock('../api', async () => ({ ...(await vi.importActual<object>('../api')), apiGet }));

const workshop = (id: number, title: string): Workshop => ({
  id, title, description: null, starts_at: '2030-01-10T02:00:00Z', ends_at: '2030-01-10T04:00:00Z',
  starts_local: '2030-01-10T10:00', ends_local: '2030-01-10T12:00', mode: 'in_person', venue: 'Hall', online_url: null,
  capacity: 30, audience: ['student'], status: 'published', skill_areas: [], going_count: 0, waitlist_count: 0,
  spots_left: 30, started: false, ended: false, in_audience: true, my_rsvp: null,
});
const me = { csrf_token: 't', permissions: [], user: { id: 1, role: 'student' } } as unknown as Me;
const page = (items: Workshop[]) => ({ items, page: 1, per_page: 10, total: items.length });

beforeEach(() => {
  window.history.replaceState({}, '', '/workshops?open=5');
});
afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

describe('a workshop opened from another page (?open=)', () => {
  it('says so when it cannot be loaded, keeps the list, and Close removes ?open', async () => {
    apiGet.mockImplementation((path: string) =>
      path === '/api/workshops/5' ? Promise.reject(new Error('That workshop is gone.')) : Promise.resolve(page([workshop(7, 'Seven')])),
    );
    render(<WorkshopsPage me={me} />);
    expect((await screen.findByRole('alert')).textContent).toContain('Something went wrong');
    expect(await screen.findByText('Seven')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    expect(window.location.search).toBe('');
    await waitFor(() => expect(screen.queryByRole('alert')).toBeNull());
  });

  it('shows a loading state, and keeps its own card in the list until it has loaded', async () => {
    let finish: (w: Workshop) => void = () => undefined;
    apiGet.mockImplementation((path: string) =>
      path === '/api/workshops/5' ? new Promise<Workshop>((resolve) => { finish = resolve; }) : Promise.resolve(page([workshop(5, 'Five'), workshop(7, 'Seven')])),
    );
    render(<WorkshopsPage me={me} />);
    expect(await screen.findByText(/Loading the workshop you opened/)).toBeTruthy();
    expect(await screen.findAllByText('Five')).toHaveLength(1); // still in the list while the opened one loads
    finish(workshop(5, 'Five'));
    await waitFor(() => expect(screen.getByText('The workshop you opened')).toBeTruthy());
    expect(screen.getAllByText('Five')).toHaveLength(1); // now shown once, above the list
  });

  it('shows no empty notice when the opened workshop is the only one', async () => {
    apiGet.mockImplementation((path: string) =>
      Promise.resolve(path === '/api/workshops/5' ? workshop(5, 'Five') : page([workshop(5, 'Five')])),
    );
    render(<WorkshopsPage me={me} />);
    await screen.findByText('The workshop you opened');
    expect(screen.getAllByText('Five')).toHaveLength(1);
    expect(screen.queryByText('No workshops coming up')).toBeNull();
  });

  it('still says a tab is empty when it has none, even with a workshop opened above', async () => {
    apiGet.mockImplementation((path: string) =>
      Promise.resolve(path === '/api/workshops/5' ? workshop(5, 'Five') : page([])),
    );
    render(<WorkshopsPage me={me} />);
    await screen.findByText('The workshop you opened');
    expect(await screen.findByText('No workshops coming up')).toBeTruthy();
  });
});
