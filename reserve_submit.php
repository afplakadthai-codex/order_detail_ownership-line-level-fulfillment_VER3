<?php
declare(strict_types=1);

/**
 * Bettavaro Phase 3
 * reserve_submit.php
 *
 * - creates reservation/order row
 * - syncs listing sale state
 * - creates order_items row when table exists
 * - queues reservation emails AFTER COMMIT
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$bootstrapCandidates = [
    __DIR__ . '/includes/bootstrap.php',
    __DIR__ . '/includes/db.php',
    __DIR__ . '/include/db.php',
    __DIR__ . '/config/db.php',
];

$bootstrapLoaded = false;
foreach ($bootstrapCandidates as $candidate) {
    if (is_file($candidate)) {
        require_once $candidate;
        $bootstrapLoaded = true;
        break;
    }
}

if (!$bootstrapLoaded && !isset($pdo)) {
    http_response_code(500);
    exit('Database bootstrap not found. Please adjust reserve_submit.php include paths.');
}

require_once __DIR__ . '/includes/order_status.php';
require_once __DIR__ . '/includes/listing_sale_sync.php';
if (is_file(__DIR__ . '/includes/mailer.php')) {
    require_once __DIR__ . '/includes/mailer.php';
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    exit('PDO connection not available.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

function btv_post(string $key, string $default = ''): string
{
    return isset($_POST[$key]) ? trim((string) $_POST[$key]) : $default;
}

function btv_h($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function btv_table_exists(PDO $pdo, string $table): bool
{
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }

    try {
        $table = str_replace('`', '', $table);
        $stmt = $pdo->query("SHOW TABLES LIKE '{$table}'");
        $cache[$table] = (bool)$stmt->fetchColumn();
        return $cache[$table];
    } catch (Throwable $e) {
        return false;
    }
}

function btv_columns(PDO $pdo, string $table): array
{
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }

    $cols = [];
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cols[$row['Field']] = true;
        }
    } catch (Throwable $e) {
        // ignore
    }

    $cache[$table] = $cols;
    return $cols;
}

function btv_fetch_listing_with_seller(PDO $pdo, int $listingId): ?array
{
    $sql = "
        SELECT
            l.*,
            u.email AS seller_email,
            CONCAT(
                COALESCE(u.first_name, ''),
                CASE WHEN COALESCE(u.last_name, '') <> '' THEN ' ' ELSE '' END,
                COALESCE(u.last_name, '')
            ) AS seller_name
        FROM listings l
        LEFT JOIN users u ON u.id = l.seller_id
        WHERE l.id = ?
        LIMIT 1
        FOR UPDATE
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$listingId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function btv_insert_order_item(PDO $pdo, int $orderId, array $listing, string $buyerEmail = ''): void
{
    if (!btv_table_exists($pdo, 'order_items')) {
        return;
    }

    $cols = btv_columns($pdo, 'order_items');
    if (!$cols) {
        return;
    }

    $payload = [
        'order_id'      => $orderId,
        'listing_id'    => (int)($listing['id'] ?? 0),
        'seller_id'     => isset($listing['seller_id']) ? (int)$listing['seller_id'] : null,
        'seller_email'  => trim((string)($listing['seller_email'] ?? '')),
        'title'         => (string)($listing['title'] ?? ''),
        'item_name'     => (string)($listing['title'] ?? ''),
        'listing_title' => (string)($listing['title'] ?? ''),
        'sku'           => (string)($listing['slug'] ?? ''),
        'slug'          => (string)($listing['slug'] ?? ''),
        'quantity'      => 1,
        'qty'           => 1,
        'currency'      => (string)($listing['currency'] ?? 'USD'),
        'unit_price'    => (float)($listing['price'] ?? 0),
        'price'         => (float)($listing['price'] ?? 0),
        'subtotal'      => (float)($listing['price'] ?? 0),
        'total'         => (float)($listing['price'] ?? 0),
        'buyer_email'   => $buyerEmail,
        'meta_json'     => json_encode([
            'source' => 'reserve_submit.php',
            'auto_created' => true,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'created_at'    => date('Y-m-d H:i:s'),
        'updated_at'    => date('Y-m-d H:i:s'),
    ];

    $insertCols = [];
    $insertVals = [];
    $params = [];

    foreach ($payload as $k => $v) {
        if (isset($cols[$k])) {
            $insertCols[] = "`{$k}`";
            $insertVals[] = '?';
            $params[] = $v;
        }
    }

    if (!$insertCols) {
        return;
    }

    $sql = "INSERT INTO order_items (" . implode(', ', $insertCols) . ") VALUES (" . implode(', ', $insertVals) . ")";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
}

function btv_build_reservation_mail_payload(PDO $pdo, int $orderId): array
{
    $sql = "
        SELECT
            o.*,
            l.title AS listing_title,
            l.slug AS listing_slug,
            u.email AS seller_email,
            CONCAT(
                COALESCE(u.first_name, ''),
                CASE WHEN COALESCE(u.last_name, '') <> '' THEN ' ' ELSE '' END,
                COALESCE(u.last_name, '')
            ) AS seller_name
        FROM orders o
        LEFT JOIN listings l ON l.id = o.listing_id
        LEFT JOIN users u ON u.id = l.seller_id
        WHERE o.id = ?
        LIMIT 1
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$orderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: [];
}

function btv_queue_reservation_notifications(PDO $pdo, int $orderId): array
{
    if (!function_exists('bv_queue_mail')) {
        return ['queued' => false, 'reason' => 'queue_not_available'];
    }

    $mail = btv_build_reservation_mail_payload($pdo, $orderId);
    if (!$mail) {
        return ['queued' => false, 'reason' => 'order_not_found'];
    }

    $orderCode    = (string)($mail['order_code'] ?? ('#' . $orderId));
    $listingTitle = (string)($mail['listing_title'] ?? 'Listing');
    $buyerName    = (string)($mail['buyer_name'] ?? 'Customer');
    $buyerEmail   = trim((string)($mail['buyer_email'] ?? ''));
    $sellerEmail  = trim((string)($mail['seller_email'] ?? ''));
    $sellerName   = trim((string)($mail['seller_name'] ?? 'Seller'));
    $adminEmail   = function_exists('bv_mailer_role_email')
        ? trim((string)bv_mailer_role_email('admin_alert', ''))
        : '';

    $results = [
        'buyer' => null,
        'seller' => null,
        'admin' => null,
    ];

    if ($buyerEmail !== '') {
        $buyerHtml = ''
            . '<p>Hello ' . btv_h($buyerName) . ',</p>'
            . '<p>Your reservation has been created successfully.</p>'
            . '<p><strong>Order:</strong> ' . btv_h($orderCode) . '<br>'
            . '<strong>Listing:</strong> ' . btv_h($listingTitle) . '</p>'
            . '<p>Please complete payment within the hold period shown on the checkout screen.</p>'
            . '<p>Thank you for choosing Bettavaro.</p>';

        $results['buyer'] = bv_queue_mail([
            'queue_key' => 'reservation_buyer_' . $orderId,
            'profile'   => 'default',
            'to'        => [$buyerEmail],
            'subject'   => '[Bettavaro] Reservation created ' . $orderCode,
            'html'      => $buyerHtml,
            'text'      => 'Your reservation has been created successfully. Order: ' . $orderCode,
            'meta'      => [
                'event_type' => 'reservation_created',
                'target'     => 'buyer',
                'order_id'   => $orderId,
                'source'     => 'reserve_submit',
            ],
        ]);
    }

    if ($sellerEmail !== '') {
        $sellerHtml = ''
            . '<p>Hello ' . btv_h($sellerName !== '' ? $sellerName : 'Seller') . ',</p>'
            . '<p>A new reservation has been created for one of your listings.</p>'
            . '<p><strong>Order:</strong> ' . btv_h($orderCode) . '<br>'
            . '<strong>Listing:</strong> ' . btv_h($listingTitle) . '</p>'
            . '<p>Please watch for payment confirmation.</p>';

        $results['seller'] = bv_queue_mail([
            'queue_key' => 'reservation_seller_' . $orderId . '_' . md5(strtolower($sellerEmail)),
            'profile'   => 'support',
            'to'        => [$sellerEmail],
            'subject'   => '[Bettavaro] New reservation ' . $orderCode,
            'html'      => $sellerHtml,
            'text'      => 'A new reservation has been created. Order: ' . $orderCode,
            'meta'      => [
                'event_type' => 'reservation_created',
                'target'     => 'seller',
                'order_id'   => $orderId,
                'source'     => 'reserve_submit',
            ],
        ]);
    }

    if ($adminEmail !== '') {
        $adminHtml = ''
            . '<p>Admin alert: a new reservation has been created.</p>'
            . '<p><strong>Order:</strong> ' . btv_h($orderCode) . '<br>'
            . '<strong>Listing:</strong> ' . btv_h($listingTitle) . '<br>'
            . '<strong>Buyer:</strong> ' . btv_h($buyerName) . ' (' . btv_h($buyerEmail) . ')</p>';

        $results['admin'] = bv_queue_mail([
            'queue_key' => 'reservation_admin_' . $orderId,
            'profile'   => 'support',
            'to'        => [$adminEmail],
            'subject'   => '[Bettavaro] New reservation ' . $orderCode,
            'html'      => $adminHtml,
            'text'      => 'Admin alert: a new reservation has been created. Order: ' . $orderCode,
            'meta'      => [
                'event_type' => 'reservation_created',
                'target'     => 'admin',
                'order_id'   => $orderId,
                'source'     => 'reserve_submit',
            ],
        ]);
    }

    return [
        'queued' => true,
        'results' => $results,
    ];
}

$listingId = (int) btv_post('listing_id', '0');
if ($listingId <= 0) {
    http_response_code(422);
    exit('Invalid listing_id');
}

$buyerName = btv_post('buyer_name');
$buyerEmail = btv_post('buyer_email');
$shipName = btv_post('ship_name', $buyerName);
$shipAddressLine1 = btv_post('ship_address_line1');
$shipSubdistrict = btv_post('ship_subdistrict');
$shipDistrict = btv_post('ship_district');
$shipProvince = btv_post('ship_province');
$shipPostalCode = btv_post('ship_postal_code');
$shipCountry = btv_post('ship_country', 'Thailand');

if ($buyerName === '' || $buyerEmail === '' || $shipName === '' || $shipAddressLine1 === '' || $shipSubdistrict === '' || $shipDistrict === '' || $shipProvince === '' || $shipPostalCode === '' || $shipCountry === '') {
    http_response_code(422);
    exit('Missing required buyer / shipping fields.');
}

$userId = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : null;
$holdMinutes = 30;
$orderId = 0;
$orderCode = '';
$holdExpiresAt = '';
$afterCommit = [];

try {
    $pdo->beginTransaction();

    $listing = btv_fetch_listing_with_seller($pdo, $listingId);
    if (!$listing) {
        throw new RuntimeException('Listing not found.');
    }

    if ((string) $listing['status'] !== 'active') {
        throw new RuntimeException('Listing is not active.');
    }

    if ((string) $listing['sale_status'] !== 'available') {
        throw new RuntimeException('Listing is not available.');
    }

    if ((int) $listing['stock_available'] < 1) {
        throw new RuntimeException('No stock available.');
    }

    if (function_exists('btv_has_active_locking_order') && btv_has_active_locking_order($pdo, $listingId)) {
        throw new RuntimeException('This listing is already locked by another order.');
    }

    $now = new DateTimeImmutable('now');
    $holdExpiresAt = $now->modify('+' . $holdMinutes . ' minutes')->format('Y-m-d H:i:s');
    $orderCode = 'BTV-' . $now->format('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));

    $subtotal = (float) $listing['price'];
    $shippingAmount = 0.00;
    $discountAmount = 0.00;
    $total = $subtotal + $shippingAmount - $discountAmount;

    $stmt = $pdo->prepare(
        "INSERT INTO orders (
            user_id, listing_id, session_token, order_code, status, currency, subtotal, discount_amount, shipping_amount, total,
            buyer_name, buyer_email, buyer_phone, buyer_line_id, buyer_whatsapp, country, ship_name, ship_phone, ship_email, trans_shipper,
            payment_method, payment_status, hold_expires_at, ship_address_line1, ship_address_line2, ship_road, ship_subdistrict, ship_district,
            ship_province, ship_postal_code, ship_country, note, meta_json, created_at, updated_at
        ) VALUES (
            :user_id, :listing_id, :session_token, :order_code, 'reserved', :currency, :subtotal, :discount_amount, :shipping_amount, :total,
            :buyer_name, :buyer_email, :buyer_phone, :buyer_line_id, :buyer_whatsapp, :country, :ship_name, :ship_phone, :ship_email, :trans_shipper,
            :payment_method, 'pending', :hold_expires_at, :ship_address_line1, :ship_address_line2, :ship_road, :ship_subdistrict, :ship_district,
            :ship_province, :ship_postal_code, :ship_country, :note, :meta_json, NOW(), NOW()
        )"
    );

    $meta = [
        'source' => 'phase3_reserve_submit',
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
        'created_via' => 'reserve_submit.php',
        'created_at' => $now->format('Y-m-d H:i:s'),
    ];

    $stmt->execute([
        ':user_id' => $userId,
        ':listing_id' => $listingId,
        ':session_token' => session_id() ?: null,
        ':order_code' => $orderCode,
        ':currency' => (string) $listing['currency'],
        ':subtotal' => $subtotal,
        ':discount_amount' => $discountAmount,
        ':shipping_amount' => $shippingAmount,
        ':total' => $total,
        ':buyer_name' => $buyerName,
        ':buyer_email' => $buyerEmail,
        ':buyer_phone' => btv_post('buyer_phone'),
        ':buyer_line_id' => btv_post('buyer_line_id'),
        ':buyer_whatsapp' => btv_post('buyer_whatsapp'),
        ':country' => btv_post('country'),
        ':ship_name' => $shipName,
        ':ship_phone' => btv_post('ship_phone'),
        ':ship_email' => btv_post('ship_email', $buyerEmail),
        ':trans_shipper' => btv_post('trans_shipper'),
        ':payment_method' => btv_post('payment_method'),
        ':hold_expires_at' => $holdExpiresAt,
        ':ship_address_line1' => $shipAddressLine1,
        ':ship_address_line2' => btv_post('ship_address_line2'),
        ':ship_road' => btv_post('ship_road'),
        ':ship_subdistrict' => $shipSubdistrict,
        ':ship_district' => $shipDistrict,
        ':ship_province' => $shipProvince,
        ':ship_postal_code' => $shipPostalCode,
        ':ship_country' => $shipCountry,
        ':note' => btv_post('note'),
        ':meta_json' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);

    $orderId = (int)$pdo->lastInsertId();

    btv_insert_order_item($pdo, $orderId, $listing, $buyerEmail);
    btv_sync_listing_from_orders($pdo, $listingId);

    $pdo->commit();

    $afterCommit['mail_queue'] = btv_queue_reservation_notifications($pdo, $orderId);

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => true,
        'message' => 'Reservation created successfully.',
        'order_id' => $orderId,
        'order_code' => $orderCode,
        'listing_id' => $listingId,
        'hold_expires_at' => $holdExpiresAt,
        'after_commit' => $afterCommit,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => false,
        'message' => $e->getMessage(),
        'order_id' => $orderId,
        'order_code' => $orderCode,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}