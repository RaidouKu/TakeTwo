<?php
require_once __DIR__ . '/common.php';
requireMethod('GET');
careRun(function () {
    $date = trim((string)($_GET['date'] ?? date('Y-m-d')));
    $db = getDb();
    $settings = careSettings($db);
    $slots = careComputeSlots($db, $date);
    jsonResponse([
        'date' => $date,
        'maxCapacityPerSlot' => $settings['maxCapacityPerSlot'],
        'closedDates' => $settings['closedDates'],
        'slots' => $slots,
    ]);
});
