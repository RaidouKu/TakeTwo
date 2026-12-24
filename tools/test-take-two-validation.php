<?php
require_once __DIR__.'/../api/care/common.php';
require_once __DIR__.'/../api/care/mail.php';
$valid=['customerName'=>'Test Customer','email'=>'test@example.com','phone'=>'09171234567','serviceId'=>'cleaning','shoeDetails'=>'Canvas shoes with dirt','pairCount'=>1,'dropoffDate'=>'2026-12-26','notes'=>'','requestId'=>'d254ad78-75ae-42a1-99d4-c73c05a486af','partColors'=>[]];
$normalized=validateCareBooking($valid);
if($normalized['serviceId']!=='cleaning')throw new RuntimeException('Valid request rejected');
$rejected=0;
foreach(['customerName'=>['a',[],str_repeat('x',121)],'email'=>['bad',[]],'phone'=>['letters'], 'serviceId'=>['seller'], 'pairCount'=>[0,6,1.2], 'dropoffDate'=>['2026-02-30','bad'], 'partColors'=>[['upper'=>'#ffffff']], 'requestId'=>['not-a-uuid']] as $key=>$values){
    foreach($values as $value){$bad=$valid;$bad[$key]=$value;try{validateCareBooking($bad);}catch(InvalidArgumentException $e){$rejected++;continue;}throw new RuntimeException('Accepted invalid '.$key);}
}
$recolor=$valid;$recolor['serviceId']='recolor';$recolor['partColors']=['upper'=>'#aabbcc'];validateCareBooking($recolor);
foreach([['unknown'=>'#ffffff'],['upper'=>'javascript:alert(1)'],['upper'=>[]]] as $colors){$recolor['partColors']=$colors;try{validateCareBooking($recolor);}catch(InvalidArgumentException $e){$rejected++;continue;}throw new RuntimeException('Accepted invalid colors');}
echo json_encode(['services'=>array_column(careServices(),'id'),'transitions'=>careTransitions(),'rejected'=>$rejected]);
