<?php
require_once __DIR__ . '/common.php';

careRun(function () {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $db = getDb();

    if ($method === 'GET') {
        $all = ($_GET['all'] ?? '') === '1';
        if ($all) requireStaffOrOwner();
        jsonResponse([
            'services' => careServicesFromDb($db, $all),
            'addOns' => careAddOns(),
        ]);
    }

    requireMethod('POST');
    requireStaffOrOwner();
    $body = getJsonBody();
    $action = trim((string)($body['action'] ?? 'save'));

    if ($action === 'archive') {
        $id = careText($body, 'id', 40, 1);
        $db->prepare('UPDATE take_two_services SET deleted_at=NOW(), is_active=0 WHERE id=?')->execute([$id]);
        $db->prepare('UPDATE take_two_services_meta SET is_active=0 WHERE service_id=?')->execute([$id]);
        jsonResponse(['success' => true]);
    }

    if ($action === 'toggle') {
        $id = careText($body, 'id', 40, 1);
        $active = !empty($body['isActive']) ? 1 : 0;
        $db->prepare('UPDATE take_two_services SET is_active=? WHERE id=? AND deleted_at IS NULL')->execute([$active, $id]);
        $db->prepare('UPDATE take_two_services_meta SET is_active=? WHERE service_id=?')->execute([$active, $id]);
        jsonResponse(['success' => true]);
    }

    $name = careText($body, 'name', 120, 2);
    $description = careText($body, 'description', 300, 2);
    $detail = careText($body, 'detail', 500, 0);
    $icon = careText($body, 'icon', 24, 0) ?: 'clean';
    if (!in_array($icon, ['clean', 'deep', 'repair', 'recolor'], true)) $icon = 'clean';
    $requiresIntake = !empty($body['requiresIntake']) ? 1 : 0;
    $requires3d = !empty($body['requires3dPreview']) ? 1 : 0;
    $isActive = ($body['isActive'] ?? true) ? 1 : 0;

    $rawOptions = $body['options'] ?? [];
    if (!is_array($rawOptions) || !count($rawOptions)) {
        throw new InvalidArgumentException('Add at least one treatment option with a price.');
    }
    $options = [];
    foreach ($rawOptions as $opt) {
        if (!is_array($opt)) continue;
        $optName = trim((string)($opt['name'] ?? ''));
        $price = $opt['price'] ?? null;
        if ($optName === '' || !is_numeric($price) || (float)$price < 0 || (float)$price > 999999) {
            throw new InvalidArgumentException('Each treatment option needs a name and a valid price (0–999999).');
        }
        $optId = trim((string)($opt['id'] ?? ''));
        if ($optId === '' || !preg_match('/^[a-z0-9-]+$/', $optId)) {
            $optId = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($optName)), '-');
            if ($optId === '') $optId = 'opt-' . bin2hex(random_bytes(3));
        }
        $options[] = [
            'id' => substr($optId, 0, 40),
            'name' => substr($optName, 0, 100),
            'price' => (float)$price,
            'startsAt' => !empty($opt['startsAt']),
        ];
    }
    if (!$options) throw new InvalidArgumentException('Add at least one valid treatment option.');

    $id = trim((string)($body['id'] ?? ''));
    if ($id !== '' && !preg_match('/^[a-z0-9-]+$/', $id)) {
        throw new InvalidArgumentException('Invalid service ID.');
    }
    if ($id === '') {
        $base = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        $id = substr($base !== '' ? $base : 'service', 0, 32);
        $chk = $db->prepare('SELECT COUNT(*) FROM take_two_services WHERE id=?');
        $chk->execute([$id]);
        if ((int)$chk->fetchColumn() > 0) $id .= '-' . bin2hex(random_bytes(2));
    }

    $chk = $db->prepare('SELECT id FROM take_two_services WHERE id=?');
    $chk->execute([$id]);
    if ($chk->fetch()) {
        $db->prepare('UPDATE take_two_services SET name=?, description=?, detail=?, icon=?, options_json=?, requires_intake=?, requires_3d_preview=?, is_active=?, deleted_at=NULL WHERE id=?')->execute([
            $name, $description, $detail, $icon, json_encode($options, JSON_UNESCAPED_UNICODE), $requiresIntake, $requires3d, $isActive, $id,
        ]);
    } else {
        $maxOrder = (int)$db->query('SELECT COALESCE(MAX(sort_order),0) FROM take_two_services')->fetchColumn();
        $db->prepare('INSERT INTO take_two_services (id,name,description,detail,icon,options_json,requires_intake,requires_3d_preview,is_active,sort_order) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([
            $id, $name, $description, $detail, $icon, json_encode($options, JSON_UNESCAPED_UNICODE), $requiresIntake, $requires3d, $isActive, $maxOrder + 1,
        ]);
    }

    $zones = $requires3d ? json_encode(TT_ALLOWED_REPAINT_ZONES) : null;
    $db->prepare('INSERT INTO take_two_services_meta (service_id,requires_intake,requires_3d_preview,allowed_zones_json,is_active) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE requires_intake=VALUES(requires_intake),requires_3d_preview=VALUES(requires_3d_preview),allowed_zones_json=VALUES(allowed_zones_json),is_active=VALUES(is_active)')->execute([
        $id, $requiresIntake, $requires3d, $zones, $isActive,
    ]);

    jsonResponse(['service' => careServiceFromDb($db, $id), 'services' => careServicesFromDb($db, true)]);
});
