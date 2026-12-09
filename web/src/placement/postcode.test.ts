import { describe, expect, it } from 'vitest';
import { stateForPostcode } from './postcode';
import { MALAYSIAN_STATES } from './types';

describe('stateForPostcode', () => {
  it('names the state of a Malaysian postcode', () => {
    expect(stateForPostcode('30250')).toBe('Perak');
    expect(stateForPostcode('50450')).toBe('Kuala Lumpur');
    expect(stateForPostcode('47800')).toBe('Selangor');
    expect(stateForPostcode('63000')).toBe('Selangor');
    expect(stateForPostcode('62000')).toBe('Putrajaya');
    expect(stateForPostcode('39000')).toBe('Pahang');
    expect(stateForPostcode('01000')).toBe('Perlis');
    expect(stateForPostcode('93350')).toBe('Sarawak');
    expect(stateForPostcode(' 88000 ')).toBe('Sabah');
  });

  it('gives nothing for unknown or foreign postcodes', () => {
    expect(stateForPostcode('99999')).toBeNull();
    expect(stateForPostcode('61000')).toBeNull();
    expect(stateForPostcode('3025')).toBeNull();
    expect(stateForPostcode('SW1A 1AA')).toBeNull();
    expect(stateForPostcode('')).toBeNull();
  });

  it('only names states of the form list', () => {
    for (let prefix = 0; prefix < 100; prefix += 1) {
      const state = stateForPostcode(`${String(prefix).padStart(2, '0')}000`);
      if (state !== null) expect(MALAYSIAN_STATES).toContain(state);
    }
  });
});
