// Skills self-rating and gap view as the slice 2b API returns them.

export interface SkillArea {
  id: number;
  name: string;
  description: string;
}

/** What builds one skill area for this person (GET /api/skills, `growth`, by area id). */
export interface AreaGrowth {
  attended: GrowthWorkshop[];
  upcoming: GrowthWorkshop[];
  steps: { id: number; title: string; path_title: string; done: boolean }[];
}

export interface GrowthWorkshop {
  id: number;
  title: string;
  starts_at: string;
  starts_local: string;
}

/** A skill area as CPDC's screen lists it (GET /api/skills/manage). */
export interface ManagedArea {
  id: number;
  name: string;
  description: string;
  retired: boolean;
  ratings: number;
  jobs: number;
  workshops: number;
  steps: number;
}

export interface Assessment {
  id: number;
  created_at: string;
  ratings: Record<string, number>; // area id => level 1-5
}

export interface GapRow {
  area_id: number;
  name: string;
  required: number;
  mine: number | null;
  gap: number;
}

export interface GapView {
  job: { id: number; title: string; employer_name: string };
  rated_at: string | null;
  rows: GapRow[];
  met: number;
  total: number;
}
