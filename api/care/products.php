<?php
require_once __DIR__.'/common.php';
careRun(function(){
    $method=$_SERVER['REQUEST_METHOD']??'';
    if($method!=='GET')requireAdmin();
    $db=getDb();
    if($method==='GET'){
        $owner=(currentSessionUser()['role']??'')==='owner';
        jsonResponse(['products'=>$db->query('SELECT id,name,description,price,available FROM take_two_products'.($owner?'':' WHERE available=1').' ORDER BY id DESC')->fetchAll()]);
    }
    requireMethod('POST');$body=getJsonBody();
    $name=careText($body,'name',120,2);$description=careText($body,'description',1000,2);
    $price=$body['price']??null;
    $price=careProductPrice($price);
    if (isset($body['available']) && !is_bool($body['available'])) throw new InvalidArgumentException('Choose product availability.');
    $available=($body['available']??false)===true?1:0;
    if(isset($body['id'])){
        $id=filter_var($body['id'],FILTER_VALIDATE_INT);if(!$id)throw new InvalidArgumentException('Invalid product.');
        $db->prepare('UPDATE take_two_products SET name=?,description=?,price=?,available=? WHERE id=?')->execute([$name,$description,$price,$available,$id]);
    }else{$db->prepare('INSERT INTO take_two_products (name,description,price,available) VALUES (?,?,?,?)')->execute([$name,$description,$price,$available]);}
    jsonResponse(['success'=>true]);
});
