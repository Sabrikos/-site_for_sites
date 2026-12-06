-- @if-missing-column orders obligations_completed_at
ALTER TABLE orders ADD COLUMN obligations_completed_at DATETIME NULL;

-- @if-missing-column orders proof_saved_at
ALTER TABLE orders ADD COLUMN proof_saved_at DATETIME NULL;

