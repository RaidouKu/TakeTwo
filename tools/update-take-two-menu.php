<?php
// Additive schema update and idempotent drafts from the client's supplied product artwork.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../api/care/common.php';
$db=getDb();
$db->exec(file_get_contents(__DIR__.'/../api/database/take-two.sql'));
$columns=array_column($db->query('SHOW COLUMNS FROM service_bookings')->fetchAll(),'Field');
if (!in_array('service_details',$columns,true)) $db->exec('ALTER TABLE service_bookings ADD COLUMN service_details JSON NULL');
$columns=array_column($db->query('SHOW COLUMNS FROM take_two_products')->fetchAll(),'Field');
if (!in_array('catalog_key',$columns,true)) $db->exec('ALTER TABLE take_two_products ADD COLUMN catalog_key VARCHAR(40) NULL UNIQUE');
$db->exec('ALTER TABLE take_two_products MODIFY price DECIMAL(10,2) NULL');
$items=json_decode(file_get_contents(__DIR__.'/../public/take-two-products.json'),true,512,JSON_THROW_ON_ERROR);
$find=$db->prepare('SELECT id FROM take_two_products WHERE catalog_key=? OR name=? LIMIT 1');
$insert=$db->prepare('INSERT INTO take_two_products (catalog_key,name,description,price,available) VALUES (?,?,?,NULL,0)');
$added=0;
$db->beginTransaction();
try {
    foreach ($items as $item) {
        $find->execute([$item['key'],$item['name']]);
        if ($find->fetch()) continue;
        $insert->execute([$item['key'],$item['name'],$item['description']]);
        $added++;
    }
    $db->commit();
} catch (Throwable $e) { $db->rollBack(); throw $e; }
echo "Take Two menu ready. Added {$added} hidden product drafts; staff must confirm price and availability. Existing products and bookings preserved.\n";
