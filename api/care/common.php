<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../db.php';
require_once __DIR__.'/../helpers.php';
require_once __DIR__.'/state.php';
date_default_timezone_set('Asia/Manila');

function careStorageRoot(): string {
    $configured = function_exists('configValue') ? (string)(configValue('TAKETWO_STORAGE', '') ?: '') : '';
    $root = $configured !== '' ? rtrim($configured, "/\\") : dirname(__DIR__) . '/storage/take-two';
    if (!is_dir($root)) @mkdir($root, 0750, true);
    return $root;
}

function careSaveImageUpload(array $file, string $bucket, int $maxBytes = 5242880): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Image upload failed or was missing.');
    }
    $tmp = $file['tmp_name'] ?? '';
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes || !is_uploaded_file($tmp)) {
        // Allow CLI synthetic fixtures via move/copy only when tmp exists in CLI.
        if (!(PHP_SAPI === 'cli' && is_file($tmp) && $size > 0 && $size <= $maxBytes)) {
            throw new InvalidArgumentException('Image must be JPEG, PNG, or WebP and 5 MB or smaller.');
        }
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->file($tmp);
    $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extMap[$mime]) || @getimagesize($tmp) === false) {
        throw new InvalidArgumentException('Only valid JPEG, PNG, or WebP images are accepted.');
    }
    $dir = careStorageRoot() . '/' . preg_replace('/[^a-z0-9_-]/i', '', $bucket);
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $name = bin2hex(random_bytes(16)) . '.' . $extMap[$mime];
    $dest = $dir . '/' . $name;
    $moved = is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dest) : copy($tmp, $dest);
    if (!$moved) throw new RuntimeException('Could not store uploaded image.');
    return ['path' => $bucket . '/' . $name, 'mime' => $mime];
}

function careStreamPrivateFile(string $relPath, string $mime): void {
    $safe = str_replace('\\', '/', ltrim($relPath, '/\\'));
    if ($safe === '' || str_contains($safe, '..')) jsonError('File not found.', 404);
    $full = careStorageRoot() . '/' . $safe;
    if (!is_file($full)) jsonError('File not found.', 404);
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=300');
    header('Content-Length: ' . filesize($full));
    readfile($full);
    exit;
}

function careSettings(PDO $db): array {
    $row = $db->query('SELECT * FROM take_two_settings WHERE id=1')->fetch();
    if (!$row) {
        return [
            'shopName' => 'Take Two',
            'tagline' => 'Shoe care & restoration',
            'address' => 'Dasmariñas, Cavite',
            'phone' => '0917-555-0192',
            'email' => 'hello@taketwo.local',
            'hoursLabel' => 'Mon–Sun, 10:00 AM–7:00 PM',
            'maxCapacityPerSlot' => 2,
            'closedDates' => [],
            'slotWindows' => ttDefaultSlotWindows(),
            'paymentChannels' => ttDefaultPaymentChannels(),
        ];
    }
    return [
        'shopName' => $row['shop_name'],
        'tagline' => $row['tagline'],
        'address' => $row['address'],
        'phone' => $row['phone'],
        'email' => $row['email'],
        'hoursLabel' => $row['hours_label'],
        'maxCapacityPerSlot' => max(1, (int)$row['max_capacity_per_slot']),
        'closedDates' => json_decode($row['closed_dates_json'], true) ?: [],
        'slotWindows' => json_decode($row['slot_windows_json'], true) ?: ttDefaultSlotWindows(),
        'paymentChannels' => json_decode($row['payment_channels_json'], true) ?: ttDefaultPaymentChannels(),
    ];
}

