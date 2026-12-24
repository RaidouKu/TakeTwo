<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/mail.php';
requireMethod('POST');
careRun(function () {
    $body = getJsonBody();
    $id = strtoupper(careText($body, 'ticket', 40, 1));
    $email = strtolower(careText($body, 'email', 254, 3));
    $recent = $_SESSION['care_lookups'] ?? [];
    $recent = array_filter($recent, fn($t) => $t > time() - 60);
    if (count($recent) >= 15) jsonError('Too many lookups. Try again in one minute.', 429);
    $recent[] = time();
    $_SESSION['care_lookups'] = $recent;

    $db = getDb();
    $stmt = $db->prepare('SELECT * FROM service_bookings WHERE id=? AND email=?');
    $stmt->execute([$id, $email]);
    $bookingRow = $stmt->fetch();

    if ($bookingRow) {
        if (($body['resend'] ?? false) === true) {
            $last = $_SESSION['care_resend'] ?? 0;
            if (time() - $last < 60) jsonError('Please wait one minute before resending.', 429);
            $_SESSION['care_resend'] = time();
            $bookingRow['email_status'] = deliverCareTicket($db, $bookingRow);
        }
        $booking = careBookingFull($bookingRow);
        $photoStmt = $db->prepare('SELECT id, revision, angle, created_at FROM take_two_intake_photos WHERE ticket_id=? ORDER BY revision DESC, id ASC');
        $photoStmt->execute([$id]);
        $booking['intakePhotos'] = $photoStmt->fetchAll();

        $receipt = null;
        if (!empty($bookingRow['receipt_no'])) {
            $pStmt = $db->prepare('SELECT * FROM take_two_payments WHERE receipt_no=?');
            $pStmt->execute([$bookingRow['receipt_no']]);
            if ($pay = $pStmt->fetch()) {
                $receipt = [
                    'receiptNo' => $pay['receipt_no'],
                    'status' => $pay['status'],
                    'channelLabel' => $pay['channel_label'],
                    'referenceRaw' => $pay['reference_raw'],
                    'subtotalPhp' => (float)$pay['subtotal_php'],
                    'discountPhp' => (float)$pay['discount_php'],
                    'promoCode' => $pay['promo_code'],
                    'totalPhp' => (float)$pay['total_php'],
                    'rejectionReason' => $pay['rejection_reason'] ?? '',
                    'ticketIds' => json_decode($pay['ticket_ids_json'], true) ?: [],
                ];
            }
        }
        jsonResponse(['trackType' => 'service', 'booking' => $booking, 'receipt' => $receipt]);
    }

    // Check retail order tickets (TT-ORD-*).
    $oStmt = $db->prepare('SELECT * FROM take_two_orders WHERE id=? AND email=?');
    $oStmt->execute([$id, $email]);
    $orderRow = $oStmt->fetch();
    if ($orderRow) {
        $pStmt = $db->prepare('SELECT * FROM take_two_payments WHERE receipt_no=?');
        $pStmt->execute([$orderRow['receipt_no']]);
        $pay = $pStmt->fetch();
        $receipt = $pay ? [
            'receiptNo' => $pay['receipt_no'],
            'status' => $pay['status'],
            'channelLabel' => $pay['channel_label'],
            'referenceRaw' => $pay['reference_raw'],
            'subtotalPhp' => (float)$pay['subtotal_php'],
            'discountPhp' => (float)$pay['discount_php'],
            'promoCode' => $pay['promo_code'],
            'totalPhp' => (float)$pay['total_php'],
            'rejectionReason' => $pay['rejection_reason'] ?? '',
            'ticketIds' => json_decode($pay['ticket_ids_json'], true) ?: [],
        ] : null;
        jsonResponse([
            'trackType' => 'order',
            'order' => [
                'id' => $orderRow['id'],
                'customerName' => $orderRow['customer_name'],
                'email' => $orderRow['email'],
                'phone' => $orderRow['phone'],
                'items' => json_decode($orderRow['items_json'], true) ?: [],
                'subtotalPhp' => (float)$orderRow['subtotal_php'],
                'discountPhp' => (float)$orderRow['discount_php'],
                'totalPhp' => (float)$orderRow['total_php'],
                'status' => $orderRow['status'],
                'receiptNo' => $orderRow['receipt_no'],
                'history' => json_decode($orderRow['history_json'], true) ?: [],
                'createdAt' => $orderRow['created_at'],
                'updatedAt' => $orderRow['updated_at'],
            ],
            'receipt' => $receipt,
        ]);
    }

    // Uniform 404 prevents ticket enumeration.
    jsonError('No matching ticket. Check your ticket number and booking email.', 404);
});
