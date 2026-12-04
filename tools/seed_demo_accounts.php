<?php
/**
 * Local-only Community Plate demo seeder.
 * Run from the project root with XAMPP PHP:
 * /Applications/XAMPP/xamppfiles/bin/php tools/seed_demo_accounts.php
 *
 * Idempotent: never overwrites existing accounts or demo listings.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Run from Terminal only.\n"); }
require_once __DIR__ . '/../config/database.php';
$db = getDbConnection();

$demo = [
    'donor' => ['email'=>'demo.donor@communityplate.local','password'=>'DonorDemo@2026!','name'=>'Green Bowl Kitchen'],
    'recipient' => ['email'=>'demo.ngo@communityplate.local','password'=>'NgoDemo@2026!','name'=>'Bengaluru Community Kitchen'],
    'admin' => ['username'=>'demo_admin','password'=>'AdminDemo@2026!'],
];

function addDemoDonor(PDO $db, array $a): int {
    $q=$db->prepare('SELECT id FROM donors WHERE contact_email=?'); $q->execute([$a['email']]);
    $id=(int)$q->fetchColumn();
    if ($id) {
        $q=$db->prepare('UPDATE donors SET password_hash=? WHERE id=?');
        $q->execute([password_hash($a['password'],PASSWORD_DEFAULT),$id]);
        echo "Donor account: existing account password reset\n"; return $id;
    }
    $q=$db->prepare('INSERT INTO donors (business_name,contact_email,password_hash,address,phone,latitude,longitude) VALUES (?,?,?,?,?,?,?)');
    $q->execute([$a['name'],$a['email'],password_hash($a['password'],PASSWORD_DEFAULT),'Jayanagar, Bengaluru, Karnataka, India','9876543210',12.9250,77.5838]);
    echo "Donor account: created\n"; return (int)$db->lastInsertId();
}
function addDemoRecipient(PDO $db, array $a): int {
    $q=$db->prepare('SELECT id FROM recipients WHERE email=?'); $q->execute([$a['email']]);
    $id=(int)$q->fetchColumn();
    if ($id) {
        $q=$db->prepare('UPDATE recipients SET password_hash=?, is_verified=1, is_active=1 WHERE id=?');
        $q->execute([password_hash($a['password'],PASSWORD_DEFAULT),$id]);
        echo "Organisation account: existing account password reset and verified for local demo\n"; return $id;
    }
    $q=$db->prepare("INSERT INTO recipients (display_name,email,password_hash,organization_name,phone,address,latitude,longitude,capacity_meals,max_radius_km,diet_requirement,requires_nut_free,requires_dairy_free,preferred_category_id,is_verified,is_active) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,1)");
    $q->execute(['Demo Coordinator',$a['email'],password_hash($a['password'],PASSWORD_DEFAULT),$a['name'],'9876543211','Basavanagudi, Bengaluru, Karnataka, India',12.9416,77.5681,150,20,'any',0,0,null]);
    echo "Organisation account: created and verified for local demo\n"; return (int)$db->lastInsertId();
}
function addDemoAdmin(PDO $db, array $a): int {
    $q=$db->prepare('SELECT id FROM admins WHERE username=?'); $q->execute([$a['username']]);
    $id=(int)$q->fetchColumn();
    if ($id) {
        $q=$db->prepare('UPDATE admins SET password_hash=? WHERE id=?');
        $q->execute([password_hash($a['password'],PASSWORD_DEFAULT),$id]);
        echo "Demo admin: existing account password reset\n"; return $id;
    }
    $q=$db->prepare('INSERT INTO admins (username,password_hash) VALUES (?,?)');
    $q->execute([$a['username'],password_hash($a['password'],PASSWORD_DEFAULT)]);
    echo "Demo admin: created\n"; return (int)$db->lastInsertId();
}

$donorId=addDemoDonor($db,$demo['donor']);
$recipientId=addDemoRecipient($db,$demo['recipient']);
$adminId=addDemoAdmin($db,$demo['admin']);

// Clear failed-attempt counters for these local demo identities so an earlier
// testing typo does not leave the seeded accounts temporarily locked.
$clearAttempts=$db->prepare('DELETE FROM login_attempts WHERE (role=? AND identifier=?) OR (role=? AND identifier=?) OR (role=? AND identifier=?)');
$clearAttempts->execute([
    'donor', strtolower($demo['donor']['email']),
    'recipient', strtolower($demo['recipient']['email']),
    'admin', strtolower($demo['admin']['username'])
]);

$listings = [
    ['Fresh vegetable pulao and dal — 40 meals', 1, 40, 'meals', 'vegetarian', 'refrigerated', 1, 'Cooked meals'],
    ['Assorted whole wheat bread loaves — 25 packs', 2, 25, 'items', 'vegan', 'room_temp', 2, 'Bakery and bread'],
    ['Seasonal bananas and apples — 18 kg', 3, 18, 'kg', 'vegan', 'room_temp', 3, 'Fruits and vegetables'],
    ['Sealed rice and lentil meal kits — 30 packs', 4, 30, 'items', 'vegan', 'room_temp', 4, 'Packaged food'],
    ['Fresh curd cups — 20 servings', 5, 20, 'items', 'vegetarian', 'refrigerated', 5, 'Dairy'],
];
$insert=$db->prepare("INSERT INTO donations
    (donor_id,description,pickup_instructions,pickup_start_time,pickup_end_time,status,quantity,
     is_vegetarian,is_vegan,is_Non_Veg,food_category_id,quantity_value,quantity_unit,diet_type,
     prepared_at,expires_at,storage_condition,lifecycle_status)
    VALUES (?,?,?,?,?,'approved',?,?,?,?,?,?,?,?,?,?,?,'pending')");
$lookup=$db->prepare('SELECT id FROM donations WHERE donor_id=? AND description=? LIMIT 1');
$history=$db->prepare("INSERT INTO donation_status_history
    (donation_id,from_status,to_status,actor_role,actor_id,note)
    VALUES (?, 'created','pending','admin',?,'pre-approved local demo listing')");

$created=0; $existing=0;
foreach ($listings as $i=>$item) {
    [$description,$categoryId,$quantity,$unit,$diet,$storage,$dayOffset,$categoryName]=$item;
    $lookup->execute([$donorId,$description]);
    if ($lookup->fetchColumn()) { $existing++; continue; }
    $pickupDate=date('Y-m-d',strtotime('+'.$dayOffset.' day'));
    $pickupStart=$pickupDate.' 11:00:00';
    $pickupEnd=$pickupDate.' 15:00:00';
    $preparedAt=date('Y-m-d H:i:s');
    $expiresAt=$pickupDate.' 18:00:00';
    $isVeg=($diet==='vegetarian')?1:0;
    $isVegan=($diet==='vegan')?1:0;
    $quantityText=$quantity.' '.$unit;
    $instructions='Demo pickup counter at Green Bowl Kitchen, Jayanagar, Bengaluru. Please call the donor before arriving.';
    $insert->execute([$donorId,$description,$instructions,$pickupStart,$pickupEnd,$quantityText,
        $isVeg,$isVegan,0,$categoryId,$quantity,$unit,$diet,$preparedAt,$expiresAt,$storage]);
    $donationId=(int)$db->lastInsertId();
    $history->execute([$donationId,$adminId]);
    $created++;
}
echo "Demo listings: {$created} created, {$existing} already existed (no duplicates)\n\n";
echo "LOCAL DEMO CREDENTIALS (do not use on a public deployment)\n";
echo "Donor email: ".$demo['donor']['email']."\nDonor password: ".$demo['donor']['password']."\n\n";
echo "NGO email: ".$demo['recipient']['email']."\nNGO password: ".$demo['recipient']['password']."\n\n";
echo "Admin username: ".$demo['admin']['username']."\nAdmin password: ".$demo['admin']['password']."\n\n";
echo "The demo NGO is pre-verified for local matching tests. Newly registered organisations remain unverified until approved by an administrator.\n";
