<?php
// Use PHPMailer for SMTP authentication and TLS; never keep credentials in Vue.
function sendCareTicket(array $row): string {
    $autoload = __DIR__.'/../vendor/autoload.php';
    if (!configValue('SMTP_HOST') || !configValue('SMTP_FROM') || !is_file($autoload)) return 'not_configured';
    require_once $autoload;
    try {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = configValue('SMTP_HOST');
        $mail->Port = (int)(configValue('SMTP_PORT') ?: 587);
        $mail->SMTPAuth = (bool)configValue('SMTP_USERNAME');
        $mail->Username = configValue('SMTP_USERNAME','');
        $mail->Password = configValue('SMTP_PASSWORD','');
        $mail->SMTPSecure = configValue('SMTP_SECURITY') === 'smtps' ? 'ssl' : 'tls';
        $mail->Timeout = 10;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom(configValue('SMTP_FROM'),'Take Two Shoe Care');
        $mail->addAddress($row['email'],$row['customer_name']);
        $mail->Subject = 'Take Two ticket '.$row['id'];
        $service = $row['service_id']==='deep-cleaning' ? 'Deep cleaning' : (careService($row['service_id'])['name'] ?? $row['service_id']);
        $details = empty($row['service_details']) ? null : json_decode($row['service_details'],true);
        if ($details) {
            $service .= "\nOption: ".$details['name'].' — '.($details['startsAt']?'From ':'').'PHP '.number_format($details['price'],2);
            foreach ($details['addOns'] as $addon) $service .= "\nAdd-on: ".$addon['name'].' — PHP '.number_format($addon['price'],2);
            $service .= "\nListed menu rates only; staff confirm applicability and final quote for your pairs.";
        }
        $status = str_replace('_',' ',$row['status']);
        $mail->Body = "Hello {$row['customer_name']},\n\nYour Take Two ticket: {$row['id']}\nService: {$service}\nPairs: {$row['pair_count']}\nPreferred drop-off: {$row['dropoff_date']}\nStatus: {$status}\n\nBring your ticket when dropping off or claiming your shoes at Take Two, Dasmariñas, Cavite. Staff will confirm availability, final quote, and completion date after assessment.\n\nTrack using your ticket and this email address on the Take Two website.";
        $mail->send();
        return 'sent';
    } catch (Throwable $e) {
        error_log('Take Two SMTP delivery failed.');
        return 'failed';
    }
}
function deliverCareTicket(PDO $db, array $row): string {
    $status = sendCareTicket($row);
    try { $db->prepare('UPDATE service_bookings SET email_status=? WHERE id=? AND version=?')->execute([$status,$row['id'],$row['version']]); }
    catch (Throwable $e) { error_log('Take Two email status persistence failed.'); }
    try {
        ttLogAndSendEmail($db, 'status_update', $row['email'], $row['customer_name'], [
            'ticketId' => $row['id'],
            'statusLabel' => str_replace('_', ' ', $row['status']),
            'subject' => 'Take Two ticket '.$row['id'],
        ], false);
    } catch (Throwable $e) {}
    return $status;
}

