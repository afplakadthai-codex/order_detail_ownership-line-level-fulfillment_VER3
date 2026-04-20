<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

$root = __DIR__;

$includeCandidates = [
    $root . '/includes/config.php',
    $root . '/includes/functions.php',
    $root . '/includes/db.php',
    $root . '/config/db.php',
    $root . '/includes/cart_lib.php',
    $root . '/includes/head.php',
];

foreach ($includeCandidates as $file) {
    if (is_file($file)) {
        require_once $file;
    }
}

if (!function_exists('bv_cart_page_h')) {
    function bv_cart_page_h($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('bv_cart_page_csrf_token')) {
    function bv_cart_page_csrf_token(): string
    {
        if (function_exists('btv_cart_csrf_token')) {
            return (string) btv_cart_csrf_token();
        }

        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return (string) $_SESSION['csrf_token'];
    }
}

if (!function_exists('bv_cart_page_flash_get')) {
    function bv_cart_page_flash_get(): array
    {
        if (function_exists('btv_cart_flash_get')) {
            $flash = btv_cart_flash_get();
            if (is_array($flash)) {
                return $flash;
            }
        }

        $flash = $_SESSION['cart_flash'] ?? null;
        if (is_array($flash)) {
            unset($_SESSION['cart_flash']);
            return $flash;
        }

        return [];
    }
}

if (!function_exists('bv_cart_page_money')) {
    function bv_cart_page_money($amount, ?string $currency = null): string
    {
        $currency = strtoupper(trim((string) ($currency ?: 'USD')));
        if ($currency === '') {
            $currency = 'USD';
        }

        if (function_exists('money') && is_numeric($amount)) {
            return (string) money((float) $amount, $currency);
        }

        if (is_numeric($amount)) {
            return $currency . ' ' . number_format((float) $amount, 2);
        }

        return $currency . ' 0.00';
    }
}

if (!function_exists('bv_cart_page_member_dashboard_url')) {
    function bv_cart_page_member_dashboard_url(): string
    {
        $candidates = [
            '/member/index.php',
            '/member/dashboard.php',
            '/member/home.php',
            '/index.php',
        ];

        foreach ($candidates as $candidate) {
            $full = dirname(__FILE__) . $candidate;
            if (is_file($full)) {
                return $candidate;
            }
        }

        return '/member/index.php';
    }
}

if (!function_exists('bv_cart_page_continue_url')) {
    function bv_cart_page_continue_url(): string
    {
        $candidates = [
            '/listings.php',
            '/index.php',
            '/',
        ];

        foreach ($candidates as $candidate) {
            if ($candidate === '/') {
                return $candidate;
            }

            $full = dirname(__FILE__) . $candidate;
            if (is_file($full)) {
                return $candidate;
            }
        }

        return '/listings.php';
    }
}

if (!function_exists('bv_cart_page_checkout_url')) {
    function bv_cart_page_checkout_url(): string
    {
        $candidates = [
            '/checkout.php',
            '/checkout/index.php',
        ];

        foreach ($candidates as $candidate) {
            $full = dirname(__FILE__) . $candidate;
            if (is_file($full)) {
                return $candidate;
            }
        }

        return '/checkout.php';
    }
}

if (!function_exists('bv_cart_page_listing_url')) {
    function bv_cart_page_listing_url(array $item): string
    {
        $slug = trim((string) ($item['slug'] ?? $item['listing_slug'] ?? $item['listing_slug_snapshot'] ?? ''));
        $listingId = 0;

        foreach (['listing_id', 'id', 'product_id', 'item_id'] as $field) {
            if (isset($item[$field]) && is_numeric($item[$field]) && (int) $item[$field] > 0) {
                $listingId = (int) $item[$field];
                break;
            }
        }

        if ($slug !== '') {
            return '/listing.php?slug=' . rawurlencode($slug);
        }

        if ($listingId > 0) {
            return '/listing.php?id=' . $listingId;
        }

        return '/listings.php';
    }
}

if (!function_exists('bv_cart_page_item_title')) {
    function bv_cart_page_item_title(array $item): string
    {
        foreach (['title', 'listing_title', 'listing_title_snapshot', 'name', 'item_name', 'product_name'] as $field) {
            $value = trim((string) ($item[$field] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return 'Untitled Item';
    }
}

if (!function_exists('bv_cart_page_item_image')) {
    function bv_cart_page_item_image(array $item): string
    {
        foreach (['cover_image', 'cover_image_snapshot', 'image', 'image_path', 'image_url', 'thumb', 'thumbnail'] as $field) {
            $value = trim((string) ($item[$field] ?? ''));
            if ($value === '') {
                continue;
            }

            if (preg_match('~^https?://~i', $value)) {
                return $value;
            }

            $normalized = str_replace('\\', '/', $value);
            $normalized = preg_replace('~/+~', '/', $normalized);

            if (strpos($normalized, '/public_html/') !== false) {
                $normalized = str_replace('/public_html', '', $normalized);
            }

            if (strpos($normalized, 'public_html/') === 0) {
                $normalized = substr($normalized, strlen('public_html'));
            }

            if ($normalized === '') {
                continue;
            }

            if ($normalized[0] !== '/') {
                $normalized = '/' . ltrim($normalized, '/');
            }

            return $normalized;
        }

        return '/images/placeholder-fish.jpg';
    }
}

if (!function_exists('bv_cart_page_item_qty')) {
    function bv_cart_page_item_qty(array $item): int
    {
        foreach (['quantity', 'qty'] as $field) {
            if (isset($item[$field]) && is_numeric($item[$field])) {
                return max(1, (int) $item[$field]);
            }
        }

        return 1;
    }
}

if (!function_exists('bv_cart_page_item_price')) {
    function bv_cart_page_item_price(array $item): float
    {
        foreach (['offer_price', 'unit_price', 'price', 'item_price', 'final_price'] as $field) {
            if (isset($item[$field]) && $item[$field] !== '' && $item[$field] !== null && is_numeric($item[$field])) {
                return round((float) $item[$field], 2);
            }
        }

        return 0.0;
    }
}

if (!function_exists('bv_cart_page_item_currency')) {
    function bv_cart_page_item_currency(array $item): string
    {
        foreach (['currency', 'item_currency'] as $field) {
            $value = strtoupper(trim((string) ($item[$field] ?? '')));
            if ($value !== '') {
                return $value;
            }
        }

        return 'USD';
    }
}

if (!function_exists('bv_cart_page_item_line_total')) {
    function bv_cart_page_item_line_total(array $item): float
    {
        foreach (['line_total', 'total', 'subtotal'] as $field) {
            if (isset($item[$field]) && $item[$field] !== '' && $item[$field] !== null && is_numeric($item[$field])) {
                return round((float) $item[$field], 2);
            }
        }

        return round(bv_cart_page_item_price($item) * bv_cart_page_item_qty($item), 2);
    }
}

if (!function_exists('bv_cart_page_item_key')) {
    function bv_cart_page_item_key(array $item, $fallbackIndex): string
    {
        foreach (['cart_key', 'key', 'row_id', 'id'] as $field) {
            $value = (string) ($item[$field] ?? '');
            if ($value !== '') {
                return $value;
            }
        }

        return 'row_' . $fallbackIndex;
    }
}

if (!function_exists('bv_cart_page_get_items')) {
    function bv_cart_page_get_items(): array
    {
        $items = [];

        $functionCandidates = [
            'btv_cart_items',
            'btv_cart_get_items',
            'bv_cart_get_items',
            'cart_get_items',
        ];

        foreach ($functionCandidates as $fn) {
            if (function_exists($fn)) {
                try {
                    $result = $fn();
                    if (is_array($result)) {
                        $items = $result;
                        break;
                    }
                } catch (Throwable $e) {
                    // ignore and continue
                }
            }
        }

        if (!$items) {
            $sessionCandidates = [
                $_SESSION['cart_items'] ?? null,
                $_SESSION['cart'] ?? null,
                $_SESSION['shopping_cart'] ?? null,
            ];

            foreach ($sessionCandidates as $candidate) {
                if (is_array($candidate) && !empty($candidate)) {
                    $items = $candidate;
                    break;
                }
            }
        }

        if (!$items) {
            return [];
        }

        $normalized = [];
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }

            $normalized[] = [
                '__raw' => $item,
                'cart_key' => bv_cart_page_item_key($item, $index),
                'listing_id' => (int) ($item['listing_id'] ?? $item['id'] ?? 0),
                'title' => bv_cart_page_item_title($item),
                'image' => bv_cart_fetch_listing_image((int) ($item['listing_id'] ?? 0)),
                'url' => bv_cart_page_listing_url($item),
                'qty' => bv_cart_page_item_qty($item),
                'price' => bv_cart_page_item_price($item),
                'currency' => bv_cart_page_item_currency($item),
                'line_total' => bv_cart_page_item_line_total($item),
                'source' => (string) ($item['checkout_source'] ?? $item['source'] ?? ''),
                'offer_id' => (int) ($item['offer_id'] ?? 0),
            ];
        }

        return $normalized;
    }
}

if (!function_exists('bv_cart_fetch_listing_image')) {
    function bv_cart_fetch_listing_image(int $listingId): string
    {
        if ($listingId <= 0) {
            return '/images/placeholder-fish.jpg';
        }

        $pdo = $GLOBALS['pdo'] ?? null;
        if (!$pdo instanceof PDO) {
            return '/images/placeholder-fish.jpg';
        }

        try {
            $stmt = $pdo->prepare("SELECT cover_image FROM listings WHERE id = ? LIMIT 1");
            $stmt->execute([$listingId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row && !empty($row['cover_image'])) {
                $img = str_replace('\\', '/', $row['cover_image']);
                return '/' . ltrim($img, '/');
            }
        } catch (Throwable $e) {
            // ignore
        }

        return '/images/placeholder-fish.jpg';
    }
}

$flash = bv_cart_page_flash_get();
$flashType = strtolower(trim((string) ($flash['type'] ?? '')));
$flashMessage = trim((string) ($flash['message'] ?? ''));

$items = bv_cart_page_get_items();

$subtotal = 0.0;
$currency = 'USD';
foreach ($items as $item) {
    $subtotal += (float) ($item['line_total'] ?? 0);
    if (!empty($item['currency'])) {
        $currency = (string) $item['currency'];
    }
}

$memberDashboardUrl = bv_cart_page_member_dashboard_url();
$continueUrl = bv_cart_page_continue_url();
$checkoutUrl = bv_cart_page_checkout_url();
$csrfToken = bv_cart_page_csrf_token();

$pageTitle = 'Your Cart';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= bv_cart_page_h($pageTitle); ?></title>
    <style>
        :root{
            --bg:#06110c;
            --bg2:#0b1712;
            --panel:#ffffff;
            --ink:#0f172a;
            --muted:#64748b;
            --line:#e5e7eb;
            --brand:#253726;
            --brand2:#d7bc6b;
            --danger:#b91c1c;
            --success:#166534;
            --shadow:0 24px 70px rgba(0,0,0,.18);
            --radius:22px;
        }
        *{box-sizing:border-box}
        body{
            margin:0;
            font-family:Inter,Arial,sans-serif;
            background:linear-gradient(180deg,var(--bg) 0%, #04100b 100%);
            color:var(--ink);
        }
        .wrap{
            width:min(1200px,calc(100% - 28px));
            margin:0 auto;
            padding:24px 0 42px;
        }
        .topbar{
            display:flex;
            justify-content:space-between;
            align-items:center;
            gap:12px;
            margin-bottom:18px;
            color:#fff;
            flex-wrap:wrap;
        }
        .crumbs{
            color:rgba(255,255,255,.82);
            font-size:14px;
        }
        .crumbs a{color:#fff;text-decoration:none}
        .top-actions{
            display:flex;
            gap:10px;
            flex-wrap:wrap;
        }
        .btn,
        .btn-soft,
        .btn-outline,
        .btn-danger{
            display:inline-flex;
            align-items:center;
            justify-content:center;
            min-height:46px;
            padding:0 18px;
            border-radius:14px;
            text-decoration:none;
            font-weight:900;
            border:none;
            cursor:pointer;
        }
        .btn{
            background:var(--brand);
            color:#fff;
        }
        .btn-soft{
            background:#fff;
            color:var(--brand);
        }
        .btn-outline{
            background:transparent;
            color:#fff;
            border:1px solid rgba(255,255,255,.26);
        }
        .btn-danger{
            background:#fff1f2;
            color:var(--danger);
            border:1px solid #fecdd3;
        }
        .hero{
            background:linear-gradient(180deg,rgba(255,255,255,.97),rgba(255,255,255,.93));
            border-radius:28px;
            padding:26px;
            box-shadow:var(--shadow);
            margin-bottom:18px;
        }
        .eyebrow{
            display:inline-flex;
            align-items:center;
            gap:8px;
            font-size:12px;
            font-weight:900;
            letter-spacing:.08em;
            text-transform:uppercase;
            color:#7c5c16;
            background:#fff6db;
            border:1px solid #f1df9a;
            border-radius:999px;
            padding:8px 12px;
        }
        h1{
    margin:14px 0 8px;
    font-size:38px;
    line-height:1.05;
    color:#0f172a;
    font-weight:900;
    letter-spacing:-0.02em;
}
        .hero p{
            margin:0;
            color:var(--muted);
            line-height:1.8;
            max-width:820px;
        }
        .alert{
            margin:0 0 18px;
            padding:14px 16px;
            border-radius:16px;
            font-weight:700;
        }
        .alert.success{
            background:#ecfdf3;
            color:var(--success);
            border:1px solid #bbf7d0;
        }
        .alert.error{
            background:#fef2f2;
            color:var(--danger);
            border:1px solid #fecaca;
        }
        .layout{
            display:grid;
            grid-template-columns:minmax(0,1.6fr) minmax(320px,.9fr);
            gap:18px;
            align-items:start;
        }
        .panel{
            background:var(--panel);
            border-radius:var(--radius);
            box-shadow:var(--shadow);
            overflow:hidden;
        }
        .panel-head{
            padding:18px 22px;
            border-bottom:1px solid var(--line);
            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:10px;
            flex-wrap:wrap;
        }
        .panel-head h2{
            margin:0;
            font-size:22px;
        }
        .panel-head .sub{
            color:var(--muted);
            font-size:14px;
        }
        .cart-list{
            padding:0;
            margin:0;
            list-style:none;
        }
        .cart-row{
            display:grid;
            grid-template-columns:108px minmax(0,1fr) 240px;
            gap:18px;
            padding:20px 22px;
            border-bottom:1px solid var(--line);
        }
        .cart-row:last-child{border-bottom:none}
        .thumb{
            width:108px;
            height:108px;
            border-radius:18px;
            overflow:hidden;
            background:#f8fafc;
            border:1px solid #e2e8f0;
        }
        .thumb img{
            width:100%;
            height:100%;
            object-fit:cover;
            display:block;
        }
        .item-title{
            margin:0 0 8px;
            font-size:20px;
            line-height:1.25;
        }
        .item-title a{
            color:var(--ink);
            text-decoration:none;
        }
        .meta{
            display:flex;
            gap:10px;
            flex-wrap:wrap;
            margin-bottom:10px;
        }
        .pill{
            display:inline-flex;
            align-items:center;
            min-height:30px;
            padding:0 10px;
            border-radius:999px;
            font-size:12px;
            font-weight:800;
            background:#f8fafc;
            color:#334155;
            border:1px solid #e2e8f0;
        }
        .price-line{
            color:var(--muted);
            font-size:14px;
            line-height:1.7;
        }
        .price-strong{
            color:var(--ink);
            font-weight:900;
        }
        .qty-box{
            display:flex;
            flex-direction:column;
            gap:10px;
            align-items:stretch;
        }
        .qty-form{
            display:flex;
            flex-direction:column;
            gap:10px;
        }
        .qty-label{
            font-size:13px;
            font-weight:800;
            color:#475569;
        }
        .qty-control{
            display:grid;
            grid-template-columns:46px minmax(80px,1fr) 46px;
            gap:8px;
            align-items:center;
        }
        .qty-btn{
            min-height:46px;
            border-radius:14px;
            border:1px solid #dbe1e7;
            background:#fff;
            color:#0f172a;
            font-size:22px;
            font-weight:900;
            cursor:pointer;
        }
        .qty-input{
            width:100%;
            min-height:46px;
            border-radius:14px;
            border:1px solid #dbe1e7;
            background:#fff;
            text-align:center;
            font-size:18px;
            font-weight:900;
            color:#0f172a;
            padding:0 12px;
            appearance:textfield;
            -moz-appearance:textfield;
        }
        .qty-input::-webkit-outer-spin-button,
        .qty-input::-webkit-inner-spin-button{
            -webkit-appearance:none;
            margin:0;
        }
        .line-total{
            font-size:18px;
            font-weight:900;
            color:#0f172a;
            text-align:right;
        }
        .mini-actions{
            display:flex;
            gap:8px;
            justify-content:flex-end;
            flex-wrap:wrap;
        }
        .summary-body{
            padding:20px 22px 22px;
        }
        .sum-row{
            display:flex;
            justify-content:space-between;
            gap:12px;
            padding:10px 0;
            border-bottom:1px dashed #e5e7eb;
            color:#334155;
        }
        .sum-row:last-of-type{
            border-bottom:none;
        }
        .grand{
            font-size:24px;
            font-weight:900;
            color:#0f172a;
        }
        .summary-note{
            margin:12px 0 0;
            color:var(--muted);
            line-height:1.7;
            font-size:14px;
        }
        .summary-actions{
            display:grid;
            gap:10px;
            margin-top:18px;
        }
        .empty{
            padding:34px 22px;
        }
        .empty h2{
            margin:0 0 10px;
            font-size:28px;
        }
        .empty p{
            margin:0 0 18px;
            color:var(--muted);
            line-height:1.8;
            max-width:620px;
        }
        @media (max-width: 980px){
            .layout{
                grid-template-columns:1fr;
            }
            .cart-row{
                grid-template-columns:84px minmax(0,1fr);
            }
            .qty-box{
                grid-column:1 / -1;
            }
            .line-total,
            .mini-actions{
                text-align:left;
                justify-content:flex-start;
            }
        }
        @media (max-width: 640px){
            .wrap{
                width:min(100%,calc(100% - 20px));
                padding-top:18px;
            }
            h1{font-size:30px}
            .hero{padding:22px}
            .cart-row{
                padding:18px;
                gap:14px;
            }
            .thumb{
                width:84px;
                height:84px;
                border-radius:16px;
            }
            .qty-control{
                grid-template-columns:42px minmax(70px,1fr) 42px;
            }
            .panel-head,
            .summary-body{
                padding-left:18px;
                padding-right:18px;
            }
        }
    </style>
</head>
<body>
    <div class="wrap">
        <div class="topbar">
            <div class="crumbs">
                <a href="/">Home</a>
                <span> / </span>
                <a href="<?= bv_cart_page_h($memberDashboardUrl); ?>">Member Dashboard</a>
                <span> / </span>
                <span>Cart</span>
            </div>

            <div class="top-actions">
                <a class="btn-outline" href="<?= bv_cart_page_h($memberDashboardUrl); ?>">Back to Member Dashboard</a>
                <a class="btn-soft" href="<?= bv_cart_page_h($continueUrl); ?>">Continue Shopping</a>
            </div>
        </div>

        <section class="hero">
            <div class="eyebrow">Cart</div>
            <h1>Your Cart</h1>
    
        </section>

        <?php if ($flashMessage !== ''): ?>
            <div class="alert <?= $flashType === 'success' ? 'success' : 'error'; ?>">
                <?= bv_cart_page_h($flashMessage); ?>
            </div>
        <?php endif; ?>

        <?php if (empty($items)): ?>
            <div class="panel empty">
                <h2>Your cart is empty</h2>
                <p>
                    ยังไม่มีสินค้าหรือปลาที่ถูกใส่ไว้ในตะกร้า
                    กลับไปเลือกปลาเพิ่มก่อน แล้วค่อยกลับมาปิดดีลตรงนี้ได้เลยครับ
                </p>
                <div class="top-actions">
                    <a class="btn" href="<?= bv_cart_page_h($continueUrl); ?>">Browse Listings</a>
                    <a class="btn-soft" href="<?= bv_cart_page_h($memberDashboardUrl); ?>">Back to Member Dashboard</a>
                </div>
            </div>
        <?php else: ?>
            <div class="layout">
                <section class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>Cart Items</h2>
                            <div class="sub"><?= count($items); ?> item(s) in your cart</div>
                        </div>
                    </div>

                    <ul class="cart-list">
                        <?php foreach ($items as $index => $item): ?>
                            <?php
                            $cartKey = (string) ($item['cart_key'] ?? ('row_' . $index));
                            $listingId = (int) ($item['listing_id'] ?? 0);
                            $qty = max(1, (int) ($item['qty'] ?? 1));
                            $price = (float) ($item['price'] ?? 0);
                            $lineTotal = (float) ($item['line_total'] ?? ($price * $qty));
                            $itemCurrency = (string) ($item['currency'] ?? $currency);
                            ?>
                            <li class="cart-row">
                                <div class="thumb">
                                    <a href="<?= bv_cart_page_h((string) ($item['url'] ?? '/listings.php')); ?>">
                                        <img
    src="<?= bv_cart_page_h((string) ($item['image'] ?? '/images/placeholder-fish.jpg')); ?>"
    alt="<?= bv_cart_page_h((string) ($item['title'] ?? 'Cart item')); ?>"
    onerror="this.style.border='2px solid red'; this.title=this.src;"
>
                                    </a>
                                </div>

                                <div>
                                    <h3 class="item-title">
                                        <a href="<?= bv_cart_page_h((string) ($item['url'] ?? '/listings.php')); ?>">
                                            <?= bv_cart_page_h((string) ($item['title'] ?? 'Untitled Item')); ?>
                                        </a>
                                    </h3>

                                    <div class="meta">
                                        <span class="pill">Listing #<?= $listingId > 0 ? $listingId : '-'; ?></span>
                                        <?php if (!empty($item['source']) && strtolower((string) $item['source']) === 'offer'): ?>
                                            <span class="pill">Offer Checkout</span>
                                        <?php endif; ?>
                                        <?php if (!empty($item['offer_id'])): ?>
                                            <span class="pill">Offer #<?= (int) $item['offer_id']; ?></span>
                                        <?php endif; ?>
                                    </div>

                                    <div class="price-line">
                                        Unit Price:
                                        <span class="price-strong"><?= bv_cart_page_h(bv_cart_page_money($price, $itemCurrency)); ?></span>
                                    </div>
                                </div>

                                <div class="qty-box">
                                    <form class="qty-form" method="post" action="/cart_update.php">
                                        <input type="hidden" name="csrf_token" value="<?= bv_cart_page_h($csrfToken); ?>">
                                        <input type="hidden" name="cart_key" value="<?= bv_cart_page_h($cartKey); ?>">
                                        <input type="hidden" name="key" value="<?= bv_cart_page_h($cartKey); ?>">
                                        <input type="hidden" name="row_id" value="<?= bv_cart_page_h($cartKey); ?>">
                                        <input type="hidden" name="listing_id" value="<?= $listingId; ?>">
                                        <input type="hidden" name="redirect" value="/cart.php">

                                        <label class="qty-label" for="qty_<?= $index; ?>">Qty</label>

                                        <div class="qty-control" data-qty-control>
                                            <button type="button" class="qty-btn" data-step="-1" aria-label="Decrease quantity">−</button>
                                            <input
                                                class="qty-input"
                                                id="qty_<?= $index; ?>"
                                                type="number"
                                                name="quantity"
                                                value="<?= $qty; ?>"
                                                min="1"
                                                step="1"
                                                inputmode="numeric"
                                                autocomplete="off"
                                                required
                                            >
                                            <button type="button" class="qty-btn" data-step="1" aria-label="Increase quantity">+</button>
                                        </div>

                                        <input type="hidden" name="qty" value="<?= $qty; ?>" data-mirror-qty>
                                        <input type="hidden" name="quantities[<?= bv_cart_page_h($cartKey); ?>]" value="<?= $qty; ?>" data-mirror-array>

                                        <div class="line-total">
                                            <?= bv_cart_page_h(bv_cart_page_money($lineTotal, $itemCurrency)); ?>
                                        </div>

                                        <div class="mini-actions">
                                            <button class="btn" type="submit">Update Qty</button>
                                    </form>

                                    <form method="post" action="/cart_remove.php" style="margin:0;">
                                        <input type="hidden" name="csrf_token" value="<?= bv_cart_page_h($csrfToken); ?>">
                                        <input type="hidden" name="cart_key" value="<?= bv_cart_page_h($cartKey); ?>">
                                        <input type="hidden" name="key" value="<?= bv_cart_page_h($cartKey); ?>">
                                        <input type="hidden" name="row_id" value="<?= bv_cart_page_h($cartKey); ?>">
                                        <input type="hidden" name="listing_id" value="<?= $listingId; ?>">
                                        <input type="hidden" name="redirect" value="/cart.php">
                                        <button class="btn-danger" type="submit">Remove</button>
                                    </form>
                                        </div>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>

                <aside class="panel">
                    <div class="panel-head">
                        <div>
                            <h2>Order Summary</h2>
                            <div class="sub">Ready when you are</div>
                        </div>
                    </div>

                    <div class="summary-body">
                        <div class="sum-row">
                            <span>Items</span>
                            <strong><?= count($items); ?></strong>
                        </div>

                        <div class="sum-row">
                            <span>Subtotal</span>
                            <strong><?= bv_cart_page_h(bv_cart_page_money($subtotal, $currency)); ?></strong>
                        </div>

                        <div class="sum-row">
                            <span>Total</span>
                            <strong class="grand"><?= bv_cart_page_h(bv_cart_page_money($subtotal, $currency)); ?></strong>
                        </div>

 

                        <div class="summary-actions">
                            <a class="btn" href="<?= bv_cart_page_h($checkoutUrl); ?>">Proceed to Checkout</a>
                            <a class="btn-soft" href="<?= bv_cart_page_h($continueUrl); ?>">Continue Shopping</a>
                            <a class="btn-outline" style="color:#0f172a;border-color:#dbe1e7;" href="<?= bv_cart_page_h($memberDashboardUrl); ?>">Back to Member Dashboard</a>
                        </div>
                    </div>
                </aside>
            </div>
        <?php endif; ?>
    </div>

    <script>
    (function () {
        var controls = document.querySelectorAll('[data-qty-control]');

        controls.forEach(function (control) {
            var form = control.closest('form');
            if (!form) return;

            var input = control.querySelector('.qty-input');
            var mirrorQty = form.querySelector('[data-mirror-qty]');
            var mirrorArray = form.querySelector('[data-mirror-array]');

            function syncValue() {
                var value = parseInt(input.value || '1', 10);
                if (!Number.isFinite(value) || value < 1) value = 1;
                input.value = value;
                if (mirrorQty) mirrorQty.value = value;
                if (mirrorArray) mirrorArray.value = value;
            }

            syncValue();

            control.querySelectorAll('[data-step]').forEach(function (button) {
                button.addEventListener('click', function () {
                    var step = parseInt(button.getAttribute('data-step') || '0', 10);
                    var current = parseInt(input.value || '1', 10);
                    if (!Number.isFinite(current) || current < 1) current = 1;
                    current += step;
                    if (current < 1) current = 1;
                    input.value = current;
                    syncValue();
                });
            });

            input.addEventListener('input', syncValue);
            form.addEventListener('submit', syncValue);
        });
    })();
    </script>
</body>
</html>