function careComputeSlots(PDO $db, string $dateISO): array {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dateISO)) throw new InvalidArgumentException('Choose a valid date (YYYY-MM-DD).');
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $dateISO);
    if (!$dt || $dt->format('Y-m-d') !== $dateISO) throw new InvalidArgumentException('Choose a valid calendar date.');
    $settings = careSettings($db);
    $maxCap = max(1, (int)$settings['maxCapacityPerSlot']);
    $closed = in_array($dateISO, $settings['closedDates'], true);
    $today = date('Y-m-d');
    $nowHour = (int)date('G');
    $isPastDay = $dateISO < $today;
    $isToday = $dateISO === $today;

    $stmt = $db->prepare('SELECT slot_id, COUNT(*) AS used FROM service_slot_locks WHERE slot_date=? GROUP BY slot_id');
    $stmt->execute([$dateISO]);
    $counts = [];
    foreach ($stmt->fetchAll() as $r) $counts[$r['slot_id']] = (int)$r['used'];

    $slots = [];
    foreach ($settings['slotWindows'] as $win) {
        $sid = $win['id'];
        $used = $counts[$sid] ?? 0;
        $remaining = max(0, $maxCap - $used);
        $isPast = $isPastDay || ($isToday && (int)($win['endHour'] ?? 24) <= $nowHour);
        $isFull = $used >= $maxCap;
        $slots[] = [
            'slotId' => $sid,
            'lockKey' => $dateISO . '_' . $sid,
            'label' => $win['label'],
            'startHour' => (int)$win['startHour'],
            'endHour' => (int)$win['endHour'],
            'isExpress' => !empty($win['isExpress']),
            'capacity' => $maxCap,
            'used' => $used,
            'remaining' => $remaining,
            'isFull' => $isFull,
            'isPast' => $isPast,
            'isClosed' => $closed,
            'available' => !$isFull && !$isPast && !$closed,
        ];
    }
    return $slots;
}

function careFindSlot(array $slots, string $slotId, bool $allowFull = false): array {
    foreach ($slots as $slot) {
        if ($slot['slotId'] !== $slotId) continue;
        if ($slot['isClosed']) throw new InvalidArgumentException('The workshop is closed on the selected date.');
        if ($slot['isPast']) throw new InvalidArgumentException('That time slot has already passed. Pick an upcoming window.');
        if (!$allowFull && $slot['isFull']) throw new InvalidArgumentException('This time slot is full. Please choose another window.');
        return $slot;
    }
    throw new InvalidArgumentException('Selected time slot is invalid.');
}

function careServiceMetaMap(PDO $db): array {
    $map = [];
    try {
        foreach ($db->query('SELECT * FROM take_two_services_meta')->fetchAll() as $r) {
            $map[$r['service_id']] = [
                'requiresIntake' => (bool)$r['requires_intake'],
                'requires3dPreview' => (bool)$r['requires_3d_preview'],
                'allowedZones' => $r['allowed_zones_json'] ? json_decode($r['allowed_zones_json'], true) : null,
                'isActive' => (bool)$r['is_active'],
            ];
        }
    } catch (Throwable $e) {}
    return $map;
}

function careServicesFromDb(PDO $db, bool $includeInactive = false): array {
    try {
        $sql = $includeInactive
            ? 'SELECT * FROM take_two_services WHERE deleted_at IS NULL ORDER BY sort_order, created_at'
            : 'SELECT * FROM take_two_services WHERE is_active=1 AND deleted_at IS NULL ORDER BY sort_order, created_at';
        $rows = $db->query($sql)->fetchAll();
        if ($rows) {
            return array_map(fn($r) => [
                'id' => $r['id'],
                'name' => $r['name'],
                'description' => $r['description'],
                'detail' => $r['detail'],
                'icon' => $r['icon'] ?: 'clean',
                'options' => json_decode($r['options_json'], true) ?: [],
                'requiresIntake' => (bool)$r['requires_intake'],
                'requires3dPreview' => (bool)$r['requires_3d_preview'],
                'isActive' => (bool)$r['is_active'],
                'sortOrder' => (int)$r['sort_order'],
            ], $rows);
        }
    } catch (Throwable $e) {}
    // Fallback to static menu JSON when DB table is empty or not migrated yet.
    return array_map(fn($s) => array_merge($s, [
        'requiresIntake' => $s['id'] === 'recolor',
        'requires3dPreview' => $s['id'] === 'recolor',
        'isActive' => true,
    ]), careServices());
}

function careServiceFromDb(PDO $db, string $id): ?array {
    if ($id === 'deep-cleaning') $id = 'cleaning';
    foreach (careServicesFromDb($db, true) as $s) {
        if ($s['id'] === $id) return $s;
    }
    return careService($id);
}

