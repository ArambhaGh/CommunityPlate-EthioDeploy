-- 005: donation lifecycle, pickups, status history and in-app notifications.
-- Safe to resume if MySQL applied only part of this migration before a deploy/restart.
-- MySQL DDL auto-commits, so every ALTER below checks whether its object already exists.

-- Add lifecycle_status only when it is missing.
SET @ddl = IF(
    (SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'donations'
       AND column_name = 'lifecycle_status') = 0,
    'ALTER TABLE donations ADD COLUMN lifecycle_status VARCHAR(20) NOT NULL DEFAULT ''created''',
    'SELECT 1'
);
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Add the lifecycle constraint only when absent.
SET @ddl = IF(
    (SELECT COUNT(*) FROM information_schema.table_constraints
     WHERE constraint_schema = DATABASE() AND table_name = 'donations'
       AND constraint_name = 'chk_donations_lifecycle') = 0,
    'ALTER TABLE donations ADD CONSTRAINT chk_donations_lifecycle CHECK (lifecycle_status IN (''created'', ''pending'', ''matched'', ''accepted'', ''pickup_scheduled'', ''picked_up'', ''delivered'', ''completed'', ''rejected'', ''cancelled'', ''expired''))',
    'SELECT 1'
);
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

UPDATE donations SET lifecycle_status = 'pending' WHERE lifecycle_status = 'created' AND status = 'approved';
UPDATE donations d SET d.lifecycle_status = 'matched'
    WHERE d.lifecycle_status = 'pending'
      AND EXISTS (SELECT 1 FROM matches m WHERE m.donation_id = d.id AND m.status = 'suggested');
UPDATE donations SET lifecycle_status = 'expired' WHERE lifecycle_status = 'created' AND status = 'expired';
UPDATE donations SET lifecycle_status = 'rejected' WHERE lifecycle_status = 'created' AND status = 'denied';

-- Add lifecycle index only when absent.
SET @ddl = IF(
    (SELECT COUNT(*) FROM information_schema.statistics
     WHERE table_schema = DATABASE() AND table_name = 'donations'
       AND index_name = 'idx_donations_lifecycle_end') = 0,
    'CREATE INDEX idx_donations_lifecycle_end ON donations (lifecycle_status, pickup_end_time)',
    'SELECT 1'
);
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

-- Replace the original matches status check with the workflow states.
SET @ddl = IF(
    (SELECT COUNT(*) FROM information_schema.table_constraints
     WHERE constraint_schema = DATABASE() AND table_name = 'matches'
       AND constraint_name = 'chk_matches_status') > 0,
    'ALTER TABLE matches DROP CHECK chk_matches_status',
    'SELECT 1'
);
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

SET @ddl = IF(
    (SELECT COUNT(*) FROM information_schema.table_constraints
     WHERE constraint_schema = DATABASE() AND table_name = 'matches'
       AND constraint_name = 'chk_matches_status') = 0,
    'ALTER TABLE matches ADD CONSTRAINT chk_matches_status CHECK (status IN (''suggested'', ''accepted'', ''rejected'', ''withdrawn'', ''cancelled'', ''expired''))',
    'SELECT 1'
);
PREPARE migration_stmt FROM @ddl;
EXECUTE migration_stmt;
DEALLOCATE PREPARE migration_stmt;

CREATE TABLE IF NOT EXISTS donation_status_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    donation_id {{donations.id}} NOT NULL,
    from_status VARCHAR(20) NULL,
    to_status VARCHAR(20) NOT NULL,
    actor_role VARCHAR(20) NOT NULL,
    actor_id INT NULL,
    note VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_history_donation (donation_id, created_at),
    CONSTRAINT fk_history_donation FOREIGN KEY (donation_id) REFERENCES donations(id) ON DELETE CASCADE,
    CONSTRAINT chk_history_actor CHECK (actor_role IN ('admin', 'donor', 'recipient', 'system')),
    CONSTRAINT chk_history_to CHECK (to_status IN ('created', 'pending', 'matched', 'accepted', 'pickup_scheduled', 'picked_up', 'delivered', 'completed', 'rejected', 'cancelled', 'expired'))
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
    CONSTRAINT fk_pickups_match FOREIGN KEY (match_id) REFERENCES matches(id) ON DELETE CASCADE,
    CONSTRAINT chk_pickups_delivered_after_pickup CHECK (delivered_at IS NULL OR (picked_up_at IS NOT NULL AND delivered_at >= picked_up_at))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    donor_id {{donors.id}} NULL,
    recipient_id {{recipients.id}} NULL,
    type VARCHAR(40) NOT NULL,
    message VARCHAR(300) NOT NULL,
    link VARCHAR(255) NULL,
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_notifications_donor (donor_id, is_read, created_at),
    KEY idx_notifications_recipient (recipient_id, is_read, created_at),
    CONSTRAINT fk_notifications_donor FOREIGN KEY (donor_id) REFERENCES donors(id) ON DELETE CASCADE,
    CONSTRAINT fk_notifications_recipient FOREIGN KEY (recipient_id) REFERENCES recipients(id) ON DELETE CASCADE,
    CONSTRAINT chk_notifications_one_owner CHECK ((donor_id IS NOT NULL) + (recipient_id IS NOT NULL) = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
