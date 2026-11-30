-- Expand denormalized workflow snapshot columns for authenticated ciphertext.
-- Existing values are encrypted by backend/cli/pii_backfill_and_rotate.php.
ALTER TABLE paanyayas
    MODIFY complainant_name VARCHAR(512) NULL,
    MODIFY invitee_name VARCHAR(512) NOT NULL,
    MODIFY complainant_address TEXT NULL,
    MODIFY complainant_contact_no VARCHAR(512) NULL,
    MODIFY complainant_email VARCHAR(512) NULL,
    MODIFY invitee_address TEXT NULL,
    MODIFY invitee_contact_no VARCHAR(512) NULL,
    MODIFY invitee_email VARCHAR(512) NULL;

ALTER TABLE paanyaya_stages MODIFY invitee_name VARCHAR(512) NULL;
ALTER TABLE paanyaya_sessions MODIFY invitee_name VARCHAR(512) NULL;
ALTER TABLE summon_deliveries MODIFY recipient_name VARCHAR(512) NULL;
