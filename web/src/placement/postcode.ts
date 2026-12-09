// The Malaysian state a postcode belongs to, from its first two digits (Pos Malaysia's ranges). A suggestion only:
// the form fills the state when it is empty, and the student can still change it.

const RANGES: [number, number, string][] = [
  [1, 2, 'Perlis'],
  [5, 9, 'Kedah'],
  [10, 14, 'Pulau Pinang'],
  [15, 18, 'Kelantan'],
  [20, 24, 'Terengganu'],
  [25, 28, 'Pahang'],
  [30, 36, 'Perak'],
  [39, 39, 'Pahang'],
  [40, 48, 'Selangor'],
  [49, 49, 'Pahang'],
  [50, 60, 'Kuala Lumpur'],
  [62, 62, 'Putrajaya'],
  [63, 68, 'Selangor'],
  [69, 69, 'Pahang'],
  [70, 73, 'Negeri Sembilan'],
  [75, 78, 'Melaka'],
  [79, 86, 'Johor'],
  [87, 87, 'Labuan'],
  [88, 91, 'Sabah'],
  [93, 98, 'Sarawak'],
];

/** "30250" -> "Perak"; null for anything that is not a known five-digit Malaysian postcode. */
export function stateForPostcode(postcode: string): string | null {
  const digits = postcode.trim();
  if (!/^\d{5}$/.test(digits)) return null;
  const prefix = Number(digits.slice(0, 2));
  return RANGES.find(([from, to]) => prefix >= from && prefix <= to)?.[2] ?? null;
}
