<?php
require_once __DIR__ . '/common.php';

function ttFormatPromo(array $row): array {
    return [
        'id' => $row['id'],
        'code' => $row['code'],
        'title' => $row['title'],
        'description' => $row['description'],
        'type' => $row['type'],
        'value' => (float)$row['value'],
        'maxDiscountPhp' => $row['max_discount_php'] !== null ? (float)$row['max_discount_php'] : null,
        'minSpendPhp' => (float)$row['min_spend_php'],
        'applicableTo' => $row['applicable_to'],
        'requiredServiceIds' => json_decode($row['required_service_ids_json'], true) ?: [],
        'requiredProductIds' => json_decode($row['required_product_ids_json'], true) ?: [],
        'startsAt' => $row['starts_at'],
        'expiresAt' => $row['expires_at'],
        'usageLimit' => $row['usage_limit'] !== null ? (int)$row['usage_limit'] : null,
        'usageCount' => (int)$row['usage_count'],
        'isActive' => (bool)$row['is_active'],
    ];
}

careRun(function () {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $db = getDb();

    if ($method === 'GET') {
        $all = ($_GET['all'] ?? '') === '1';
        if ($all) {
            requireStaffOrOwner();
            $rows = $db->query('SELECT * FROM take_two_promos WHERE deleted_at IS NULL ORDER BY created_at DESC')->fetchAll();
        } else {
            $rows = $db->query('SELECT * FROM take_two_promos WHERE is_active=1 AND deleted_at IS NULL AND expires_at >= NOW() ORDER BY created_at DESC')->fetchAll();
        }
        jsonResponse(['promos' => array_map('ttFormatPromo', $rows)]);
    }

    requireMethod('POST');
    $body = getJsonBody();
    $action = trim((string)($body['action'] ?? 'save'));

    if ($action === 'evaluate') {
        $code = strtoupper(careText($body, 'code', 32, 1));
        $stmt = $db->prepare('SELECT * FROM take_two_promos WHERE code=? AND deleted_at IS NULL');
        $stmt->execute([$code]);
        $promo = $stmt->fetch();
        if (!$promo) jsonResponse(['valid' => false, 'code' => $code, 'discountPhp' => 0, 'reason' => "Promo code \"{$code}\" was not found."]);

        $servicesSubtotal = 0.0;
        $productsSubtotal = 0.0;
        $presentServices = [];
        $presentProducts = [];
        $addOns = array_column(careAddOns(), null, 'id');

        foreach (($body['cartItems'] ?? []) as $item) {
            if (!is_array($item)) continue;
            if (($item['type'] ?? '') === 'service') {
                if (!empty($item['payTicketId'])) {
                    $bStmt = $db->prepare('SELECT service_id, service_option_id, total_php, pair_count, service_details FROM service_bookings WHERE id=?');
                    $bStmt->execute([strtoupper((string)$item['payTicketId'])]);
                    if ($b = $bStmt->fetch()) {
                        $price = (float)($b['total_php'] ?? 0);
                        if ($price <= 0) {
                            $d = json_decode($b['service_details'] ?? 'null', true);
                            $price = ((float)($d['price'] ?? 0) + array_sum(array_column($d['addOns'] ?? [], 'price'))) * max(1, (int)$b['pair_count']);
                        }
                        $servicesSubtotal += $price;
                        $presentServices[] = $b['service_id'];
                        if (!empty($b['service_option_id'])) $presentServices[] = $b['service_option_id'];
                    }
                } else {
                    $svc = careServiceFromDb($db, (string)($item['serviceId'] ?? ''));
                    if (!$svc) continue;
                    $optPrice = 0.0;
                    foreach ($svc['options'] as $o) if ($o['id'] === ($item['serviceOptionId'] ?? '')) $optPrice = (float)$o['price'];
                    $extra = 0.0;
                    foreach (($item['addOnIds'] ?? []) as $aid) $extra += (float)($addOns[$aid]['price'] ?? 0);
                    $servicesSubtotal += ($optPrice + $extra) * max(1, (int)($item['pairCount'] ?? 1));
                    $presentServices[] = $svc['id'];
                    if (!empty($item['serviceOptionId'])) $presentServices[] = (string)$item['serviceOptionId'];
                }
            } else {
                $pid = filter_var($item['productId'] ?? null, FILTER_VALIDATE_INT);
                if (!$pid) continue;
                $pStmt = $db->prepare('SELECT id, sku, price FROM take_two_products WHERE id=? AND available=1 AND deleted_at IS NULL');
                $pStmt->execute([$pid]);
                if (($p = $pStmt->fetch()) && $p['price'] !== null) {
                    $productsSubtotal += (float)$p['price'] * max(1, (int)($item['qty'] ?? 1));
                    $presentProducts[] = (string)$p['id'];
                    if (!empty($p['sku'])) $presentProducts[] = (string)$p['sku'];
                }
            }
        }
        $res = ttEvaluatePromo($promo, $servicesSubtotal, $productsSubtotal, $presentServices, $presentProducts);
        jsonResponse(array_merge($res, ['code' => $promo['code'], 'applicableTo' => $promo['applicable_to']]));
    }

    requireStaffOrOwner();

    if ($action === 'archive') {
        $id = careText($body, 'id', 40, 1);
        $db->prepare('UPDATE take_two_promos SET deleted_at=NOW(), is_active=0 WHERE id=?')->execute([$id]);
        jsonResponse(['success' => true]);
    }

    if ($action === 'toggle') {
        $id = careText($body, 'id', 40, 1);
        $active = !empty($body['isActive']) ? 1 : 0;
        $db->prepare('UPDATE take_two_promos SET is_active=? WHERE id=? AND deleted_at IS NULL')->execute([$active, $id]);
        jsonResponse(['success' => true]);
    }

    $code = strtoupper(careText($body, 'code', 32, 3));
    if (!preg_match('/^[A-Z0-9_-]{3,24}$/D', $code)) throw new InvalidArgumentException('Promo code must be 3–24 uppercase letters, numbers, - or _.');
    $title = careText($body, 'title', 120, 2);
    $description = careText($body, 'description', 500, 0);
    $type = careText($body, 'type', 16, 1);
    if (!in_array($type, ['percent', 'fixed', 'bundle'], true)) throw new InvalidArgumentException('Type must be percent, fixed, or bundle.');
    $value = (float)($body['value'] ?? 0);
    if ($value <= 0 || ($type === 'percent' && $value > 100)) throw new InvalidArgumentException('Enter a valid discount value.');
    $applicableTo = careText($body, 'applicableTo', 16, 1) ?: 'all';
    if (!in_array($applicableTo, ['all', 'services', 'products'], true)) throw new InvalidArgumentException('Invalid applicableTo.');
    $maxDisc = ($body['maxDiscountPhp'] ?? '') === '' || ($body['maxDiscountPhp'] ?? null) === null ? null : (float)$body['maxDiscountPhp'];
    $minSpend = max(0.0, (float)($body['minSpendPhp'] ?? 0));
    $usageLimit = ($body['usageLimit'] ?? '') === '' || ($body['usageLimit'] ?? null) === null ? null : max(1, (int)$body['usageLimit']);
    $startsAt = !empty($body['startsAt']) ? date('Y-m-d H:i:s', strtotime((string)$body['startsAt'])) : '2026-01-01 00:00:00';
    $expiresAt = !empty($body['expiresAt']) ? date('Y-m-d H:i:s', strtotime((string)$body['expiresAt'])) : '2027-12-31 23:59:59';
    $reqSvc = array_values(array_filter(is_array($body['requiredServiceIds'] ?? null) ? $body['requiredServiceIds'] : [], 'is_string'));
    $reqProd = array_values(array_filter(is_array($body['requiredProductIds'] ?? null) ? $body['requiredProductIds'] : [], fn($v) => is_string($v) || is_int($v)));
    $isActive = ($body['isActive'] ?? true) ? 1 : 0;

    if (!empty($body['id'])) {
        $id = careText($body, 'id', 40, 1);
        $db->prepare('UPDATE take_two_promos SET code=?,title=?,description=?,type=?,value=?,max_discount_php=?,min_spend_php=?,applicable_to=?,required_service_ids_json=?,required_product_ids_json=?,starts_at=?,expires_at=?,usage_limit=?,is_active=? WHERE id=? AND deleted_at IS NULL')->execute([
            $code, $title, $description, $type, $value, $maxDisc, $minSpend, $applicableTo,
            json_encode($reqSvc), json_encode(array_map('strval', $reqProd)), $startsAt, $expiresAt, $usageLimit, $isActive, $id,
        ]);
    } else {
        $id = 'PRM-' . strtoupper(bin2hex(random_bytes(4)));
        $db->prepare('INSERT INTO take_two_promos (id,code,title,description,type,value,max_discount_php,min_spend_php,applicable_to,required_service_ids_json,required_product_ids_json,starts_at,expires_at,usage_limit,is_active) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([
            $id, $code, $title, $description, $type, $value, $maxDisc, $minSpend, $applicableTo,
            json_encode($reqSvc), json_encode(array_map('strval', $reqProd)), $startsAt, $expiresAt, $usageLimit, $isActive,
        ]);
    }
    $stmt = $db->prepare('SELECT * FROM take_two_promos WHERE id=?');
    $stmt->execute([$id]);
    jsonResponse(['promo' => ttFormatPromo($stmt->fetch())]);
});
