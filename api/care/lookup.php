<?php
require_once __DIR__.'/common.php';
require_once __DIR__.'/mail.php';
requireMethod('POST');
careRun(function() {
    $body=getJsonBody();
    $id=careText($body,'ticket',40,1);$email=careText($body,'email',254,3);
    $recent=$_SESSION['care_lookups']??[];$recent=array_filter($recent,fn($t)=>$t>time()-60);
    if(count($recent)>=15)jsonError('Too many lookups. Try again in one minute.',429);
    $recent[]=time();$_SESSION['care_lookups']=$recent;
    $db=getDb();$stmt=$db->prepare('SELECT * FROM service_bookings WHERE id=? AND email=?');$stmt->execute([strtoupper($id),strtolower($email)]);$row=$stmt->fetch();
    if(!$row)jsonError('No matching ticket. Check your ticket number and booking email.',404);
    if(($body['resend']??false)===true){
        $last=$_SESSION['care_resend']??0;
        if(time()-$last<60)jsonError('Please wait one minute before resending.',429);
        $_SESSION['care_resend']=time();
        $row['email_status']=deliverCareTicket($db,$row);
    }
    jsonResponse(['booking'=>careBooking($row)]);
});
