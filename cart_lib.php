<?php
// Bettavaro Cart Library - Phase A Foundation
// Session cart for marketplace listings.

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (!defined('BETTAVARO_CART_SESSION_KEY')) {
    define('BETTAVARO_CART_SESSION_KEY', 'bettavaro_cart');
}

if (!defined('BETTAVARO_CART_CSRF_KEY')) {
    define('BETTAVARO_CART_CSRF_KEY', 'bettavaro_cart_csrf');
}

function btv_cart_get_pdo()
{
    global $pdo;

    if (isset($pdo) && $pdo instanceof PDO) {
        return $pdo;
    }

    $candidates = array(
        dirname(__DIR__) . '/includes/db.php',
        dirname(__DIR__) . '/include/db.php',
        dirname(__DIR__) . '/includes/bootstrap.php',
        dirname(__DIR__) . '/include/bootstrap.php',
        dirname(__DIR__) . '/db.php',
    );

    foreach ($candidates as $file) {
        if (is_file($file)) {
            require_once $file;
            if (isset($pdo) && $pdo instanceof PDO) {
                return $pdo;
            }
        }
    }

    throw new RuntimeException('PDO connection not available for cart library.');
}

function btv_cart_user_id()
{
    if (!empty($_SESSION['user']['id'])) {
        return (int) $_SESSION['user']['id'];
    }
    if (!empty($_SESSION['user_id'])) {
        return (int) $_SESSION['user_id'];
    }
    if (!empty($_SESSION['member']['id'])) {
        return (int) $_SESSION['member']['id'];
    }
    return 0;
}

function btv_cart_get()
{
    if (empty($_SESSION[BETTAVARO_CART_SESSION_KEY]) || !is_array($_SESSION[BETTAVARO_CART_SESSION_KEY])) {
        $_SESSION[BETTAVARO_CART_SESSION_KEY] = array();
    }
    return $_SESSION[BETTAVARO_CART_SESSION_KEY];
}

function btv_cart_save(array $cart)
{
    $_SESSION[BETTAVARO_CART_SESSION_KEY] = $cart;
}

function btv_cart_count()
{
    return count(btv_cart_get());
}

function btv_cart_csrf_token()
{
    if (empty($_SESSION[BETTAVARO_CART_CSRF_KEY])) {
        $_SESSION[BETTAVARO_CART_CSRF_KEY] = bin2hex(random_bytes(24));
    }
    return $_SESSION[BETTAVARO_CART_CSRF_KEY];
}

function btv_cart_verify_csrf($token)
{
    return is_string($token)
        && !empty($_SESSION[BETTAVARO_CART_CSRF_KEY])
        && hash_equals($_SESSION[BETTAVARO_CART_CSRF_KEY], $token);
}

function btv_cart_money($amount, $currency)
{
    $amount = (float) $amount;
    $currency = strtoupper((string) $currency);
    return $currency . ' ' . number_format($amount, 2);
}