function ttRenderEmail(string $templateKey, array $data = []): array {
    $ticketId = (string)($data['ticketId'] ?? '');
    $receiptNo = (string)($data['receiptNo'] ?? '');
    $email = strtolower((string)($data['toEmail'] ?? ''));
    $promoCode = strtoupper((string)($data['promoCode'] ?? ''));
    $statusLabel = (string)($data['statusLabel'] ?? 'Updated');
    $notes = (string)($data['notes'] ?? '');
    $trackRoute = ($ticketId && $email) ? '#track?ticket='.rawurlencode($ticketId).'&email='.rawurlencode($email) : '#track';
    $defaults = [
        'booking_confirmation' => ['subject' => "[Take Two] Booking Received".($ticketId?" — {$ticketId}":''), 'bodyText' => "We received your booking request".($ticketId?" ({$ticketId})":'').". Track progress with your ticket ID and email.", 'ctaRoute' => $trackRoute],
        'repaint_intake_received' => ['subject' => "[Take Two] 3-Angle Repaint Photos Queued".($ticketId?" — {$ticketId}":''), 'bodyText' => "Your shoe photos and 3D colorway preview are queued for specialist review. No payment is collected until review finishes.", 'ctaRoute' => $trackRoute],
        'repaint_needs_revision' => ['subject' => "[Take Two] Retake Requested".($ticketId?" — {$ticketId}":''), 'bodyText' => "Before we approve payment, please upload clearer photos. {$notes}", 'ctaRoute' => $trackRoute],
        'repaint_approved' => ['subject' => "[Take Two] Repaint Approved for Payment".($ticketId?" — {$ticketId}":''), 'bodyText' => "Your photos passed review. Complete cashless checkout to lock your preferred slot.", 'ctaRoute' => $ticketId ? '#checkout?payTicket='.rawurlencode($ticketId) : '#checkout'],
        'payment_receipt' => ['subject' => "[Take Two] Cashless Receipt".($receiptNo?" {$receiptNo}":''), 'bodyText' => "Receipt {$receiptNo} is logged in our system".($ticketId?" for ticket {$ticketId}":'').".", 'ctaRoute' => $trackRoute],
        'payment_rejected' => ['subject' => "[Take Two] Payment Proof Needs Resubmission".($receiptNo?" — {$receiptNo}":''), 'bodyText' => "Receipt {$receiptNo} was rejected: {$notes}. Re-upload a clearer proof screenshot from your ticket tracker.", 'ctaRoute' => $trackRoute],
        'ticket_issued' => ['subject' => "[Take Two] Ticket Issued".($ticketId?" — {$ticketId}":''), 'bodyText' => "Your tracking ticket {$ticketId} is active".($receiptNo?" under receipt {$receiptNo}":'').".", 'ctaRoute' => $trackRoute],
        'status_update' => ['subject' => "[Take Two] ".($ticketId?"{$ticketId} — ":'').$statusLabel, 'bodyText' => "Your ticket {$ticketId} moved to \"{$statusLabel}\". {$notes}", 'ctaRoute' => $trackRoute],
        'promo_broadcast' => ['subject' => "[Take Two]".($promoCode?" Use {$promoCode} —":'')." Studio Update", 'bodyText' => "Enjoy our latest promotion".($promoCode?" with code {$promoCode}":'')." at Take Two, Dasmariñas.", 'ctaRoute' => '#products'],
    ];
    $tpl = $defaults[$templateKey] ?? ['subject' => '[Take Two] Notification', 'bodyText' => 'Update from Take Two.', 'ctaRoute' => '#track'];
    return [
        'subject' => trim((string)($data['subject'] ?? $tpl['subject'])),
        'bodyText' => trim((string)($data['bodyText'] ?? $tpl['bodyText'])),
        'ctaRoute' => trim((string)($data['ctaRoute'] ?? $tpl['ctaRoute'])),
    ];
}

function ttSendRawSmtp(string $toEmail, string $toName, string $subject, string $bodyText): string {
    $autoload = __DIR__.'/../vendor/autoload.php';
    if (!configValue('SMTP_HOST') || !configValue('SMTP_FROM') || !is_file($autoload)) return 'not_configured';
    require_once $autoload;
    try {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = configValue('SMTP_HOST');
        $mail->Port = (int)(configValue('SMTP_PORT') ?: 587);
        $mail->SMTPAuth = (bool)configValue('SMTP_USERNAME');
        $mail->Username = configValue('SMTP_USERNAME','');
        $mail->Password = configValue('SMTP_PASSWORD','');
        $mail->SMTPSecure = configValue('SMTP_SECURITY') === 'smtps' ? 'ssl' : 'tls';
        $mail->Timeout = 10;
        $mail->CharSet = 'UTF-8';
        $mail->setFrom(configValue('SMTP_FROM'),'Take Two Shoe Care');
        $mail->addAddress($toEmail, $toName ?: $toEmail);
        $mail->Subject = $subject;
        $mail->Body = $bodyText;
        $mail->send();
        return 'sent';
    } catch (Throwable $e) {
        error_log('Take Two SMTP delivery failed.');
        return 'failed';
    }
}

function ttLogAndSendEmail(PDO $db, string $templateKey, string $toEmail, string $toName, array $data = [], bool $sendSmtp = true): string {
    $email = strtolower(trim($toEmail));
    $rendered = ttRenderEmail($templateKey, array_merge($data, ['toEmail' => $email]));
    $status = $sendSmtp ? ttSendRawSmtp($email, $toName, $rendered['subject'], $rendered['bodyText']) : 'queued';
    try {
        $id = 'EML-' . strtoupper(bin2hex(random_bytes(5)));
        $db->prepare('INSERT INTO take_two_email_logs (id,template_key,to_email,to_name,subject,body_text,cta_route,ticket_id,receipt_no,promo_code,delivery_status) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([
            $id, $templateKey, $email, $toName, $rendered['subject'], $rendered['bodyText'], $rendered['ctaRoute'],
            $data['ticketId'] ?? null, $data['receiptNo'] ?? null, $data['promoCode'] ?? null, $status,
        ]);
    } catch (Throwable $e) {
        error_log('Take Two email log failed: ' . $e->getMessage());
    }
    return $status;
}
