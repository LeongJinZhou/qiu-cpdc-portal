// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { LinkEmployer } from './LinkEmployer';

const { apiGet, apiWrite } = vi.hoisted(() => ({ apiGet: vi.fn(), apiWrite: vi.fn() }));

vi.mock('../api', async () => ({ ...(await vi.importActual<object>('../api')), apiGet, apiWrite }));

beforeEach(() => {
  apiGet.mockImplementation((path: string) =>
    Promise.resolve(
      path.endsWith('/unlinked')
        ? { items: [{ company: 'Zed Trading', internships: 2 }] }
        : { items: [{ id: 7, name: 'Fake Zed Berhad', industry: null, location: null }] },
    ),
  );
  apiWrite.mockResolvedValue({ linked: 2 });
});

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

describe('Link to employer', () => {
  it('never links when Enter is pressed in a filter', async () => {
    render(<LinkEmployer csrf="t" onLinked={() => undefined} />);
    for (const label of ['Find a name', 'Find an employer']) {
      const filter = screen.getByLabelText(label);
      // fireEvent returns false when the key's default action (submitting the form) was prevented.
      expect(fireEvent.keyDown(filter, { key: 'Enter' })).toBe(false);
    }
    await screen.findByText('Zed Trading');
    expect(apiWrite).not.toHaveBeenCalled();
  });

  it('forgets the chosen employer as well as the names after a successful link', async () => {
    render(<LinkEmployer csrf="t" onLinked={() => undefined} />);
    fireEvent.click(await screen.findByLabelText(/Zed Trading/));
    fireEvent.click(await screen.findByLabelText(/Fake Zed Berhad/));
    const button = screen.getByRole('button', { name: /Link 1 name to Fake Zed Berhad/ });
    fireEvent.click(button);

    await screen.findByText(/now linked to Fake Zed Berhad/);
    expect(apiWrite).toHaveBeenCalledTimes(1);
    await waitFor(() => expect(screen.getByRole('button', { name: /^Link names$/ })).toHaveProperty('disabled', true));
    expect((await screen.findByLabelText(/Fake Zed Berhad/) as HTMLInputElement).checked).toBe(false);
  });
});