function btv_cart_fetch_listing($listingId)
{
    $pdo = btv_cart_get_pdo();

    $sql = "
        SELECT
            l.id,
            l.seller_id,
            l.title,
            l.slug,
            l.price,
            COALESCE(NULLIF(l.currency, ''), 'USD') AS currency,
            l.status,
            COALESCE(NULLIF(l.sale_status, ''), 'available') AS sale_status,
            (
                SELECT lm.storage_path
                FROM listing_media lm
                WHERE lm.listing_id = l.id
                  AND lm.status = 'active'
                ORDER BY lm.is_cover DESC, lm.sort_order ASC, lm.id ASC
                LIMIT 1
            ) AS cover_path
        FROM listings l
        WHERE l.id = :id
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute(array(':id' => (int) $listingId));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function btv_cart_validate_listing_for_cart(array $listing)
{
    if (empty($listing)) {
        return 'Listing not found.';
    }

    $status = strtolower((string) ($listing['status'] ?? ''));
    $saleStatus = strtolower((string) ($listing['sale_status'] ?? 'available'));
    $listingId = (int) ($listing['id'] ?? 0);
    $isOfferFlow = !empty($_SESSION['offer_cart_context'][$listingId] ?? null);

    if ($status !== 'active' && !$isOfferFlow) {
        return 'This listing is not active.';
    }

    if ($saleStatus !== 'available' && !$isOfferFlow) {
        return 'This fish is not available for cart right now.';
    }


    $price = isset($listing['price']) ? (float) $listing['price'] : 0;
    if ($price <= 0) {
        return 'This listing does not have a valid sale price.';
    }

    $sellerId = isset($listing['seller_id']) ? (int) $listing['seller_id'] : 0;
    $userId = btv_cart_user_id();
    if ($userId > 0 && $sellerId > 0 && $sellerId === $userId) {
        return 'You cannot add your own listing to cart.';
    }

    return null;
}

function btv_cart_add_listing($listingId)
{
    $listingId = (int) $listingId;
    if ($listingId <= 0) {
        return array(false, 'Invalid listing ID.');
    }

    $listing = btv_cart_fetch_listing($listingId);
    $error = btv_cart_validate_listing_for_cart($listing ?: array());
    if ($error !== null) {
        return array(false, $error);
    }

    $cart = btv_cart_get();

    $cart[$listingId] = array(
        'listing_id'   => (int) $listing['id'],
        'seller_id'    => (int) $listing['seller_id'],
        'title'        => (string) $listing['title'],
        'slug'         => (string) ($listing['slug'] ?? ''),
        'price'        => (float) $listing['price'],
        'currency'     => (string) $listing['currency'],
        'qty'          => 1,
        'cover_path'   => (string) ($listing['cover_path'] ?? ''),
        'added_at'     => date('Y-m-d H:i:s'),
    );

    btv_cart_save($cart);

    return array(true, 'Added to cart.');
}

function btv_cart_remove_listing($listingId)
{
    $listingId = (int) $listingId;
    $cart = btv_cart_get();
    if (isset($cart[$listingId])) {
        unset($cart[$listingId]);
        btv_cart_save($cart);
    }
}

function btv_cart_update_qty($listingId, $qty)
{
    $listingId = (int) $listingId;
    $qty = (int) $qty;
    $cart = btv_cart_get();

    if (!isset($cart[$listingId])) {
        return;
    }

    // Bettavaro live fish listings are unique. Keep quantity as 1 or remove.
    if ($qty <= 0) {
        unset($cart[$listingId]);
    } else {
        $cart[$listingId]['qty'] = max(1, $qty);
    }

    btv_cart_save($cart);
}

function btv_cart_items()
{
    $items = array_values(btv_cart_get());
    usort($items, function ($a, $b) {
        return strcmp((string) ($b['added_at'] ?? ''), (string) ($a['added_at'] ?? ''));
    });
    return $items;
}

function btv_cart_totals()
{
    $items = btv_cart_items();
    $subtotal = 0.0;
    $currency = 'USD';

    foreach ($items as $item) {
        $subtotal += ((float) $item['price']) * ((int) $item['qty']);
        if (!empty($item['currency'])) {
            $currency = strtoupper((string) $item['currency']);
        }
    }

    return array(
        'items_count' => count($items),
        'subtotal'    => $subtotal,
        'discount'    => 0.0,
        'shipping'    => 0.0,
        'total'       => $subtotal,
        'currency'    => $currency,
    );
}

function btv_cart_listing_url(array $item)
{
    $id = isset($item['listing_id']) ? (int) $item['listing_id'] : 0;
    $slug = trim((string) ($item['slug'] ?? ''));

    if ($slug !== '') {
        return 'listing.php?slug=' . urlencode($slug);
    }
    return 'listing.php?id=' . $id;
}

function btv_cart_image_url($path)
{
    $path = trim((string) $path);
    if ($path === '') {
        return '';
    }

    if (preg_match('~^https?://~i', $path)) {
        return $path;
    }

    return ltrim($path, '/');
}

function btv_cart_flash_set($type, $message)
{
    $_SESSION['bettavaro_cart_flash'] = array(
        'type' => (string) $type,
        'message' => (string) $message,
    );
}

function btv_cart_flash_get()
{
    if (empty($_SESSION['bettavaro_cart_flash']) || !is_array($_SESSION['bettavaro_cart_flash'])) {
        return null;
    }
    $flash = $_SESSION['bettavaro_cart_flash'];
    unset($_SESSION['bettavaro_cart_flash']);
    return $flash;
}

function btv_cart_add_item($listingId, $qty = 1)
{
    list($ok, $msg) = btv_cart_add_listing($listingId);
    return $ok;
}
