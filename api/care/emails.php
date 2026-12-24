<?php
require_once __DIR__ . '/common.php';
requireMethod('GET');
careRun(function () {
    $db = getDb();
    $user = currentSessionUser();
    $isStaff = $user && in_array($user['role'] ?? '', ['owner', 'staff'], true);

    if ($isStaff) {
        $template = trim((string)($_GET['template'] ?? ''));
        $search = strtolower(trim((string)($_GET['search'] ?? '')));
        $sql = 'SELECT * FROM take_two_email_logs WHERE 1=1';
        $params = [];
        if ($template !== '' && $template !== 'all') {
            $sql .= ' AND template_key=?';
            $params[] = $template;
        }
        if ($search !== '') {
            $sql .= ' AND (LOWER(to_email) LIKE ? OR LOWER(subject) LIKE ? OR LOWER(COALESCE(ticket_id,\'\')) LIKE ? OR LOWER(COALESCE(receipt_no,\'\')) LIKE ?)';
            $like = '%' . $search . '%';
            array_push($params, $like, $like, $like, $like);
        }
        $sql .= ' ORDER BY created_at DESC LIMIT 200';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    } else {
        $ticket = strtoupper(trim((string)($_GET['ticket'] ?? '')));
        $email = strtolower(trim((string)($_GET['email'] ?? '')));
        if ($ticket === '' || $email === '') jsonError('Authentication required.', 401);
        $stmt = $db->prepare('SELECT * FROM take_two_email_logs WHERE to_email=? AND ticket_id=? ORDER BY created_at DESC LIMIT 30');
        $stmt->execute([$email, $ticket]);
        $rows = $stmt->fetchAll();
    }

    jsonResponse(['emails' => array_map(fn($r) => [
        'id' => $r['id'],
        'templateKey' => $r['template_key'],
        'toEmail' => $r['to_email'],
        'toName' => $r['to_name'],
        'subject' => $r['subject'],
        'bodyText' => $r['body_text'],
        'ctaRoute' => $r['cta_route'],
        'ticketId' => $r['ticket_id'],
        'receiptNo' => $r['receipt_no'],
        'promoCode' => $r['promo_code'],
        'deliveryStatus' => $r['delivery_status'],
        'createdAt' => $r['created_at'],
    ], $rows)]);
});
