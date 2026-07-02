-- Migration: manual next-dose scheduling workflow
USE vaxtrack_db;

ALTER TABLE patient_requests
    ADD COLUMN IF NOT EXISTS scheduled_date DATE NULL DEFAULT NULL AFTER request_date,
    ADD COLUMN IF NOT EXISTS linked_vaccine_id INT NULL DEFAULT NULL AFTER scheduled_date;
