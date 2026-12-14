-- VeriScholar — status workflow + provider forwarding record
-- Safe to run more than once. Run on an EXISTING database:  psql -d verischolar -f sql/update_status_workflow.sql
-- (A fresh install from database.sql already contains all of this.)

BEGIN;

-- 1. Application statuses: Submitted -> Under Review -> Requirements Verified -> Forwarded to Providers
DO $$
DECLARE c TEXT;
BEGIN
    FOR c IN
        SELECT conname FROM pg_constraint
        WHERE conrelid = 'applications'::regclass AND contype = 'c'
          AND pg_get_constraintdef(oid) LIKE '%status%'
          AND pg_get_constraintdef(oid) LIKE '%Submitted%'
    LOOP
        EXECUTE format('ALTER TABLE applications DROP CONSTRAINT %I', c);
    END LOOP;
END $$;

UPDATE applications SET status = 'Under Review'          WHERE status = 'Action Required';
UPDATE applications SET status = 'Requirements Verified' WHERE status = 'Requirements Complete';

ALTER TABLE applications
    ADD CONSTRAINT applications_status_check CHECK (status IN (
        'Submitted', 'Under Review', 'Requirements Verified', 'Forwarded to Providers'
    ));

-- 2. When and by whom an application was forwarded to the scholarship provider
ALTER TABLE applications ADD COLUMN IF NOT EXISTS forwarded_at TIMESTAMP;
ALTER TABLE applications ADD COLUMN IF NOT EXISTS forwarded_by INT REFERENCES staff(id) ON DELETE SET NULL;

-- Applications that were already forwarded before this update get the best date we have
UPDATE applications SET forwarded_at = updated_at
WHERE status = 'Forwarded to Providers' AND forwarded_at IS NULL;

-- 3. One row per submission to a provider, and which applications it contained
CREATE TABLE IF NOT EXISTS provider_submissions (
    id              SERIAL PRIMARY KEY,
    scholarship_id  INT          NOT NULL REFERENCES scholarships(id) ON DELETE CASCADE,
    submitted_by    INT          REFERENCES staff(id) ON DELETE SET NULL,
    provider_email  VARCHAR(190) NOT NULL,
    note            TEXT,
    applicant_count INT          NOT NULL DEFAULT 0,
    submitted_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_provider_sub_scholarship ON provider_submissions (scholarship_id, submitted_at DESC);

CREATE TABLE IF NOT EXISTS provider_submission_items (
    submission_id  INT NOT NULL REFERENCES provider_submissions(id) ON DELETE CASCADE,
    application_id INT NOT NULL REFERENCES applications(id) ON DELETE CASCADE,
    PRIMARY KEY (submission_id, application_id)
);

-- 4. Status rules
--    Requirements Verified: every document must be Verified.
--    Forwarded to Providers: no document may be waiting for a correction.
--    (Forwarding never approves a student: the provider makes the final decision.)
CREATE OR REPLACE FUNCTION fn_validate_application_status()
RETURNS TRIGGER AS $$
DECLARE
    v_unverified INT;
    v_fix        INT;
BEGIN
    IF OLD.status IS DISTINCT FROM NEW.status THEN
        IF NEW.status = 'Requirements Verified' THEN
            SELECT COUNT(*) INTO v_unverified
            FROM application_documents d
            JOIN scholarship_requirements sr ON sr.id = d.requirement_id AND sr.is_active = 1
            WHERE d.application_id = NEW.id AND d.status <> 'Verified';
            IF v_unverified > 0 THEN
                RAISE EXCEPTION 'Cannot set status to "%": % document(s) are not yet Verified.', NEW.status, v_unverified
                    USING ERRCODE = 'check_violation';
            END IF;
        ELSIF NEW.status = 'Forwarded to Providers' THEN
            SELECT COUNT(*) INTO v_fix
            FROM application_documents d
            JOIN scholarship_requirements sr ON sr.id = d.requirement_id AND sr.is_active = 1
            WHERE d.application_id = NEW.id AND d.status = 'Needs Correction';
            IF v_fix > 0 THEN
                RAISE EXCEPTION 'Cannot forward: % document(s) still need correction.', v_fix
                    USING ERRCODE = 'check_violation';
            END IF;
        END IF;
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_validate_application_status ON applications;
CREATE TRIGGER trg_validate_application_status
BEFORE UPDATE OF status ON applications
FOR EACH ROW
EXECUTE FUNCTION fn_validate_application_status();

COMMIT;
