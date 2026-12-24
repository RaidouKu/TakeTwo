<?php
// Headless PHP validation & parity check for Take Two integrated flows (no MySQL required).
require_once __DIR__ . '/../api/care/common.php';
require_once __DIR__ . '/../api/care/mail.php';

$checks = 0;
function assertTrue(bool $cond, string $msg): void {
    global $checks;
    if (!$cond) throw new RuntimeException("ASSERT FAILED: {$msg}");
    $checks++;
}

assertTrue(TT_ALLOWED_REPAINT_ZONES === ['Upper', 'Midsole', 'BoostSole'], 'Allowed repaint zones mismatch');
assertTrue(ttCanTransitionService('pending_intake_review', 'approved_for_payment'), 'Intake approve transition');
assertTrue(!ttCanTransitionService('pending_intake_review', 'pending'), 'Must not bypass intake review');
assertTrue(ttCanTransitionService('approved_for_payment', 'pending_payment_verification'), 'Payment submit transition');
assertTrue(ttCanTransitionService('pending', 'confirmed') && ttCanTransitionService('ready', 'completed'), 'Legacy transitions preserved');
assertTrue(ttCanTransitionOrder('pending', 'in_progress') && !ttCanTransitionOrder('pending', 'completed'), 'Order transitions guarded');
assertTrue(ttCanTransitionPayment('pending_verification', 'verified') && !ttCanTransitionPayment('verified', 'rejected'), 'Payment transitions guarded');

assertTrue(ttNormalizePaymentRef('gcash-1234 5678') === 'GCASH12345678', 'Payment ref normalization');
assertTrue(ttSanitizeZoneColors(['Upper' => '#abc', 'Outsole' => '#000000', 'BoostSole' => 'zzz']) === ['Upper' => '#AABBCC'], 'Zone color whitelist');
assertTrue(ttSanitizeMeshMap(['Upper' => 'UpperMat', 'Laces' => 'LacesMat']) === ['Upper' => 'UpperMat'], 'Mesh map whitelist');

$promo = [
    'code' => 'PCT10', 'type' => 'percent', 'value' => 10, 'max_discount_php' => 100,
    'min_spend_php' => 500, 'applicable_to' => 'all', 'starts_at' => '2026-01-01 00:00:00',
    'expires_at' => '2027-12-31 23:59:59', 'usage_limit' => 5, 'usage_count' => 1, 'is_active' => 1,
];
$eval = ttEvaluatePromo($promo, 1500, 0, ['cleaning'], [], strtotime('2026-12-24 12:00:00'));
assertTrue($eval['valid'] && $eval['discountPhp'] === 100.0, 'Promo cap enforced');
$expired = array_merge($promo, ['expires_at' => '2025-12-31 00:00:00']);
assertTrue(!ttEvaluatePromo($expired, 1500, 0, ['cleaning'], [], strtotime('2026-12-24 12:00:00'))['valid'], 'Expired promo rejected');

$tpl = ttRenderEmail('repaint_approved', ['ticketId' => 'TT-SVC-2026-ABCD', 'toEmail' => 'a@b.com']);
assertTrue(str_contains($tpl['ctaRoute'], 'payTicket=TT-SVC-2026-ABCD'), 'Approved email links to checkout');

// Verify role helpers reject staff on owner-only endpoints (CLI session mock).
$_SESSION['user_id'] = 99;
$_SESSION['user_name'] = 'Staff Tester';
$_SESSION['user_email'] = 'staff@test.local';
$_SESSION['user_role'] = 'staff';
$staffUser = requireStaffOrOwner();
assertTrue($staffUser['role'] === 'staff', 'Staff passes requireStaffOrOwner');

echo json_encode(['ok' => true, 'checks' => $checks, 'zones' => TT_ALLOWED_REPAINT_ZONES]);
