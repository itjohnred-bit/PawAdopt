-- Add the adoption workflow's validated status while preserving legacy values.
-- Safe to re-run on MySQL 8 and MariaDB 10.6+.
ALTER TABLE adoption_applications
  MODIFY COLUMN status
    ENUM('PENDING','Submitted','Under Review','Validated','Approved','Rejected','Cancelled','Withdrawn')
    NOT NULL DEFAULT 'PENDING';

-- Update the generated active-application flag if security_hardening.sql
-- installed it. This keeps validated applications protected from duplicates.
SET @pa_has_application_active_flag = (
  SELECT COUNT(*)
    FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'adoption_applications'
     AND COLUMN_NAME = 'is_active'
);

SET @pa_update_application_active_flag = IF(
  @pa_has_application_active_flag > 0,
  'ALTER TABLE adoption_applications MODIFY COLUMN is_active TINYINT(1) GENERATED ALWAYS AS (CASE WHEN status IN (''PENDING'',''Submitted'',''Under Review'',''Validated'',''Approved'') THEN 1 ELSE 0 END) STORED',
  'SELECT ''Skipped: no generated active-application flag'' AS migration_note'
);

PREPARE pa_application_status_stmt FROM @pa_update_application_active_flag;
EXECUTE pa_application_status_stmt;
DEALLOCATE PREPARE pa_application_status_stmt;
