-- 006: hashed bearer tokens for the redesigned website and companion mobile apps.
-- Tokens are random, returned once at login, and stored only as SHA-256 hashes.
CREATE TABLE IF NOT EXISTS api_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_type VARCHAR(20) NOT NULL,
    owner_id INT NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    label VARCHAR(80) NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME NULL,
    KEY idx_api_tokens_owner (owner_type, owner_id),
    KEY idx_api_tokens_expiry (expires_at),
    CONSTRAINT chk_api_tokens_owner CHECK (owner_type IN ('donor', 'recipient', 'admin'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
