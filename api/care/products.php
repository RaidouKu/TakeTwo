<?php
require_once __DIR__.'/common.php';

function careSaveProductImage(array $file): string {
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new InvalidArgumentException('Product image must be 5 MB or smaller.');
    }
    if ($err !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Product image upload failed. Please try again.');
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > 5 * 1024 * 1024) {
        throw new InvalidArgumentException('Product image must be 5 MB or smaller.');
    }
    $isCliFixture = PHP_SAPI === 'cli' && is_file($tmp);
    if (!is_uploaded_file($tmp) && !$isCliFixture) {
        throw new InvalidArgumentException('Invalid image upload.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->file($tmp);
    $extMap = ['image/png' => 'png', 'image/jpeg' => 'jpg'];
    if (!isset($extMap[$mime]) || @getimagesize($tmp) === false) {
        throw new InvalidArgumentException('Only PNG or JPG product images are allowed.');
    }
    $dir = dirname(__DIR__, 2) . '/public/images/uploads/products';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $name = 'tt-prod-' . bin2hex(random_bytes(8)) . '.' . $extMap[$mime];
    $dest = $dir . '/' . $name;
    $ok = is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dest) : copy($tmp, $dest);
    if (!$ok) throw new RuntimeException('Could not save product image.');
    return '/images/uploads/products/' . $name;
}

careRun(function(){
    $method=$_SERVER['REQUEST_METHOD']??'';
    if($method!=='GET')requireStaffOrOwner();
    $db=getDb();
    if($method==='GET'){
        $user=currentSessionUser();
        $privileged=in_array($user['role']??'',['owner','staff'],true);
        $sql=$privileged
            ?'SELECT id,name,description,price,available,sku,category,stock,low_stock_threshold,size_label,image_path FROM take_two_products WHERE deleted_at IS NULL ORDER BY id DESC'
            :'SELECT id,name,description,price,available,sku,category,stock,low_stock_threshold,size_label,image_path FROM take_two_products WHERE available=1 AND deleted_at IS NULL ORDER BY id DESC';
        $rows=$db->query($sql)->fetchAll();
        $products=array_map(fn($r)=>[
            'id'=>(int)$r['id'],
            'name'=>$r['name'],
            'description'=>$r['description'],
            'price'=>$r['price'],
            'available'=>(int)$r['available'],
            'sku'=>$r['sku']??null,
            'category'=>$r['category']??'care',
            'stock'=>(int)($r['stock']??0),
            'lowStockThreshold'=>(int)($r['low_stock_threshold']??5),
            'sizeLabel'=>$r['size_label']??'',
            'imagePath'=>$r['image_path']??null,
        ],$rows);
        jsonResponse(['products'=>$products,'serviceMeta'=>careServiceMetaMap($db)]);
    }

    requireMethod('POST');
    $contentType=(string)($_SERVER['CONTENT_TYPE']??'');
    $isMultipart=stripos($contentType,'multipart/form-data')!==false;
    $body=$isMultipart?$_POST:getJsonBody();
    $action=trim((string)($body['action']??'save'));

    if($action==='archive'){
        $id=filter_var($body['id']??null,FILTER_VALIDATE_INT);if(!$id)throw new InvalidArgumentException('Invalid product.');
        $db->prepare('UPDATE take_two_products SET deleted_at=NOW(),available=0 WHERE id=?')->execute([$id]);
        jsonResponse(['success'=>true]);
    }
    if($action==='service_meta'){
        $serviceId=careText($body,'serviceId',40,1);
        if(!careService($serviceId))throw new InvalidArgumentException('Unknown service.');
        $reqIntake=!empty($body['requiresIntake'])?1:0;
        $req3d=!empty($body['requires3dPreview'])?1:0;
        $isActive=($body['isActive']??true)?1:0;
        $zones=$req3d?json_encode(TT_ALLOWED_REPAINT_ZONES):null;
        $db->prepare('INSERT INTO take_two_services_meta (service_id,requires_intake,requires_3d_preview,allowed_zones_json,is_active) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE requires_intake=VALUES(requires_intake),requires_3d_preview=VALUES(requires_3d_preview),allowed_zones_json=VALUES(allowed_zones_json),is_active=VALUES(is_active)')->execute([$serviceId,$reqIntake,$req3d,$zones,$isActive]);
        jsonResponse(['success'=>true,'serviceMeta'=>careServiceMetaMap($db)]);
    }

    $name=careText($body,'name',120,2);
    $description=careText($body,'description',1000,2);
    $price=careProductPrice($body['price']??null);
    if ($isMultipart) {
        $available=in_array((string)($body['available']??'0'),['1','true','on'],true)?1:0;
    } else {
        if (isset($body['available']) && !is_bool($body['available'])) throw new InvalidArgumentException('Choose product availability.');
        $available=($body['available']??false)===true?1:0;
    }
    $sku=trim((string)($body['sku']??''));$sku=$sku===''?null:mb_substr($sku,0,40);
    $category=careText($body,'category',40,0)?:'care';
    $stock=max(0,(int)($body['stock']??0));
    $lowThreshold=max(0,(int)($body['lowStockThreshold']??5));
    $sizeLabel=careText($body,'sizeLabel',80,0);

    $newImagePath=null;
    if (!empty($_FILES['image']) && ($_FILES['image']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE) {
        $newImagePath=careSaveProductImage($_FILES['image']);
    }

    $idVal=$body['id']??null;
    $id=($idVal!==null && $idVal!=='')?filter_var($idVal,FILTER_VALIDATE_INT):false;
    if($idVal!==null && $idVal!=='' && !$id)throw new InvalidArgumentException('Invalid product.');

    if($id){
        if($newImagePath!==null){
            $db->prepare('UPDATE take_two_products SET name=?,description=?,price=?,available=?,sku=?,category=?,stock=?,low_stock_threshold=?,size_label=?,image_path=? WHERE id=?')->execute([$name,$description,$price,$available,$sku,$category,$stock,$lowThreshold,$sizeLabel,$newImagePath,$id]);
        }else{
            $db->prepare('UPDATE take_two_products SET name=?,description=?,price=?,available=?,sku=?,category=?,stock=?,low_stock_threshold=?,size_label=? WHERE id=?')->execute([$name,$description,$price,$available,$sku,$category,$stock,$lowThreshold,$sizeLabel,$id]);
        }
    }else{
        $db->prepare('INSERT INTO take_two_products (name,description,price,available,sku,category,stock,low_stock_threshold,size_label,image_path) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$name,$description,$price,$available,$sku,$category,$stock,$lowThreshold,$sizeLabel,$newImagePath]);
    }
    jsonResponse(['success'=>true,'imagePath'=>$newImagePath]);
});
