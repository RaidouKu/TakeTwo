<?php
require_once __DIR__ . '/common.php';

careRun(function () {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $db = getDb();

    if ($method === 'GET') {
        $settings = careSettings($db);
        $user = currentSessionUser();
        $isOwner = ($user['role'] ?? '') === 'owner';
        $payload = ['settings' => $settings];
        if ($isOwner && ($_GET['staff'] ?? '') === '1') {
            $stmt = $db->query("SELECT id, name, email, role, created_at, deleted_at FROM users WHERE role IN ('owner','staff') AND permanently_deleted=0 ORDER BY role, id");
            $payload['accounts'] = array_map(fn($u) => [
                'id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role'],
                'isActive' => empty($u['deleted_at']), 'createdAt' => $u['created_at'],
            ], $stmt->fetchAll());
        }
        jsonResponse($payload);
    }

    requireMethod('POST');
    requireAdmin(); // Owner only!
    $body = getJsonBody();
    $action = trim((string)($body['action'] ?? 'settings'));

    if ($action === 'create_staff') {
        $name = careText($body, 'name', 120, 2);
        $email = strtolower(careText($body, 'email', 254, 3));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid email address.');
        $password = (string)($body['password'] ?? '');
        if (strlen($password) < 8) throw new InvalidArgumentException('Password must be at least 8 characters.');
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $db->prepare("INSERT INTO users (name,email,password_hash,role) VALUES (?,?,?,'staff')")->execute([$name, $email, $hash]);
        jsonResponse(['success' => true], 201);
    }

    if ($action === 'toggle_staff') {
        $uid = filter_var($body['userId'] ?? null, FILTER_VALIDATE_INT);
        $active = !empty($body['isActive']);
        if (!$uid) throw new InvalidArgumentException('Invalid user.');
        $db->prepare("UPDATE users SET deleted_at=IF(?,NULL,NOW()) WHERE id=? AND role='staff'")->execute([$active ? 1 : 0, $uid]);
        jsonResponse(['success' => true]);
    }

    $shopName = careText($body, 'shopName', 120, 2);
    $tagline = careText($body, 'tagline', 200, 0);
    $address = careText($body, 'address', 300, 2);
    $phone = careText($body, 'phone', 40, 0);
    $email = careText($body, 'email', 254, 0);
    $hoursLabel = careText($body, 'hoursLabel', 160, 0);
    $maxCap = max(1, min(20, (int)($body['maxCapacityPerSlot'] ?? 2)));
    $closedDates = array_values(array_filter(is_array($body['closedDates'] ?? null) ? $body['closedDates'] : [], fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d)));
    $channels = is_array($body['paymentChannels'] ?? null) ? $body['paymentChannels'] : ttDefaultPaymentChannels();
    $windows = is_array($body['slotWindows'] ?? null) ? $body['slotWindows'] : ttDefaultSlotWindows();

    $db->prepare('UPDATE take_two_settings SET shop_name=?,tagline=?,address=?,phone=?,email=?,hours_label=?,max_capacity_per_slot=?,closed_dates_json=?,slot_windows_json=?,payment_channels_json=? WHERE id=1')->execute([
        $shopName, $tagline, $address, $phone, $email, $hoursLabel, $maxCap,
        json_encode($closedDates), json_encode($windows, JSON_UNESCAPED_UNICODE), json_encode($channels, JSON_UNESCAPED_UNICODE),
    ]);
    jsonResponse(['settings' => careSettings($db)]);
});
