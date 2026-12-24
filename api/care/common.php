<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../db.php';
require_once __DIR__.'/../helpers.php';
date_default_timezone_set('Asia/Manila');

function careServices(): array {
    return json_decode(file_get_contents(__DIR__.'/../../public/take-two-services.json'), true, 512, JSON_THROW_ON_ERROR);
}
function careTransitions(): array {
    return ['pending'=>['confirmed','cancelled'], 'confirmed'=>['received','cancelled'], 'received'=>['in_progress','cancelled'], 'in_progress'=>['ready'], 'ready'=>['completed'], 'completed'=>[], 'cancelled'=>[]];
}
function careText(array $body, string $key, int $max, int $min = 0): string {
    $value = $body[$key] ?? '';
    if (!is_string($value) || mb_strlen(trim($value)) < $min || mb_strlen($value) > $max) {
        throw new InvalidArgumentException('Please check '.$key.'.');
    }
    return trim($value);
}
function validateCareBooking(array $body): array {
    $data = [];
    foreach (['customerName'=>[120,2], 'email'=>[254,3], 'phone'=>[30,7], 'serviceId'=>[40,1], 'shoeDetails'=>[500,3], 'dropoffDate'=>[10,10], 'notes'=>[1000,0], 'requestId'=>[36,36]] as $key=>$limits) {
        $data[$key] = careText($body,$key,...$limits);
    }
    if (!filter_var($data['email'],FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid email address.');
    $data['email'] = strtolower($data['email']);
    if (!preg_match('/^[+0-9()\s-]{7,30}$/D',$data['phone'])) throw new InvalidArgumentException('Enter a valid contact number.');
    if (!in_array($data['serviceId'],array_column(careServices(),'id'),true)) throw new InvalidArgumentException('Choose an available service.');
    if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/Di',$data['requestId'])) throw new InvalidArgumentException('Invalid booking request. Refresh and try again.');
    $date = DateTimeImmutable::createFromFormat('!Y-m-d',$data['dropoffDate']);
    if (!$date || $date->format('Y-m-d') !== $data['dropoffDate']) throw new InvalidArgumentException('Choose a valid drop-off date.');
    $data['pairCount'] = filter_var($body['pairCount']??null,FILTER_VALIDATE_INT);
    if (!$data['pairCount'] || $data['pairCount'] < 1 || $data['pairCount'] > 5) throw new InvalidArgumentException('Book between 1 and 5 pairs.');
    $colors = $body['partColors']??[];
    if (!is_array($colors) || count($colors)>8 || ($data['serviceId']!=='recolor' && count($colors))) throw new InvalidArgumentException('Invalid recolor selection.');
    foreach ($colors as $part=>$color) {
        if (!in_array($part,['upper','toe-cap','tongue','laces','heel-panel','side-accents','midsole','outsole'],true) || !is_string($color) || !preg_match('/^#[0-9a-f]{6}$/Di',$color)) throw new InvalidArgumentException('Invalid shoe part or color.');
    }
    ksort($colors);
    $data['partColors']=$colors;
    return $data;
}
function careBooking(array $row): array {
    return ['id'=>$row['id'],'customerName'=>$row['customer_name'],'email'=>$row['email'],'phone'=>$row['phone'],'serviceId'=>$row['service_id'],'shoeDetails'=>$row['shoe_details'],'pairCount'=>(int)$row['pair_count'],'dropoffDate'=>$row['dropoff_date'],'partColors'=>json_decode($row['part_colors'],true),'notes'=>$row['notes'],'status'=>$row['status'],'emailStatus'=>$row['email_status'],'version'=>(int)$row['version'],'createdAt'=>$row['created_at'],'updatedAt'=>$row['updated_at']];
}
function careRun(callable $callback): void {
    try {
        if (($_SERVER['REQUEST_METHOD']??'') === 'POST' && ($_SERVER['HTTP_X_REQUESTED_WITH']??'') !== 'KickCraft') jsonError('Invalid request origin.',403);
        header('Cache-Control: no-store');
        $callback();
    }
    catch (InvalidArgumentException $e) { jsonError($e->getMessage(),400); }
    catch (Throwable $e) { error_log('Take Two: '.$e->getMessage()); jsonError('Take Two services are unavailable. Please try again shortly.',503); }
}
