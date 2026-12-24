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
    return $status;
}
