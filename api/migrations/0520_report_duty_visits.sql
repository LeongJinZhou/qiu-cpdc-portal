-- Report duty notification and the university supervisor's visit (docs/SPEC.md section 16). Runs on MySQL 8.4 and
-- MariaDB 10.11. The industry supervisor has no login: they sign the report duty form through a single-use link
-- (only the SHA-256 of its secret is stored, as in the logbook). A signed form keeps its own copy of every value, so
-- a later change to the placement never changes what was signed. Dates on it come from the server clock.

ALTER TABLE internship
    ADD COLUMN uni_supervisor_id BIGINT UNSIGNED NULL AFTER supervisor_phone,
    ADD KEY ix_internship_uni_supervisor (uni_supervisor_id),
    ADD CONSTRAINT fk_internship_uni_supervisor FOREIGN KEY (uni_supervisor_id) REFERENCES `user` (id)
        ON DELETE SET NULL;

-- One row per email sent to the industry supervisor. used_at set = the form was signed with it.
CREATE TABLE report_duty_link (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    organisation_id BIGINT UNSIGNED NOT NULL,
    internship_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    supervisor_email VARCHAR(254) NOT NULL,
    expires_at DATETIME(3) NOT NULL,
    used_at DATETIME(3) NULL,
    created_at DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    UNIQUE KEY uq_report_duty_link_token (token_hash),
    KEY ix_report_duty_link_internship (internship_id, created_at),
    CONSTRAINT fk_report_duty_link_organisation FOREIGN KEY (organisation_id) REFERENCES organisation (id),
    CONSTRAINT fk_report_duty_link_internship FOREIGN KEY (internship_id) REFERENCES internship (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The signed form, one per internship. signature_png is the drawn signature (PNG bytes, checked on the server).
CREATE TABLE report_duty (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    organisation_id BIGINT UNSIGNED NOT NULL,
    internship_id BIGINT UNSIGNED NOT NULL,
    link_id BIGINT UNSIGNED NULL,
    student_name VARCHAR(200) NOT NULL,
    student_matric VARCHAR(64) NULL,
    programme VARCHAR(200) NULL,
    supervisor_name VARCHAR(200) NOT NULL,
    supervisor_designation VARCHAR(200) NOT NULL,
    supervisor_phone VARCHAR(40) NOT NULL,
    supervisor_fax VARCHAR(40) NULL,
    supervisor_email VARCHAR(254) NOT NULL,
    organisation_name VARCHAR(200) NOT NULL,
    organisation_address VARCHAR(800) NOT NULL,
    duties TEXT NOT NULL,
    reported_on DATE NOT NULL,
    signed_at DATETIME(3) NOT NULL,
    signed_ip VARCHAR(45) NULL,
    signature_png MEDIUMBLOB NOT NULL,
    signature_sha256 CHAR(64) NOT NULL,
    created_at DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    UNIQUE KEY uq_report_duty_internship (internship_id),
    KEY ix_report_duty_org (organisation_id, signed_at),
    CONSTRAINT fk_report_duty_organisation FOREIGN KEY (organisation_id) REFERENCES organisation (id),
    CONSTRAINT fk_report_duty_internship FOREIGN KEY (internship_id) REFERENCES internship (id) ON DELETE CASCADE,
    CONSTRAINT fk_report_duty_link FOREIGN KEY (link_id) REFERENCES report_duty_link (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The university supervisor's meeting with the industry supervisor, one per internship. visited_at is the server
-- time of the first save; later saves change the answers, never that time.
CREATE TABLE supervisor_visit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    organisation_id BIGINT UNSIGNED NOT NULL,
    internship_id BIGINT UNSIGNED NOT NULL,
    visitor_id BIGINT UNSIGNED NULL,
    visitor_name VARCHAR(200) NOT NULL,
    visit_mode ENUM('in_person', 'online', 'phone') NOT NULL,
    met_with VARCHAR(200) NOT NULL,
    student_status ENUM('on_track', 'needs_support', 'at_risk') NOT NULL,
    industry_feedback TEXT NOT NULL,
    notes TEXT NULL,
    follow_up TINYINT(1) NOT NULL DEFAULT 0,
    visited_at DATETIME(3) NOT NULL,
    updated_at DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    UNIQUE KEY uq_supervisor_visit_internship (internship_id),
    KEY ix_supervisor_visit_visitor (visitor_id),
    KEY ix_supervisor_visit_org (organisation_id, student_status),
    CONSTRAINT fk_supervisor_visit_organisation FOREIGN KEY (organisation_id) REFERENCES organisation (id),
    CONSTRAINT fk_supervisor_visit_internship FOREIGN KEY (internship_id) REFERENCES internship (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_supervisor_visit_visitor FOREIGN KEY (visitor_id) REFERENCES `user` (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-off visit emails already sent (kind: visit_upcoming, visit_overdue, visit_industry_notice), so none goes twice.
CREATE TABLE placement_reminder (
    internship_id BIGINT UNSIGNED NOT NULL,
    kind VARCHAR(40) NOT NULL,
    organisation_id BIGINT UNSIGNED NOT NULL,
    sent_at DATETIME(3) NOT NULL,
    PRIMARY KEY (internship_id, kind),
    KEY ix_placement_reminder_org (organisation_id),
    CONSTRAINT fk_placement_reminder_organisation FOREIGN KEY (organisation_id) REFERENCES organisation (id),
    CONSTRAINT fk_placement_reminder_internship FOREIGN KEY (internship_id) REFERENCES internship (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- When the due placement emails last went out, per organisation. No cron: a normal request claims a run at most
-- every reminder_sweep_minutes by moving last_run_at forward (one UPDATE, so two requests never both run it).
CREATE TABLE mail_sweep (
    organisation_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    last_run_at DATETIME(3) NOT NULL,
    CONSTRAINT fk_mail_sweep_organisation FOREIGN KEY (organisation_id) REFERENCES organisation (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO mail_sweep (organisation_id, last_run_at) VALUES (1, '2000-01-01 00:00:00');

-- Day offsets count from the internship start date; CPDC changes them on /internships (Supervision, Settings).
INSERT INTO setting (organisation_id, setting_key, value) VALUES
    (1, 'report_duty_offset_days', '0'),
    (1, 'report_duty_link_days', '14'),
    (1, 'report_duty_resend_days', '3'),
    (1, 'report_duty_max_emails', '3'),
    (1, 'visit_offset_days', '14'),
    (1, 'visit_reminder_days_before', '3'),
    (1, 'reminder_sweep_minutes', '15'),
    (1, 'reminder_sweep_max_emails', '5'),
    (1, 'rate_report_duty_per_ip_per_min', '20');

-- placement.supervise: the university supervisor's own students and visit records (staff and CPDC).
INSERT INTO role_permission (organisation_id, role, permission, scope) VALUES
    (1, 'staff', 'placement.supervise', 'assigned'),
    (1, 'admin', 'placement.supervise', 'assigned'),
    (1, 'superadmin', 'placement.supervise', 'assigned');
