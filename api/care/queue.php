<?php
require_once __DIR__.'/common.php';
require_once __DIR__.'/mail.php';
requireAdmin();
careRun(function(){
    $db=getDb();
    if(($_SERVER['REQUEST_METHOD']??'')==='GET'){
        jsonResponse(['bookings'=>array_map('careBooking',$db->query('SELECT * FROM service_bookings ORDER BY dropoff_date,created_at')->fetchAll())]);
    }
    requireMethod('POST');$body=getJsonBody();
    $id=careText($body,'id',40,1);$status=careText($body,'status',25,1);
    $version=filter_var($body['version']??null,FILTER_VALIDATE_INT);
    $stmt=$db->prepare('SELECT * FROM service_bookings WHERE id=?');$stmt->execute([$id]);$row=$stmt->fetch();
    if(!$row)jsonError('Booking not found.',404);
    if(!in_array($status,careTransitions()[$row['status']]??[],true))jsonError('That status change is not allowed.',409);
    $update=$db->prepare('UPDATE service_bookings SET status=?,version=version+1,email_status=\'pending\' WHERE id=? AND version=?');$update->execute([$status,$id,$version]);
    if(!$update->rowCount())jsonError('Another staff member changed this ticket. Refresh the queue.',409);
    $stmt->execute([$id]);$row=$stmt->fetch();$row['email_status']=deliverCareTicket($db,$row);
    jsonResponse(['booking'=>careBooking($row)]);
});
