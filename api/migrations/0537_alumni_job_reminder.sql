-- Part B: the reminder email to an alumnus whose job confirmation is overdue. job_reminder_sent_at is the last one
-- sent (a new one goes after alumni_job_reminder_days at the earliest); job_reminder_failed_at rests a refused email
-- for a day so a bad address never holds up the others.
ALTER TABLE career_profile
    ADD COLUMN job_reminder_sent_at DATETIME(3) NULL AFTER job_confirmed_at,
    ADD COLUMN job_reminder_failed_at DATETIME(3) NULL AFTER job_reminder_sent_at;

INSERT INTO setting (organisation_id, setting_key, value) VALUES
    (1, 'alumni_job_reminder_days', '30');
