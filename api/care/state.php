<?php
// Canonical workflow state machines, 3-zone whitelist, payment-ref normalization,
// and trusted promo evaluation shared across all api/care/* endpoints.

const TT_ALLOWED_REPAINT_ZONES = ['Upper', 'Midsole', 'BoostSole'];

const TT_REQUIRED_INTAKE_ANGLES = ['side', 'top', 'midsole'];
const TT_OPTIONAL_INTAKE_ANGLES = ['detail'];

function ttServiceTransitions(): array {
    return [
        'pending_intake_review' => ['approved_for_payment', 'needs_revision', 'rejected', 'cancelled'],
        'needs_revision' => ['pending_intake_review', 'cancelled'],
        'approved_for_payment' => ['pending_payment_verification', 'cancelled'],
        'pending_payment_verification' => ['pending', 'approved_for_payment', 'rejected', 'cancelled'],
        'pending' => ['confirmed', 'in_progress', 'rejected', 'cancelled'],
        'confirmed' => ['received', 'in_progress', 'cancelled'],
        'received' => ['in_progress', 'cancelled'],
        'in_progress' => ['ready', 'ready_for_pickup', 'cancelled'],
        'ready' => ['completed'],
        'ready_for_pickup' => ['completed', 'cancelled'],
        'completed' => [],
        'rejected' => [],
        'cancelled' => [],
    ];
}

function ttOrderTransitions(): array {
    return [
        'pending' => ['in_progress', 'rejected', 'cancelled'],
        'in_progress' => ['ready_for_pickup', 'cancelled'],
        'ready_for_pickup' => ['completed', 'cancelled'],
        'completed' => [],
        'rejected' => [],
        'cancelled' => [],
    ];
}

function ttPaymentTransitions(): array {
    return [
        'pending_verification' => ['verified', 'rejected'],
        'verified' => [],
        'rejected' => ['pending_verification'],
    ];
}

function ttCanTransitionService(string $from, string $to): bool {
    return in_array($to, ttServiceTransitions()[$from] ?? [], true);
}

function ttCanTransitionOrder(string $from, string $to): bool {
    return in_array($to, ttOrderTransitions()[$from] ?? [], true);
}

function ttCanTransitionPayment(string $from, string $to): bool {
    return in_array($to, ttPaymentTransitions()[$from] ?? [], true);
}

function ttNormalizePaymentRef(string $raw): string {
    return preg_replace('/[^A-Z0-9]/', '', strtoupper($raw)) ?? '';
}

function ttSanitizeZoneColors($rawColors): array {
    if (!is_array($rawColors)) return [];
    $clean = [];
    foreach (TT_ALLOWED_REPAINT_ZONES as $zone) {
        $val = $rawColors[$zone] ?? null;
        if (!is_string($val)) continue;
        $hex = ltrim(trim($val), '#');
        if (preg_match('/^[0-9a-fA-F]{3}$/', $hex)) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        if (preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            $clean[$zone] = '#' . strtoupper($hex);
        }
    }
    return $clean;
}

function ttSanitizeMeshMap($rawMap): array {
    if (!is_array($rawMap)) return [];
    $clean = [];
    foreach (TT_ALLOWED_REPAINT_ZONES as $zone) {
        $mat = $rawMap[$zone] ?? null;
        if (is_string($mat) && trim($mat) !== '' && mb_strlen(trim($mat)) <= 120) {
            $clean[$zone] = trim($mat);
        }
    }
    return $clean;
}

function ttDefaultSlotWindows(): array {
    return [
        ['id' => '10-12', 'label' => '10:00–12:00', 'startHour' => 10, 'endHour' => 12, 'isExpress' => false],
        ['id' => '12-14', 'label' => '12:00–14:00', 'startHour' => 12, 'endHour' => 14, 'isExpress' => false],
        ['id' => '14-16', 'label' => '14:00–16:00', 'startHour' => 14, 'endHour' => 16, 'isExpress' => false],
        ['id' => '16-18', 'label' => '16:00–18:00', 'startHour' => 16, 'endHour' => 18, 'isExpress' => false],
        ['id' => '18-19', 'label' => '18:00–19:00 (Express)', 'startHour' => 18, 'endHour' => 19, 'isExpress' => true],
    ];
}

