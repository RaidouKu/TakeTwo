<?php
// Explicitly labelled fixtures only; never run against a production database.
require_once __DIR__.'/../api/care/common.php';
if(configValue('DB_NAME')!=='kickcraft_photo_scan_dev')throw new RuntimeException('Isolated development database required.');
$base=$argv[1]??'http://localhost:5174/api';
if(!preg_match('~^http://(localhost|127\.0\.0\.1)(:\d+)?/api$~D',$base))throw new RuntimeException('Local API required.');
$db=getDb();$email='take-two-verification-'.bin2hex(random_bytes(4)).'@example.test';$password=bin2hex(random_bytes(18));$ownerId=null;$ticket=null;$legacyTicket=null;$productId=null;$cookie=tempnam(sys_get_temp_dir(),'tt-test-');$requestId='d254ad78-75ae-42a1-99d4-'.bin2hex(random_bytes(6));$checks=0;
function expectCare($condition,$message){global $checks;if(!$condition)throw new RuntimeException($message);$checks++;}
function callCare($path,$body=null,$owner=false){global $base,$cookie;$curl=curl_init($base.'/'.$path);$options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Requested-With: KickCraft'],CURLOPT_TIMEOUT=>30];if($body!==null){$options[CURLOPT_POST]=true;$options[CURLOPT_POSTFIELDS]=json_encode($body);}if($owner){$options[CURLOPT_COOKIEFILE]=$cookie;$options[CURLOPT_COOKIEJAR]=$cookie;}curl_setopt_array($curl,$options);$raw=curl_exec($curl);$code=curl_getinfo($curl,CURLINFO_HTTP_CODE);curl_close($curl);return [$code,json_decode((string)$raw,true)];}
try{
    $db->prepare("INSERT INTO users (name,email,password_hash,role) VALUES (?,?,?,'owner')")->execute(['Take Two Verification',$email,password_hash($password,PASSWORD_DEFAULT)]);$ownerId=(int)$db->lastInsertId();
    [$code]=callCare('care/queue.php');expectCare($code===401,'Guest read protected queue');
    $data=['requestId'=>$requestId,'customerName'=>'Take Two Verification','email'=>$email,'phone'=>'09171234567','serviceId'=>'recolor','shoeDetails'=>'Verification fixture: original canvas sample','pairCount'=>2,'dropoffDate'=>date('Y-m-d',strtotime('+2 days')),'partColors'=>['upper'=>'#aabbcc'],'notes'=>'Automated fixture. Not a customer booking.'];
    $stocks=$db->query('SELECT id,stock FROM shoes ORDER BY id')->fetchAll();
    $data['serviceOptionId']='upper-mid';$data['addOnIds']=['rush-service','double-wash'];$data['serviceDetails']=['price'=>1];
    [$code,$saved]=callCare('care/book.php',$data);expectCare($code===201,'Booking failed');$ticket=$saved['booking']['id'];expectCare(str_starts_with($ticket,'TT-'),'Missing Take Two ticket');
    expectCare($saved['booking']['serviceDetails']['price']===499 && array_column($saved['booking']['serviceDetails']['addOns'],'price')===[149,99],'Booking did not save trusted menu rates');
    $reordered=$data;$reordered['addOnIds']=array_reverse($data['addOnIds']);$reordered['serviceDetails']=['price'=>99999];
    [$code,$same]=callCare('care/book.php',$reordered);expectCare($code===200 && $same['booking']['serviceDetails']===$saved['booking']['serviceDetails'],'Reordered add-ons or browser rates changed saved booking');
    [$code,$retry]=callCare('care/book.php',$data);expectCare($code===200 && $retry['booking']['id']===$ticket,'Retry duplicated booking');
    $changed=$data;$changed['pairCount']=3;[$code]=callCare('care/book.php',$changed);expectCare($code===409,'Request key reused with changed data');
    [$code]=callCare('care/lookup.php',['ticket'=>$ticket,'email'=>'wrong@example.test']);expectCare($code===404,'Ticket exposed to wrong email');
    [$code]=callCare('care/queue.php',['id'=>$ticket,'status'=>'completed','version'=>1]);expectCare($code===401,'Guest updated status');
    [$code]=callCare('auth/login.php',['email'=>$email,'password'=>$password],true);expectCare($code===200,'Owner login failed');
    [$code,$queue]=callCare('care/queue.php',null,true);expectCare($code===200 && count(array_filter($queue['bookings'],fn($b)=>$b['id']===$ticket))===1,'Owner queue missing ticket');
    [$code]=callCare('care/queue.php',['id'=>$ticket,'status'=>'completed','version'=>1],true);expectCare($code===409,'Allowed status skip');
    $version=1;
    foreach(['confirmed','received','in_progress','ready','completed'] as $status){
        [$code,$updated]=callCare('care/queue.php',['id'=>$ticket,'status'=>$status,'version'=>$version],true);expectCare($code===200 && $updated['booking']['status']===$status,'Status transition failed: '.$status);
        [$code,$tracked]=callCare('care/lookup.php',['ticket'=>$ticket,'email'=>$email]);expectCare($code===200 && $tracked['booking']['status']===$status,'Tracking did not reflect '.$status);
        if($status==='confirmed'){[$code]=callCare('care/queue.php',['id'=>$ticket,'status'=>'received','version'=>$version],true);expectCare($code===409,'Stale status write accepted');}
        $version++;
    }
    expectCare($db->query('SELECT id,stock FROM shoes ORDER BY id')->fetchAll()===$stocks,'Service booking changed shoe inventory');
    [$code,$catalog]=callCare('care/products.php');expectCare($code===200 && is_array($catalog['products']),'Product shelf unavailable');
    $product=['name'=>'Verification product '.bin2hex(random_bytes(3)),'description'=>'Automated test fixture. Not for sale.','price'=>123.45,'available'=>false];
    [$code]=callCare('care/products.php',$product);expectCare($code===401,'Guest changed products');
    [$code]=callCare('care/products.php',$product,true);expectCare($code===200,'Owner product save failed');
    $findProduct=$db->prepare('SELECT id FROM take_two_products WHERE name=?');$findProduct->execute([$product['name']]);$productId=(int)$findProduct->fetchColumn();expectCare($productId>0,'Product missing from database');
    [$code,$catalog]=callCare('care/products.php');expectCare(!in_array($productId,array_column($catalog['products'],'id')),'Hidden product exposed');
    $product['id']=$productId;$product['available']=true;[$code]=callCare('care/products.php',$product,true);expectCare($code===200,'Product publication failed');
    [$code,$catalog]=callCare('care/products.php');expectCare(in_array($productId,array_column($catalog['products'],'id')),'Visible product missing');
    $product['price']=null;[$code]=callCare('care/products.php',$product,true);expectCare($code===200,'Unknown price rejected');
    [$code,$catalog]=callCare('care/products.php');$published=array_values(array_filter($catalog['products'],fn($p)=>(int)$p['id']===$productId));expectCare(count($published)===1 && $published[0]['price']===null,'Unknown product price became zero');
    $product['price']=-1;[$code]=callCare('care/products.php',$product,true);expectCare($code===400,'Negative product price accepted');
    $invalid=$data;$invalid['serviceOptionId']='deep-clean';[$code]=callCare('care/book.php',$invalid);expectCare($code===400,'Cross-service menu option accepted');
    $legacy=$data;unset($legacy['serviceOptionId'],$legacy['addOnIds'],$legacy['serviceDetails']);$legacy['serviceId']='deep-cleaning';$legacy['partColors']=[];$legacy['requestId']='d254ad78-75ae-42a1-99d4-'.bin2hex(random_bytes(6));
    [$code,$old]=callCare('care/book.php',$legacy);expectCare($code===201,'Legacy booking format rejected');$legacyTicket=$old['booking']['id'];
    expectCare($old['booking']['serviceDetails']===null,'Legacy request given invented menu details');
    $oldHashData=validateCareBooking($legacy);unset($oldHashData['serviceOptionId'],$oldHashData['addOnIds']);$oldHash=hash('sha256',json_encode($oldHashData,JSON_UNESCAPED_UNICODE));
    $findHash=$db->prepare('SELECT request_hash FROM service_bookings WHERE id=?');$findHash->execute([$legacyTicket]);expectCare($findHash->fetchColumn()===$oldHash,'Pre-menu retry hash changed');
    [$code,$oldRetry]=callCare('care/book.php',$legacy);expectCare($code===200 && $oldRetry['booking']['id']===$legacyTicket,'Legacy retry failed');
    $invalid=$data;$invalid['serviceId']='seller';[$code]=callCare('care/book.php',$invalid);expectCare($code===400,'Invalid service accepted');
    $invalid=$data;$invalid['dropoffDate']=date('Y-m-d',strtotime('-1 day'));$invalid['requestId']='d254ad78-75ae-42a1-99d4-'.bin2hex(random_bytes(6));[$code]=callCare('care/book.php',$invalid);expectCare($code===400,'Past drop-off accepted');
    echo "Take Two workflow: {$checks} checks passed.\n";
}finally{
    if($ticket)$db->prepare('DELETE FROM service_bookings WHERE id=? AND email=?')->execute([$ticket,$email]);
    if($legacyTicket)$db->prepare('DELETE FROM service_bookings WHERE id=? AND email=?')->execute([$legacyTicket,$email]);
    if($ownerId)$db->prepare('DELETE FROM users WHERE id=? AND email=?')->execute([$ownerId,$email]);
    if($productId)$db->prepare('DELETE FROM take_two_products WHERE id=?')->execute([$productId]);
    if(is_file($cookie))unlink($cookie);
}
