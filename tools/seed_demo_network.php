<?php
/**
 * Local-only Community Plate expanded demo network.
 * Run from the project root:
 * /Applications/XAMPP/xamppfiles/bin/php tools/seed_demo_network.php
 *
 * Creates additional fictional donors, verified NGOs and pending donations.
 * Idempotent: re-running resets only these demo passwords and does not duplicate
 * demo accounts or donations. Never run on a public/production database.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Run from Terminal only.\n"); }
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../src/Services/DonationWorkflow.php';
$db = getDbConnection();

$donors = [
 ['name'=>'Sunrise Cafe Demo','email'=>'demo.donor.sunrise@communityplate.local','password'=>'SunriseDemo@2026!','address'=>'Jayanagar 4th Block, Bengaluru, Karnataka, India','phone'=>'9876501001','lat'=>12.9250,'lng'=>77.5838],
 ['name'=>'Campus Canteen Demo','email'=>'demo.donor.campus@communityplate.local','password'=>'CampusDemo@2026!','address'=>'Basavanagudi, Bengaluru, Karnataka, India','phone'=>'9876501002','lat'=>12.9416,'lng'=>77.5681],
 ['name'=>'Green Leaf Grocers Demo','email'=>'demo.donor.greenleaf@communityplate.local','password'=>'GreenLeafDemo@2026!','address'=>'VV Puram, Bengaluru, Karnataka, India','phone'=>'9876501003','lat'=>12.9435,'lng'=>77.5738],
 ['name'=>'North Star Bakery Demo','email'=>'demo.donor.northstar@communityplate.local','password'=>'NorthStarDemo@2026!','address'=>'Malleshwaram, Bengaluru, Karnataka, India','phone'=>'9876501004','lat'=>13.0031,'lng'=>77.5703],
];
$ngos = [
 ['name'=>'Basavanagudi Food Relief Demo','email'=>'demo.ngo.basavanagudi@communityplate.local','password'=>'BasavaNGO@2026!','address'=>'Basavanagudi, Bengaluru, Karnataka, India','phone'=>'9876511001','lat'=>12.9412,'lng'=>77.5678,'capacity'=>180,'radius'=>18,'diet'=>'any'],
 ['name'=>'Jayanagar Community Meals Demo','email'=>'demo.ngo.jayanagar@communityplate.local','password'=>'JayanagarNGO@2026!','address'=>'Jayanagar, Bengaluru, Karnataka, India','phone'=>'9876511002','lat'=>12.9255,'lng'=>77.5830,'capacity'=>120,'radius'=>15,'diet'=>'vegetarian'],
 ['name'=>'VV Puram Care Kitchen Demo','email'=>'demo.ngo.vvpuram@communityplate.local','password'=>'VVPuramNGO@2026!','address'=>'VV Puram, Bengaluru, Karnataka, India','phone'=>'9876511003','lat'=>12.9450,'lng'=>77.5710,'capacity'=>220,'radius'=>20,'diet'=>'any'],
 ['name'=>'Malleshwaram Community Trust Demo','email'=>'demo.ngo.malleshwaram@communityplate.local','password'=>'MalleshwaramNGO@2026!','address'=>'Malleshwaram, Bengaluru, Karnataka, India','phone'=>'9876511004','lat'=>13.0035,'lng'=>77.5700,'capacity'=>300,'radius'=>25,'diet'=>'any'],
 ['name'=>'Chamarajpet Neighbourhood Kitchen Demo','email'=>'demo.ngo.chamarajpet@communityplate.local','password'=>'ChamarajpetNGO@2026!','address'=>'Chamarajpet, Bengaluru, Karnataka, India','phone'=>'9876511005','lat'=>12.9580,'lng'=>77.5630,'capacity'=>100,'radius'=>12,'diet'=>'vegetarian'],
 ['name'=>'Vijayanagar Meal Support Demo','email'=>'demo.ngo.vijayanagar@communityplate.local','password'=>'VijayanagarNGO@2026!','address'=>'Vijayanagar, Bengaluru, Karnataka, India','phone'=>'9876511006','lat'=>12.9719,'lng'=>77.5350,'capacity'=>250,'radius'=>25,'diet'=>'any'],
];

function ensureDonor(PDO $db, array $a): int {
 $q=$db->prepare('SELECT id FROM donors WHERE contact_email=?'); $q->execute([$a['email']]); $id=(int)$q->fetchColumn();
 if ($id) {
  $db->prepare('UPDATE donors SET business_name=?,password_hash=?,address=?,phone=?,latitude=?,longitude=? WHERE id=?')
   ->execute([$a['name'],password_hash($a['password'],PASSWORD_DEFAULT),$a['address'],$a['phone'],$a['lat'],$a['lng'],$id]);
  return $id;
 }
 $q=$db->prepare('INSERT INTO donors (business_name,contact_email,password_hash,address,phone,latitude,longitude) VALUES (?,?,?,?,?,?,?)');
 $q->execute([$a['name'],$a['email'],password_hash($a['password'],PASSWORD_DEFAULT),$a['address'],$a['phone'],$a['lat'],$a['lng']]);
 return (int)$db->lastInsertId();
}
function ensureNgo(PDO $db, array $a): int {
 $q=$db->prepare('SELECT id FROM recipients WHERE email=?'); $q->execute([$a['email']]); $id=(int)$q->fetchColumn();
 $values=['Demo Coordinator',$a['email'],password_hash($a['password'],PASSWORD_DEFAULT),$a['name'],$a['phone'],$a['address'],$a['lat'],$a['lng'],$a['capacity'],$a['radius'],$a['diet'],0,0,null];
 if ($id) {
  $db->prepare('UPDATE recipients SET display_name=?,password_hash=?,organization_name=?,phone=?,address=?,latitude=?,longitude=?,capacity_meals=?,max_radius_km=?,diet_requirement=?,requires_nut_free=?,requires_dairy_free=?,preferred_category_id=?,is_verified=1,is_active=1 WHERE id=?')
   ->execute([$values[0],$values[2],$values[3],$values[4],$values[5],$values[6],$values[7],$values[8],$values[9],$values[10],$values[11],$values[12],$values[13],$id]);
  return $id;
 }
 $q=$db->prepare('INSERT INTO recipients (display_name,email,password_hash,organization_name,phone,address,latitude,longitude,capacity_meals,max_radius_km,diet_requirement,requires_nut_free,requires_dairy_free,preferred_category_id,is_verified,is_active) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,1)');
 $q->execute($values); return (int)$db->lastInsertId();
}
$donorIds=[]; foreach($donors as $a) $donorIds[$a['email']]=ensureDonor($db,$a);
$ngoIds=[]; foreach($ngos as $a) $ngoIds[$a['email']]=ensureNgo($db,$a);

$foods=[
 ['Cooked vegetable rice and dal trays',1,35,'meals','vegetarian','refrigerated'],
 ['Fresh bread and buns packs',2,28,'items','vegan','room_temp'],
 ['Seasonal fruit boxes',3,22,'kg','vegan','room_temp'],
 ['Sealed lentil and rice meal kits',4,45,'items','vegan','room_temp'],
 ['Fresh curd and yoghurt cups',5,24,'items','vegetarian','refrigerated'],
 ['Freshly prepared snack boxes',1,30,'meals','vegetarian','refrigerated'],
 ['Packaged breakfast kits',4,32,'items','vegetarian','room_temp'],
 ['Banana and apple crates',3,26,'kg','vegan','room_temp'],
];
$lookup=$db->prepare('SELECT id FROM donations WHERE donor_id=? AND description=? LIMIT 1');
$insert=$db->prepare("INSERT INTO donations
 (donor_id,description,pickup_instructions,pickup_start_time,pickup_end_time,status,quantity,
 is_vegetarian,is_vegan,is_Non_Veg,food_category_id,quantity_value,quantity_unit,diet_type,
 prepared_at,expires_at,storage_condition,lifecycle_status)
 VALUES (?,?,?,?,?,'pending',?,?,?,?,?,?,?,?,?,?,?,'created')");
$created=0; $existing=0;
foreach($donors as $di=>$donor) {
 for($j=0;$j<2;$j++) {
  $food=$foods[($di*2+$j)%count($foods)];
  $description=$food[0].' — Demo batch '.($di+1).'.'.($j+1);
  $lookup->execute([$donorIds[$donor['email']],$description]);
  if($lookup->fetchColumn()) {$existing++;continue;}
  $day=2+$di+$j; $date=date('Y-m-d',strtotime("+$day days"));
  $start="$date 11:00:00"; $end="$date 15:00:00"; $prepared=date('Y-m-d H:i:s'); $expiry="$date 18:00:00";
  $diet=$food[4]; $insert->execute([
   $donorIds[$donor['email']],$description,
   'Fictional local demo pickup point near '.$donor['address'].'. Exact pickup details are shared only after acceptance.',
   $start,$end,$food[2].' '.$food[3],$diet==='vegetarian'?1:0,$diet==='vegan'?1:0,0,
   $food[1],$food[2],$food[3],$diet,$prepared,$expiry,$food[5]
  ]);
  $id=(int)$db->lastInsertId();
  DonationWorkflow::recordCreated($db,$id,'donor',$donorIds[$donor['email']]);
  $created++;
 }
}
echo "EXPANDED LOCAL DEMO NETWORK\n";
echo "Additional donors: ".count($donors)."\n";
echo "Additional verified organisations: ".count($ngos)."\n";
echo "New pending donations: $created; already present: $existing\n\n";
echo "DEMO DONOR ACCOUNTS\n";
foreach($donors as $a) echo $a['email']." | ".$a['password']."\n";
echo "\nDEMO ORGANISATION ACCOUNTS (verified for local matching tests)\n";
foreach($ngos as $a) echo $a['email']." | ".$a['password']."\n";
echo "\nAll organisations are fictional and use approximate Bengaluru demo coordinates.\n";
echo "Run only against a local demo database. Newly created donations await admin approval.\n";
