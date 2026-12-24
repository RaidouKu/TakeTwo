<?php
require_once __DIR__ . '/common.php';
require_once __DIR__ . '/mail.php';

careRun(function () {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $db = getDb();

    if ($method === 'GET') {
        $photoId = filter_var($_GET['photoId'] ?? null, FILTER_VALIDATE_INT);
        if (!$photoId) {
            // Serve preview snapshot by ticket
            $snapTicket = strtoupper(trim((string)($_GET['snapshotTicket'] ?? '')));
            if ($snapTicket === '') jsonError('Missing photo identifier.', 400);
            $user = currentSessionUser();
            $isStaff = $user && in_array($user['role'] ?? '', ['owner', 'staff'], true);
            $stmt = $db->prepare('SELECT email, preview_snapshot_path FROM service_bookings WHERE id=?');
            $stmt->execute([$snapTicket]);
            $row = $stmt->fetch();
            if (!$row || empty($row['preview_snapshot_path'])) jsonError('Snapshot not found.', 404);
            if (!$isStaff) {
                $email = strtolower(trim((string)($_GET['email'] ?? '')));
                if ($email === '' || !hash_equals(strtolower($row['email']), $email)) jsonError('Not authorized.', 403);
            }
            $ext = strtolower(pathinfo($row['preview_snapshot_path'], PATHINFO_EXTENSION));
            $mime = $ext === 'png' ? 'image/png' : ($ext === 'webp' ? 'image/webp' : 'image/jpeg');
            careStreamPrivateFile($row['preview_snapshot_path'], $mime);
        }

        $stmt = $db->prepare('SELECT p.*, b.email FROM take_two_intake_photos p JOIN service_bookings b ON b.id=p.ticket_id WHERE p.id=?');
        $stmt->execute([$photoId]);
        $photo = $stmt->fetch();
        if (!$photo) jsonError('Photo not found.', 404);
        $user = currentSessionUser();
        $isStaff = $user && in_array($user['role'] ?? '', ['owner', 'staff'], true);
        if (!$isStaff) {
            $email = strtolower(trim((string)($_GET['email'] ?? '')));
            if ($email === '' || !hash_equals(strtolower($photo['email']), $email)) jsonError('Not authorized.', 403);
        }
        careStreamPrivateFile($photo['storage_path'], $photo['mime_type']);
    }

    requireMethod('POST');
    $contentType = (string)($_SERVER['CONTENT_TYPE'] ?? '');
    $isMultipart = stripos($contentType, 'multipart/form-data') !== false;
    $body = $isMultipart ? $_POST : getJsonBody();
    $action = trim((string)($body['action'] ?? 'submit'));

    if ($action === 'review') {
        $reviewer = requireStaffOrOwner();
        $ticketId = strtoupper(careText($body, 'ticketId', 40, 1));
        $decision = careText($body, 'decision', 20, 1);
        $notes = careText($body, 'notes', 1000, 0);
        if (!in_array($decision, ['approved', 'needs_revision'], true)) {
            throw new InvalidArgumentException('Decision must be approved or needs_revision.');
        }
        if ($decision === 'needs_revision' && $notes === '') {
            throw new InvalidArgumentException('Explain what needs to be retaken or revised.');
        }

        $target = $decision === 'approved' ? 'approved_for_payment' : 'needs_revision';
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT * FROM service_bookings WHERE id=? FOR UPDATE');
        $stmt->execute([$ticketId]);
        $row = $stmt->fetch();
        if (!$row) {
            $db->rollBack();
            jsonError('Repaint ticket not found.', 404);
        }
        if (!ttCanTransitionService($row['status'], $target)) {
            $db->rollBack();
            jsonError("Cannot move ticket from {$row['status']} to {$target}.", 409);
        }
        $history = ttAppendHistory(
            $row['history_json'] ?? null,
            $target,
            $notes !== '' ? $notes : ($decision === 'approved' ? 'Photos approved for payment.' : 'Retake requested.'),
            (string)$reviewer['name']
        );
        $db->prepare('UPDATE service_bookings SET status=?, intake_status=?, review_notes=?, intake_reviewer_id=?, intake_reviewed_at=NOW(), history_json=?, version=version+1 WHERE id=?')->execute([
            $target, $decision, $notes, (int)$reviewer['id'], $history, $ticketId,
        ]);
        $db->commit();

        $tpl = $decision === 'approved' ? 'repaint_approved' : 'repaint_needs_revision';
        ttLogAndSendEmail($db, $tpl, $row['email'], $row['customer_name'], [
            'ticketId' => $ticketId,
            'notes' => $notes,
        ]);

        $stmt->execute([$ticketId]);
        jsonResponse(['booking' => careBookingFull($stmt->fetch())]);
    }

    if ($action === 'resubmit') {
        $ticketId = strtoupper(careText($body, 'ticketId', 40, 1));
        $email = strtolower(careText($body, 'email', 254, 3));
        $notes = careText($body, 'notes', 1000, 0);

        $stmt = $db->prepare('SELECT * FROM service_bookings WHERE id=? AND email=?');
        $stmt->execute([$ticketId, $email]);
        $row = $stmt->fetch();
        if (!$row) jsonError('Ticket not found for that email address.', 404);
        if (!ttCanTransitionService($row['status'], 'pending_intake_review')) {
            jsonError('Photos can only be re-submitted when a retake is requested.', 409);
        }

        $savedPhotos = [];
        foreach (array_merge(TT_REQUIRED_INTAKE_ANGLES, TT_OPTIONAL_INTAKE_ANGLES) as $angle) {
            if (!empty($_FILES[$angle]) && ($_FILES[$angle]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $saved = careSaveImageUpload($_FILES[$angle], 'intake');
                $savedPhotos[] = ['angle' => $angle, 'path' => $saved['path'], 'mime' => $saved['mime']];
            }
        }
        if (!$savedPhotos) throw new InvalidArgumentException('Upload at least one updated shoe photo.');

        $rev = (int)$row['intake_revision'] + 1;
        $history = ttAppendHistory($row['history_json'] ?? null, 'pending_intake_review', $notes !== '' ? $notes : "Revision {$rev} photos uploaded.", 'customer');
        $db->beginTransaction();
        $ins = $db->prepare('INSERT INTO take_two_intake_photos (ticket_id,revision,angle,storage_path,mime_type) VALUES (?,?,?,?,?)');
        foreach ($savedPhotos as $p) $ins->execute([$ticketId, $rev, $p['angle'], $p['path'], $p['mime']]);
        $db->prepare('UPDATE service_bookings SET status=?, intake_status=?, intake_revision=?, intake_notes=?, history_json=?, version=version+1 WHERE id=?')->execute([
            'pending_intake_review', 'pending_review', $rev, $notes !== '' ? $notes : $row['intake_notes'], $history, $ticketId,
        ]);
        $db->commit();

        ttLogAndSendEmail($db, 'repaint_intake_received', $row['email'], $row['customer_name'], [
            'ticketId' => $ticketId,
            'subject' => "[Take Two] Revised Photos Received — {$ticketId}",
        ]);
        $stmt->execute([$ticketId, $email]);
        jsonResponse(['booking' => careBookingFull($stmt->fetch())]);
    }

    // Default: submit new 3-angle repaint intake (NO payment & NO hard slot lock).
    $name = careText($body, 'customerName', 120, 2);
    $email = strtolower(careText($body, 'email', 254, 3));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid email address.');
    $phone = careText($body, 'phone', 30, 7);
    if (!preg_match('/^[+0-9()\s-]{7,30}$/D', $phone)) throw new InvalidArgumentException('Enter a valid contact number.');
    $shoeDetails = careText($body, 'shoeDetails', 500, 3);
    $slotDate = careText($body, 'slotDate', 10, 10);
    $slotId = careText($body, 'slotId', 20, 1);
    $fulfillment = ($body['fulfillmentType'] ?? 'dropoff') === 'pickup' ? 'pickup' : 'dropoff';
    $intakeNotes = careText($body, 'notes', 1000, 0);
    $pairCount = filter_var($body['pairCount'] ?? 1, FILTER_VALIDATE_INT);
    if (!$pairCount || $pairCount < 1 || $pairCount > 5) throw new InvalidArgumentException('Choose 1–5 pairs.');
    $serviceOptionId = careText($body, 'serviceOptionId', 40, 1);
    $recolorService = careService('recolor');
    $validOption = null;
    foreach ($recolorService['options'] as $opt) {
        if ($opt['id'] === $serviceOptionId) $validOption = $opt;
    }
    if (!$validOption) throw new InvalidArgumentException('Choose a valid Re-paint treatment option.');

    $addOnIds = [];
    if (!empty($body['addOnIds'])) {
        $rawAddOns = is_string($body['addOnIds']) ? json_decode($body['addOnIds'], true) : $body['addOnIds'];
        if (!is_array($rawAddOns)) throw new InvalidArgumentException('Invalid add-ons.');
        $catalogAddOns = array_column(careAddOns(), 'id');
        foreach ($rawAddOns as $aid) {
            if (!is_string($aid) || !in_array($aid, $catalogAddOns, true)) throw new InvalidArgumentException('Invalid add-on selection.');
            if (!in_array($aid, $addOnIds, true)) $addOnIds[] = $aid;
        }
    }
    sort($addOnIds);

    $zoneColorsRaw = !empty($body['zoneColors']) ? (is_string($body['zoneColors']) ? json_decode($body['zoneColors'], true) : $body['zoneColors']) : [];
    $zoneColors = ttSanitizeZoneColors($zoneColorsRaw);
    $silhouetteId = careText($body, 'silhouetteId', 80, 0) ?: 'shoe-soleview-final';

    // Validate slot exists and is not closed/past (allowFull = true because soft slot only).
    $slots = careComputeSlots($db, $slotDate);
    careFindSlot($slots, $slotId, true);

    foreach (TT_REQUIRED_INTAKE_ANGLES as $reqAngle) {
        if (empty($_FILES[$reqAngle]) || ($_FILES[$reqAngle]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Upload all 3 required shoe photos: Side Profile, Top / Upper View, and Midsole / Boost Sole.');
        }
    }

    $savedPhotos = [];
    foreach (array_merge(TT_REQUIRED_INTAKE_ANGLES, TT_OPTIONAL_INTAKE_ANGLES) as $angle) {
        if (!empty($_FILES[$angle]) && ($_FILES[$angle]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $saved = careSaveImageUpload($_FILES[$angle], 'intake');
            $savedPhotos[] = ['angle' => $angle, 'path' => $saved['path'], 'mime' => $saved['mime']];
        }
    }
    $snapshotPath = null;
    if (!empty($_FILES['previewSnapshot']) && ($_FILES['previewSnapshot']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $snap = careSaveImageUpload($_FILES['previewSnapshot'], 'intake');
        $snapshotPath = $snap['path'];
    }

    $details = careServiceDetails(['serviceId' => 'recolor', 'serviceOptionId' => $serviceOptionId, 'addOnIds' => $addOnIds]);
    $addOnSum = array_sum(array_column($details['addOns'], 'price'));
    $totalPhp = ttRoundMoney(((float)$validOption['price'] + (float)$addOnSum) * $pairCount);

    $ticketId = ttTicketId('TT-SVC');
    $requestId = sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0x0fff), random_int(0x8000, 0xbfff), random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff));
    $hash = hash('sha256', $ticketId . $email . time());
    $history = ttAppendHistory([], 'pending_intake_review', '3-angle repaint photos submitted for free intake review.', 'customer');

    $db->beginTransaction();
    $db->prepare('INSERT INTO service_bookings (id,request_id,request_hash,customer_name,email,phone,service_id,service_option_id,shoe_details,pair_count,dropoff_date,fulfillment_type,slot_id,slot_locked,silhouette_id,preview_snapshot_path,part_colors,service_details,notes,intake_notes,status,intake_status,intake_revision,total_php,history_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,?,?,?,?,?,1,?,?)')->execute([
        $ticketId, $requestId, $hash, $name, $email, $phone, 'recolor', $serviceOptionId, $shoeDetails, $pairCount,
        $slotDate, $fulfillment, $slotId, $silhouetteId, $snapshotPath,
        json_encode((object)$zoneColors), json_encode($details, JSON_UNESCAPED_UNICODE),
        $intakeNotes, $intakeNotes, 'pending_intake_review', 'pending_review', $totalPhp, $history,
    ]);
    $insPhoto = $db->prepare('INSERT INTO take_two_intake_photos (ticket_id,revision,angle,storage_path,mime_type) VALUES (?,1,?,?,?)');
    foreach ($savedPhotos as $p) $insPhoto->execute([$ticketId, $p['angle'], $p['path'], $p['mime']]);
    $db->commit();

    ttLogAndSendEmail($db, 'booking_confirmation', $email, $name, ['ticketId' => $ticketId]);
    $emailStatus = ttLogAndSendEmail($db, 'repaint_intake_received', $email, $name, ['ticketId' => $ticketId]);
    $db->prepare('UPDATE service_bookings SET email_status=? WHERE id=?')->execute([$emailStatus, $ticketId]);

    $fetch = $db->prepare('SELECT * FROM service_bookings WHERE id=?');
    $fetch->execute([$ticketId]);
    jsonResponse(['booking' => careBookingFull($fetch->fetch())], 201);
});
