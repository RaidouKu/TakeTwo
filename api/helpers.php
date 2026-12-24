<?php
// KickCraft Shared API Helpers

function jsonResponse($data, int $statusCode = 200): void {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function jsonError(string $message, int $statusCode = 400, $details = null): void {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    $payload = ['error' => $message];
    if ($details !== null) {
        $payload['details'] = $details;
    }
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function requireMethod(string $method): void {
    $currentMethod = $_SERVER['REQUEST_METHOD'] ?? '';
    if (strcasecmp($currentMethod, $method) !== 0) {
        jsonError('Method not allowed', 405);
    }
}

function requireAuth(): void {
    if (currentSessionUser() === null) {
        jsonError('Authentication required', 401);
    }
}

function requireAdmin(): void {
    $user = currentSessionUser();
    if ($user === null) {
        jsonError('Authentication required', 401);
    }
    if (($user['role'] ?? '') !== 'owner') {
        jsonError('Owner privileges required', 403);
    }
}

function requireStaffOrOwner(): array {
    $user = currentSessionUser();
    if ($user === null) {
        jsonError('Authentication required', 401);
    }
    if (!in_array($user['role'] ?? '', ['owner', 'staff'], true)) {
        jsonError('Staff or owner privileges required', 403);
    }
    return $user;
}

/** Return the current active user, refreshing role/email from the database. */
function currentSessionUser(): ?array {
    if (!isset($_SESSION['user_id'])) {
        return null;
    }

    // CLI endpoint checks inject a session and intentionally run without MySQL.
    if (PHP_SAPI === 'cli' && isset($_SESSION['user_role'])) {
        return [
            'id' => (int)$_SESSION['user_id'],
            'name' => (string)($_SESSION['user_name'] ?? ''),
            'email' => (string)($_SESSION['user_email'] ?? ''),
            'role' => (string)$_SESSION['user_role'],
        ];
    }

    try {
        $stmt = getDb()->prepare(
            "SELECT u.id, u.name, u.email, u.role, sp.status AS seller_status FROM users u LEFT JOIN seller_profiles sp ON sp.user_id=u.id WHERE u.id = ? AND u.role IN ('owner','seller','staff') AND u.deleted_at IS NULL AND u.permanently_deleted = 0"
        );
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();
        if (!$user) {
            session_unset();
            session_destroy();
            return null;
        }
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['user_role'] = (string)$user['role'];
        $_SESSION['user_email'] = (string)$user['email'];
        $_SESSION['user_name'] = (string)$user['name'];
        return $user;
    } catch (Throwable $e) {
        error_log('KickCraft auth lookup failed: ' . $e->getMessage());
        jsonError('Authentication service unavailable', 503);
    }
}

function getJsonBody(): array {
    $raw = file_get_contents('php://input');
    if (!$raw && php_sapi_name() === 'cli' && isset($GLOBALS['__JSON_BODY__'])) {
        $raw = is_string($GLOBALS['__JSON_BODY__']) ? $GLOBALS['__JSON_BODY__'] : json_encode($GLOBALS['__JSON_BODY__']);
    }
    if (!$raw) {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function sanitizeString(?string $val): string {
    return trim(htmlspecialchars((string)($val ?? ''), ENT_QUOTES, 'UTF-8'));
}

function validateEmail(?string $val) {
    $email = trim((string)($val ?? ''));
    return filter_var($email, FILTER_VALIDATE_EMAIL);
}

function isLocalAssetPath(string $path, string $directory, array $extensions): bool {
    if (!str_starts_with($path, "/{$directory}/")) {
        return false;
    }
    $extension = strtolower(pathinfo((string)(parse_url($path, PHP_URL_PATH) ?: ''), PATHINFO_EXTENSION));
    return in_array($extension, $extensions, true) && !str_contains($path, '..');
}

function formatShoeRow(array $row): array {
    $price = (float)($row['price'] ?? 0);
    $formattedPrice = '₱' . number_format($price, floor($price) == $price ? 0 : 2);

    $decodeJson = function($val) {
        if (is_array($val)) return $val;
        if (is_string($val) && trim($val) !== '') {
            $decoded = json_decode($val, true);
            if (is_array($decoded)) return $decoded;
        }
        return [];
    };

    return [
        'id' => (string)($row['id'] ?? ''),
        'name' => (string)($row['name'] ?? ''),
        'description' => (string)($row['description'] ?? ''),
        'price' => $price,
        'formattedPrice' => $formattedPrice,
        'stock' => (int)($row['stock'] ?? 0),
        'status' => (string)($row['status'] ?? 'available'),
        'sellerUserId' => isset($row['seller_user_id']) ? (int)$row['seller_user_id'] : null,
        'publicationState' => $row['publication_state'] ?? 'approved',
        'reviewNote' => $row['review_note'] ?? '',
        'sourceScanId' => $row['source_scan_id'] ?? null,
        'sourceTemplateId' => $row['source_template_id'] ?? null,
        'sizes' => $decodeJson($row['sizes'] ?? '[7,8,9,10,11]'),
        'storeName' => $row['seller_store_name'] ?? 'KickCraft Flagship Studio',
        'pickupAddress' => $row['pickup_address'] ?? 'KickCraft Flagship Studio — contact pickup desk for directions',
        'storeContact' => $row['seller_contact'] ?? '',
        'glbPath' => (string)($row['glb_path'] ?? ''),
        'thumbnailPath' => (string)($row['thumbnail_path'] ?? '/images/kickcraft-one-card.png'),
        'charmsEnabled' => false,
        'charmOffset' => null,
        'charmScale' => '1 1 1',
        'charmDir' => null,
        'categories' => $decodeJson($row['categories'] ?? null),
        'parts' => $decodeJson($row['parts'] ?? null),
        'colors' => $decodeJson($row['colors'] ?? null),
        'createdAt' => $row['created_at'] ?? null,
        'updatedAt' => $row['updated_at'] ?? null,
        'deletedAt' => $row['deleted_at'] ?? null,
        'permanentlyDeleted' => (int)($row['permanently_deleted'] ?? 0),
    ];
}

function generateReceiptId(?PDO $db = null): string {
    $year = date('Y');
    $candidate = "KC-{$year}-" . random_int(1000, 9999);
    if ($db) {
        for ($i = 0; $i < 10; $i++) {
            $stmt = $db->prepare('SELECT COUNT(*) FROM reservations WHERE id = ?');
            $stmt->execute([$candidate]);
            if ((int)$stmt->fetchColumn() === 0) {
                return $candidate;
            }
            $candidate = "KC-{$year}-" . random_int(1000, 9999);
        }
    }
    return $candidate;
}

function formatReservationRow(array $row): array {
    $price = (float)($row['price'] ?? 0);
    $formattedPrice = '₱' . number_format($price, floor($price) == $price ? 0 : 2);

    $decodeJson = function($val) {
        if (is_array($val)) return $val;
        if (is_string($val) && trim($val) !== '') {
            $decoded = json_decode($val, true);
            if (is_array($decoded)) return $decoded;
        }
        return [];
    };

    $email = (string)($row['email'] ?? '');

    return [
        'id' => (string)($row['id'] ?? ''),
        'sellerUserId' => isset($row['seller_user_id']) ? (int)$row['seller_user_id'] : null,
        'pickupStore' => $row['pickup_store'] ?? 'KickCraft Flagship Studio',
        'pickupAddress' => $row['pickup_address'] ?? 'KickCraft Flagship Studio — contact pickup desk for directions',
        'customerName' => (string)($row['customer_name'] ?? ''),
        'email' => $email,
        'customerEmail' => $email,
        'pickupDate' => (string)($row['pickup_date'] ?? ''),
        'shoeId' => (string)($row['shoe_id'] ?? ''),
        'shoeName' => (string)($row['shoe_name'] ?? ''),
        'size' => (int)($row['size'] ?? 0),
        'price' => $price,
        'formattedPrice' => $formattedPrice,
        'partColors' => $decodeJson($row['part_colors'] ?? null),
        'charmId' => (string)($row['charm_id'] ?? 'none'),
        'charmLabel' => (string)($row['charm_label'] ?? 'None'),
        'status' => (string)($row['status'] ?? 'pending'),
        'notes' => (string)($row['notes'] ?? ''),
        'date' => $row['created_at'] ?? null,
        'createdAt' => $row['created_at'] ?? null,
        'updatedAt' => $row['updated_at'] ?? null,
    ];
}

function requireApprovedSeller(): array {
    $user=currentSessionUser();
    if (!$user) jsonError('Authentication required',401);
    if ($user['role']!=='seller' || ($user['seller_status'] ?? '')!=='approved') jsonError('An approved seller account is required',403);
    return $user;
}
function requireScanAccess(): array {
    $user=currentSessionUser();
    if (!$user) jsonError('Authentication required',401);
    if ($user['role']==='owner') return $user;
    return requireApprovedSeller();
}
