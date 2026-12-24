<?php
require_once __DIR__ . '/common.php';

function ttFormatSilhouette(array $r): array {
    return [
        'id' => $r['id'],
        'name' => $r['name'],
        'subtitle' => $r['subtitle'],
        'category' => $r['category'],
        'sourceType' => $r['source_type'],
        'modelUrl' => $r['model_url'],
        'isSingleMesh' => (bool)$r['is_single_mesh'],
        'meshMap' => json_decode($r['mesh_map_json'], true) ?: (object)[],
        'lockedMaterials' => json_decode($r['locked_materials_json'], true) ?: [],
        'defaultZoneColors' => json_decode($r['default_zone_colors_json'], true) ?: (object)[],
        'notes' => $r['notes'],
        'isActive' => (bool)$r['is_active'],
        'sortOrder' => (int)$r['sort_order'],
    ];
}

careRun(function () {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $db = getDb();

    if ($method === 'GET') {
        $all = ($_GET['all'] ?? '') === '1';
        if ($all) {
            requireAdmin();
            $rows = $db->query('SELECT * FROM take_two_silhouettes WHERE deleted_at IS NULL ORDER BY sort_order, created_at')->fetchAll();
        } else {
            $rows = $db->query('SELECT * FROM take_two_silhouettes WHERE is_active=1 AND deleted_at IS NULL ORDER BY sort_order, created_at')->fetchAll();
        }
        jsonResponse(['silhouettes' => array_map('ttFormatSilhouette', $rows)]);
    }

    requireMethod('POST');
    requireAdmin(); // Owner only!

    $contentType = (string)($_SERVER['CONTENT_TYPE'] ?? '');
    $isMultipart = stripos($contentType, 'multipart/form-data') !== false;
    $body = $isMultipart ? $_POST : getJsonBody();
    $action = trim((string)($body['action'] ?? 'save'));

    if ($action === 'archive') {
        $id = careText($body, 'id', 80, 1);
        $db->prepare('UPDATE take_two_silhouettes SET deleted_at=NOW(), is_active=0 WHERE id=?')->execute([$id]);
        jsonResponse(['success' => true]);
    }

    $name = careText($body, 'name', 120, 2);
    $subtitle = careText($body, 'subtitle', 160, 0);
    $category = careText($body, 'category', 40, 1) ?: 'lifestyle';
    $notes = careText($body, 'notes', 500, 0);
    $meshMapRaw = is_string($body['meshMap'] ?? null) ? json_decode($body['meshMap'], true) : ($body['meshMap'] ?? []);
    $meshMap = ttSanitizeMeshMap(is_array($meshMapRaw) ? $meshMapRaw : []);
    $defaultsRaw = is_string($body['defaultZoneColors'] ?? null) ? json_decode($body['defaultZoneColors'], true) : ($body['defaultZoneColors'] ?? []);
    $defaultColors = ttSanitizeZoneColors(is_array($defaultsRaw) ? $defaultsRaw : []);
    $isActive = ($body['isActive'] ?? true) && ($body['isActive'] ?? true) !== 'false' && ($body['isActive'] ?? true) !== '0' ? 1 : 0;

    if (!empty($_FILES['glb']) && ($_FILES['glb']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $file = $_FILES['glb'];
        if ((int)$file['size'] <= 0 || (int)$file['size'] > 20 * 1024 * 1024) {
            throw new InvalidArgumentException('GLB file must be 20 MB or smaller.');
        }
        $fp = fopen($file['tmp_name'], 'rb');
        $header = $fp ? fread($fp, 8) : '';
        if ($fp) fclose($fp);
        if (strlen($header) < 8 || unpack('V', substr($header, 0, 4))[1] !== 0x46546C67 || unpack('V', substr($header, 4, 4))[1] !== 2) {
            throw new InvalidArgumentException('File must be a valid binary glTF 2.0 (.glb) model.');
        }
        $dir = dirname(__DIR__, 2) . '/public/models/uploads';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $fname = 'tt-' . bin2hex(random_bytes(8)) . '.glb';
        if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $fname)) {
            throw new RuntimeException('Could not save uploaded GLB file.');
        }
        $modelUrl = '/models/uploads/' . $fname;
        $sourceType = 'upload';
    } else {
        $modelUrl = careText($body, 'modelUrl', 500, 1);
        if (!isLocalAssetPath($modelUrl, 'models', ['glb'])) {
            throw new InvalidArgumentException('Model path must point to a local .glb file under /models/.');
        }
        $sourceType = 'builtin';
    }

    $id = careText($body, 'id', 80, 0);
    if ($id !== '' && ($check = $db->prepare('SELECT id FROM take_two_silhouettes WHERE id=?')) && $check->execute([$id]) && $check->fetch()) {
        $db->prepare('UPDATE take_two_silhouettes SET name=?,subtitle=?,category=?,mesh_map_json=?,default_zone_colors_json=?,notes=?,is_active=?,is_single_mesh=? WHERE id=?')->execute([
            $name, $subtitle, $category, json_encode((object)$meshMap), json_encode((object)$defaultColors), $notes, $isActive, count($meshMap) === 0 ? 1 : 0, $id,
        ]);
    } else {
        $id = 'sil-' . bin2hex(random_bytes(5));
        $db->prepare('INSERT INTO take_two_silhouettes (id,name,subtitle,category,source_type,model_url,is_single_mesh,mesh_map_json,locked_materials_json,default_zone_colors_json,notes,is_active,sort_order) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,20)')->execute([
            $id, $name, $subtitle, $category, $sourceType, $modelUrl, count($meshMap) === 0 ? 1 : 0,
            json_encode((object)$meshMap), json_encode([]), json_encode((object)$defaultColors), $notes, $isActive,
        ]);
    }
    $stmt = $db->prepare('SELECT * FROM take_two_silhouettes WHERE id=?');
    $stmt->execute([$id]);
    jsonResponse(['silhouette' => ttFormatSilhouette($stmt->fetch())]);
});
