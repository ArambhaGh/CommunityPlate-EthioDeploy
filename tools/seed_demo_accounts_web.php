<?php
/**
 * Hosted demo seeder. Invoke once with POST header X-Demo-Seed-Key.
 * Set DEMO_SEED_KEY in the hosting service environment first.
 * Creates/resets the three demo roles and adds sample approved listings.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405); exit(json_encode(['error'=>'POST required']));
}
$key = getenv('DEMO_SEED_KEY') ?: ($_SERVER['DEMO_SEED_KEY'] ?? $_ENV['DEMO_SEED_KEY'] ?? '');
$provided = $_SERVER['HTTP_X_DEMO_SEED_KEY'] ?? '';
if ($key === '' || !hash_equals($key, $provided)) {
    http_response_code(403); exit(json_encode(['error'=>'Invalid setup key']));
}
require_once __DIR__ . '/../config/database.php';
$db = getDbConnection();

function cp_has_column(PDO $db, string $table, string $column): bool {
    $q=$db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
    $q->execute([$table,$column]); return (int)$q->fetchColumn()>0;
}
function cp_ensure_column(PDO $db, string $table, string $column, string $definition): void {
    if (!cp_has_column($db,$table,$column)) $db->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
}
function cp_upsert_account(PDO $db, string $table, string $keyColumn, string $keyValue, array $values): int {
    $q=$db->prepare("SELECT id FROM `$table` WHERE `$keyColumn`=? LIMIT 1"); $q->execute([$keyValue]); $id=(int)$q->fetchColumn();
    if ($id) {
        $sets=[]; $args=[];
        foreach ($values as $col=>$value) { $sets[]="`$col`=?"; $args[]=$value; }
        $args[]=$id; $db->prepare("UPDATE `$table` SET ".implode(',',$sets)." WHERE id=?")->execute($args);
        return $id;
    }
    $cols=array_keys($values); $quoted=array_map(fn($x)=>"`$x`",$cols);
    $sql="INSERT INTO `$table` (".implode(',',$quoted).") VALUES (".implode(',',array_fill(0,count($cols),'?')).")";
    $db->prepare($sql)->execute(array_values($values)); return (int)$db->lastInsertId();
}
try {
    // Required by the hosted API login/token flow; additive and safe to repeat.
    $db->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, role VARCHAR(20) NOT NULL,
        identifier VARCHAR(255) NOT NULL, ip_address VARCHAR(45) NOT NULL,
        success TINYINT(1) NOT NULL DEFAULT 0, attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_login_attempts_identifier (role,identifier,attempted_at),
        INDEX idx_login_attempts_ip (ip_address,attempted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS api_tokens (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, owner_type VARCHAR(20) NOT NULL,
        owner_id INT NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, label VARCHAR(80) NULL,
        expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_used_at DATETIME NULL, KEY idx_api_tokens_owner (owner_type,owner_id),
        KEY idx_api_tokens_expiry (expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Ensure the organisation profile fields expected by the current web app exist.
    $recipientColumns = [
        'organization_name'=>"VARCHAR(255) NULL", 'phone'=>"VARCHAR(20) NULL", 'address'=>"TEXT NULL",
        'latitude'=>"DECIMAL(10,8) NULL", 'longitude'=>"DECIMAL(11,8) NULL",
        'capacity_meals'=>"INT UNSIGNED NOT NULL DEFAULT 0", 'max_radius_km'=>"DECIMAL(5,1) NOT NULL DEFAULT 15.0",
        'diet_requirement'=>"VARCHAR(20) NOT NULL DEFAULT 'any'", 'requires_nut_free'=>"TINYINT(1) NOT NULL DEFAULT 0",
        'requires_dairy_free'=>"TINYINT(1) NOT NULL DEFAULT 0", 'preferred_category_id'=>"INT UNSIGNED NULL",
        'is_verified'=>"TINYINT(1) NOT NULL DEFAULT 0", 'is_active'=>"TINYINT(1) NOT NULL DEFAULT 1"
    ];
    foreach ($recipientColumns as $col=>$definition) cp_ensure_column($db,'recipients',$col,$definition);

    $donorEmail='demo.donor@communityplate.local'; $donorPassword='DonorDemo@2026!';
    $ngoEmail='demo.ngo@communityplate.local'; $ngoPassword='NgoDemo@2026!';
    $adminUser='demo_admin'; $adminPassword='AdminDemo@2026!';
    $donorId=cp_upsert_account($db,'donors','contact_email',$donorEmail,[
        'business_name'=>'Green Bowl Kitchen','contact_email'=>$donorEmail,
        'password_hash'=>password_hash($donorPassword,PASSWORD_DEFAULT),
        'address'=>'Jayanagar, Bengaluru, Karnataka, India','phone'=>'9876543210',
        'latitude'=>12.9250,'longitude'=>77.5838
    ]);
    $ngoId=cp_upsert_account($db,'recipients','email',$ngoEmail,[
        'display_name'=>'Demo Coordinator','email'=>$ngoEmail,
        'password_hash'=>password_hash($ngoPassword,PASSWORD_DEFAULT),
        'organization_name'=>'Bengaluru Community Kitchen','phone'=>'9876543211',
        'address'=>'Basavanagudi, Bengaluru, Karnataka, India','latitude'=>12.9416,'longitude'=>77.5681,
        'capacity_meals'=>150,'max_radius_km'=>20,'diet_requirement'=>'any',
        'requires_nut_free'=>0,'requires_dairy_free'=>0,'preferred_category_id'=>null,
        'is_verified'=>1,'is_active'=>1
    ]);
    $adminId=cp_upsert_account($db,'admins','username',$adminUser,[
        'username'=>$adminUser,'password_hash'=>password_hash($adminPassword,PASSWORD_DEFAULT)
    ]);

    // Add a small, realistic set of listings. Build the INSERT from columns present
    // so this also works on a database where some optional migrations are pending.
    $items=[
        ['Fresh vegetable pulao and dal — 40 meals',40,'meals',1],
        ['Assorted whole wheat bread loaves — 25 packs',25,'items',2],
        ['Seasonal bananas and apples — 18 kg',18,'kg',3],
        ['Sealed rice and lentil meal kits — 30 packs',30,'items',4],
        ['Fresh curd cups — 20 servings',20,'items',5]
    ];
    $created=0; $existing=0;
    foreach($items as $i=>$item) {
        [$description,$qty,$unit,$categoryId]=$item;
        $q=$db->prepare('SELECT id FROM donations WHERE donor_id=? AND description=? LIMIT 1');
        $q->execute([$donorId,$description]); if($q->fetchColumn()) {$existing++;continue;}
        $day=$i+2; $date=date('Y-m-d',strtotime("+$day days"));
        $values=[
            'donor_id'=>$donorId,'description'=>$description,
            'pickup_instructions'=>'Demo pickup counter at Green Bowl Kitchen, Jayanagar, Bengaluru. Please contact the donor before arriving.',
            'pickup_start_time'=>$date.' 11:00:00','pickup_end_time'=>$date.' 15:00:00',
            'status'=>'approved','quantity'=>$qty.' '.$unit,
            'is_vegetarian'=>1,'is_vegan'=>($i===1||$i===2||$i===3)?1:0,'is_Non_Veg'=>0
        ];
        if(cp_has_column($db,'donations','food_category_id')) $values['food_category_id']=$categoryId;
        if(cp_has_column($db,'donations','quantity_value')) $values['quantity_value']=$qty;
        if(cp_has_column($db,'donations','quantity_unit')) $values['quantity_unit']=$unit;
        if(cp_has_column($db,'donations','diet_type')) $values['diet_type']=($i===0||$i===4)?'vegetarian':'vegan';
        if(cp_has_column($db,'donations','prepared_at')) $values['prepared_at']=date('Y-m-d H:i:s');
        if(cp_has_column($db,'donations','expires_at')) $values['expires_at']=$date.' 18:00:00';
        if(cp_has_column($db,'donations','storage_condition')) $values['storage_condition']=($i===0||$i===4)?'refrigerated':'room_temp';
        if(cp_has_column($db,'donations','lifecycle_status')) $values['lifecycle_status']='pending';
        $cols=array_keys($values); $quoted=array_map(fn($x)=>"`$x`",$cols);
        $sql="INSERT INTO donations (".implode(',',$quoted).") VALUES (".implode(',',array_fill(0,count($cols),'?')).")";
        $db->prepare($sql)->execute(array_values($values)); $created++;
    }
    $db->prepare('DELETE FROM login_attempts WHERE (role=? AND identifier=?) OR (role=? AND identifier=?) OR (role=? AND identifier=?)')
       ->execute(['donor',$donorEmail,'recipient',$ngoEmail,'admin',$adminUser]);
    echo json_encode([
        'ok'=>true,'accounts'=>[
            'donor'=>['email'=>$donorEmail,'password'=>$donorPassword,'id'=>$donorId],
            'organisation'=>['email'=>$ngoEmail,'password'=>$ngoPassword,'id'=>$ngoId,'verified'=>true],
            'admin'=>['username'=>$adminUser,'password'=>$adminPassword,'id'=>$adminId]
        ],
        'listings'=>['created'=>$created,'already_present'=>$existing],
        'note'=>'Fictional demo accounts and sample food listings were seeded into this hosted database.'
    ],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
} catch(Throwable $e) {
    error_log('Community Plate hosted demo seeder failed: '.$e->getMessage());
    http_response_code(500); echo json_encode(['error'=>'Demo setup failed. Check service logs for the exact database error.']);
}
