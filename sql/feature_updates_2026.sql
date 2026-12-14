-- VeriScholar feature updates (safe to run on an existing PostgreSQL database)
BEGIN;

ALTER TABLE students ADD COLUMN IF NOT EXISTS has_existing_scholarship SMALLINT NOT NULL DEFAULT 0;
ALTER TABLE students ADD COLUMN IF NOT EXISTS existing_provider_name VARCHAR(150);
ALTER TABLE students ADD COLUMN IF NOT EXISTS existing_scholarship_title VARCHAR(150);
ALTER TABLE students ADD COLUMN IF NOT EXISTS existing_scholarship_start_year INT;
ALTER TABLE students ADD COLUMN IF NOT EXISTS existing_scholarship_end_year INT;

ALTER TABLE applications ADD COLUMN IF NOT EXISTS resubmission_requested_at TIMESTAMP;
ALTER TABLE applications ADD COLUMN IF NOT EXISTS resubmission_completed_at TIMESTAMP;

-- A student may have one application per scholarship (also present in fresh-install schema).
CREATE UNIQUE INDEX IF NOT EXISTS idx_one_application_per_student_scholarship
    ON applications(student_id, scholarship_id);

COMMIT;
