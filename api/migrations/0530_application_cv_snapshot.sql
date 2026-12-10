-- Part A: an application can carry a frozen copy of the student's portal CV (the CV builder) instead of a PDF.
-- cv_snapshot_json holds {"profile": ..., "cv": ...} as it was when the student applied. NULL for a PDF or no CV.
-- Runs on MySQL 8.4 and MariaDB 10.11.

ALTER TABLE job_application
    ADD COLUMN cv_snapshot_json JSON NULL AFTER cv_size,
    ADD COLUMN cv_snapshot_at DATETIME(3) NULL AFTER cv_snapshot_json;
