-- 007: repair/complete workflow schema safely after interrupted MySQL DDL.
-- Every ALTER is guarded by information_schema so this can be rerun after a partial migration.
-- This migration is intentionally additive: it does not drop or rewrite application rows.

CREATE TABLE IF NOT EXISTS matching_config (
    config_key VARCHAR(50) NOT NULL PRIMARY KEY,
    config_value DECIMAL(12,4) NOT NULL,
    description VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO matching_config (config_key, config_value, description) VALUES
('w_distance',0.3000,'Weight of closeness between donor and recipient'),
('w_timeliness',0.2500,'Weight of time remaining after travel'),
('w_capacity',0.2000,'Weight of recipient capacity fit'),
('w_compatibility',0.1500,'Weight of food category fit'),
('w_reliability',0.1000,'Weight of recipient pickup reliability'),
('distance_reference_km',15.0000,'Distance where score reaches zero'),
('assumed_speed_kmph',20.0000,'Assumed travel speed'),
('reliability_prior',0.7000,'Prior completion rate'),
('reliability_prior_strength',5.0000,'Prior sample strength'),
('urgency_very_high_hours',1.0000,'Very high urgency threshold'),
('urgency_high_hours',3.0000,'High urgency threshold'),
('urgency_medium_hours',6.0000,'Medium urgency threshold'),
('persist_top_n',10.0000,'Number of ranked recipients stored');

CREATE TABLE IF NOT EXISTS matches (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    donation_id INT NOT NULL,
    recipient_id INT NOT NULL,
    origin VARCHAR(20) NOT NULL DEFAULT 'algorithm',
    status VARCHAR(20) NOT NULL DEFAULT 'suggested',
    rank_position SMALLINT UNSIGNED NULL,
    score DECIMAL(5,2) NOT NULL DEFAULT 0,
    distance_km DECIMAL(7,2) NOT NULL DEFAULT 0,
    score_breakdown LONGTEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    responded_at DATETIME NULL,
    accepted_donation_id INT GENERATED ALWAYS AS (CASE WHEN status='accepted' THEN donation_id ELSE NULL END) STORED,
    UNIQUE KEY uq_matches_donation_recipient (donation_id, recipient_id),
    UNIQUE KEY uq_matches_one_accepted (accepted_donation_id),
    KEY idx_matches_recipient_status (recipient_id, status),
    KEY idx_matches_donation_rank (donation_id, rank_position),
    CONSTRAINT fk_matches_donation FOREIGN KEY (donation_id) REFERENCES donations(id) ON DELETE CASCADE,
    CONSTRAINT fk_matches_recipient FOREIGN KEY (recipient_id) REFERENCES recipients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @ddl = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='donations' AND column_name='lifecycle_status')=0,
'ALTER TABLE donations ADD COLUMN lifecycle_status VARCHAR(20) NOT NULL DEFAULT ''created''','SELECT 1');
PREPARE cp_stmt FROM @ddl;
EXECUTE cp_stmt;
DEALLOCATE PREPARE cp_stmt;

SET @ddl = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema=DATABASE() AND table_name='donations' AND constraint_name='chk_donations_lifecycle')=0,
'ALTER TABLE donations ADD CONSTRAINT chk_donations_lifecycle CHECK (lifecycle_status IN (''created'',''pending'',''matched'',''accepted'',''pickup_scheduled'',''picked_up'',''delivered'',''completed'',''rejected'',''cancelled'',''expired''))','SELECT 1');
PREPARE cp_stmt FROM @ddl;
EXECUTE cp_stmt;
DEALLOCATE PREPARE cp_stmt;

UPDATE donations SET lifecycle_status='pending' WHERE lifecycle_status='created' AND status='approved';
UPDATE donations d SET d.lifecycle_status='matched' WHERE d.lifecycle_status='pending' AND EXISTS (SELECT 1 FROM matches m WHERE m.donation_id=d.id AND m.status='suggested');
UPDATE donations SET lifecycle_status='expired' WHERE lifecycle_status='created' AND status='expired';
UPDATE donations SET lifecycle_status='rejected' WHERE lifecycle_status='created' AND status='denied';

SET @ddl = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name='donations' AND index_name='idx_donations_lifecycle_end')=0,
'CREATE INDEX idx_donations_lifecycle_end ON donations (lifecycle_status,pickup_end_time)','SELECT 1');
PREPARE cp_stmt FROM @ddl;
EXECUTE cp_stmt;
DEALLOCATE PREPARE cp_stmt;

SET @ddl = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema=DATABASE() AND table_name='matches' AND constraint_name='chk_matches_status')>0,
'ALTER TABLE matches DROP CHECK chk_matches_status','SELECT 1');
PREPARE cp_stmt FROM @ddl;
EXECUTE cp_stmt;
DEALLOCATE PREPARE cp_stmt;

SET @ddl = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE constraint_schema=DATABASE() AND table_name='matches' AND constraint_name='chk_matches_status')=0,
'ALTER TABLE matches ADD CONSTRAINT chk_matches_status CHECK (status IN (''suggested'',''accepted'',''rejected'',''withdrawn'',''cancelled'',''expired''))','SELECT 1');
PREPARE cp_stmt FROM @ddl;
EXECUTE cp_stmt;
DEALLOCATE PREPARE cp_stmt;

CREATE TABLE IF NOT EXISTS donation_status_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    donation_id INT NOT NULL,
    from_status VARCHAR(20) NULL,
    to_status VARCHAR(20) NOT NULL,
    actor_role VARCHAR(20) NOT NULL,
    actor_id INT NULL,
    note VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_history_donation (donation_id,created_at),
    CONSTRAINT fk_history_donation FOREIGN KEY (donation_id) REFERENCES donations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pickups (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    match_id BIGINT UNSIGNED NOT NULL,
    scheduled_at DATETIME NOT NULL,
    picked_up_at DATETIME NULL,
    delivered_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pickups_match (match_id),
    CONSTRAINT fk_pickups_match FOREIGN KEY (match_id) REFERENCES matches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    donor_id INT NULL,
    recipient_id INT NULL,
    type VARCHAR(40) NOT NULL,
    message VARCHAR(300) NOT NULL,
    link VARCHAR(255) NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_notifications_donor (donor_id,is_read,created_at),
    KEY idx_notifications_recipient (recipient_id,is_read,created_at),
    CONSTRAINT fk_notifications_donor FOREIGN KEY (donor_id) REFERENCES donors(id) ON DELETE CASCADE,
    CONSTRAINT fk_notifications_recipient FOREIGN KEY (recipient_id) REFERENCES recipients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS api_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_type VARCHAR(20) NOT NULL,
    owner_id INT NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    label VARCHAR(80) NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME NULL,
    KEY idx_api_tokens_owner (owner_type,owner_id),
    KEY idx_api_tokens_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
