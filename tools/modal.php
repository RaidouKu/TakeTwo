<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/tripo.php';

function modalDownload(string $jobId,string $target,?callable $request=null): void {
 $request??='modalApi';
 $bytes=$request('GET','/download/'.$jobId,null,true);
 if(!is_string($bytes) || strlen($bytes)<28 || strlen($bytes)>20*1024*1024) {
  scanFail('Modal model download failed or exceeded 20 MB. Retry resumes this task without new generation.',502);
 }
 if(file_put_contents($target.'.part',$bytes,LOCK_EX)!==strlen($bytes))scanFail('Cannot write private generated model',503);
 scanSurfaceQuality(scanGlbInfo($target.'.part'));
 if(!rename($target.'.part',$target))scanFail('Cannot save private generated model',503);
}

function modalProcess(array $job,callable $progress,?callable $request=null,?callable $download=null): array {
 $request??='modalApi';
 $download??=function(string $jobId,string $target)use($request): void {modalDownload($jobId,$target,$request);};
 $dir=scanJobDir($job['id']);
 $record=$dir.'/modal-task.json';
 $attempt=$dir.'/modal-attempt.json';
 $task=tripoRecord($record);
 if(isset($task['task_id']) && is_file($dir.'/preview.glb'))return tripoPreview($dir.'/preview.glb');
 if(empty($task['task_id'])) {
  if(is_file($attempt))scanFail('Generation response was lost. Check the Modal dashboard; automatic resubmission is blocked to prevent duplicate runs.');
  $useMasks=tripoRecord($dir.'/modal-options.json')['useMasks']??(bool)array_filter($job['images'],fn($image)=>!empty($image['maskReviewed']));
  if($useMasks)scanCheckMasks($job['images'],$dir.'/masks');
  $progress('Preparing photos for Modal Hunyuan3D');
  $encoded=[];
  foreach(tripoViews($job['images']) as $view=>$image) {
   $file=tripoInput($image,$dir,$view,$useMasks,'modal');
   $raw=file_get_contents($file);
   if($raw===false)scanFail('Cannot read prepared reference photo',503);
   $encoded[$view]=base64_encode($raw);
  }
  $fence=@fopen($attempt,'x');
  if(!$fence)scanFail('Generation already attempted; no duplicate Modal request was sent');
  $fenceData=json_encode(['startedAt'=>gmdate('c'),'useMasks'=>$useMasks,'inputHashes'=>array_column($job['images'],'hash'),'views'=>array_keys($encoded)],JSON_THROW_ON_ERROR);
  $written=fwrite($fence,$fenceData);fflush($fence);fclose($fence);
  if($written!==strlen($fenceData))scanFail('Cannot save generation guard; no request was sent');
  $progress('Modal Hunyuan3D generation requested');
  $task=$request('POST','/generate',['images'=>$encoded,'use_masks'=>$useMasks,'seed'=>1234]);
  if(!is_string($task['task_id']??null) || !preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$task['task_id'])) {
   scanFail('Modal endpoint returned no valid task ID. Automatic resubmission is blocked.');
  }
  tripoWrite($record,$task);
 }
 $id=$task['task_id'];
 if(!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$id))scanFail('Invalid saved Modal task ID');
 $started=microtime(true);
 while(true) {
  $progress('Checking Modal generation task');
  $statusResp=$request('GET','/status/'.$id);
  $statusResp['task_id']=$id;
  if(isset($task['job_id']) && !isset($statusResp['job_id']))$statusResp['job_id']=$task['job_id'];
  tripoWrite($record,$statusResp);
  $status=$statusResp['status']??'';
  if($status==='success')break;
  if(!in_array($status,['queued','running','processing'],true)) {
   $err=is_string($statusResp['error']??null)?': '.$statusResp['error']:'';
   scanFail('Modal generation did not succeed ('.($status?:'unknown status').$err.'). Existing photos are kept.');
  }
  $percent=is_numeric($statusResp['progress']??null)?max(0,min(100,(int)$statusResp['progress'])):50;
  $progress('Generating 3D shoe on Modal: '.$percent.'%');
  if(microtime(true)-$started>1800)scanFail('Modal generation timed out. Retry resumes the saved task without starting another GPU run.');
  sleep(3);
 }
 $jobId=$statusResp['job_id']??$task['job_id']??'';
 if(!is_string($jobId) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$jobId)) {
  scanFail('Modal endpoint returned no valid output model ID');
 }
 $progress('Downloading and validating Modal model');
 $download($jobId,$dir.'/preview.glb');
 return tripoPreview($dir.'/preview.glb');
}
