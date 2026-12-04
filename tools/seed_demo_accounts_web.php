<?php
/**
 * Hosted fictional teacher-demo seeder.
 * POST with X-Demo-Seed-Key; set DEMO_SEED_KEY in EthioDeploy first.
 * Idempotent: re-running updates these demo account passwords/profiles and does
 * not duplicate the demo listings. Never use this on a real production database.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); exit(json_encode(['error'=>'POST required'])); }
$key=getenv('DEMO_SEED_KEY') ?: ($_SERVER['DEMO_SEED_KEY'] ?? $_ENV['DEMO_SEED_KEY'] ?? '');
$provided=$_SERVER['HTTP_X_DEMO_SEED_KEY'] ?? '';
if($key==='' || !hash_equals($key,$provided)){http_response_code(403);exit(json_encode(['error'=>'Invalid setup key']));}
require_once __DIR__.'/../config/database.php';
$db=getDbConnection();

function cp_has_column(PDO $db,string $table,string $column):bool{
 $q=$db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
 $q->execute([$table,$column]);return (int)$q->fetchColumn()>0;
}
function cp_has_table(PDO $db,string $table):bool{
 $q=$db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
 $q->execute([$table]);return (int)$q->fetchColumn()>0;
}
function cp_ensure_column(PDO $db,string $table,string $column,string $definition):void{
 if(!cp_has_column($db,$table,$column))$db->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
}
function cp_upsert(PDO $db,string $table,string $keyColumn,string $keyValue,array $values):int{
 $q=$db->prepare("SELECT id FROM `$table` WHERE `$keyColumn`=? LIMIT 1");$q->execute([$keyValue]);$id=(int)$q->fetchColumn();
 if($id){$sets=[];$args=[];foreach($values as $col=>$value){$sets[]="`$col`=?";$args[]=$value;}$args[]=$id;$db->prepare("UPDATE `$table` SET ".implode(',',$sets)." WHERE id=?")->execute($args);return $id;}
 $cols=array_keys($values);$quoted=array_map(fn($x)=>"`$x`",$cols);
 $db->prepare("INSERT INTO `$table` (".implode(',',$quoted).") VALUES (".implode(',',array_fill(0,count($cols),'?')).")")->execute(array_values($values));
 return (int)$db->lastInsertId();
}
function cp_add_donation(PDO $db,int $donorId,array $item,string $state='pending'):array{
 $description=$item['description'];
 $q=$db->prepare('SELECT id FROM donations WHERE donor_id=? AND description=? LIMIT 1');$q->execute([$donorId,$description]);
 if($id=$q->fetchColumn())return ['id'=>(int)$id,'created'=>false];
 $date=$item['date'];$diet=$item['diet'];
 $v=[
  'donor_id'=>$donorId,'description'=>$description,
  'pickup_instructions'=>'Fictional teacher-demo listing. Exact pickup instructions are shared after an organisation accepts.',
  'pickup_start_time'=>$date.' 11:00:00','pickup_end_time'=>$date.' 15:00:00',
  // Legacy status must mirror the workflow state: created listings wait for admin review.
  'status'=>$state==='created'?'pending':'approved','quantity'=>$item['quantity'].' '.$item['unit'],
  'is_vegetarian'=>in_array($diet,['vegetarian','vegan','mixed'],true)?1:0,
  'is_vegan'=>$diet==='vegan'?1:0,'is_Non_Veg'=>in_array($diet,['non_vegetarian','mixed'],true)?1:0
 ];
 $optional=[
  'food_category_id'=>$item['category'],'quantity_value'=>$item['quantity'],'quantity_unit'=>$item['unit'],
  'diet_type'=>$diet,'prepared_at'=>$state==='completed'?date('Y-m-d H:i:s',strtotime($date.' -1 day')):date('Y-m-d H:i:s'),
  'expires_at'=>$date.' 18:00:00','storage_condition'=>$item['storage'],
  'lifecycle_status'=>$state
 ];
 foreach($optional as $col=>$value)if(cp_has_column($db,'donations',$col))$v[$col]=$value;
 $cols=array_keys($v);$quoted=array_map(fn($x)=>"`$x`",$cols);
 $db->prepare("INSERT INTO donations (".implode(',',$quoted).") VALUES (".implode(',',array_fill(0,count($cols),'?')).")")->execute(array_values($v));
 $id=(int)$db->lastInsertId();
 if(cp_has_table($db,'donation_status_history')){
  $to=$state==='completed'?'completed':'pending';
  $db->prepare("INSERT INTO donation_status_history (donation_id,from_status,to_status,actor_role,actor_id,note) VALUES (?,NULL,?,'system',NULL,?)")
     ->execute([$id,$to,'Fictional teacher-demo sample record']);
 }
 return ['id'=>$id,'created'=>true];
}
try{
 $db->exec("CREATE TABLE IF NOT EXISTS login_attempts(
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,role VARCHAR(20) NOT NULL,
  identifier VARCHAR(255) NOT NULL,ip_address VARCHAR(45) NOT NULL,success TINYINT(1) NOT NULL DEFAULT 0,
  attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_login_attempts_identifier(role,identifier,attempted_at),INDEX idx_login_attempts_ip(ip_address,attempted_at)
 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
 $db->exec("CREATE TABLE IF NOT EXISTS api_tokens(
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,owner_type VARCHAR(20) NOT NULL,owner_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,label VARCHAR(80) NULL,expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,last_used_at DATETIME NULL,
  KEY idx_api_tokens_owner(owner_type,owner_id),KEY idx_api_tokens_expiry(expires_at)
 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
 $recipientColumns=[
  'organization_name'=>"VARCHAR(255) NULL",'phone'=>"VARCHAR(20) NULL",'address'=>"TEXT NULL",
  'latitude'=>"DECIMAL(10,8) NULL",'longitude'=>"DECIMAL(11,8) NULL",
  'capacity_meals'=>"INT UNSIGNED NOT NULL DEFAULT 0",'max_radius_km'=>"DECIMAL(5,1) NOT NULL DEFAULT 15.0",
  'diet_requirement'=>"VARCHAR(20) NOT NULL DEFAULT 'any'",'requires_nut_free'=>"TINYINT(1) NOT NULL DEFAULT 0",
  'requires_dairy_free'=>"TINYINT(1) NOT NULL DEFAULT 0",'preferred_category_id'=>"INT UNSIGNED NULL",
  'is_verified'=>"TINYINT(1) NOT NULL DEFAULT 0",'is_active'=>"TINYINT(1) NOT NULL DEFAULT 1"
 ];
 foreach($recipientColumns as $col=>$def)cp_ensure_column($db,'recipients',$col,$def);

 $adminPass='AdminDemo@2026!';
 $adminId=cp_upsert($db,'admins','username','demo_admin',['username'=>'demo_admin','password_hash'=>password_hash($adminPass,PASSWORD_DEFAULT)]);
 $donors=[
  ['Green Bowl Kitchen','demo.donor@communityplate.local','DonorDemo@2026!','Jayanagar, Bengaluru, Karnataka, India','9876543210',12.9250,77.5838],
  ['Sunrise Cafe Demo','demo.donor.sunrise@communityplate.local','SunriseDemo@2026!','Jayanagar 4th Block, Bengaluru, Karnataka, India','9876501001',12.9250,77.5838],
  ['Campus Canteen Demo','demo.donor.campus@communityplate.local','CampusDemo@2026!','Basavanagudi, Bengaluru, Karnataka, India','9876501002',12.9416,77.5681],
  ['Green Leaf Grocers Demo','demo.donor.greenleaf@communityplate.local','GreenLeafDemo@2026!','VV Puram, Bengaluru, Karnataka, India','9876501003',12.9435,77.5738],
  ['North Star Bakery Demo','demo.donor.northstar@communityplate.local','NorthStarDemo@2026!','Malleshwaram, Bengaluru, Karnataka, India','9876501004',13.0031,77.5703]
 ];
 $donorIds=[];$donorCredentials=[];
 foreach($donors as $d){
  [$name,$email,$pass,$address,$phone,$lat,$lng]=$d;
  $id=cp_upsert($db,'donors','contact_email',$email,['business_name'=>$name,'contact_email'=>$email,'password_hash'=>password_hash($pass,PASSWORD_DEFAULT),'address'=>$address,'phone'=>$phone,'latitude'=>$lat,'longitude'=>$lng]);
  $donorIds[]=$id;$donorCredentials[]=['business'=>$name,'email'=>$email,'password'=>$pass];
 }
 $ngos=[
  ['Bengaluru Community Kitchen','demo.ngo@communityplate.local','NgoDemo@2026!','Basavanagudi, Bengaluru, Karnataka, India','9876543211',12.9416,77.5681,150,20,'any'],
  ['Basavanagudi Food Relief Demo','demo.ngo.basavanagudi@communityplate.local','BasavaNGO@2026!','Basavanagudi, Bengaluru, Karnataka, India','9876511001',12.9412,77.5678,180,18,'any'],
  ['Jayanagar Community Meals Demo','demo.ngo.jayanagar@communityplate.local','JayanagarNGO@2026!','Jayanagar, Bengaluru, Karnataka, India','9876511002',12.9255,77.5830,120,15,'vegetarian'],
  ['VV Puram Care Kitchen Demo','demo.ngo.vvpuram@communityplate.local','VVPuramNGO@2026!','VV Puram, Bengaluru, Karnataka, India','9876511003',12.9450,77.5710,220,20,'any'],
  ['Malleshwaram Community Trust Demo','demo.ngo.malleshwaram@communityplate.local','MalleshwaramNGO@2026!','Malleshwaram, Bengaluru, Karnataka, India','9876511004',13.0035,77.5700,300,25,'any'],
  ['Chamarajpet Neighbourhood Kitchen Demo','demo.ngo.chamarajpet@communityplate.local','ChamarajpetNGO@2026!','Chamarajpet, Bengaluru, Karnataka, India','9876511005',12.9580,77.5630,100,12,'vegetarian'],
  ['Vijayanagar Meal Support Demo','demo.ngo.vijayanagar@communityplate.local','VijayanagarNGO@2026!','Vijayanagar, Bengaluru, Karnataka, India','9876511006',12.9719,77.5350,250,25,'any']
 ];
 $ngoCredentials=[];
 foreach($ngos as $n){
  [$name,$email,$pass,$address,$phone,$lat,$lng,$capacity,$radius,$diet]=$n;
  $id=cp_upsert($db,'recipients','email',$email,[
   'display_name'=>'Demo Coordinator','email'=>$email,'password_hash'=>password_hash($pass,PASSWORD_DEFAULT),
   'organization_name'=>$name,'phone'=>$phone,'address'=>$address,'latitude'=>$lat,'longitude'=>$lng,
   'capacity_meals'=>$capacity,'max_radius_km'=>$radius,'diet_requirement'=>$diet,
   'requires_nut_free'=>0,'requires_dairy_free'=>0,'preferred_category_id'=>null,'is_verified'=>1,'is_active'=>1
  ]);
  $ngoCredentials[]=['organisation'=>$name,'email'=>$email,'password'=>$pass,'verified'=>true];
 }
 $food=[
  ['Cooked vegetable rice and dal trays',35,'meals',1,'vegetarian','refrigerated'],
  ['Fresh bread and buns packs',28,'items',2,'vegan','room_temp'],
  ['Seasonal fruit boxes',22,'kg',3,'vegan','room_temp'],
  ['Sealed lentil and rice meal kits',45,'items',4,'vegan','room_temp'],
  ['Fresh curd and yoghurt cups',24,'items',5,'vegetarian','refrigerated'],
  ['Freshly prepared snack boxes',30,'meals',1,'vegetarian','refrigerated'],
  ['Packaged breakfast kits',32,'items',4,'vegetarian','room_temp'],
  ['Banana and apple crates',26,'kg',3,'vegan','room_temp']
 ];
 $created=0;$existing=0;$completed=0;
 foreach($donors as $di=>$donor){
  for($j=0;$j<2;$j++){
   $item=$food[($di*2+$j)%count($food)];
   $listing=['description'=>$item[0].' — Demo batch '.($di+1).'.'.($j+1),'quantity'=>$item[1],'unit'=>$item[2],'category'=>$item[3],'diet'=>$item[4],'storage'=>$item[5],'date'=>date('Y-m-d',strtotime('+'.(3+$di+$j).' days'))];
   // Keep three listings available publicly; leave the remaining seven awaiting admin approval.
   $workflowState=($di*2+$j)<3?'pending':'created';
   $res=cp_add_donation($db,$donorIds[$di],$listing,$workflowState);$res['created']?$created++:$existing++;
  }
  // Clearly fictional completed examples make the teacher-demo leaderboard meaningful.
  $done=['description'=>$donor[0].' — completed demo donation','quantity'=>20+$di*5,'unit'=>'meals','category'=>1,'diet'=>'vegetarian','storage'=>'refrigerated','date'=>date('Y-m-d',strtotime('-'.(2+$di).' days'))];
  $res=cp_add_donation($db,$donorIds[$di],$done,'completed');if($res['created'])$completed++;
 }
 // Convert the seven already-seeded sample batches into the admin review queue.
 // Only touch original seeder-created rows that have never been actioned by an admin.
 $q=$db->query("SELECT dn.id FROM donations dn
  WHERE dn.description LIKE '% — Demo batch %' AND dn.lifecycle_status='pending'
    AND EXISTS (SELECT 1 FROM donation_status_history h
      WHERE h.donation_id=dn.id AND h.from_status IS NULL AND h.to_status='pending'
        AND h.actor_role='system' AND h.note='Fictional teacher-demo sample record')
    AND NOT EXISTS (SELECT 1 FROM donation_status_history h2
      WHERE h2.donation_id=dn.id AND h2.actor_role='admin')
  ORDER BY dn.id ASC");
 $reviewIds=array_slice($q->fetchAll(PDO::FETCH_COLUMN),3);
 foreach($reviewIds as $reviewId){
  $db->prepare("UPDATE donations SET lifecycle_status='created',status='pending' WHERE id=? AND lifecycle_status='pending'")
     ->execute([(int)$reviewId]);
  $db->prepare("UPDATE donation_status_history SET to_status='created'
    WHERE donation_id=? AND from_status IS NULL AND actor_role='system'
      AND note='Fictional teacher-demo sample record' AND to_status='pending'")
     ->execute([(int)$reviewId]);
 }
 $db->prepare('DELETE FROM login_attempts WHERE (role=? AND identifier=?) OR (role=? AND identifier=?) OR (role=? AND identifier=?)')
  ->execute(['donor','demo.donor@communityplate.local','recipient','demo.ngo@communityplate.local','admin','demo_admin']);
 echo json_encode([
  'ok'=>true,'demo_data'=>true,'admin'=>['username'=>'demo_admin','password'=>$adminPass],
  'donors'=>$donorCredentials,'organisations'=>$ngoCredentials,
  'listings'=>['pending_created'=>$created,'already_present'=>$existing,'completed_demo_records_created'=>$completed],
  'notice'=>'All accounts, organisations, locations and completed donations are fictional demo data for presentation purposes.'
 ],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
}catch(Throwable $e){
 error_log('Community Plate hosted demo seeder failed: '.$e->getMessage());
 http_response_code(500);echo json_encode(['error'=>'Demo setup failed. Check EthioDeploy logs for the database error.']);
}
