<?php
// Idempotent additive migration runner for Take Two 3D flow integration.
// Safe to rerun: preserves all existing bookings, products, accounts, and edits.
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/db.php';
require_once __DIR__ . '/../api/care/state.php';

$db = getDb();
$sql = file_get_contents(__DIR__ . '/../api/database/take-two-flows.sql');
foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
    if ($stmt === '' || str_starts_with($stmt, '--')) continue;
    $db->exec($stmt);
}

// Seed singleton shop settings only if missing.
$exists = (int)$db->query('SELECT COUNT(*) FROM take_two_settings WHERE id=1')->fetchColumn();
if (!$exists) {
    $db->prepare('INSERT INTO take_two_settings (id,shop_name,tagline,address,phone,email,hours_label,max_capacity_per_slot,closed_dates_json,slot_windows_json,payment_channels_json) VALUES (1,?,?,?,?,?,?,?,?,?,?)')->execute([
        'Take Two',
        'Shoe care & restoration',
        'Dasmariñas, Cavite',
        '0917-555-0192',
        'hello@taketwo.local',
        'Mon–Sun, 10:00 AM–7:00 PM',
        2,
        json_encode([]),
        json_encode(ttDefaultSlotWindows(), JSON_UNESCAPED_UNICODE),
        json_encode(ttDefaultPaymentChannels(), JSON_UNESCAPED_UNICODE),
    ]);
}

// Seed service metadata flags & editable services table (preserving existing client menu).
$services = json_decode(file_get_contents(__DIR__ . '/../public/take-two-services.json'), true, 512, JSON_THROW_ON_ERROR);
$insMeta = $db->prepare('INSERT IGNORE INTO take_two_services_meta (service_id,requires_intake,requires_3d_preview,allowed_zones_json,is_active) VALUES (?,?,?,?,1)');
$insSvc = $db->prepare('INSERT IGNORE INTO take_two_services (id,name,description,detail,icon,options_json,requires_intake,requires_3d_preview,is_active,sort_order) VALUES (?,?,?,?,?,?,?,?,1,?)');
foreach ($services as $i => $svc) {
    $isRecolor = $svc['id'] === 'recolor';
    $insMeta->execute([
        $svc['id'],
        $isRecolor ? 1 : 0,
        $isRecolor ? 1 : 0,
        $isRecolor ? json_encode(TT_ALLOWED_REPAINT_ZONES) : null,
    ]);
    $insSvc->execute([
        $svc['id'],
        $svc['name'],
        $svc['description'] ?? '',
        $svc['detail'] ?? '',
        $svc['icon'] ?? 'clean',
        json_encode($svc['options'] ?? [], JSON_UNESCAPED_UNICODE),
        $isRecolor ? 1 : 0,
        $isRecolor ? 1 : 0,
        $i + 1,
    ]);
}

// Seed built-in unbranded silhouettes from existing public/models/ files if missing.
$insSil = $db->prepare('INSERT IGNORE INTO take_two_silhouettes (id,name,subtitle,category,source_type,model_url,is_single_mesh,mesh_map_json,locked_materials_json,default_zone_colors_json,notes,is_active,sort_order) VALUES (?,?,?,?,?,?,?,?,?,?,?,1,?)');
$seedSilhouettes = [
    ['shoe-soleview-final', 'Classic Low Silhouette', 'Upper & Midsole zones ready', 'lifestyle', 'builtin', '/models/shoe-soleview-final.glb', 0, ['Upper' => 'UpperMaterial', 'Midsole' => 'MidsoleMaterial'], ['ToeCapMaterial', 'TongueMaterial', 'LacesMaterial', 'HeelPanelMaterial', 'SideAccentsMaterial', 'OutsoleMaterial'], ['Upper' => '#F4F3F0', 'Midsole' => '#E5E2DC', 'BoostSole' => null], 'BoostSole not present on this silhouette. Other shoe materials remain locked.', 1],
    ['blue_sneaker', 'Cobalt Runner (Single Mesh)', 'Reference preview only until mapped', 'runner', 'builtin', '/models/blue_sneaker.glb', 1, [], [], ['Upper' => null, 'Midsole' => null, 'BoostSole' => null], 'Single mesh model. Map zones or use the 2D→3D tool for multi-zone prep.', 2],
    ['canvas_shoe', 'Canvas Daily (Single Mesh)', 'Reference preview only until mapped', 'canvas', 'builtin', '/models/canvas_shoe.glb', 1, [], [], ['Upper' => null, 'Midsole' => null, 'BoostSole' => null], 'Local unbranded canvas reference model.', 3],
];
foreach ($seedSilhouettes as $s) {
    $insSil->execute([$s[0], $s[1], $s[2], $s[3], $s[4], $s[5], $s[6], json_encode($s[7]), json_encode($s[8]), json_encode($s[9]), $s[10], $s[11]]);
}

echo "Take Two flows migration complete.\n";
