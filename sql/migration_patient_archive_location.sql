-- Migration: patient archive to schedule + location columns
ALTER TABLE patients
    ADD COLUMN IF NOT EXISTS archived_to_schedule TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS archived_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS latitude DECIMAL(10,8) NULL,
    ADD COLUMN IF NOT EXISTS longitude DECIMAL(11,8) NULL,
    ADD COLUMN IF NOT EXISTS location_updated_at DATETIME NULL;
