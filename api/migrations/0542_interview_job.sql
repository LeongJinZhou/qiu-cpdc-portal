-- Part C: a practice session can start from a job the student applied for. job_id is only a pointer back (the
-- session's field already holds the job's title and type as text); a deleted job leaves the session in place.

ALTER TABLE interview_session
    ADD COLUMN job_id BIGINT UNSIGNED NULL AFTER field,
    ADD KEY ix_interview_session_job (job_id),
    ADD CONSTRAINT fk_interview_session_job FOREIGN KEY (job_id) REFERENCES job_posting (id) ON DELETE SET NULL;