function ttDefaultPaymentChannels(): array {
    return [
        ['id' => 'gcash', 'label' => 'GCash (DEMO)', 'accountName' => 'Take Two Shoe Care', 'accountNumber' => '0917 000 2019', 'instructions' => 'DEMO ONLY — do not transfer real funds. Use any unique mock reference.', 'isDemo' => true, 'isActive' => true],
        ['id' => 'maya', 'label' => 'Maya (DEMO)', 'accountName' => 'Take Two Shoe Care', 'accountNumber' => '0918 000 2019', 'instructions' => 'DEMO ONLY — do not transfer real funds. Enter your mock Maya ref #.', 'isDemo' => true, 'isActive' => true],
        ['id' => 'qrph', 'label' => 'QRPH (DEMO)', 'accountName' => 'Take Two — Dasmariñas', 'accountNumber' => 'QRPH-DEMO-TT-2019', 'instructions' => 'DEMO ONLY — upload any sample receipt screenshot.', 'isDemo' => true, 'isActive' => true],
        ['id' => 'bank_transfer', 'label' => 'BPI Demo Transfer', 'accountName' => 'Take Two Studio (Demo)', 'accountNumber' => '0000-2019-3301', 'instructions' => 'DEMO ONLY — do not send real money. Attach any sample proof image.', 'isDemo' => true, 'isActive' => true],
    ];
}

function ttRoundMoney($val): float {
    return round((float)$val, 2);
}

function ttTicketId(string $prefix): string {
    return $prefix . '-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
}

function ttEvaluatePromo(array $promo, float $servicesTotal, float $productsTotal, array $presentServices, array $presentProducts, ?int $nowTs = null): array {
    $nowTs = $nowTs ?? time();
    $invalid = fn(string $reason) => ['valid' => false, 'discountPhp' => 0.0, 'appliedLabel' => '', 'reason' => $reason];

    if (empty($promo['is_active']) || !empty($promo['deleted_at'])) return $invalid('Promo code is inactive.');
    if (!empty($promo['starts_at']) && $nowTs < strtotime($promo['starts_at'])) return $invalid('Promo has not started yet.');
    if (!empty($promo['expires_at']) && $nowTs > strtotime($promo['expires_at'])) return $invalid('Promo has expired.');
    if ($promo['usage_limit'] !== null && (int)$promo['usage_count'] >= (int)$promo['usage_limit']) return $invalid('Promo usage limit has been reached.');

    $applicable = $promo['applicable_to'] ?? 'all';
    $eligible = ttRoundMoney($applicable === 'services' ? $servicesTotal : ($applicable === 'products' ? $productsTotal : $servicesTotal + $productsTotal));
    $overall = ttRoundMoney($servicesTotal + $productsTotal);
    if ($eligible <= 0) {
        return $invalid($applicable === 'products' ? 'Add a care product to use this code.' : ($applicable === 'services' ? 'Add a service to use this code.' : 'Cart is empty.'));
    }
    $minSpend = (float)($promo['min_spend_php'] ?? 0);
    if ($eligible < $minSpend && ($applicable !== 'all' || $overall < $minSpend)) {
        return $invalid('Minimum spend of PHP ' . number_format($minSpend, 2) . ' required.');
    }

    if (($promo['type'] ?? '') === 'bundle') {
        $reqSvc = is_array($promo['required_service_ids_json'] ?? null)
            ? $promo['required_service_ids_json']
            : (json_decode($promo['required_service_ids_json'] ?? '[]', true) ?: []);
        $reqProd = is_array($promo['required_product_ids_json'] ?? null)
            ? $promo['required_product_ids_json']
            : (json_decode($promo['required_product_ids_json'] ?? '[]', true) ?: []);
        foreach ($reqSvc as $id) {
            if (!in_array($id, $presentServices, true)) return $invalid('Bundle requires a matching service in your cart.');
        }
        foreach ($reqProd as $id) {
            if (!in_array((string)$id, $presentProducts, true)) return $invalid('Bundle requires a matching care product in your cart.');
        }
    }

    $val = (float)($promo['value'] ?? 0);
    if (($promo['type'] ?? '') === 'percent') {
        $discount = $eligible * ($val / 100.0);
        if ($promo['max_discount_php'] !== null) $discount = min($discount, (float)$promo['max_discount_php']);
    } else {
        $discount = $val;
    }
    $discount = ttRoundMoney(min($eligible, max(0.0, $discount)));
    $label = $promo['type'] === 'percent' ? "{$promo['code']} ({$val}% off)" : "{$promo['code']} (-PHP " . number_format($discount, 2) . ')';
    return ['valid' => true, 'discountPhp' => $discount, 'appliedLabel' => $label, 'reason' => ''];
}

function ttAppendHistory($existingJson, string $status, string $note, string $actor): string {
    $history = is_array($existingJson) ? $existingJson : (json_decode((string)($existingJson ?? '[]'), true) ?: []);
    $history[] = ['status' => $status, 'note' => $note, 'actor' => $actor, 'at' => gmdate('c')];
    return json_encode($history, JSON_UNESCAPED_UNICODE);
}
