// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { MAX_AREAS, SkillAreaPicker } from './SkillAreaPicker';

const { apiGet } = vi.hoisted(() => ({ apiGet: vi.fn() }));
vi.mock('../api', async () => ({ ...(await vi.importActual<object>('../api')), apiGet }));

const areas = Array.from({ length: 52 }, (_, i) => ({ id: i + 1, name: `Area ${i + 1}`, description: '' }));

beforeEach(() => {
  apiGet.mockResolvedValue({ areas });
});

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

describe('the skill area picker', () => {
  it('stops at the most areas one item may have and says so', async () => {
    const onChange = vi.fn();
    const selected = Array.from({ length: MAX_AREAS }, (_, i) => i + 1);
    render(<SkillAreaPicker idPrefix="t" legend="Skills" selected={selected} onChange={onChange} />);
    const free = (await screen.findByLabelText('Area 51')) as HTMLInputElement;
    expect(free.disabled).toBe(true);
    expect(screen.getByText(/at most 50 skill areas/i)).toBeTruthy();
    // A chosen one can still be taken off.
    const chosen = screen.getByLabelText('Area 1') as HTMLInputElement;
    expect(chosen.disabled).toBe(false);
    fireEvent.click(chosen);
    expect(onChange).toHaveBeenCalledWith(selected.slice(1));
  });

  it('lets a new area be added below the limit, without a hint', async () => {
    const onChange = vi.fn();
    render(<SkillAreaPicker idPrefix="t" legend="Skills" selected={[1]} onChange={onChange} />);
    fireEvent.click(await screen.findByLabelText('Area 2'));
    expect(onChange).toHaveBeenCalledWith([1, 2]);
    expect(screen.queryByText(/at most 50/i)).toBeNull();
  });
});
