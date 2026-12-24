<?php
require_once __DIR__.'/common.php';

function modalExternalEnv(string $configKey): array {
 $file=(string)configValue($configKey);
 if($file==='')return [];
 $real=realpath($file);
 if(!$real)return [];
 foreach([dirname(__DIR__,2),$_SERVER['DOCUMENT_ROOT']??dirname(__DIR__,2)] as $web) {
  if(str_starts_with(strtolower(str_replace('\\','/',$real)),rtrim(strtolower(str_replace('\\','/',$web)),'/').'/')) {
   scanFail('AI provider key file must be outside the web project',503);
  }
 }
 $values=@parse_ini_file($real,false,INI_SCANNER_RAW);
 return is_array($values)?$values:[];
}

function modalEndpointUrl($url): string {
 $url=is_string($url)?rtrim(trim($url),'/'):'';
 $parts=$url!==''?parse_url($url):false;
 if(!$parts || ($parts['scheme']??'')!=='https' || !preg_match('/(?:^|\.)modal\.run$/Di',$parts['host']??'') || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['query']) || isset($parts['fragment'])) {
  scanFail('Modal endpoint URL must be an HTTPS *.modal.run URL without query or credentials',503);
 }
 return $url;
}

function modalConfig(): array {
 $env=modalExternalEnv('MODAL_ENV_FILE');
 $url=trim((string)(configValue('MODAL_ENDPOINT_URL')?:($env['MODAL_ENDPOINT_URL']??'')));
 $token=trim((string)(configValue('MODAL_AUTH_TOKEN')?:($env['MODAL_AUTH_TOKEN']??'')));
 if($url==='' || $token==='')scanFail('Modal serverless endpoint is not configured on the local server',503);
 if(strlen($token)>512 || preg_match('/[\r\n]/',$token))scanFail('Modal auth token format is invalid',503);
 return ['url'=>modalEndpointUrl($url),'token'=>$token];
}

function modalConfigured(): bool {
 try { modalConfig(); return extension_loaded('curl'); }
 catch(Throwable $e) { return false; }
}

function modalConsent(array $body): void {
 if(($body['confirmCloud']??false)!==true)scanFail('Confirm sending photos to the Modal serverless endpoint',400);
 if(($body['experimental']??false)!==false)scanFail('Alignment thresholds do not apply to AI provider generation',400);
}

function modalCanResume(array $job): bool {
 return cloudCanResume($job,'modal-attempt.json','modal-task.json');
}

function modalApi(string $method,string $path,?array $body=null,bool $binary=false) {
 if(!preg_match('~^/(?:health|generate|status/[a-zA-Z0-9_-]{1,200}|download/[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})$~D',$path)) {
  scanFail('Invalid Modal API request');
 }
 $cfg=modalConfig();
 $headers=['Authorization: Bearer '.$cfg['token']];
 if($body!==null)$headers[]='Content-Type: application/json';
 $maxBytes=$binary?20*1024*1024:2*1024*1024;
 $response='';
 $curl=curl_init($cfg['url'].$path);
 curl_setopt_array($curl,[
  CURLOPT_CUSTOMREQUEST=>$method,
  CURLOPT_HTTPHEADER=>$headers,
  CURLOPT_CONNECTTIMEOUT=>15,
  CURLOPT_TIMEOUT=>$binary?180:90,
  CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
  CURLOPT_FOLLOWLOCATION=>false,
  CURLOPT_WRITEFUNCTION=>function($handle,$data)use(&$response,$maxBytes){
   if(strlen($response)+strlen($data)>$maxBytes)return 0;
   $response.=$data;
   return strlen($data);
  }
 ]);
 if($body!==null)curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR));
 $ok=curl_exec($curl);
 $status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
 curl_close($curl);
 if($ok===false)scanFail('Modal endpoint connection interrupted. Saved task will be resumed when known; generation will not be submitted twice.',503);
 if($binary) {
  if($status!==200 || strlen($response)<28)scanFail('Modal model download failed (HTTP '.$status.'). Retry resumes this task without new generation.',502);
  return $response;
 }
 $json=json_decode($response,true);
 if($status<200 || $status>=300 || !is_array($json)) {
  $detail=is_array($json)?($json['detail']??$json['error']??''):'';
  if($status===401)scanFail('Modal auth token was rejected. Ask the owner to check server configuration.',502);
  scanFail('Modal endpoint request failed (HTTP '.$status.($detail!==''?': '.$detail:'').'). Existing photos are kept.',502);
 }
 return $json;
}
