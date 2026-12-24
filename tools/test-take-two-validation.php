<?php
require_once __DIR__.'/../api/care/common.php';
require_once __DIR__.'/../api/care/mail.php';
$valid=['customerName'=>'Test Customer','email'=>'test@example.com','phone'=>'09171234567','serviceId'=>'cleaning','shoeDetails'=>'Canvas shoes with dirt','pairCount'=>1,'dropoffDate'=>'2026-12-26','notes'=>'','requestId'=>'d254ad78-75ae-42a1-99d4-c73c05a486af','partColors'=>[]];
$normalized=validateCareBooking($valid);
if($normalized['serviceId']!=='cleaning')throw new RuntimeException('Valid request rejected');
if(careServiceDetails($normalized)!==null)throw new RuntimeException('Invented a menu option for a legacy request');
$legacy=$valid;$legacy['serviceId']='deep-cleaning';validateCareBooking($legacy);
$menu=$valid;$menu['serviceOptionId']='deep-clean';$menu['addOnIds']=['rush-service','double-wash'];$menu['price']=1;$menu['serviceDetails']=['price'=>1];
$normalized=validateCareBooking($menu);$details=careServiceDetails($normalized);
if($details['price']!==399 || $details['name']!=='Deep Clean' || array_column($details['addOns'],'price')!==[149,99])throw new RuntimeException('Menu snapshot must use trusted rates');
$reordered=$menu;$reordered['addOnIds']=array_reverse($menu['addOnIds']);
if(validateCareBooking($menu)!==validateCareBooking($reordered))throw new RuntimeException('Add-on order changed retry identity');
$menuRejected=0;
foreach([['serviceOptionId'=>'boost-sole'],['addOnIds'=>['rush-service','rush-service']],['addOnIds'=>['fake']],['addOnIds'=>'rush-service'],['serviceOptionId'=>null]] as $changes){try{validateCareBooking(array_replace($menu,$changes));}catch(InvalidArgumentException $e){$menuRejected++;continue;}throw new RuntimeException('Accepted invalid menu selection');}
foreach([null,''] as $price)if(careProductPrice($price)!==null)throw new RuntimeException('Unknown price became zero');
if(careProductPrice(0)!=='0.00' || careProductPrice('299.50')!=='299.50')throw new RuntimeException('Product price invalid');
foreach([-1,true,[],999999.99,'1.999','free'] as $price){try{careProductPrice($price);}catch(InvalidArgumentException $e){$menuRejected++;continue;}throw new RuntimeException('Accepted invalid price');}
$rejected=0;
foreach(['customerName'=>['a',[],str_repeat('x',121)],'email'=>['bad',[]],'phone'=>['letters'], 'serviceId'=>['seller'], 'pairCount'=>[0,6,1.2], 'dropoffDate'=>['2026-02-30','bad'], 'partColors'=>[['upper'=>'#ffffff']], 'requestId'=>['not-a-uuid']] as $key=>$values){
    foreach($values as $value){$bad=$valid;$bad[$key]=$value;try{validateCareBooking($bad);}catch(InvalidArgumentException $e){$rejected++;continue;}throw new RuntimeException('Accepted invalid '.$key);}
}
$recolor=$valid;$recolor['serviceId']='recolor';$recolor['partColors']=['upper'=>'#aabbcc'];validateCareBooking($recolor);
foreach([['unknown'=>'#ffffff'],['upper'=>'javascript:alert(1)'],['upper'=>[]]] as $colors){$recolor['partColors']=$colors;try{validateCareBooking($recolor);}catch(InvalidArgumentException $e){$rejected++;continue;}throw new RuntimeException('Accepted invalid colors');}
echo json_encode(['services'=>array_column(careServices(),'id'),'transitions'=>careTransitions(),'rejected'=>$rejected,'menuRejected'=>$menuRejected,'details'=>$details]);
