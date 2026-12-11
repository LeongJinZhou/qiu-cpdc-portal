// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me } from '../auth';
import { SkillAreasManage } from './SkillAreasManage';
import type { ManagedArea } from './types';

const { apiGet, apiWrite } = vi.hoisted(() => ({ apiGet: vi.fn(), apiWrite: vi.fn() }));
vi.mock('../api', async () => ({ ...(await vi.importActual<object>('../api')), apiGet, apiWrite }));

const area = (id: number, name: string, retired = false): ManagedArea =>
  ({ id, name, description: '', retired, ratings: 0, jobs: 0, workshops: 0, steps: 0 }) as ManagedArea;
const me = { csrf_token: 't' } as Me;
const start = [area(1, 'One'), area(2, 'Two'), area(3, 'Three')];

beforeEach(() => {
  apiGet.mockResolvedValue({ items: start });
});
afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

describe('skill areas keep keyboard focus', () => {
  it('stays on the arrow of the moved row, and says so in a polite live region', async () => {
    apiWrite.mockResolvedValue({ items: [start[1], start[0], start[2]] });
    render(<SkillAreasManage me={me} />);
    fireEvent.click(await screen.findByRole('button', { name: 'Move One down' }));
    await waitFor(() => expect(document.activeElement?.id).toBe('sk-down-1'));
    expect(screen.getByRole('status').textContent).toBe('One moved down.');
    expect(screen.getByRole('status').getAttribute('aria-live')).toBe('polite');
  });

  it('moves focus to the other arrow when the row reaches the end of the list', async () => {
    apiWrite.mockResolvedValue({ items: [start[0], start[2], start[1]] });
    render(<SkillAreasManage me={me} />);
    fireEvent.click(await screen.findByRole('button', { name: 'Move Two down' }));
    await waitFor(() => expect(document.activeElement?.id).toBe('sk-up-2'));
  });

  it('focuses the Name field after an add', async () => {
    apiWrite.mockResolvedValue({ items: [...start, area(4, 'Four')] });
    render(<SkillAreasManage me={me} />);
    const name = (await screen.findByLabelText('Name', { selector: '#sk-new-name' })) as HTMLInputElement;
    fireEvent.change(name, { target: { value: 'Four' } });
    fireEvent.click(screen.getByRole('button', { name: /Add skill area/ }));
    await waitFor(() => expect(document.activeElement).toBe(name));
  });

  it('puts focus on the same row\'s Bring back button after a retire', async () => {
    apiWrite.mockResolvedValue({ items: [start[0], start[2], area(2, 'Two', true)] });
    render(<SkillAreasManage me={me} />);
    fireEvent.click(await screen.findByRole('button', { name: 'Retire Two' }));
    await waitFor(() => expect(document.activeElement?.id).toBe('sk-restore-2'));
  });
});
