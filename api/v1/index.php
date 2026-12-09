<?php
/** Community Plate API v1. All writes are validated and role-scoped; workflow changes delegate to DonationWorkflow. */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/helpers.php';
require_once __DIR__ . '/../../src/Services/DonationWorkflow.php';
require_once __DIR__ . '/../../src/Services/AnalyticsService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
$origin = isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '';
$allowed = defined('APP_API_ORIGIN') ? APP_API_ORIGIN : '';
if ($allowed !== '' && hash_equals($allowed, $origin)) { header('Access-Control-Allow-Origin: ' . $allowed); header('Vary: Origin'); }
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, PATCH, OPTIONS');
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function api_respond($data, $status) { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit; }
function api_body() { $raw = file_get_contents('php://input'); $data = json_decode($raw ? $raw : '{}', true); return is_array($data) ? $data : []; }
function api_bearer() {
    // Apache/mod_php and some CGI/FastCGI setups do not populate HTTP_AUTHORIZATION
    // unless it is explicitly forwarded. Check common server variables and headers.
    $h = isset($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '';
    if ($h === '' && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $h = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    if ($h === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $name => $value) {
                if (strcasecmp($name, 'Authorization') === 0) {
                    $h = $value;
                    break;
                }
            }
        }
    }
    return preg_match('/Bearer\\s+(.+)/i', $h, $m) ? trim($m[1]) : '';
}
function api_ip() { return substr(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0', 0, 45); }
function api_login_locked(PDO $db, $role, $identifier) {
    $q = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE role = ? AND identifier = ? AND ip_address = ? AND success = 0 AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
    $q->execute(array($role, $identifier, api_ip())); return (int)$q->fetchColumn() >= 8;
}
function api_login_record(PDO $db, $role, $identifier, $success) {
    $q = $db->prepare('INSERT INTO login_attempts (role, identifier, ip_address, success) VALUES (?, ?, ?, ?)');
    $q->execute(array($role, $identifier, api_ip(), $success ? 1 : 0));
}
function api_current_user(PDO $db) {
    $token = api_bearer(); if (!$token) return null;
    $q = $db->prepare('SELECT owner_type, owner_id, id FROM api_tokens WHERE token_hash = ? AND expires_at > NOW() LIMIT 1');
    $q->execute(array(hash('sha256', $token))); $row = $q->fetch(); if (!$row) return null;
    // Tokens must stop working as soon as an account is disabled or removed.
    // Keep identifiers selected from this fixed role map; never interpolate a client value.
    $accountQueries = array(
        'donor' => array('SELECT 1 FROM donors WHERE id = ?', false),
        'recipient' => array('SELECT is_active FROM recipients WHERE id = ?', true),
        'admin' => array('SELECT 1 FROM admins WHERE id = ?', false),
    );
    if (!isset($accountQueries[$row['owner_type']])) {
        $db->prepare('DELETE FROM api_tokens WHERE id = ?')->execute(array($row['id']));
        return null;
    }
    list($accountSql, $mustBeActive) = $accountQueries[$row['owner_type']];
    $account = $db->prepare($accountSql);
    $account->execute(array((int)$row['owner_id']));
    $accountState = $account->fetchColumn();
    if ($accountState === false || ($mustBeActive && (int)$accountState !== 1)) {
        $db->prepare('DELETE FROM api_tokens WHERE id = ?')->execute(array($row['id']));
        return null;
    }
    $db->prepare('UPDATE api_tokens SET last_used_at = NOW() WHERE id = ?')->execute(array($row['id']));
    return array('role' => $row['owner_type'], 'id' => (int)$row['owner_id'], 'token_id' => (int)$row['id']);
}
function api_require_user(PDO $db, $role = null) {
    $u = api_current_user($db); if (!$u) api_respond(array('error'=>'Authentication required'), 401);
    if ($role && $u['role'] !== $role) api_respond(array('error'=>'This action is not available for your account'), 403); return $u;
}
function api_has_table(PDO $db, $table) {
    $q = $db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $q->execute(array($table));
    return (int)$q->fetchColumn() > 0;
}
function api_has_column(PDO $db, $table, $column) {
    $q = $db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
    $q->execute(array($table, $column));
    return (int)$q->fetchColumn() > 0;
}
function api_donation_row($r, $locationMode = 'exact') {
    $latitude = isset($r['latitude']) && $r['latitude'] !== null ? (float)$r['latitude'] : null;
    $longitude = isset($r['longitude']) && $r['longitude'] !== null ? (float)$r['longitude'] : null;
    if ($locationMode === 'hidden') {
        $latitude = null;
        $longitude = null;
    } elseif ($locationMode === 'approximate') {
        // Public and pre-acceptance views only need neighbourhood-level precision.
        // Rounding to two decimals is roughly 1 km at the equator and avoids returning
        // the exact coordinates supplied by the donor.
        $latitude = $latitude === null ? null : round($latitude, 2);
        $longitude = $longitude === null ? null : round($longitude, 2);
    }
    return array('id'=>(int)$r['id'], 'title'=>$r['description'], 'description'=>$r['description'], 'donor'=>$r['business_name'],
        'address'=>isset($r['public_address']) ? $r['public_address'] : 'Location shared after acceptance',
        'category'=>!empty($r['category_name']) ? $r['category_name'] : 'Food',
        'quantity'=>isset($r['quantity_value']) && $r['quantity_value'] !== null ? (float)$r['quantity_value'] : $r['quantity'],
        'unit'=>isset($r['quantity_unit']) ? $r['quantity_unit'] : '', 'diet'=>isset($r['diet_type']) ? $r['diet_type'] : 'not_specified',
        'storage'=>isset($r['storage_condition']) ? $r['storage_condition'] : 'not_specified', 'pickup_start'=>$r['pickup_start_time'],
        'pickup_end'=>$r['pickup_end_time'], 'expires_at'=>isset($r['expires_at']) ? $r['expires_at'] : null,
        'status'=>isset($r['lifecycle_status']) ? $r['lifecycle_status'] : $r['status'],
        'latitude'=>$latitude, 'longitude'=>$longitude);
}
function api_fetch_donation(PDO $db, $id) {
    $hasCategory = api_has_table($db, 'food_categories') && api_has_column($db, 'donations', 'food_category_id');
    $categoryJoin = $hasCategory ? ' LEFT JOIN food_categories fc ON fc.id=dn.food_category_id ' : ' ';
    $categorySelect = $hasCategory ? 'fc.name AS category_name' : 'NULL AS category_name';
    $q=$db->prepare("SELECT dn.*, d.business_name, d.address AS donor_address, d.latitude, d.longitude, $categorySelect FROM donations dn JOIN donors d ON d.id=dn.donor_id $categoryJoin WHERE dn.id=?");
    $q->execute(array((int)$id)); return $q->fetch();
}
function api_can_view_donation(PDO $db, $u, $donation) {
    if ($u['role']==='admin' || ($u['role']==='donor' && (int)$donation['donor_id']===(int)$u['id'])) return true;
    if ($u['role']==='recipient') { $q=$db->prepare("SELECT 1 FROM matches WHERE donation_id=? AND recipient_id=? AND status IN ('accepted','suggested') LIMIT 1"); $q->execute(array($donation['id'],$u['id'])); return (bool)$q->fetchColumn(); }
    return false;
}
function api_profile(PDO $db, $u) {
    if ($u['role']==='admin') { $q=$db->prepare('SELECT id, username FROM admins WHERE id=?'); $q->execute(array($u['id'])); $r=$q->fetch(); return $r ? array('id'=>(int)$r['id'],'role'=>'admin','name'=>$r['username'],'email'=>'') : null; }
    $table=$u['role']==='donor'?'donors':'recipients'; $q=$db->prepare("SELECT * FROM `$table` WHERE id=?"); $q->execute(array($u['id'])); $r=$q->fetch(); if(!$r)return null;
    return array('id'=>(int)$u['id'],'role'=>$u['role'],'name'=>$u['role']==='donor'?$r['business_name']:(!empty($r['organization_name'])?$r['organization_name']:$r['display_name']),
        'email'=>$u['role']==='donor'?$r['contact_email']:$r['email'], 'verified'=>$u['role']==='recipient'?(bool)$r['is_verified']:true,
        'active'=>$u['role']==='recipient'?(bool)$r['is_active']:true);
}
function api_require_donation(PDO $db, $id, $u) {
    $d=api_fetch_donation($db,$id); if(!$d)api_respond(array('error'=>'Donation not found'),404);
    if(!api_can_view_donation($db,$u,$d))api_respond(array('error'=>'You do not have access to this donation'),403); return $d;
}

try {
    $db=getDbConnection(); $method=$_SERVER['REQUEST_METHOD'];
    // EthioDeploy's Nginx serves existing PHP files but does not rewrite arbitrary nested API paths.
    // Accept the route in ?route=... so requests reach this front controller reliably.
    $path = isset($_GET['route']) ? (string) $_GET['route'] : '';
    if ($path === '') {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $path = preg_replace('#^.*/api/v1(?:/index\.php)?#', '', $path);
    }
    $path = '/' . ltrim($path, '/');
    if ($path === '/') { $path = '/'; }
    if ($method==='GET' && $path==='/health') api_respond(array('ok'=>true,'service'=>'Community Plate API','version'=>'v1'),200);

    // Demo-friendly bootstrap: migration 006 is a single additive table. If the
    // hosting database has not run the CLI migration yet, create that table here
    // so authentication can still be demonstrated. The normal migration remains
    // safe to run later because it uses CREATE TABLE IF NOT EXISTS.
    $db->exec("CREATE TABLE IF NOT EXISTS api_tokens (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");


    if ($method==='POST' && $path==='/auth/register') {
        // The React website uses this endpoint; keep its validation aligned with the
        // existing donor/organisation registration forms.
        require_once __DIR__ . '/../../config/validation.php';
        $b = api_body();
        $role = isset($b['role']) ? $b['role'] : '';
        if (!in_array($role, array('donor', 'recipient'), true)) {
            api_respond(array('error' => 'Choose donor or organisation registration'), 422);
        }

        $name = trim((string)(isset($b['name']) ? $b['name'] : ''));
        $email = strtolower(trim((string)(isset($b['email']) ? $b['email'] : '')));
        $phone = trim((string)(isset($b['phone']) ? $b['phone'] : ''));
        $address = trim((string)(isset($b['address']) ? $b['address'] : ''));
        $password = (string)(isset($b['password']) ? $b['password'] : '');
        $confirm = (string)(isset($b['confirm_password']) ? $b['confirm_password'] : '');

        if ($name === '' || $email === '' || $address === '' || $password === '') {
            api_respond(array('error' => 'Please complete all required fields'), 422);
        }
        if (strlen($name) > 255 || strlen($address) > 1000 || !is_valid_email($email)) {
            api_respond(array('error' => 'Enter a valid name, email address and address'), 422);
        }
        if ($phone !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $phone)) {
            api_respond(array('error' => 'Please enter a valid phone number'), 422);
        }
        if (strlen($password) < 8) {
            api_respond(array('error' => 'Password must be at least 8 characters long'), 422);
        }
        if ($password !== $confirm) {
            api_respond(array('error' => 'Passwords do not match'), 422);
        }

        $latRaw = isset($b['latitude']) ? (string)$b['latitude'] : '';
        $lngRaw = isset($b['longitude']) ? (string)$b['longitude'] : '';
        list($latitude, $longitude, $coordinateError) = parse_coordinates($latRaw, $lngRaw);
        if ($coordinateError !== null) {
            api_respond(array('error' => $coordinateError), 422);
        }

        if ($role === 'donor') {
            $q = $db->prepare('SELECT id FROM donors WHERE contact_email = ? LIMIT 1');
            $q->execute(array($email));
            if ($q->fetchColumn()) api_respond(array('error' => 'Email already registered. Please log in instead.'), 409);

            $q = $db->prepare('INSERT INTO donors (business_name, contact_email, password_hash, address, phone, latitude, longitude) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $q->execute(array($name, $email, password_hash($password, PASSWORD_DEFAULT), $address, $phone, $latitude, $longitude));
            $newId = (int)$db->lastInsertId();
        } else {
            require_once __DIR__ . '/../../config/recipient_validation.php';
            $categoryRows = $db->query('SELECT id FROM food_categories WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN);
            $categoryIds = array_map('intval', $categoryRows);
            $profileInput = array(
                'organization_name' => $name,
                'phone' => $phone,
                'address' => $address,
                'latitude' => $latRaw,
                'longitude' => $lngRaw,
                'capacity_meals' => isset($b['capacity_meals']) ? (string)$b['capacity_meals'] : '',
                'max_radius_km' => isset($b['max_radius_km']) ? (string)$b['max_radius_km'] : '15',
                'diet_requirement' => isset($b['diet_requirement']) ? (string)$b['diet_requirement'] : 'any',
                'requires_nut_free' => 0,
                'requires_dairy_free' => 0,
                'preferred_category_id' => ''
            );
            list($profile, $profileErrors) = validate_recipient_profile($profileInput, $categoryIds);
            if ($profileErrors) api_respond(array('error' => implode(' ', $profileErrors)), 422);

            $q = $db->prepare('SELECT id FROM recipients WHERE email = ? LIMIT 1');
            $q->execute(array($email));
            if ($q->fetchColumn()) api_respond(array('error' => 'Email already registered. Please log in instead.'), 409);

            $displayName = trim((string)(isset($b['display_name']) ? $b['display_name'] : ''));
            if ($displayName === '') $displayName = 'Organisation coordinator';
            $q = $db->prepare('INSERT INTO recipients (display_name, email, password_hash, organization_name, phone, address, latitude, longitude, capacity_meals, max_radius_km, diet_requirement, requires_nut_free, requires_dairy_free, preferred_category_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $q->execute(array(
                substr($displayName, 0, 100), $email, password_hash($password, PASSWORD_DEFAULT),
                $profile['organization_name'], $profile['phone'], $profile['address'],
                $profile['latitude'], $profile['longitude'], $profile['capacity_meals'],
                $profile['max_radius_km'], $profile['diet_requirement'],
                $profile['requires_nut_free'], $profile['requires_dairy_free'], $profile['preferred_category_id']
            ));
            $newId = (int)$db->lastInsertId();
        }

        api_respond(array(
            'ok' => true,
            'message' => $role === 'recipient'
                ? 'Registration successful. Your organisation can sign in now; an administrator must verify it before matching.'
                : 'Registration successful. You can now sign in.',
            'user' => array('id' => $newId, 'role' => $role)
        ), 201);
    }

    if ($method==='POST' && $path==='/auth/login') {
        $b=api_body(); $role=isset($b['role'])?$b['role']:''; $identifier=trim((string)(isset($b['email'])?$b['email']:(isset($b['username'])?$b['username']:''))); $password=(string)(isset($b['password'])?$b['password']:'');
        if(!in_array($role,array('donor','recipient','admin'),true)||$identifier===''||$password==='')api_respond(array('error'=>'Enter a valid role, username/email and password'),422);
        if(api_login_locked($db,$role,$identifier))api_respond(array('error'=>'Too many attempts. Wait 15 minutes and try again.'),429);
        if($role==='admin'){$q=$db->prepare('SELECT id,password_hash FROM admins WHERE username=? LIMIT 1');$q->execute(array($identifier));}
        else{$table=$role==='donor'?'donors':'recipients';$col=$role==='donor'?'contact_email':'email';$q=$db->prepare("SELECT id,password_hash".($role==='recipient'?',is_active':'')." FROM `$table` WHERE `$col`=? LIMIT 1");$q->execute(array($identifier));}
        $r=$q->fetch(); $valid=$r&&password_verify($password,$r['password_hash'])&&($role!=='recipient'||(int)$r['is_active']===1);
        api_login_record($db,$role,$identifier,$valid);
        if(!$valid)api_respond(array('error'=>'Invalid credentials or inactive account'),401);
        $raw=bin2hex(random_bytes(32));$expires=date('Y-m-d H:i:s',time()+60*60*24*30);
        $db->prepare('INSERT INTO api_tokens (owner_type,owner_id,token_hash,label,expires_at) VALUES (?,?,?,?,?)')->execute(array($role,(int)$r['id'],hash('sha256',$raw),substr(isset($b['device'])?$b['device']:'Community Plate client',0,80),$expires));
        api_respond(array('token'=>$raw,'token_type'=>'Bearer','expires_at'=>$expires,'user'=>array('id'=>(int)$r['id'],'role'=>$role)),200);
    }
    if ($method==='GET' && $path==='/donations') {
        // Support both the current structured schema and the original baseline
        // schema while the host's additive migrations are being brought up to date.
        $hasLifecycle = api_has_column($db, 'donations', 'lifecycle_status');
        $hasExpiry = api_has_column($db, 'donations', 'expires_at');
        $hasCategory = api_has_table($db, 'food_categories') && api_has_column($db, 'donations', 'food_category_id');
        $categoryJoin = $hasCategory ? ' LEFT JOIN food_categories fc ON fc.id=dn.food_category_id ' : ' ';
        $categorySelect = $hasCategory ? 'fc.name AS category_name' : 'NULL AS category_name';
        $availability = $hasLifecycle
            ? "dn.lifecycle_status IN ('pending','matched')"
            : "dn.status = 'approved'";
        $deadline = $hasExpiry
            ? 'LEAST(dn.pickup_end_time, COALESCE(dn.expires_at, dn.pickup_end_time))'
            : 'dn.pickup_end_time';
        $sql = "SELECT dn.*, d.business_name, d.latitude, d.longitude, $categorySelect
                FROM donations dn
                JOIN donors d ON d.id=dn.donor_id
                $categoryJoin
                WHERE $availability AND $deadline > NOW()
                ORDER BY dn.pickup_end_time ASC LIMIT 100";
        $rows=$db->query($sql)->fetchAll();
        $data=array();
        foreach($rows as $r){
            $r['public_address']='Location shared after acceptance';
            $data[]=api_donation_row($r, 'approximate');
        }
        api_respond(array('data'=>$data),200);
    }
    if ($method==='GET' && $path==='/auth/me') { $u=api_require_user($db);$p=api_profile($db,$u);if(!$p)api_respond(array('error'=>'Account not found'),404);api_respond(array('user'=>$p),200); }
    if ($method==='POST' && $path==='/auth/logout') { $u=api_require_user($db);$db->prepare('DELETE FROM api_tokens WHERE id=?')->execute(array($u['token_id']));api_respond(array('ok'=>true),200); }

    if ($method==='GET' && $path==='/dashboard') {
        $u=api_require_user($db);
        if($u['role']==='admin'){$a=new AnalyticsService($db);api_respond(array('stats'=>$a->summary(),'accounts'=>$a->accounts(),'donations'=>$a->donationCounts()),200);}
        if($u['role']==='donor'){$q=$db->prepare("SELECT COUNT(*) total, SUM(lifecycle_status='completed') completed, SUM(lifecycle_status IN ('created','pending','matched','accepted','pickup_scheduled','picked_up','delivered')) active, SUM(lifecycle_status='created') awaiting_approval FROM donations WHERE donor_id=?");}
        else{$q=$db->prepare("SELECT COUNT(DISTINCT d.id) total, SUM(d.lifecycle_status='completed') completed, SUM(d.lifecycle_status IN ('accepted','pickup_scheduled','picked_up','delivered')) active, 0 awaiting_approval FROM matches m JOIN donations d ON d.id=m.donation_id WHERE m.recipient_id=? AND m.status IN ('accepted','suggested')");}
        $q->execute(array($u['id']));$s=$q->fetch();api_respond(array('stats'=>$s),200);
    }
    if ($method==='GET' && $path==='/donations/mine') {
        $u=api_require_user($db,'donor');$q=$db->prepare('SELECT dn.*,d.business_name,d.address AS donor_address,d.latitude,d.longitude,fc.name AS category_name FROM donations dn JOIN donors d ON d.id=dn.donor_id LEFT JOIN food_categories fc ON fc.id=dn.food_category_id WHERE dn.donor_id=? ORDER BY dn.created_at DESC LIMIT 200');$q->execute(array($u['id']));$rows=$q->fetchAll();$data=array();foreach($rows as $r){$r['public_address']=$r['donor_address'];$data[]=api_donation_row($r);}api_respond(array('data'=>$data),200);
    }
    if ($method==='GET' && $path==='/recipient/matches') {
        $u=api_require_user($db,'recipient');$q=$db->prepare("SELECT dn.*,d.business_name,d.latitude,d.longitude,fc.name AS category_name,m.score,m.distance_km,m.score_breakdown,m.rank_position FROM matches m JOIN donations dn ON dn.id=m.donation_id JOIN donors d ON d.id=dn.donor_id LEFT JOIN food_categories fc ON fc.id=dn.food_category_id WHERE m.recipient_id=? AND m.status='suggested' AND dn.lifecycle_status IN ('pending','matched') AND dn.pickup_end_time>NOW() ORDER BY m.rank_position ASC,m.score DESC LIMIT 100");$q->execute(array($u['id']));$rows=$q->fetchAll();$data=array();foreach($rows as $r){$r['public_address']='Location shared after acceptance';$v=api_donation_row($r, 'approximate');$v['score']=(float)$r['score'];$v['distance_km']=round((float)$r['distance_km']);$v['score_breakdown']=json_decode($r['score_breakdown']? $r['score_breakdown']:'{}',true);if(isset($v['score_breakdown']['reasons'])&&is_array($v['score_breakdown']['reasons'])){$v['score_breakdown']['reasons']=array_values(array_filter($v['score_breakdown']['reasons'],function($reason){return strpos($reason,' km away (about ')===false;}));}if(isset($v['score_breakdown']['factors']['distance']['value'])){$v['score_breakdown']['factors']['distance']['value']=round((float)$v['score_breakdown']['factors']['distance']['value'],1);$v['score_breakdown']['factors']['distance']['points']=round((float)$v['score_breakdown']['factors']['distance']['points'],1);}$v['ml_probability']=isset($v['score_breakdown']['ml_probability'])?(float)$v['score_breakdown']['ml_probability']:null;$data[]=$v;}api_respond(array('data'=>$data),200);
    }
    if ($method==='GET' && $path==='/recipient/assignments') {
        $u=api_require_user($db,'recipient');
        $q=$db->prepare("SELECT dn.*,d.business_name,d.address AS donor_address,d.latitude,d.longitude,fc.name AS category_name,m.score,m.distance_km,p.scheduled_at,p.picked_up_at,p.delivered_at FROM matches m JOIN donations dn ON dn.id=m.donation_id JOIN donors d ON d.id=dn.donor_id LEFT JOIN food_categories fc ON fc.id=dn.food_category_id LEFT JOIN pickups p ON p.match_id=m.id WHERE m.recipient_id=? AND m.status='accepted' ORDER BY dn.created_at DESC LIMIT 100");
        $q->execute(array($u['id']));$rows=$q->fetchAll();$data=array();foreach($rows as $r){$r['public_address']=$r['donor_address'];$v=api_donation_row($r);$v['address']=$r['donor_address'];$v['latitude']=$r['latitude'];$v['longitude']=$r['longitude'];$v['score']=(float)$r['score'];$v['distance_km']=(float)$r['distance_km'];$v['scheduled_at']=$r['scheduled_at'];$v['picked_up_at']=$r['picked_up_at'];$v['delivered_at']=$r['delivered_at'];$data[]=$v;}api_respond(array('data'=>$data),200);
    }
    if ($method==='GET' && $path==='/profile') {
        $u=api_require_user($db);if($u['role']==='admin')api_respond(array('profile'=>api_profile($db,$u)),200);
        if($u['role']==='donor'){$q=$db->prepare('SELECT business_name,address,phone,latitude,longitude FROM donors WHERE id=?');}
        else{$q=$db->prepare('SELECT display_name,organization_name,address,phone,latitude,longitude,capacity_meals,max_radius_km,diet_requirement,requires_nut_free,requires_dairy_free,preferred_category_id,is_verified,is_active FROM recipients WHERE id=?');}
        $q->execute(array($u['id']));$profile=$q->fetch();if(!$profile)api_respond(array('error'=>'Profile not found'),404);api_respond(array('profile'=>$profile),200);
    }
    if ($method==='PATCH' && $path==='/profile') {
        $u=api_require_user($db);$b=api_body();
        if($u['role']==='admin')api_respond(array('error'=>'Admin profile editing is managed by the administrator account'),403);
        $lat=array_key_exists('latitude',$b)&&$b['latitude']!==''?(float)$b['latitude']:null;$lng=array_key_exists('longitude',$b)&&$b['longitude']!==''?(float)$b['longitude']:null;
        if(($lat===null)!==($lng===null)||($lat!==null&&($lat < -90||$lat>90||$lng < -180||$lng>180)))api_respond(array('error'=>'Enter a valid latitude and longitude pair'),422);
        if($u['role']==='donor'){
            $name=trim((string)(isset($b['business_name'])?$b['business_name']:''));$address=trim((string)(isset($b['address'])?$b['address']:''));$phone=trim((string)(isset($b['phone'])?$b['phone']:''));
            if($name===''||$address==='')api_respond(array('error'=>'Business name and address are required'),422);
            $q=$db->prepare('UPDATE donors SET business_name=?,address=?,phone=?,latitude=?,longitude=? WHERE id=?');$q->execute(array($name,$address,$phone,$lat,$lng,$u['id']));
        } else {
            $name=trim((string)(isset($b['organization_name'])?$b['organization_name']:''));$display=trim((string)(isset($b['display_name'])?$b['display_name']:''));$address=trim((string)(isset($b['address'])?$b['address']:''));$phone=trim((string)(isset($b['phone'])?$b['phone']:''));$capacity=isset($b['capacity_meals'])?(int)$b['capacity_meals']:0;$radius=isset($b['max_radius_km'])?(float)$b['max_radius_km']:15;$diet=isset($b['diet_requirement'])?$b['diet_requirement']:'any';
            if($name===''||$address===''||$capacity<0||$capacity>1000000||$radius<=0||$radius>200||!in_array($diet,array('any','vegetarian','vegan'),true))api_respond(array('error'=>'Check organisation name, address, capacity, radius and dietary requirement'),422);
            $preferred=isset($b['preferred_category_id'])&&$b['preferred_category_id']!==''?(int)$b['preferred_category_id']:null;if($preferred!==null){$cq=$db->prepare('SELECT 1 FROM food_categories WHERE id=? AND is_active=1');$cq->execute(array($preferred));if(!$cq->fetchColumn())api_respond(array('error'=>'Choose a valid preferred category'),422);}$q=$db->prepare('UPDATE recipients SET organization_name=?,display_name=?,address=?,phone=?,latitude=?,longitude=?,capacity_meals=?,max_radius_km=?,diet_requirement=?,requires_nut_free=?,requires_dairy_free=?,preferred_category_id=? WHERE id=?');$q->execute(array($name,$display,$address,$phone,$lat,$lng,$capacity,$radius,$diet,!empty($b['requires_nut_free'])?1:0,!empty($b['requires_dairy_free'])?1:0,$preferred,$u['id']));
        }
        api_respond(array('ok'=>true,'user'=>api_profile($db,$u)),200);
    }
    if ($method==='POST' && $path==='/flags') {
        $u=api_current_user($db);$b=api_body();$type=isset($b['flagged_type'])?$b['flagged_type']:'';$id=isset($b['flagged_id'])?(int)$b['flagged_id']:0;$reason=trim((string)(isset($b['reason'])?$b['reason']:''));
        if(!in_array($type,array('donation','donor','recipient'),true)||$id<1||$reason===''||strlen($reason)>2000)api_respond(array('error'=>'Provide a valid item and a short report reason'),422);
        $role=$u?$u['role']:'anonymous';if($role==='admin')$role='anonymous';$actor=$u&&$role!=='anonymous'?$u['id']:null;
        $q=$db->prepare("INSERT INTO flags (reporter_type,reporter_id,flagged_type,flagged_id,reason,status) VALUES (?,?,?,?,?,'pending')");$q->execute(array($role,$actor,$type,$id,$reason));api_respond(array('ok'=>true,'id'=>(int)$db->lastInsertId()),201);
    }
    if ($method==='GET' && $path==='/notifications') {
        $u=api_require_user($db);$col=$u['role']==='donor'?'donor_id':($u['role']==='recipient'?'recipient_id':null);if(!$col)api_respond(array('data'=>array()),200);
        $q=$db->prepare("SELECT id,type,message,link,is_read,created_at FROM notifications WHERE `$col`=? ORDER BY created_at DESC LIMIT 100");$q->execute(array($u['id']));api_respond(array('data'=>$q->fetchAll()),200);
    }
    if (preg_match('#^/notifications/(\d+)/read$#',$path,$m) && $method==='POST') {
        $u=api_require_user($db);$col=$u['role']==='donor'?'donor_id':($u['role']==='recipient'?'recipient_id':null);if(!$col)api_respond(array('error'=>'Not available'),403);
        $q=$db->prepare("UPDATE notifications SET is_read=1 WHERE id=? AND `$col`=?");$q->execute(array((int)$m[1],$u['id']));api_respond(array('ok'=>true),200);
    }
    if ($method==='POST' && $path==='/donations') {
        $u=api_require_user($db,'donor');$b=api_body();$title=trim((string)(isset($b['description'])?$b['description']:''));$start=isset($b['pickup_start_time'])?$b['pickup_start_time']:'';$end=isset($b['pickup_end_time'])?$b['pickup_end_time']:'';
        if($title===''||strlen($title)>2000||!$start||!$end||strtotime($end)<=time()||strtotime($end)<=strtotime($start))api_respond(array('error'=>'Provide a description and a valid future pickup window'),422);
        $qty=isset($b['quantity_value'])&&$b['quantity_value']!==''?(float)$b['quantity_value']:null;$unit=isset($b['quantity_unit'])?$b['quantity_unit']:null;
        if(($qty===null&&$unit!==null)||($qty!==null&&($qty<=0||$qty>100000||!in_array($unit,array('meals','kg','items','litres'),true))))api_respond(array('error'=>'Quantity or unit is invalid'),422);
        if(isset($b['food_category_id'])&&$b['food_category_id']!==''){$cq=$db->prepare('SELECT 1 FROM food_categories WHERE id=? AND is_active=1');$cq->execute(array((int)$b['food_category_id']));if(!$cq->fetchColumn())api_respond(array('error'=>'Choose a valid food category'),422);}
        $diet=isset($b['diet_type'])?$b['diet_type']:null;if($diet!==null&&!in_array($diet,array('vegan','vegetarian','non_vegetarian','mixed'),true))api_respond(array('error'=>'Diet type is invalid'),422);
        $storage=isset($b['storage_condition'])?$b['storage_condition']:null;if($storage!==null&&!in_array($storage,array('room_temp','refrigerated','frozen','hot'),true))api_respond(array('error'=>'Storage condition is invalid'),422);
        $db->beginTransaction();try{$sql="INSERT INTO donations (donor_id,description,pickup_instructions,pickup_start_time,pickup_end_time,status,quantity,food_category_id,quantity_value,quantity_unit,diet_type,storage_condition,prepared_at,expires_at,lifecycle_status) VALUES (?,?,?,?,?,'pending',?,?,?,?,?,?,?,?, 'created')";
            $db->prepare($sql)->execute(array($u['id'],$title,isset($b['pickup_instructions'])?$b['pickup_instructions']:null,$start,$end,$qty!==null?($qty.' '.$unit):null,isset($b['food_category_id'])?(int)$b['food_category_id']:null,$qty,$unit,$diet,$storage,isset($b['prepared_at'])&&$b['prepared_at']!==''?$b['prepared_at']:null,isset($b['expires_at'])&&$b['expires_at']!==''?$b['expires_at']:null));
            $id=(int)$db->lastInsertId();DonationWorkflow::recordCreated($db,$id,'donor',$u['id']);$db->commit();api_respond(array('ok'=>true,'id'=>$id,'status'=>'created'),201);
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
    if (preg_match('#^/donations/(\d+)$#',$path,$m) && $method==='GET') { $u=api_require_user($db);$d=api_require_donation($db,(int)$m[1],$u);$shareLocation=$u['role']==='admin'||($u['role']==='donor'&&(int)$d['donor_id']===(int)$u['id']);if($u['role']==='recipient'){$q=$db->prepare("SELECT 1 FROM matches WHERE donation_id=? AND recipient_id=? AND status='accepted' LIMIT 1");$q->execute(array((int)$m[1],$u['id']));$shareLocation=(bool)$q->fetchColumn();}$d['public_address']=$shareLocation?$d['donor_address']:'Location shared after acceptance';$out=api_donation_row($d, $shareLocation ? 'exact' : 'hidden');$out['pickup_instructions']=$shareLocation?$d['pickup_instructions']:null;$out['donor_address']=$shareLocation?$d['donor_address']:null;$out['latitude']=$shareLocation?$d['latitude']:null;$out['longitude']=$shareLocation?$d['longitude']:null;$extra=array();if($u['role']==='admin'){$q=$db->prepare("SELECT m.*,r.organization_name,r.display_name FROM matches m JOIN recipients r ON r.id=m.recipient_id WHERE m.donation_id=? ORDER BY m.rank_position ASC,m.score DESC");$q->execute(array((int)$m[1]));$extra=$q->fetchAll();foreach($extra as &$x){$x['score']=(float)$x['score'];$x['score_breakdown']=json_decode($x['score_breakdown']?$x['score_breakdown']:'{}',true);}unset($x);}api_respond(array('donation'=>$out,'history'=>(new DonationWorkflow($db))->history((int)$m[1]),'matches'=>$extra),200); }

    if ($method==='GET' && $path==='/admin/ml/status') {
        api_require_user($db, 'admin');
        api_respond(array('model'=>(new OutcomeRankingModel($db))->status()), 200);
    }
    if ($method==='POST' && $path==='/admin/ml/train') {
        api_require_user($db, 'admin');
        $model = new OutcomeRankingModel($db);
        $status = $model->train();
        $rematched = 0;
        if ($status['active']) {
            $ids = $db->query("SELECT id FROM donations WHERE lifecycle_status IN ('pending', 'matched') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
            $matching = new MatchingService($db);
            foreach ($ids as $id) {
                $matching->generateAndStore((int)$id);
                $rematched++;
            }
        }
        api_respond(array('model'=>$status, 'rematched_donations'=>$rematched), 200);
    }
    if ($method==='POST' && $path==='/admin/ml/demo') {
        api_require_user($db, 'admin');
        api_respond(array('demo'=>(new OutcomeRankingModel($db))->demo()), 200);
    }
    if ($method==='GET' && $path==='/admin/donations') { $u=api_require_user($db,'admin');$status=isset($_GET['status'])?$_GET['status']:'';$sql="SELECT dn.*,d.business_name,d.latitude,d.longitude,fc.name AS category_name FROM donations dn JOIN donors d ON d.id=dn.donor_id LEFT JOIN food_categories fc ON fc.id=dn.food_category_id";$params=array();if($status!==''){$sql.=' WHERE dn.lifecycle_status=?';$params[]=$status;}$sql.=' ORDER BY dn.created_at DESC LIMIT 300';$q=$db->prepare($sql);$q->execute($params);$rows=$q->fetchAll();$data=array();foreach($rows as $r){$r['public_address']='';$data[]=api_donation_row($r);}$flags=(int)$db->query("SELECT COUNT(*) FROM flags WHERE status='pending'")->fetchColumn();api_respond(array('data'=>$data,'pending_flags'=>$flags),200); }
    if ($method==='GET' && $path==='/admin/analytics') {
        $u=api_require_user($db,'admin');
        try {
            $a=new AnalyticsService($db);
            api_respond(array('overview'=>$a->overview(),'summary'=>$a->summary(),'accounts'=>$a->accounts(),'donations'=>$a->donationCounts(),'monthly'=>$a->monthlyTrends()),200);
        } catch (Throwable $analyticsError) {
            // Supplementary analytics must not break moderation or organisation management.
            error_log('Community Plate admin analytics fallback: '.$analyticsError->getMessage());
            $accounts=array(
                'donors'=>(int)$db->query('SELECT COUNT(*) FROM donors')->fetchColumn(),
                'recipients'=>(int)$db->query('SELECT COUNT(*) FROM recipients')->fetchColumn(),
                'admins'=>(int)$db->query('SELECT COUNT(*) FROM admins')->fetchColumn(),
                'verified_recipients'=>api_has_column($db,'recipients','is_verified')
                    ? (int)$db->query('SELECT COUNT(*) FROM recipients WHERE is_verified=1'.(api_has_column($db,'recipients','is_active')?' AND is_active=1':''))->fetchColumn() : 0
            );
            $states=array_fill_keys(array('created','pending','matched','accepted','pickup_scheduled','picked_up','delivered','completed','rejected','cancelled','expired'),0);
            if (api_has_column($db,'donations','lifecycle_status')) {
                foreach($db->query('SELECT lifecycle_status,COUNT(*) AS c FROM donations GROUP BY lifecycle_status') as $row) {
                    if (isset($states[$row['lifecycle_status']])) $states[$row['lifecycle_status']]=(int)$row['c'];
                }
            } else {
                foreach($db->query('SELECT status,COUNT(*) AS c FROM donations GROUP BY status') as $row) {
                    $mapped=$row['status']==='approved'?'pending':($row['status']==='denied'?'rejected':($row['status']==='expired'?'expired':'created'));
                    $states[$mapped]+=(int)$row['c'];
                }
            }
            $total=array_sum($states);$finished=$states['completed']+$states['expired']+$states['cancelled'];
            $donations=array('by_state'=>$states,'total'=>$total,'awaiting_approval'=>$states['created'],
                'available'=>$states['pending']+$states['matched'],'not_yet_accepted'=>$states['created']+$states['pending']+$states['matched'],
                'completed'=>$states['completed'],'completion_rate'=>$finished>0?$states['completed']/$finished:null);
            $summary=array('total_users'=>$accounts['donors']+$accounts['recipients'],'total_donations'=>$total,
                'completed_donations'=>$states['completed'],'awaiting_approval'=>$states['created']);
            api_respond(array('overview'=>array(),'summary'=>$summary,'accounts'=>$accounts,'donations'=>$donations,'monthly'=>array()),200);
        }
    }
    if ($method==='GET' && $path==='/admin/recipients') { $u=api_require_user($db,'admin');$q=$db->query('SELECT id,display_name,organization_name,email,phone,address,capacity_meals,max_radius_km,is_verified,is_active,created_at FROM recipients ORDER BY created_at DESC');api_respond(array('data'=>$q->fetchAll()),200); }
    if ($method==='POST' && preg_match('#^/admin/recipients/(\d+)/(verify|deactivate|activate)$#',$path,$m)) { $u=api_require_user($db,'admin');$active=$m[2]==='deactivate'?0:1;$verified=$m[2]==='verify'?1:null;if($verified!==null)$q=$db->prepare('UPDATE recipients SET is_verified=1,is_active=1 WHERE id=?');else $q=$db->prepare('UPDATE recipients SET is_active=? WHERE id=?');$verified!==null?$q->execute(array((int)$m[1])):$q->execute(array($active,(int)$m[1]));api_respond(array('ok'=>true),200); }
    if ($method==='GET' && $path==='/admin/flags') { $u=api_require_user($db,'admin');$q=$db->query('SELECT * FROM flags ORDER BY created_at DESC LIMIT 200');api_respond(array('data'=>$q->fetchAll()),200); }
    if ($method==='POST' && preg_match('#^/admin/flags/(\d+)/(review|resolve)$#',$path,$m)) { $u=api_require_user($db,'admin');$status=$m[2]==='resolve'?'resolved':'reviewed';$q=$db->prepare('UPDATE flags SET status=? WHERE id=?');$q->execute(array($status,(int)$m[1]));api_respond(array('ok'=>true),200); }

    $workflow=new DonationWorkflow($db);
    if ($method==='POST' && $path==='/admin/workflow/sweep') { $u=api_require_user($db,'admin');api_respond(array('result'=>$workflow->sweep()),200); }
    if (preg_match('#^/admin/donations/(\d+)/(approve|reject|rematch|cancel|complete)$#',$path,$m) && $method==='POST') { $u=api_require_user($db,'admin');if($m[2]==='approve')$workflow->adminApprove((int)$m[1],$u['id']);elseif($m[2]==='reject')$workflow->adminReject((int)$m[1],$u['id']);elseif($m[2]==='rematch')$workflow->rematch((int)$m[1]);elseif($m[2]==='cancel')$workflow->cancel((int)$m[1],'admin',$u['id'],'cancelled by admin');else $workflow->complete((int)$m[1],'admin',$u['id']);api_respond(array('ok'=>true),200); }
    if (preg_match('#^/donations/(\d+)/(accept|decline|schedule-pickup|picked-up|delivered|complete|cancel|withdraw)$#',$path,$m) && $method==='POST') {
        $u=api_require_user($db);$id=(int)$m[1];$action=$m[2];$b=api_body();
        if($action==='accept'||$action==='decline'){$r=api_require_user($db,'recipient');if($action==='accept')$result=$workflow->accept($id,$u['id']);else{$workflow->decline($id,$u['id']);$result=array('ok'=>true);}}
        elseif($action==='schedule-pickup'){$r=api_require_user($db,'recipient');$result=array('scheduled_at'=>$workflow->schedulePickup($id,$u['id'],isset($b['scheduled_at'])?$b['scheduled_at']:''));}
        elseif($action==='picked-up'){if(!in_array($u['role'],array('donor','recipient'),true))api_respond(array('error'=>'Not available'),403);$workflow->markPickedUp($id,$u['role'],$u['id']);$result=array('ok'=>true);}
        elseif($action==='delivered'){$r=api_require_user($db,'recipient');$workflow->markDelivered($id,$u['id']);$result=array('ok'=>true);}
        elseif($action==='complete'){if(!in_array($u['role'],array('donor','admin'),true))api_respond(array('error'=>'Not available'),403);$workflow->complete($id,$u['role'],$u['id']);$result=array('ok'=>true);}
        elseif($action==='cancel'){if(!in_array($u['role'],array('donor','admin'),true))api_respond(array('error'=>'Not available'),403);$workflow->cancel($id,$u['role'],$u['id'],isset($b['reason'])?$b['reason']:null);$result=array('ok'=>true);}
        else{$r=api_require_user($db,'recipient');$workflow->withdraw($id,$u['id']);$result=array('ok'=>true);}
        api_respond(array('ok'=>true,'result'=>$result),200);
    }
    api_respond(array('error'=>'Route not found'),404);
} catch (WorkflowException $e) { api_respond(array('error'=>$e->getMessage(),'reason'=>$e->reason),409); }
catch (Throwable $e) { error_log('Community Plate API error: '.$e->getMessage()); api_respond(array('error'=>'Unexpected server error'),500); }
