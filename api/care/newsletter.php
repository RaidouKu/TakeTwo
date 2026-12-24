<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/mail.php';

careRun(function () {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $db = getDb();

    if ($method === 'GET') {
        requireStaffOrOwner();
        $subs = $db->query('SELECT id,email,name,is_active,subscribed_at FROM take_two_subscribers ORDER BY subscribed_at DESC')->fetchAll();
        $broadcasts = $db->query('SELECT id,subject,promo_code,body_text,recipient_count,sent_by,sent_at FROM take_two_broadcasts ORDER BY sent_at DESC')->fetchAll();
        jsonResponse([
            'subscribers' => array_map(fn($r) => ['id' => $r['id'], 'email' => $r['email'], 'name' => $r['name'], 'isActive' => (bool)$r['is_active'], 'subscribedAt' => $r['subscribed_at']], $subs),
            'broadcasts' => array_map(fn($r) => ['id' => $r['id'], 'subject' => $r['subject'], 'promoCode' => $r['promo_code'], 'bodyText' => $r['body_text'], 'recipientCount' => (int)$r['recipient_count'], 'sentAt' => $r['sent_at']], $broadcasts),
        ]);
    }

    requireMethod('POST');
    $body = getJsonBody();
    $action = trim((string)($body['action'] ?? 'subscribe'));

    if ($action === 'subscribe') {
        $email = strtolower(careText($body, 'email', 254, 3));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid email address.');
        $name = careText($body, 'name', 120, 0);
        $stmt = $db->prepare('SELECT * FROM take_two_subscribers WHERE email=?');
        $stmt->execute([$email]);
        if ($existing = $stmt->fetch()) {
            if ((int)$existing['is_active'] === 1) {
                jsonResponse(['duplicate' => true, 'reactivated' => false, 'email' => $email]);
            }
            $db->prepare('UPDATE take_two_subscribers SET is_active=1, name=?, subscribed_at=NOW() WHERE id=?')->execute([$name ?: $existing['name'], $existing['id']]);
            jsonResponse(['duplicate' => false, 'reactivated' => true, 'email' => $email]);
        }
        $id = 'SUB-' . strtoupper(bin2hex(random_bytes(4)));
        $db->prepare('INSERT INTO take_two_subscribers (id,email,name,is_active) VALUES (?,?,?,1)')->execute([$id, $email, $name ?: explode('@', $email)[0]]);
        jsonResponse(['duplicate' => false, 'reactivated' => false, 'email' => $email], 201);
    }

    if ($action === 'unsubscribe') {
        $email = strtolower(careText($body, 'email', 254, 3));
        $db->prepare('UPDATE take_two_subscribers SET is_active=0 WHERE email=?')->execute([$email]);
        jsonResponse(['success' => true]);
    }

    if ($action === 'broadcast') {
        $actor = requireStaffOrOwner();
        $subject = careText($body, 'subject', 200, 3);
        $bodyText = careText($body, 'bodyText', 3000, 5);
        $promoCode = strtoupper(trim((string)($body['promoCode'] ?? '')));
        $subs = $db->query('SELECT email, name FROM take_two_subscribers WHERE is_active=1')->fetchAll();
        $bid = 'BRC-' . strtoupper(bin2hex(random_bytes(4)));
        $db->prepare('INSERT INTO take_two_broadcasts (id,subject,promo_code,body_text,recipient_count,sent_by) VALUES (?,?,?,?,?,?)')->execute([
            $bid, $subject, $promoCode !== '' ? $promoCode : null, $bodyText, count($subs), (int)$actor['id'],
        ]);
        foreach ($subs as $sub) {
            ttLogAndSendEmail($db, 'promo_broadcast', $sub['email'], $sub['name'], [
                'subject' => $subject,
                'bodyText' => $bodyText,
                'promoCode' => $promoCode !== '' ? $promoCode : null,
            ]);
        }
        jsonResponse(['id' => $bid, 'recipientCount' => count($subs)], 201);
    }

    throw new InvalidArgumentException('Unknown newsletter action.');
});
