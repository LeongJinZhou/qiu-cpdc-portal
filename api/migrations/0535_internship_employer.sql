-- Part B: a placement's company can point at an employer of CPDC's list. NULL = the company is only typed text.
-- Deleting an employer leaves the placement with its typed company name.
ALTER TABLE internship
    ADD COLUMN employer_id BIGINT UNSIGNED NULL AFTER company,
    ADD KEY ix_internship_employer (employer_id),
    ADD CONSTRAINT fk_internship_employer FOREIGN KEY (employer_id) REFERENCES employer (id) ON DELETE SET NULL;
