<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/mail.php';
$actor = requireStaffOrOwner();
careRun(function () use ($actor) {
    $db = getDb();
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        $rows = $db->query('SELECT * FROM service_bookings ORDER BY dropoff_date DESC, created_at DESC')->fetchAll();
        $photoStmt = $db->prepare('SELECT id, revision, angle, created_at FROM take_two_intake_photos WHERE ticket_id=? ORDER BY revision DESC, id ASC');
        $payStmt = $db->prepare('SELECT receipt_no, status, channel_label, reference_raw, total_php FROM take_two_payments WHERE receipt_no=?');
        $bookings = [];
        foreach ($rows as $row) {
            $b = careBookingFull($row);
            $photoStmt->execute([$row['id']]);
            $b['intakePhotos'] = $photoStmt->fetchAll();
            if (!empty($row['receipt_no'])) {
                $payStmt->execute([$row['receipt_no']]);
                $pay = $payStmt->fetch();
                $b['receipt'] = $pay ? [
                    'receiptNo' => $pay['receipt_no'],
                    'status' => $pay['status'],
                    'channelLabel' => $pay['channel_label'],
                    'referenceRaw' => $pay['reference_raw'],
                    'totalPhp' => (float)$pay['total_php'],
                ] : null;
            } else {
                $b['receipt'] = null;
            }
            $bookings[] = $b;
        }
        jsonResponse(['bookings' => $bookings]);
    }

    requireMethod('POST');
    $body = getJsonBody();
    $id = careText($body, 'id', 40, 1);
    $status = careText($body, 'status', 30, 1);
    $version = filter_var($body['version'] ?? null, FILTER_VALIDATE_INT);
    $note = careText($body, 'note', 500, 0);

    $db->beginTransaction();
    $stmt = $db->prepare('SELECT * FROM service_bookings WHERE id=? FOR UPDATE');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) { $db->rollBack(); jsonError('Booking not found.', 404); }
    if (!ttCanTransitionService($row['status'], $status)) { $db->rollBack(); jsonError('That status change is not allowed.', 409); }

    $isTerminalCancel = in_array($status, ['cancelled', 'rejected'], true);
    $history = ttAppendHistory($row['history_json'] ?? null, $status, $note !== '' ? $note : 'Status updated to ' . str_replace('_', ' ', $status) . '.', (string)$actor['name']);
    $update = $db->prepare("UPDATE service_bookings SET status=?, slot_locked=IF(?,0,slot_locked), history_json=?, version=version+1, email_status='pending' WHERE id=? AND version=?");
    $update->execute([$status, $isTerminalCancel ? 1 : 0, $history, $id, $version]);
    if (!$update->rowCount()) { $db->rollBack(); jsonError('Another staff member changed this ticket. Refresh the queue.', 409); }
    if ($isTerminalCancel) {
        $db->prepare('DELETE FROM service_slot_locks WHERE ticket_id=?')->execute([$id]);
    }
    $db->commit();

    $stmt->execute([$id]);
    $row = $stmt->fetch();
    $row['email_status'] = deliverCareTicket($db, $row);
    jsonResponse(['booking' => careBookingFull($row)]);
});
