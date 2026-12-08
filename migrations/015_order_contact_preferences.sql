-- @if-missing-column orders contact_method
ALTER TABLE orders ADD COLUMN contact_method VARCHAR(16) NULL DEFAULT 'phone';

-- @if-missing-column orders telegram_username
ALTER TABLE orders ADD COLUMN telegram_username VARCHAR(32) NULL DEFAULT NULL;
