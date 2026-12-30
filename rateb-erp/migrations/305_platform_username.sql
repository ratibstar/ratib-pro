-- Platform login identity: optional username on rateb_users.
-- Target: ERP database only. Email stays unique for existing accounts.
-- Production apply needs a separate approval.
SET NAMES utf8mb4;

ALTER TABLE rateb_users
    ADD COLUMN username VARCHAR(80) NULL AFTER name,
    ADD UNIQUE KEY uq_users_username (username);