function careBookingFull(array $row): array {
    $base = careBooking($row);
    $base['serviceOptionId'] = $row['service_option_id'] ?? null;
    $base['fulfillmentType'] = $row['fulfillment_type'] ?? 'dropoff';
    $base['slotId'] = $row['slot_id'] ?? null;
    $base['slotLocked'] = !empty($row['slot_locked']);
    $base['silhouetteId'] = $row['silhouette_id'] ?? null;
    $base['hasPreviewSnapshot'] = !empty($row['preview_snapshot_path']);
    $base['intakeStatus'] = $row['intake_status'] ?? null;
    $base['intakeRevision'] = (int)($row['intake_revision'] ?? 0);
    $base['intakeNotes'] = $row['intake_notes'] ?? '';
    $base['reviewNotes'] = $row['review_notes'] ?? '';
    $base['receiptNo'] = $row['receipt_no'] ?? null;
    $base['totalPhp'] = isset($row['total_php']) && $row['total_php'] !== null ? (float)$row['total_php'] : null;
    $base['history'] = !empty($row['history_json']) ? (json_decode($row['history_json'], true) ?: []) : [];
    return $base;
}

function careCareRunJsonOk(array $body, string $key, int $max, int $min = 0): string {
    return careText($body, $key, $max, $min);
}

function careServices(): array {
    return json_decode(file_get_contents(__DIR__.'/../../public/take-two-services.json'), true, 512, JSON_THROW_ON_ERROR);
}
function careService(string $id): ?array {
    if ($id === 'deep-cleaning') $id = 'cleaning';
    foreach (careServices() as $service) if ($service['id'] === $id) return $service;
    return null;
}
function careAddOns(): array {
    return json_decode(file_get_contents(__DIR__.'/../../public/take-two-addons.json'), true, 512, JSON_THROW_ON_ERROR);
}
function careProductPrice($price): ?string {
    if ($price === null || $price === '') return null;
    if ((!is_string($price) && !is_int($price) && !is_float($price)) || !preg_match('/^\d{1,6}(?:\.\d{1,2})?$/D',(string)$price) || (float)$price > 999999) throw new InvalidArgumentException('Enter a price from 0 to 999999 with up to two decimals, or leave it blank.');
    return number_format((float)$price,2,'.','');
}
function careServiceDetails(array $data): ?array {
    // Legacy requests did not select a menu option. Never invent one for historical tickets.
    if ($data['serviceOptionId'] === null) return null;
    $service = careService($data['serviceId']);
    $option = array_values(array_filter($service['options'], fn($o) => $o['id'] === $data['serviceOptionId']))[0];
    $option['serviceName'] = $service['name'];
    $option['addOns'] = array_values(array_filter(careAddOns(), fn($a) => in_array($a['id'], $data['addOnIds'], true)));
    return $option;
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
    if (!careService($data['serviceId'])) throw new InvalidArgumentException('Choose an available service.');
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
    $data['serviceOptionId'] = array_key_exists('serviceOptionId', $body) ? careText($body, 'serviceOptionId', 40, 1) : null;
    if ($data['serviceOptionId'] !== null && !in_array($data['serviceOptionId'], array_column(careService($data['serviceId'])['options'], 'id'), true)) throw new InvalidArgumentException('Choose an option from this service.');
    $ids = $body['addOnIds'] ?? [];
    if (!is_array($ids) || !array_is_list($ids) || count($ids) > count(careAddOns())) throw new InvalidArgumentException('Invalid add-ons.');
    foreach ($ids as $id) if (!is_string($id) || !in_array($id, array_column(careAddOns(), 'id'), true)) throw new InvalidArgumentException('Choose available add-ons.');
    if (count(array_unique($ids)) !== count($ids) || ($ids && $data['serviceOptionId'] === null)) throw new InvalidArgumentException('Choose a service option and each add-on only once.');
    sort($ids);
    $data['addOnIds'] = $ids;
    return $data;
}
function careBooking(array $row): array {
    return ['id'=>$row['id'],'customerName'=>$row['customer_name'],'email'=>$row['email'],'phone'=>$row['phone'],'serviceId'=>$row['service_id'],'shoeDetails'=>$row['shoe_details'],'pairCount'=>(int)$row['pair_count'],'dropoffDate'=>$row['dropoff_date'],'partColors'=>json_decode($row['part_colors'],true),'serviceDetails'=>empty($row['service_details'])?null:json_decode($row['service_details'],true),'notes'=>$row['notes'],'status'=>$row['status'],'emailStatus'=>$row['email_status'],'version'=>(int)$row['version'],'createdAt'=>$row['created_at'],'updatedAt'=>$row['updated_at']];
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
