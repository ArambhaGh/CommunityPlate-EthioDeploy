-- 004: matching engine configuration and stored match suggestions.
-- {{table.column}} placeholders are replaced by the runner with the real column type from YOUR database
-- (e.g. "int(11)" or "bigint(20) unsigned"), so the foreign keys always line up with the existing tables.
-- Additive only. Requires MariaDB 10.2+ (CHECK constraints, JSON_VALID, stored generated columns).

-- Tunable parameters of the ranking formula. Stored as data so weights can be changed (and the effect measured)
-- without touching code. The engine normalises the five weights, so they do not have to sum to 1.
CREATE TABLE IF NOT EXISTS matching_config (
    config_key VARCHAR(50) NOT NULL PRIMARY KEY,
    config_value DECIMAL(12, 4) NOT NULL,
    description VARCHAR(255) NOT NULL,
    CONSTRAINT chk_matching_config_nonneg CHECK (config_value >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO matching_config (config_key, config_value, description) VALUES
    ('w_distance', 0.3000, 'Weight of closeness between donor and recipient'),
    ('w_timeliness', 0.2500, 'Weight of how much time is left after travelling there'),
    ('w_capacity', 0.2000, 'Weight of how much of the donation the recipient can take'),
    ('w_compatibility', 0.1500, 'Weight of preferred food category fit'),
    ('w_reliability', 0.1000, 'Weight of the recipient''s pickup completion history'),
    ('distance_reference_km', 15.0000, 'Distance at which the distance score reaches 0'),
    ('assumed_speed_kmph', 20.0000, 'Average travel speed used to estimate travel time'),
    ('reliability_prior', 0.7000, 'Assumed completion rate for a recipient with no history'),
    ('reliability_prior_strength', 5.0000, 'How many past pickups the assumed rate is worth'),
    ('urgency_very_high_hours', 1.0000, 'Under this many hours left: very high urgency'),
    ('urgency_high_hours', 3.0000, 'Under this many hours left: high urgency'),
    ('urgency_medium_hours', 6.0000, 'Under this many hours left: medium urgency'),
    ('persist_top_n', 10.0000, 'How many ranked recipients are stored per donation');

-- One row per (donation, recipient) suggestion or response.
-- The generated column plus its UNIQUE index makes "a donation can be accepted by at most one recipient"
-- a rule the DATABASE enforces, even if two requests race each other.
CREATE TABLE IF NOT EXISTS matches (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    donation_id INT NOT NULL,
    recipient_id INT NOT NULL,
    origin VARCHAR(20) NOT NULL DEFAULT 'algorithm',
    status VARCHAR(20) NOT NULL DEFAULT 'suggested',
    rank_position SMALLINT UNSIGNED NULL,
    score DECIMAL(5, 2) NOT NULL,
    distance_km DECIMAL(7, 2) NOT NULL,
    score_breakdown LONGTEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    responded_at DATETIME NULL,
    accepted_donation_id INT GENERATED ALWAYS AS (CASE WHEN status = 'accepted' THEN donation_id ELSE NULL END) STORED,
    UNIQUE KEY uq_matches_donation_recipient (donation_id, recipient_id),
    UNIQUE KEY uq_matches_one_accepted (accepted_donation_id),
    KEY idx_matches_recipient_status (recipient_id, status),
    KEY idx_matches_donation_rank (donation_id, rank_position),
    CONSTRAINT fk_matches_donation FOREIGN KEY (donation_id) REFERENCES donations(id) ON DELETE CASCADE,
    CONSTRAINT fk_matches_recipient FOREIGN KEY (recipient_id) REFERENCES recipients(id) ON DELETE CASCADE,
    CONSTRAINT chk_matches_origin CHECK (origin IN ('algorithm', 'recipient_request')),
    CONSTRAINT chk_matches_status CHECK (status IN ('suggested', 'accepted', 'rejected', 'expired', 'cancelled')),
    CONSTRAINT chk_matches_score CHECK (score >= 0 AND score <= 100),
    CONSTRAINT chk_matches_distance CHECK (distance_km >= 0),
    CONSTRAINT chk_matches_breakdown CHECK (score_breakdown IS NULL OR JSON_VALID(score_breakdown))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
