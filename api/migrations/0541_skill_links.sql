-- Part C: which skill areas a workshop and a career-path step build. Plain join tables; deleting the workshop or the
-- step removes its links, and a skill area is never deleted (it is retired), so the area side has no cascade.

CREATE TABLE workshop_skill_area (
    workshop_id BIGINT UNSIGNED NOT NULL,
    area_id BIGINT UNSIGNED NOT NULL,
    organisation_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (workshop_id, area_id),
    KEY ix_workshop_skill_area_area (area_id),
    CONSTRAINT fk_workshop_skill_area_workshop FOREIGN KEY (workshop_id) REFERENCES workshop (id) ON DELETE CASCADE,
    CONSTRAINT fk_workshop_skill_area_area FOREIGN KEY (area_id) REFERENCES skill_area (id),
    CONSTRAINT fk_workshop_skill_area_organisation FOREIGN KEY (organisation_id) REFERENCES organisation (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE career_path_step_skill_area (
    step_id BIGINT UNSIGNED NOT NULL,
    area_id BIGINT UNSIGNED NOT NULL,
    organisation_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (step_id, area_id),
    KEY ix_career_step_skill_area_area (area_id),
    CONSTRAINT fk_career_step_skill_area_step FOREIGN KEY (step_id) REFERENCES career_path_step (id) ON DELETE CASCADE,
    CONSTRAINT fk_career_step_skill_area_area FOREIGN KEY (area_id) REFERENCES skill_area (id),
    CONSTRAINT fk_career_step_skill_area_organisation FOREIGN KEY (organisation_id) REFERENCES organisation (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
