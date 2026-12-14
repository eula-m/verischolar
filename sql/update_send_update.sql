-- =====================================================================
-- VeriScholar: "Send Update" (Qualified / Not Qualified + group chat link)
-- Run once on the verischolar database, e.g.
--   psql -U postgres -d verischolar -f sql/update_send_update.sql
-- Safe to run more than once.
-- =====================================================================
BEGIN;

-- 1. Link shown with the notification (Messenger group chat)
ALTER TABLE notifications ADD COLUMN IF NOT EXISTS link_url VARCHAR(500);

-- 2. Allow the two new notification types: 'qualified' and 'not_qualified'
DO $$
DECLARE
    col_type regtype;
    r        record;
BEGIN
    SELECT a.atttypid::regtype INTO col_type
    FROM pg_attribute a
    WHERE a.attrelid = 'notifications'::regclass AND a.attname = 'type';

    IF EXISTS (SELECT 1 FROM pg_type WHERE oid = col_type AND typtype = 'e') THEN
        -- the column is an ENUM: add the new values
        EXECUTE format('ALTER TYPE %s ADD VALUE IF NOT EXISTS %L', col_type, 'qualified');
        EXECUTE format('ALTER TYPE %s ADD VALUE IF NOT EXISTS %L', col_type, 'not_qualified');
        EXECUTE format('ALTER TYPE %s ADD VALUE IF NOT EXISTS %L', col_type, 'need_resubmission');
    ELSE
        -- make sure 'not_qualified' (13 characters) fits
        IF EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_name = 'notifications' AND column_name = 'type'
                     AND character_maximum_length IS NOT NULL AND character_maximum_length < 20) THEN
            ALTER TABLE notifications ALTER COLUMN type TYPE VARCHAR(20);
        END IF;

        -- the column is text: replace any CHECK constraint on it with one that includes the new types
        FOR r IN
            SELECT c.conname
            FROM pg_constraint c
            WHERE c.conrelid = 'notifications'::regclass AND c.contype = 'c'
              AND pg_get_constraintdef(c.oid) ~* '\mtype\M'
        LOOP
            EXECUTE format('ALTER TABLE notifications DROP CONSTRAINT %I', r.conname);
        END LOOP;

        ALTER TABLE notifications ADD CONSTRAINT chk_notifications_type CHECK (type IN (
            'received', 'review', 'correction', 'need_resubmission', 'complete', 'forwarded', 'reminder', 'update', 'info',
            'qualified', 'not_qualified'
        ));
    END IF;
END $$;

COMMIT;
