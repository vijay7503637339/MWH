-- Add Ping4SMS message identifiers and delivery report metadata to signup OTP records.
-- Run this migration once on the production MWH database before deploying the updated API.

ALTER TABLE otp_codes
    ADD COLUMN provider_message_id VARCHAR(64) NULL AFTER requested_ip,
    ADD COLUMN delivery_ref_hash CHAR(64) NULL AFTER provider_message_id,
    ADD COLUMN provider_delivery_status VARCHAR(40) NULL AFTER delivery_ref_hash,
    ADD COLUMN provider_delivery_time VARCHAR(50) NULL AFTER provider_delivery_status,
    ADD INDEX idx_otp_provider_message_id (provider_message_id),
    ADD UNIQUE KEY uq_otp_delivery_ref_hash (delivery_ref_hash);
