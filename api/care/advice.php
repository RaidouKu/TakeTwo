<?php
require_once __DIR__.'/common.php';
requireMethod('POST');
careRun(function(){
    $body=getJsonBody();$kind=careText($body,'kind',20,1);
    if(!in_array($kind,['service','workload'],true))throw new InvalidArgumentException('Unknown guidance request.');
    if($kind==='workload')requireStaffOrOwner();
    $counts=$_SESSION['care_advice']??[];$counts=array_filter($counts,fn($t)=>$t>time()-3600);
    if(count($counts)>=10)jsonError('Guidance limit reached. Try again in an hour.',429);
    $counts[]=time();$_SESSION['care_advice']=$counts;
    $service=null;$option=null;
    if($kind==='service'){
        $condition=careText($body,'condition',30,1);
        $map=['surface'=>'cleaning','stains'=>'cleaning','yellowing'=>'sole-whitening','damage'=>'repair','faded'=>'recolor'];
        if(!isset($map[$condition]))throw new InvalidArgumentException('Choose a shoe condition.');
        $service=$map[$condition];
        $option=['surface'=>'standard-clean','stains'=>'deep-clean','yellowing'=>'normal-sole','damage'=>'full-outer-sole','faded'=>'upper-mid'][$condition];
        $context=['condition'=>$condition,'suggestedService'=>$service,'suggestedOption'=>$option];
        $text=['surface'=>'Standard Clean is a starting point for surface dirt. Staff will check the material before treatment.','stains'=>'Deep Clean may help with embedded dirt and odor. Stain removal depends on material and condition.','yellowing'=>'Consider sole whitening. Staff must inspect the sole material and confirm whether Normal Sole or Icy Sole and Gum Sole treatment is appropriate. Results depend on condition.','damage'=>'Book a re-glue assessment before cosmetic work. Staff need to inspect damage and confirm repair feasibility and the appropriate repair option.','faded'=>'Explore re-painting for faded surfaces. Preview is a color reference; staff must confirm material suitability.'][$condition];
    }else{
        $rows=getDb()->query("SELECT dropoff_date,service_id,SUM(pair_count) AS pairs FROM service_bookings WHERE status NOT IN ('completed','cancelled') GROUP BY dropoff_date,service_id ORDER BY dropoff_date")->fetchAll();
        $context=['activePairsByDateAndService'=>$rows,'today'=>date('Y-m-d')];
        $total=array_sum(array_column($rows,'pairs'));
        $text=$total ? "Active pairs: {$total}. Review upcoming drop-offs before confirming new bookings. Group similar treatments, inspect repairs first, and confirm completion dates after assessment. No staffing capacity has been configured; these counts do not predict completion times." : 'No active bookings yet. Confirm staff availability and treatment capacity before accepting drop-offs. More completed service data is needed for forecasting.';
    }
    $source='rules';$notice='Rule-based guidance. Gemini is not configured.';
    $key=configValue('GEMINI_API_KEY');$model=configValue('GEMINI_MODEL');
    if($key && $model && preg_match('/^[a-zA-Z0-9._-]+$/D',$model) && function_exists('curl_init')){
        try{
            $instruction='You assist Take Two shoe-care staff and customers. Give concise plain-text advisory guidance in at most 100 words. Use only the supplied facts. Do not invent prices, capacity, diagnoses, or guaranteed outcomes. Staff must confirm decisions. For service guidance explain the suggested service without choosing another service. For workload use actual counts, distinguish drop-off requests from confirmed capacity, and never claim to forecast completion without historical duration/staff data.';
            $payload=['systemInstruction'=>['parts'=>[['text'=>$instruction]]],'contents'=>[['parts'=>[['text'=>json_encode(['kind'=>$kind,'data'=>$context])]]]],'generationConfig'=>['maxOutputTokens'=>400]];
            $curl=curl_init('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent');
            curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-goog-api-key: '.$key],CURLOPT_POSTFIELDS=>json_encode($payload)]);
            $raw=curl_exec($curl);$code=curl_getinfo($curl,CURLINFO_HTTP_CODE);curl_close($curl);
            $response=json_decode((string)$raw,true);
            $parts=$response['candidates'][0]['content']['parts']??[];
            $answer=trim(implode("\n",array_column(array_filter($parts,fn($p)=>empty($p['thought'])),'text')));
            if($code!==200 || $answer==='')throw new RuntimeException('Provider unavailable');
            $text=mb_substr($answer,0,2400);$source='gemini';$notice='AI-generated guidance. Staff review required.';
        }catch(Throwable $e){$notice='Gemini unavailable. Showing rule-based guidance.';}
    }
    jsonResponse(['source'=>$source,'notice'=>$notice,'text'=>$text,'serviceId'=>$service,'serviceOptionId'=>$option]);
});
