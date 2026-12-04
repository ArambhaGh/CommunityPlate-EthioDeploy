<?php
/**
 * One-time, additive repair for a hosted Community Plate database where migrations
 * 004/005 stopped part-way through. POST with X-Demo-Seed-Key and DEMO_SEED_KEY.
 * Safe to repeat. Does not drop tables, delete rows, or reset existing accounts.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit(json_encode(['ok'=>false,'error'=>'POST required']));
}
$key = getenv('DEMO_SEED_KEY') ?: ($_SERVER['DEMO_SEED_KEY'] ?? $_ENV['DEMO_SEED_KEY'] ?? '');
$provided = $_SERVER['HTTP_X_DEMO_SEED_KEY'] ?? '';
if ($key === '' || !hash_equals($key, $provided)) {
    http_response_code(403);
    exit(json_encode(['ok'=>false,'error'=>'Invalid setup key']));
}
require_once __DIR__ . '/../config/database.php';

function cp_repair_has_table(PDO $db, string $table): bool {
    $q=$db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
    $q->execute([$table]); return (int)$q->fetchColumn()>0;
}
function cp_repair_has_column(PDO $db, string $table, string $column): bool {
    $q=$db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
    $q->execute([$table,$column]); return (int)$q->fetchColumn()>0;
}
function cp_repair_add_column(PDO $db, string $table, string $column, string $definition): void {
    if (!cp_repair_has_column($db,$table,$column)) {
        $db->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
    }
}
try {
    $db=getDbConnection();
    $created=[];
    // The original baseline uses INT primary keys for donations and recipients.
    // Keep matching foreign-key columns compatible with that schema.
    if (!cp_repair_has_table($db,'matches')) {
        $db->exec("CREATE TABLE matches (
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
            KEY idx_matches_donation_recipient (donation_id,recipient_id),
            KEY idx_matches_recipient_status (recipient_id,status),
            KEY idx_matches_donation_rank (donation_id,rank_position)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $created[]='matches';
    }
    if (!cp_repair_has_table($db,'matching_config')) {
        $db->exec("CREATE TABLE matching_config (
            config_key VARCHAR(50) NOT NULL PRIMARY KEY,
            config_value DECIMAL(12,4) NOT NULL,
            description VARCHAR(255) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $created[]='matching_config';
    }
    $db->exec("INSERT IGNORE INTO matching_config (config_key,config_value,description) VALUES
      ('w_distance',0.3000,'Weight of closeness between donor and recipient'),
      ('w_timeliness',0.2500,'Weight of remaining pickup time'),
      ('w_capacity',0.2000,'Weight of recipient capacity fit'),
      ('w_compatibility',0.1500,'Weight of food category fit'),
      ('w_reliability',0.1000,'Weight of recipient pickup reliability'),
      ('distance_reference_km',15.0000,'Distance score reference in kilometres'),
      ('assumed_speed_kmph',20.0000,'Assumed travel speed'),
      ('reliability_prior',0.7000,'Prior completion rate'),
      ('reliability_prior_strength',5.0000,'Prior sample strength'),
      ('urgency_very_high_hours',1.0000,'Very high urgency threshold'),
      ('urgency_high_hours',3.0000,'High urgency threshold'),
      ('urgency_medium_hours',6.0000,'Medium urgency threshold'),
      ('persist_top_n',10.0000,'Maximum ranked candidates')");
    cp_repair_add_column($db,'donations','lifecycle_status',"VARCHAR(20) NOT NULL DEFAULT 'created'");
    $db->exec("UPDATE donations SET lifecycle_status=CASE
        WHEN status='approved' THEN 'pending'
        WHEN status='expired' THEN 'expired'
        WHEN status='denied' THEN 'rejected'
        ELSE lifecycle_status END
      WHERE lifecycle_status='created'");
    $db->exec("CREATE TABLE IF NOT EXISTS donation_status_history (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        donation_id INT NOT NULL,
        from_status VARCHAR(20) NULL,
        to_status VARCHAR(20) NOT NULL,
        actor_role VARCHAR(20) NOT NULL,
        actor_id INT NULL,
        note VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_history_donation (donation_id,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!cp_repair_has_table($db,'donation_status_history')) $created[]='donation_status_history';
    $db->exec("CREATE TABLE IF NOT EXISTS pickups (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        match_id BIGINT UNSIGNED NOT NULL,
        scheduled_at DATETIME NOT NULL,
        picked_up_at DATETIME NULL,
        delivered_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_pickups_match (match_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!cp_repair_has_table($db,'pickups')) $created[]='pickups';
    $db->exec("CREATE TABLE IF NOT EXISTS notifications (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        donor_id INT NULL,
        recipient_id INT NULL,
        type VARCHAR(40) NOT NULL,
        message VARCHAR(300) NOT NULL,
        link VARCHAR(255) NULL,
        is_read TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_notifications_donor (donor_id,is_read,created_at),
        KEY idx_notifications_recipient (recipient_id,is_read,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!cp_repair_has_table($db,'notifications')) $created[]='notifications';
    $db->exec("CREATE TABLE IF NOT EXISTS api_tokens (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $missing=[];
    foreach ([
      'matches'=>['id','donation_id','recipient_id','status','score','distance_km','rank_position'],
      'donations'=>['lifecycle_status'],
      'donation_status_history'=>['id','donation_id','to_status'],
      'pickups'=>['id','match_id','scheduled_at'],
      'notifications'=>['id','donor_id','recipient_id','type','message'],
      'api_tokens'=>['id','owner_type','owner_id','token_hash','expires_at']
    ] as $table=>$columns) {
      foreach($columns as $column) if(!cp_repair_has_column($db,$table,$column)) $missing[]="$table.$column";
    }
    if ($missing) throw new RuntimeException('Schema repair incomplete: '.implode(', ',$missing));
    echo json_encode(['ok'=>true,'created'=>$created,'schema_ready'=>true,'message'=>'Workflow tables and lifecycle column are ready. Existing records were preserved.'],JSON_PRETTY_PRINT);
} catch (Throwable $e) {
    error_log('Community Plate schema repair failed: '.$e->getMessage());
    http_response_code(500);
    echo json_encode(['ok'=>false,'error'=>'Schema repair failed. Check EthioDeploy logs.']);
}
