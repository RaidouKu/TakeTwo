<?php
require_once __DIR__.'/common.php';
require_once __DIR__.'/mail.php';
requireMethod('POST');
careRun(function() {
    $body=getJsonBody();
    $data=validateCareBooking($body);
    $hashData=$data;
    // Preserve retry keys from clients predating the menu fields. Rates are never part of this hash.
    if (!array_key_exists('serviceOptionId',$body) && !array_key_exists('addOnIds',$body)) unset($hashData['serviceOptionId'],$hashData['addOnIds']);
    $hash=hash('sha256',json_encode($hashData,JSON_UNESCAPED_UNICODE));
    $db=getDb();
    $find=$db->prepare('SELECT * FROM service_bookings WHERE request_id=?');
    $find->execute([$data['requestId']]);
    if ($row=$find->fetch()) {
        if (!hash_equals($row['request_hash'],$hash)) jsonError('Booking request changed. Please start a new booking.',409);
        jsonResponse(['booking'=>careBooking($row)]);
    }
    $today=new DateTimeImmutable('today');
    $date=new DateTimeImmutable($data['dropoffDate']);
    if ($date < $today || $date > $today->modify('+90 days')) throw new InvalidArgumentException('Choose a drop-off date within the next 90 days.');
    // Guest bookings are requests. Staff confirm capacity before accepting a slot.
    $id='TT-'.date('Y').'-'.strtoupper(bin2hex(random_bytes(6)));
    try {
        $details=careServiceDetails($data);
        $db->prepare('INSERT INTO service_bookings (id,request_id,request_hash,customer_name,email,phone,service_id,shoe_details,pair_count,dropoff_date,part_colors,notes,service_details) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,$data['requestId'],$hash,$data['customerName'],$data['email'],$data['phone'],$data['serviceId'],$data['shoeDetails'],$data['pairCount'],$data['dropoffDate'],json_encode((object)$data['partColors']),$data['notes'],$details===null?null:json_encode($details,JSON_UNESCAPED_UNICODE)]);
    } catch (PDOException $e) {
        if ($e->getCode()!=='23000') throw $e;
        $find->execute([$data['requestId']]);$row=$find->fetch();
        if (!$row) throw $e;
        if (!hash_equals($row['request_hash'],$hash)) jsonError('Booking request changed. Please start a new booking.',409);
        jsonResponse(['booking'=>careBooking($row)]);
    }
    $find->execute([$data['requestId']]);$row=$find->fetch();
    $row['email_status']=deliverCareTicket($db,$row);
    jsonResponse(['booking'=>careBooking($row)],201);
});
