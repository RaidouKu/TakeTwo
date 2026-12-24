<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/mail.php';
$actor = requireStaffOrOwner();

function ttFormatOrder(array $row): array {
    return [
        'id' => $row['id'],
        'customerName' => $row['customer_name'],
        'email' => $row['email'],
        'phone' => $row['phone'],
        'items' => json_decode($row['items_json'], true) ?: [],
        'subtotalPhp' => (float)$row['subtotal_php'],
        'discountPhp' => (float)$row['discount_php'],
        'totalPhp' => (float)$row['total_php'],
        'status' => $row['status'],
        'receiptNo' => $row['receipt_no'],
        'stockRestored' => (bool)$row['stock_restored'],
        'history' => json_decode($row['history_json'], true) ?: [],
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
    ];
}

careRun(function () use ($actor) {
    $db = getDb();
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        $rows = $db->query('SELECT * FROM take_two_orders ORDER BY created_at DESC')->fetchAll();
        jsonResponse(['orders' => array_map('ttFormatOrder', $rows)]);
    }

    requireMethod('POST');
    $body = getJsonBody();
    $id = strtoupper(careText($body, 'id', 40, 1));
    $status = careText($body, 'status', 25, 1);
    $note = careText($body, 'note', 500, 0);

    $db->beginTransaction();
    $stmt = $db->prepare('SELECT * FROM take_two_orders WHERE id=? FOR UPDATE');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) { $db->rollBack(); jsonError('Order not found.', 404); }
    if (!ttCanTransitionOrder($row['status'], $status)) { $db->rollBack(); jsonError("Cannot move order from {$row['status']} to {$status}.", 409); }

    $isCancel = in_array($status, ['cancelled', 'rejected'], true);
    $restoredNow = false;
    if ($isCancel && empty($row['stock_restored'])) {
        $items = json_decode($row['items_json'], true) ?: [];
        $upd = $db->prepare('UPDATE take_two_products SET stock=stock+? WHERE id=?');
        foreach ($items as $item) {
            if (!empty($item['productId']) && !empty($item['qty'])) {
                $upd->execute([(int)$item['qty'], (int)$item['productId']]);
            }
        }
        $restoredNow = true;
    }

    $history = ttAppendHistory($row['history_json'] ?? null, $status, $note !== '' ? $note : 'Order updated to ' . str_replace('_', ' ', $status) . '.', (string)$actor['name']);
    $db->prepare('UPDATE take_two_orders SET status=?, stock_restored=IF(?,1,stock_restored), history_json=? WHERE id=?')->execute([
        $status, $restoredNow ? 1 : 0, $history, $id,
    ]);
    $db->commit();

    ttLogAndSendEmail($db, 'status_update', $row['email'], $row['customer_name'], [
        'ticketId' => $id,
        'receiptNo' => $row['receipt_no'],
        'statusLabel' => str_replace('_', ' ', $status),
        'notes' => $note,
    ]);

    $stmt->execute([$id]);
    jsonResponse(['order' => ttFormatOrder($stmt->fetch())]);
});
