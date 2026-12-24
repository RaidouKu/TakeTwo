<?php
require_once __DIR__.'/common.php';
scanRequest('GET',function(int $owner){
 $stmt=getDb()->prepare("SELECT id FROM scan_jobs j WHERE owner_id=? AND engine IN ('tripo','modal') AND (state IN ('uploading','queued','processing','ready') OR (state='failed' AND ((stage='Reconstruction failed' AND operation='reconstruct' AND JSON_LENGTH(images)>=30) OR (engine IN ('tripo','modal') AND stage IN ('Reconstruction failed','Processing interrupted')))) OR (state='finalized' AND NOT EXISTS (SELECT 1 FROM shoes s WHERE (s.source_scan_id=j.id OR s.glb_path=j.finalized_path)))) ORDER BY created_at DESC LIMIT 10");$stmt->execute([$owner]);
 jsonResponse(['jobs'=>array_map(fn($row)=>scanPublic(scanJob(getDb(),$row['id'],$owner)),$stmt->fetchAll())]);
});
