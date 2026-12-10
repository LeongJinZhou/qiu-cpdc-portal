-- Part C: CPDC keeps the skill areas. An area is retired, never deleted: old ratings, job requirements and links keep
-- pointing at it. retired_at set = hidden from new ratings and from the pickers; the old ratings stay readable.
-- skills.manage (add, rename, reorder, retire) is for admin and superadmin only. Runs on MySQL 8.4 and MariaDB 10.11.

ALTER TABLE skill_area
    ADD COLUMN retired_at DATETIME(3) NULL AFTER position;

INSERT INTO role_permission (organisation_id, role, permission, scope) VALUES
    (1, 'superadmin', 'skills.manage', 'all'),
    (1, 'admin', 'skills.manage', 'all');
