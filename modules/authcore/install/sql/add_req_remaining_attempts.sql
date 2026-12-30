ALTER TABLE auth_user_requests ADD COLUMN req_remaining_attempts integer NOT NULL DEFAULT 5;
