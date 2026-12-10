-- Part B: where a job confirmation came from. 'internship' = written by the portal when a student who was offered a
-- job by the internship company became an alumnus; the person has not said it themselves yet.
ALTER TABLE job_confirmation
    ADD COLUMN source ENUM('self', 'internship') NOT NULL DEFAULT 'self' AFTER company;
