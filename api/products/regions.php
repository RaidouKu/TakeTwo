<?php
require_once __DIR__.'/common.php';
$method=$_SERVER['REQUEST_METHOD']??'';
if(!in_array($method,['GET','POST'],true))jsonError('Method not allowed',405);
sellerRequest($method,function($user)use($method){
 $input=$method==='GET'?$_GET:$_POST;$db=getDb();
 if($method==='POST')$db->beginTransaction();
 $row=productRow(sellerText($input,'id',1,100),(int)$user['id'],$method==='POST');
 if($row['source_scan_id'])scanJob($db,$row['source_scan_id'],(int)$user['id']);
 $parts=json_decode($row['parts'],true)?:[];$path=dirname(__DIR__,2).'/public'.$row['glb_path'];
 if(!$parts){if(productMaterialNames($path,true)!==[])scanFail('This upload already has separate material parts.');}
 else scanGlbInfo($path,true);
 if($method==='GET'){
  scanGlbInfo($path,false);
  jsonResponse(['shoe'=>formatShoeRow($row)]);
 }
 if(sellerText($input,'expectedModel',1,500)!==$row['glb_path'])scanFail('Shoe model changed while painting. Reopen the latest saved model.',409);
 $model=scanUploadFile('file');$info=scanGlbInfo($model,true);scanSurfaceQuality($info);
 $neutral=scanUploadFile('neutralTexture');$thumbnail=scanUploadFile('thumbnail');
 foreach([$neutral,$thumbnail] as $image)if(scanImageInfo($image)['mime']!=='image/png')scanFail('Detail texture and thumbnail must be PNG.');
 $name='regions-'.bin2hex(random_bytes(16));$project=dirname(__DIR__,2).'/public';
 $glb='/models/uploads/'.$name.'.glb';$texture='/images/uploads/'.$name.'-neutral.png';$thumb='/images/uploads/'.$name.'-thumb.png';
 if(!copy($model,$project.$glb)||!copy($neutral,$project.$texture)||!copy($thumbnail,$project.$thumb))scanFail('Could not save revised shoe parts.',503);
 $labels=array_column(json_decode($row['parts'],true),'label','id');
 $parts=array_map(fn($part)=>array_merge($part,['label'=>$labels[$part['id']]??$part['label'],'recolorTexturePath'=>$texture]),$info['parts']);
 $db->prepare("UPDATE shoes SET glb_path=?,thumbnail_path=?,parts=?,charms_enabled=?,charm_offset=?,charm_scale=?,charm_dir=?,publication_state='draft',review_note='',reviewer_id=NULL,reviewed_at=NULL WHERE id=? AND seller_user_id=?")->execute([$glb,$thumb,json_encode($parts),0,null,'1 1 1',null,$row['id'],$user['id']]);
 $db->commit();jsonResponse(['success'=>true,'shoe'=>formatShoeRow(productRow($row['id'],(int)$user['id']))]);
});
