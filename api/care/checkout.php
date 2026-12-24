<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/mail.php';

careRun(function () {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $db = getDb();

    if ($method === 'GET') {
        $payTicket = strtoupper(trim((string)($_GET['payTicket'] ?? '')));
        if ($payTicket === '') jsonError('Missing ticket ID.', 400);
        $stmt = $db->prepare('SELECT * FROM service_bookings WHERE id=?');
        $stmt->execute([$payTicket]);
        $row = $stmt->fetch();
        if (!$row) jsonError("Ticket {$payTicket} was not found.", 404);
        $meta = careServiceMetaMap($db)[$row['service_id']] ?? ['requiresIntake' => $row['service_id'] === 'recolor'];
        if ($meta['requiresIntake'] && $row['status'] !== 'approved_for_payment') {
            jsonError("Ticket {$payTicket} is currently \"{$row['status']}\" and is not approved for payment yet.", 409);
        }
        jsonResponse(['booking' => careBookingFull($row)]);
    }

    requireMethod('POST');
    $contentType = (string)($_SERVER['CONTENT_TYPE'] ?? '');
    $isMultipart = stripos($contentType, 'multipart/form-data') !== false;
    $payloadRaw = $isMultipart ? ($_POST['payload'] ?? '{}') : null;
    $body = $isMultipart ? (json_decode((string)$payloadRaw, true) ?: []) : getJsonBody();

    $requestId = careText($body, 'requestId', 36, 36);
    if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/Di', $requestId)) {
        throw new InvalidArgumentException('Invalid checkout request ID. Refresh and try again.');
    }
    $name = careText($body, 'customerName', 120, 2);
    $email = strtolower(careText($body, 'email', 254, 3));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid email address.');
    $phone = careText($body, 'phone', 30, 7);
    if (!preg_match('/^[+0-9()\s-]{7,30}$/D', $phone)) throw new InvalidArgumentException('Enter a valid contact number.');
    $channelId = careText($body, 'channelId', 40, 1);
    $referenceRaw = careText($body, 'referenceRaw', 120, 1);
    $referenceNorm = ttNormalizePaymentRef($referenceRaw);
    if (strlen($referenceNorm) < 4) throw new InvalidArgumentException('Enter a valid cashless reference number (at least 4 characters).');
    $promoCode = strtoupper(trim((string)($body['promoCode'] ?? '')));

    $settings = careSettings($db);
    $channel = null;
    foreach ($settings['paymentChannels'] as $c) {
        if (($c['id'] ?? '') === $channelId && ($c['isActive'] ?? true) !== false) {
            $channel = $c;
            break;
        }
    }
    if (!$channel) throw new InvalidArgumentException('Select an active cashless payment channel.');

    // Idempotency recovery before storing any new file.
    $hash = hash('sha256', json_encode([
        'name' => $name, 'email' => $email, 'phone' => $phone, 'channelId' => $channelId,
        'ref' => $referenceNorm, 'promo' => $promoCode, 'items' => $body['items'] ?? [],
        'payTicketId' => $body['payTicketId'] ?? null,
    ], JSON_UNESCAPED_UNICODE));
    $existingStmt = $db->prepare('SELECT * FROM take_two_payments WHERE request_id=?');
    $existingStmt->execute([$requestId]);
    if ($existing = $existingStmt->fetch()) {
        if (!hash_equals((string)$existing['request_hash'], $hash)) jsonError('Checkout request changed. Start a new checkout.', 409);
        jsonResponse(['receipt' => [
            'receiptNo' => $existing['receipt_no'],
            'status' => $existing['status'],
            'channelLabel' => $existing['channel_label'],
            'referenceRaw' => $existing['reference_raw'],
            'subtotalPhp' => (float)$existing['subtotal_php'],
            'discountPhp' => (float)$existing['discount_php'],
            'promoCode' => $existing['promo_code'],
            'totalPhp' => (float)$existing['total_php'],
            'ticketIds' => json_decode($existing['ticket_ids_json'], true) ?: [],
        ]]);
    }

    if (empty($_FILES['proof']) || ($_FILES['proof']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Upload a payment proof screenshot (JPEG, PNG, or WebP).');
    }

    $rawItems = [];
    if (!empty($body['payTicketId'])) {
        $rawItems[] = ['type' => 'service', 'payTicketId' => strtoupper(trim((string)$body['payTicketId']))];
    } elseif (is_array($body['items'] ?? null)) {
        $rawItems = $body['items'];
    }
    if (!$rawItems) throw new InvalidArgumentException('Add at least one service or care product before checking out.');

    $savedProof = careSaveImageUpload($_FILES['proof'], 'proofs');
    $metaMap = careServiceMetaMap($db);
    $catalogAddOns = array_column(careAddOns(), null, 'id');

    $db->beginTransaction();
    try {
        // Duplicate normalized reference guard (unique across all non-rejected receipts).
        $dupStmt = $db->prepare("SELECT receipt_no FROM take_two_payments WHERE reference_normalized=? AND status<>'rejected' FOR UPDATE");
        $dupStmt->execute([$referenceNorm]);
        if ($dupStmt->fetch()) {
            throw new RuntimeException('DUPLICATE_PAYMENT_REF:Payment reference is already recorded on another receipt.', 409);
        }

        $serviceLines = [];
        $productQty = [];
        $presentServices = [];
        $presentProducts = [];
        $servicesSubtotal = 0.0;
        $productsSubtotal = 0.0;

        foreach ($rawItems as $item) {
            if (!is_array($item)) continue;
            if (($item['type'] ?? '') === 'service') {
                if (!empty($item['payTicketId'])) {
                    $tid = strtoupper(trim((string)$item['payTicketId']));
                    $bStmt = $db->prepare('SELECT * FROM service_bookings WHERE id=? FOR UPDATE');
                    $bStmt->execute([$tid]);
                    $booking = $bStmt->fetch();
                    if (!$booking) throw new InvalidArgumentException("Ticket {$tid} was not found.");
                    if (strtolower($booking['email']) !== $email) throw new RuntimeException('FORBIDDEN:Email does not match this ticket.', 403);
                    if (!ttCanTransitionService($booking['status'], 'pending_payment_verification')) {
                        throw new RuntimeException("INVALID_TRANSITION:Ticket {$tid} cannot accept payment in status {$booking['status']}.", 409);
                    }
                    $price = (float)($booking['total_php'] ?? 0);
                    if ($price <= 0) {
                        $details = json_decode($booking['service_details'] ?? 'null', true);
                        $base = (float)($details['price'] ?? 0);
                        $extras = array_sum(array_column($details['addOns'] ?? [], 'price'));
                        $price = ttRoundMoney(($base + $extras) * max(1, (int)$booking['pair_count']));
                    }
                    $servicesSubtotal += $price;
                    $presentServices[] = $booking['service_id'];
                    if (!empty($booking['service_option_id'])) $presentServices[] = $booking['service_option_id'];
                    $serviceLines[] = ['existing' => $booking, 'price' => $price];
                } else {
                    $svcId = (string)($item['serviceId'] ?? '');
                    $svc = careServiceFromDb($db, $svcId);
                    if (!$svc || ($svc['isActive'] ?? true) === false) throw new InvalidArgumentException('Choose an available service.');
                    $meta = $metaMap[$svc['id']] ?? ['requiresIntake' => !empty($svc['requiresIntake']) || $svc['id'] === 'recolor'];
                    if ($meta['requiresIntake']) {
                        throw new InvalidArgumentException('This service requires 3-angle photo intake and staff approval before checkout.');
                    }
                    $optId = (string)($item['serviceOptionId'] ?? '');
                    $opt = null;
                    foreach ($svc['options'] as $o) if ($o['id'] === $optId) $opt = $o;
                    if (!$opt) throw new InvalidArgumentException('Choose a valid service treatment option.');
                    $addOnIds = [];
                    $addOnSum = 0.0;
                    foreach (($item['addOnIds'] ?? []) as $aid) {
                        if (!isset($catalogAddOns[$aid]) || in_array($aid, $addOnIds, true)) continue;
                        $addOnIds[] = $aid;
                        $addOnSum += (float)$catalogAddOns[$aid]['price'];
                    }
                    sort($addOnIds);
                    $pairCount = filter_var($item['pairCount'] ?? 1, FILTER_VALIDATE_INT);
                    if (!$pairCount || $pairCount < 1 || $pairCount > 5) throw new InvalidArgumentException('Choose 1–5 pairs per service booking.');
                    $slotDate = (string)($item['dropoffDate'] ?? $item['slotDate'] ?? '');
                    $slotId = (string)($item['slotId'] ?? '');
                    $fulfillment = ($item['fulfillmentType'] ?? 'dropoff') === 'pickup' ? 'pickup' : 'dropoff';
                    $shoeDetails = trim((string)($item['shoeDetails'] ?? 'Customer footwear'));
                    $notes = mb_substr(trim((string)($item['notes'] ?? '')), 0, 1000);
                    $details = array_merge($opt, [
                        'serviceName' => $svc['name'],
                        'addOns' => array_values(array_filter(careAddOns(), fn($a) => in_array($a['id'], $addOnIds, true))),
                    ]);
                    $price = ttRoundMoney(((float)$opt['price'] + $addOnSum) * $pairCount);
                    $servicesSubtotal += $price;
                    $presentServices[] = $svc['id'];
                    $presentServices[] = $optId;
                    $serviceLines[] = [
                        'existing' => null,
                        'serviceId' => $svc['id'],
                        'optionId' => $optId,
                        'details' => $details,
                        'pairCount' => $pairCount,
                        'slotDate' => $slotDate,
                        'slotId' => $slotId,
                        'fulfillment' => $fulfillment,
                        'shoeDetails' => $shoeDetails,
                        'notes' => $notes,
                        'price' => $price,
                    ];
                }
            } else {
                $pid = filter_var($item['productId'] ?? null, FILTER_VALIDATE_INT);
                $qty = filter_var($item['qty'] ?? 1, FILTER_VALIDATE_INT);
                if (!$pid || !$qty || $qty < 1 || $qty > 99) throw new InvalidArgumentException('Invalid product quantity.');
                $productQty[$pid] = ($productQty[$pid] ?? 0) + $qty;
            }
        }

        // Lock & verify retail products and stock atomically.
        $orderItems = [];
        foreach ($productQty as $pid => $qty) {
            $pStmt = $db->prepare('SELECT * FROM take_two_products WHERE id=? AND available=1 AND deleted_at IS NULL FOR UPDATE');
            $pStmt->execute([$pid]);
            $prod = $pStmt->fetch();
            if (!$prod || $prod['price'] === null) throw new InvalidArgumentException('A selected product is unavailable for online checkout.');
            if ((int)$prod['stock'] < $qty) throw new RuntimeException("OUT_OF_STOCK:Only {$prod['stock']} unit(s) left for {$prod['name']}.", 409);
            $unit = (float)$prod['price'];
            $productsSubtotal += ttRoundMoney($unit * $qty);
            $presentProducts[] = (string)$prod['id'];
            if (!empty($prod['sku'])) $presentProducts[] = (string)$prod['sku'];
            $orderItems[] = ['productId' => (int)$prod['id'], 'sku' => $prod['sku'] ?: (string)$prod['id'], 'name' => $prod['name'], 'qty' => $qty, 'unitPricePhp' => $unit];
            $db->prepare('UPDATE take_two_products SET stock=stock-? WHERE id=?')->execute([$qty, $pid]);
        }

        // Evaluate promo voucher from DB.
        $discountPhp = 0.0;
        $appliedPromo = null;
        if ($promoCode !== '') {
            $prStmt = $db->prepare('SELECT * FROM take_two_promos WHERE code=? AND deleted_at IS NULL FOR UPDATE');
            $prStmt->execute([$promoCode]);
            $promoRow = $prStmt->fetch();
            if (!$promoRow) throw new InvalidArgumentException("Promo code \"{$promoCode}\" was not found.");
            $eval = ttEvaluatePromo($promoRow, $servicesSubtotal, $productsSubtotal, $presentServices, $presentProducts);
            if (!$eval['valid']) throw new InvalidArgumentException($eval['reason']);
            $discountPhp = $eval['discountPhp'];
            $appliedPromo = $promoRow;
            $db->prepare('UPDATE take_two_promos SET usage_count=usage_count+1 WHERE id=?')->execute([$promoRow['id']]);
        }

        $subtotalPhp = ttRoundMoney($servicesSubtotal + $productsSubtotal);
        $totalPhp = ttRoundMoney(max(0.0, $subtotalPhp - $discountPhp));
        $receiptNo = ttTicketId('TT-RCP');
        $linkedTicketIds = [];
        $addedSlotCounts = [];

        // Lock slots & create/update service tickets.
        foreach ($serviceLines as $line) {
            if ($line['existing']) {
                $b = $line['existing'];
                $tid = $b['id'];
                if (empty($b['slot_locked']) && !empty($b['dropoff_date']) && !empty($b['slot_id'])) {
                    $slots = careComputeSlots($db, $b['dropoff_date']);
                    $slot = careFindSlot($slots, $b['slot_id'], false);
                    $lk = $slot['lockKey'];
                    $already = $addedSlotCounts[$lk] ?? 0;
                    if ($slot['remaining'] - $already <= 0) throw new RuntimeException("SLOT_FULL:Selected slot ({$b['dropoff_date']} {$b['slot_id']}) just filled up.", 409);
                    $addedSlotCounts[$lk] = $already + 1;
                    $db->prepare('INSERT IGNORE INTO service_slot_locks (lock_key,slot_date,slot_id,ticket_id,fulfillment_type) VALUES (?,?,?,?,?)')->execute([$lk, $b['dropoff_date'], $b['slot_id'], $tid, $b['fulfillment_type']]);
                }
                $hist = ttAppendHistory($b['history_json'] ?? null, 'pending_payment_verification', "Payment proof submitted ({$receiptNo}).", 'customer');
                $db->prepare('UPDATE service_bookings SET status=?, slot_locked=1, receipt_no=?, total_php=?, history_json=?, version=version+1 WHERE id=?')->execute([
                    'pending_payment_verification', $receiptNo, $line['price'], $hist, $tid,
                ]);
                $linkedTicketIds[] = $tid;
            } else {
                $slots = careComputeSlots($db, $line['slotDate']);
                $slot = careFindSlot($slots, $line['slotId'], false);
                $lk = $slot['lockKey'];
                $already = $addedSlotCounts[$lk] ?? 0;
                if ($slot['remaining'] - $already <= 0) throw new RuntimeException("SLOT_FULL:Selected slot ({$line['slotDate']} {$line['slotId']}) just filled up.", 409);
                $addedSlotCounts[$lk] = $already + 1;

                $tid = ttTicketId('TT-SVC');
                $svcReqId = sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0x0fff), random_int(0x8000, 0xbfff), random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff));
                $hist = ttAppendHistory([], 'pending_payment_verification', "Booked with cashless receipt {$receiptNo}.", 'customer');
                $db->prepare('INSERT INTO service_bookings (id,request_id,request_hash,customer_name,email,phone,service_id,service_option_id,shoe_details,pair_count,dropoff_date,fulfillment_type,slot_id,slot_locked,part_colors,service_details,notes,status,receipt_no,total_php,history_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,?,?,?,?,?,?)')->execute([
                    $tid, $svcReqId, hash('sha256', $tid . $requestId), $name, $email, $phone,
                    $line['serviceId'], $line['optionId'], $line['shoeDetails'], $line['pairCount'],
                    $line['slotDate'], $line['fulfillment'], $line['slotId'], json_encode((object)[]),
                    json_encode($line['details'], JSON_UNESCAPED_UNICODE), $line['notes'],
                    'pending_payment_verification', $receiptNo, $line['price'], $hist,
                ]);
                $db->prepare('INSERT INTO service_slot_locks (lock_key,slot_date,slot_id,ticket_id,fulfillment_type) VALUES (?,?,?,?,?)')->execute([
                    $lk, $line['slotDate'], $line['slotId'], $tid, $line['fulfillment'],
                ]);
                $linkedTicketIds[] = $tid;
            }
        }

        $orderId = null;
        if ($orderItems) {
            $orderId = ttTicketId('TT-ORD');
            $orderDiscount = ($serviceLines && ($appliedPromo['applicable_to'] ?? 'all') !== 'products') ? 0.0 : $discountPhp;
            $orderTotal = ttRoundMoney(max(0.0, $productsSubtotal - $orderDiscount));
            $oHist = ttAppendHistory([], 'pending', "Retail order placed with receipt {$receiptNo}.", 'customer');
            $db->prepare('INSERT INTO take_two_orders (id,request_id,customer_name,email,phone,items_json,subtotal_php,discount_php,total_php,status,receipt_no,stock_restored,history_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,0,?)')->execute([
                $orderId, $requestId, $name, $email, $phone, json_encode($orderItems, JSON_UNESCAPED_UNICODE),
                $productsSubtotal, $orderDiscount, $orderTotal, 'pending', $receiptNo, $oHist,
            ]);
            $linkedTicketIds[] = $orderId;
        }

        $db->prepare('INSERT INTO take_two_payments (receipt_no,request_id,request_hash,status,channel_id,channel_label,reference_raw,reference_normalized,customer_name,email,phone,subtotal_php,discount_php,promo_code,total_php,ticket_ids_json,proof_path,proof_mime) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([
            $receiptNo, $requestId, $hash, 'pending_verification', $channel['id'], $channel['label'],
            $referenceRaw, $referenceNorm, $name, $email, $phone, $subtotalPhp, $discountPhp,
            $appliedPromo['code'] ?? null, $totalPhp, json_encode($linkedTicketIds), $savedProof['path'], $savedProof['mime'],
        ]);

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        @unlink(careStorageRoot() . '/' . $savedProof['path']);
        if ($e instanceof InvalidArgumentException) throw $e;
        $code = (int)$e->getCode();
        if (in_array($code, [403, 409], true)) {
            $msg = preg_replace('/^[A-Z_]+:/', '', $e->getMessage());
            jsonError($msg, $code);
        }
        throw $e;
    }

    // Queue & attempt SMTP notifications outside transaction.
    ttLogAndSendEmail($db, 'payment_receipt', $email, $name, [
        'receiptNo' => $receiptNo,
        'ticketId' => $linkedTicketIds[0] ?? '',
        'bodyText' => "We logged receipt {$receiptNo} ({$channel['label']}, Ref: {$referenceRaw}) totaling PHP " . number_format($totalPhp, 2) . ". Linked tickets: " . implode(', ', $linkedTicketIds) . ".",
    ]);
    foreach ($linkedTicketIds as $tid) {
        ttLogAndSendEmail($db, 'ticket_issued', $email, $name, ['ticketId' => $tid, 'receiptNo' => $receiptNo]);
    }

    jsonResponse([
        'receipt' => [
            'receiptNo' => $receiptNo,
            'status' => 'pending_verification',
            'channelLabel' => $channel['label'],
            'referenceRaw' => $referenceRaw,
            'subtotalPhp' => $subtotalPhp,
            'discountPhp' => $discountPhp,
            'promoCode' => $appliedPromo['code'] ?? null,
            'totalPhp' => $totalPhp,
            'ticketIds' => $linkedTicketIds,
            'orderId' => $orderId,
        ],
    ], 201);
});
