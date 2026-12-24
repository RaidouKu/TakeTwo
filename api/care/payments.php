<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/mail.php';

function ttFormatPayment(array $row): array {
    return [
        'receiptNo' => $row['receipt_no'],
        'status' => $row['status'],
        'channelId' => $row['channel_id'],
        'channelLabel' => $row['channel_label'],
        'referenceRaw' => $row['reference_raw'],
        'referenceNormalized' => $row['reference_normalized'],
        'customerName' => $row['customer_name'],
        'email' => $row['email'],
        'phone' => $row['phone'],
        'subtotalPhp' => (float)$row['subtotal_php'],
        'discountPhp' => (float)$row['discount_php'],
        'promoCode' => $row['promo_code'],
        'totalPhp' => (float)$row['total_php'],
        'ticketIds' => json_decode($row['ticket_ids_json'], true) ?: [],
        'hasProof' => !empty($row['proof_path']),
        'rejectionReason' => $row['rejection_reason'] ?? '',
        'verifiedBy' => $row['verified_by'],
        'verifiedAt' => $row['verified_at'],
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
    ];
}

careRun(function () {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $db = getDb();

    if ($method === 'GET') {
        $proofReceipt = strtoupper(trim((string)($_GET['proof'] ?? '')));
        if ($proofReceipt !== '') {
            $stmt = $db->prepare('SELECT email, proof_path, proof_mime FROM take_two_payments WHERE receipt_no=?');
            $stmt->execute([$proofReceipt]);
            $row = $stmt->fetch();
            if (!$row || empty($row['proof_path'])) jsonError('Proof not found.', 404);
            $user = currentSessionUser();
            $isStaff = $user && in_array($user['role'] ?? '', ['owner', 'staff'], true);
            if (!$isStaff) {
                $email = strtolower(trim((string)($_GET['email'] ?? '')));
                if ($email === '' || !hash_equals(strtolower($row['email']), $email)) jsonError('Not authorized.', 403);
            }
            careStreamPrivateFile($row['proof_path'], $row['proof_mime'] ?: 'image/jpeg');
        }

        requireStaffOrOwner();
        $rows = $db->query('SELECT * FROM take_two_payments ORDER BY created_at DESC')->fetchAll();
        jsonResponse(['payments' => array_map('ttFormatPayment', $rows)]);
    }

    requireMethod('POST');
    $contentType = (string)($_SERVER['CONTENT_TYPE'] ?? '');
    $isMultipart = stripos($contentType, 'multipart/form-data') !== false;
    $body = $isMultipart ? $_POST : getJsonBody();
    $action = trim((string)($body['action'] ?? ''));

    if ($action === 'verify') {
        $actor = requireStaffOrOwner();
        $receiptNo = strtoupper(careText($body, 'receiptNo', 40, 1));
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT * FROM take_two_payments WHERE receipt_no=? FOR UPDATE');
        $stmt->execute([$receiptNo]);
        $pay = $stmt->fetch();
        if (!$pay) { $db->rollBack(); jsonError('Receipt not found.', 404); }
        if (!ttCanTransitionPayment($pay['status'], 'verified')) { $db->rollBack(); jsonError("Cannot verify receipt in {$pay['status']} status.", 409); }
        $db->prepare("UPDATE take_two_payments SET status='verified', rejection_reason='', verified_by=?, verified_at=NOW() WHERE receipt_no=?")->execute([(int)$actor['id'], $receiptNo]);
        $ticketIds = json_decode($pay['ticket_ids_json'], true) ?: [];
        foreach ($ticketIds as $tid) {
            $bStmt = $db->prepare('SELECT * FROM service_bookings WHERE id=? FOR UPDATE');
            $bStmt->execute([$tid]);
            if ($b = $bStmt->fetch()) {
                if ($b['status'] === 'pending_payment_verification') {
                    $hist = ttAppendHistory($b['history_json'] ?? null, 'pending', "Payment {$receiptNo} verified.", (string)$actor['name']);
                    $db->prepare("UPDATE service_bookings SET status='pending', history_json=?, version=version+1 WHERE id=?")->execute([$hist, $tid]);
                }
            }
        }
        $db->commit();
        ttLogAndSendEmail($db, 'payment_receipt', $pay['email'], $pay['customer_name'], [
            'receiptNo' => $receiptNo,
            'ticketId' => $ticketIds[0] ?? '',
            'subject' => "[Take Two] Payment Verified — {$receiptNo}",
            'bodyText' => "Payment reference {$pay['reference_raw']} for receipt {$receiptNo} is verified. Your linked ticket(s) are now queued.",
        ]);
        $stmt->execute([$receiptNo]);
        jsonResponse(['payment' => ttFormatPayment($stmt->fetch())]);
    }

    if ($action === 'reject') {
        $actor = requireStaffOrOwner();
        $receiptNo = strtoupper(careText($body, 'receiptNo', 40, 1));
        $reason = careText($body, 'reason', 500, 2);
        $metaMap = careServiceMetaMap($db);
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT * FROM take_two_payments WHERE receipt_no=? FOR UPDATE');
        $stmt->execute([$receiptNo]);
        $pay = $stmt->fetch();
        if (!$pay) { $db->rollBack(); jsonError('Receipt not found.', 404); }
        if (!ttCanTransitionPayment($pay['status'], 'rejected')) { $db->rollBack(); jsonError("Cannot reject receipt in {$pay['status']} status.", 409); }
        $db->prepare("UPDATE take_two_payments SET status='rejected', rejection_reason=?, verified_by=?, verified_at=NOW() WHERE receipt_no=?")->execute([$reason, (int)$actor['id'], $receiptNo]);
        $ticketIds = json_decode($pay['ticket_ids_json'], true) ?: [];
        foreach ($ticketIds as $tid) {
            $bStmt = $db->prepare('SELECT * FROM service_bookings WHERE id=? FOR UPDATE');
            $bStmt->execute([$tid]);
            if ($b = $bStmt->fetch()) {
                $requiresIntake = ($metaMap[$b['service_id']]['requiresIntake'] ?? ($b['service_id'] === 'recolor'));
                if ($requiresIntake && $b['status'] === 'pending_payment_verification') {
                    $hist = ttAppendHistory($b['history_json'] ?? null, 'approved_for_payment', "Payment rejected: {$reason}", (string)$actor['name']);
                    $db->prepare("UPDATE service_bookings SET status='approved_for_payment', slot_locked=0, history_json=?, version=version+1 WHERE id=?")->execute([$hist, $tid]);
                    $db->prepare('DELETE FROM service_slot_locks WHERE ticket_id=?')->execute([$tid]);
                }
            }
        }
        $db->commit();
        ttLogAndSendEmail($db, 'payment_rejected', $pay['email'], $pay['customer_name'], [
            'receiptNo' => $receiptNo,
            'ticketId' => $ticketIds[0] ?? '',
            'notes' => $reason,
        ]);
        $stmt->execute([$receiptNo]);
        jsonResponse(['payment' => ttFormatPayment($stmt->fetch())]);
    }

    if ($action === 'resubmit') {
        $receiptNo = strtoupper(careText($body, 'receiptNo', 40, 1));
        $email = strtolower(careText($body, 'email', 254, 3));
        $referenceRaw = careText($body, 'referenceRaw', 120, 1);
        $referenceNorm = ttNormalizePaymentRef($referenceRaw);
        if (strlen($referenceNorm) < 4) throw new InvalidArgumentException('Enter a valid cashless reference number.');
        if (empty($_FILES['proof']) || ($_FILES['proof']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Upload a clearer payment proof screenshot.');
        }

        $savedProof = careSaveImageUpload($_FILES['proof'], 'proofs');
        $db->beginTransaction();
        try {
            $stmt = $db->prepare('SELECT * FROM take_two_payments WHERE receipt_no=? AND email=? FOR UPDATE');
            $stmt->execute([$receiptNo, $email]);
            $pay = $stmt->fetch();
            if (!$pay) throw new RuntimeException('NOT_FOUND:Receipt not found for that email.', 404);
            if (!ttCanTransitionPayment($pay['status'], 'pending_verification')) throw new RuntimeException('CONFLICT:Receipt cannot be resubmitted in this status.', 409);
            $dup = $db->prepare("SELECT receipt_no FROM take_two_payments WHERE reference_normalized=? AND receipt_no<>? AND status<>'rejected' FOR UPDATE");
            $dup->execute([$referenceNorm, $receiptNo]);
            if ($dup->fetch()) throw new RuntimeException('DUPLICATE:Reference number is already used on another receipt.', 409);

            $ticketIds = json_decode($pay['ticket_ids_json'], true) ?: [];
            foreach ($ticketIds as $tid) {
                $bStmt = $db->prepare('SELECT * FROM service_bookings WHERE id=? FOR UPDATE');
                $bStmt->execute([$tid]);
                if (($b = $bStmt->fetch()) && $b['status'] === 'approved_for_payment') {
                    if (empty($b['slot_locked']) && !empty($b['dropoff_date']) && !empty($b['slot_id'])) {
                        $slot = careFindSlot(careComputeSlots($db, $b['dropoff_date']), $b['slot_id'], false);
                        $db->prepare('INSERT IGNORE INTO service_slot_locks (lock_key,slot_date,slot_id,ticket_id,fulfillment_type) VALUES (?,?,?,?,?)')->execute([$slot['lockKey'], $b['dropoff_date'], $b['slot_id'], $tid, $b['fulfillment_type']]);
                    }
                    $hist = ttAppendHistory($b['history_json'] ?? null, 'pending_payment_verification', "Payment proof resubmitted ({$referenceRaw}).", 'customer');
                    $db->prepare("UPDATE service_bookings SET status='pending_payment_verification', slot_locked=1, history_json=?, version=version+1 WHERE id=?")->execute([$hist, $tid]);
                }
            }
            $db->prepare("UPDATE take_two_payments SET status='pending_verification', reference_raw=?, reference_normalized=?, proof_path=?, proof_mime=?, rejection_reason='' WHERE receipt_no=?")->execute([
                $referenceRaw, $referenceNorm, $savedProof['path'], $savedProof['mime'], $receiptNo,
            ]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            @unlink(careStorageRoot() . '/' . $savedProof['path']);
            $code = (int)$e->getCode();
            if (in_array($code, [404, 409], true)) jsonError(preg_replace('/^[A-Z_]+:/', '', $e->getMessage()), $code);
            throw $e;
        }
        $stmt->execute([$receiptNo, $email]);
        jsonResponse(['payment' => ttFormatPayment($stmt->fetch())]);
    }

    throw new InvalidArgumentException('Unknown payment action.');
});
