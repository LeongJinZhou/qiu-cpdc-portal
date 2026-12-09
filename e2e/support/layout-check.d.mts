// Types for the layout check used from the Playwright specs.
import type { Page } from '@playwright/test';

/** One line per layout defect on the page; an empty list means none of the checked faults. */
export function layoutProblems(page: Page, options?: { notes?: boolean }): Promise<string[]>;
