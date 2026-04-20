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
    $root . '/includes/listing_offers.php',
    $root . '/includes/seller_discount.php',
];

foreach ($includeCandidates as $file) {
    if (is_file($file)) {
        require_once $file;
    }
}

if (!function_exists('bv_cart_add_h')) {
    function bv_cart_add_h($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('bv_cart_add_redirect')) {
    function bv_cart_add_redirect(string $url): void
    {
        header('Location: ' . $url);
        exit;
    }
}

if (!function_exists('bv_cart_add_build_url')) {
    function bv_cart_add_build_url(string $path, array $params = []): string
    {
        $clean = [];
        foreach ($params as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $clean[$key] = $value;
        }

        if (!$clean) {
            return $path;
        }

        return $path . (strpos($path, '?') === false ? '?' : '&') . http_build_query($clean);
    }
}

if (!function_exists('bv_cart_add_safe_redirect_target')) {
    function bv_cart_add_safe_redirect_target(?string $target, string $fallback = '/cart.php'): string
    {
        $target = trim((string) $target);
        if ($target === '') {
            return $fallback;
        }

        if (preg_match('~^https?://~i', $target)) {
            return $fallback;
        }

        if (stripos($target, 'javascript:') === 0) {
            return $fallback;
        }

        if (strpos($target, "\n") !== false || strpos($target, "\r") !== false) {
            return $fallback;
        }

        if ($target[0] !== '/') {
            $target = '/' . ltrim($target, '/');
        }

        return $target;
    }
}

if (!function_exists('bv_cart_add_set_flash')) {
    function bv_cart_add_set_flash(string $type, string $message): void
    {
        if (function_exists('btv_cart_flash_set')) {
            btv_cart_flash_set($type, $message);
            return;
        }

        $_SESSION['cart_flash'] = [
            'type' => $type,
            'message' => $message,
        ];
    }
}

if (!function_exists('bv_cart_add_csrf_ok')) {
    function bv_cart_add_csrf_ok(?string $token): bool
    {
        $token = (string) $token;
        if ($token === '') {
            return false;
        }

        if (function_exists('btv_cart_verify_csrf')) {
            return (bool) btv_cart_verify_csrf($token);
        }

        $sessionToken = (string) ($_SESSION['csrf_token'] ?? '');
        if ($sessionToken === '') {
            return false;
        }

        return hash_equals($sessionToken, $token);
    }
}

if (!function_exists('bv_cart_add_db')) {
    function bv_cart_add_db(): ?PDO
    {
        $candidates = [
            $GLOBALS['pdo'] ?? null,
            $GLOBALS['PDO'] ?? null,
            $GLOBALS['db'] ?? null,
            $GLOBALS['conn'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if ($candidate instanceof PDO) {
                return $candidate;
            }
        }

        return null;
    }
}

if (!function_exists('bv_cart_add_table_exists')) {
    function bv_cart_add_table_exists(PDO $pdo, string $table): bool
    {
        try {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
            $stmt->execute([$table]);
            return (int) $stmt->fetchColumn() > 0;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('bv_cart_add_columns')) {
    function bv_cart_add_columns(PDO $pdo, string $table): array
    {
        static $cache = [];

        if (isset($cache[$table])) {
            return $cache[$table];
        }

        $cols = [];
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if (!empty($row['Field'])) {
                    $cols[(string) $row['Field']] = true;
                }
            }
        } catch (Throwable $e) {
            // ignore
        }

        $cache[$table] = $cols;
        return $cols;
    }
}

if (!function_exists('bv_cart_add_has_col')) {
    function bv_cart_add_has_col(PDO $pdo, string $table, string $column): bool
    {
        $cols = bv_cart_add_columns($pdo, $table);
        return isset($cols[$column]);
    }
}

if (!function_exists('bv_cart_add_listing_row')) {
    function bv_cart_add_listing_row(int $listingId): ?array
    {
        if ($listingId <= 0) {
            return null;
        }

        $pdo = bv_cart_add_db();
        if (!$pdo) {
            return null;
        }

        if (!bv_cart_add_table_exists($pdo, 'listings')) {
            return null;
        }

        $statusClause = '';
        if (bv_cart_add_has_col($pdo, 'listings', 'status')) {
            $statusClause = " AND status IN ('active','available','published','reserved','sold','hidden','pending')";
        }

        try {
            $stmt = $pdo->prepare("SELECT * FROM listings WHERE id = ?{$statusClause} LIMIT 1");
            $stmt->execute([$listingId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('bv_cart_add_listing_title')) {
    function bv_cart_add_listing_title(array $row): string
    {
        foreach (['title', 'name'] as $field) {
            $value = trim((string) ($row[$field] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return 'Untitled Fish';
    }
}

if (!function_exists('bv_cart_add_listing_image')) {
    function bv_cart_add_listing_image(array $row): string
    {
        foreach (['cover_image', 'image', 'image_path', 'image_url'] as $field) {
            $value = trim((string) ($row[$field] ?? ''));
            if ($value !== '') {
                if (preg_match('~^https?://~i', $value)) {
                    return $value;
                }
                return '/' . ltrim(str_replace('\\', '/', $value), '/');
            }
        }

        return '/images/placeholder-fish.jpg';
    }
}

if (!function_exists('bv_cart_add_listing_slug')) {
    function bv_cart_add_listing_slug(array $row): string
    {
        return trim((string) ($row['slug'] ?? ''));
    }
}

if (!function_exists('bv_cart_add_listing_price')) {
    function bv_cart_add_listing_price(array $row): float
    {
        foreach (['final_price', 'price'] as $field) {
            if (isset($row[$field]) && $row[$field] !== '' && $row[$field] !== null && is_numeric($row[$field])) {
                return round((float) $row[$field], 2);
            }
        }

        return 0.0;
    }
}

if (!function_exists('bv_cart_add_listing_currency')) {
    function bv_cart_add_listing_currency(array $row): string
    {
        $currency = strtoupper(trim((string) ($row['currency'] ?? 'USD')));
        return $currency !== '' ? $currency : 'USD';
    }
}

if (!function_exists('bv_cart_add_stock_info')) {
    function bv_cart_add_stock_info(array $row): array
    {
        $total = 1;
        foreach (['stock_total', 'stock', 'quantity', 'qty'] as $field) {
            if (isset($row[$field]) && $row[$field] !== '' && $row[$field] !== null) {
                $total = max(0, (int) $row[$field]);
                break;
            }
        }

        $sold = 0;
        foreach (['stock_sold', 'sold_qty', 'qty_sold'] as $field) {
            if (isset($row[$field]) && $row[$field] !== '' && $row[$field] !== null) {
                $sold = max(0, (int) $row[$field]);
                break;
            }
        }

        $available = null;
        foreach (['stock_available', 'available_qty', 'qty_available'] as $field) {
            if (isset($row[$field]) && $row[$field] !== '' && $row[$field] !== null) {
                $available = max(0, (int) $row[$field]);
                break;
            }
        }

        $saleStatus = strtolower(trim((string) ($row['sale_status'] ?? '')));
        $status = strtolower(trim((string) ($row['status'] ?? '')));

        if ($available === null) {
            if (in_array($saleStatus, ['sold'], true) || in_array($status, ['sold'], true)) {
                $available = 0;
            } else {
                $available = max(0, $total - $sold);
            }
        }

        return [
            'total' => $total,
            'sold' => $sold,
            'available' => $available,
            'sale_status' => $saleStatus,
            'status' => $status,
        ];
    }
}

if (!function_exists('bv_cart_add_normalize_qty')) {
    function bv_cart_add_normalize_qty($value): int
    {
        if (!is_numeric($value)) {
            return 1;
        }

        $qty = (int) $value;
        return $qty > 0 ? $qty : 1;
    }
}

if (!function_exists('bv_cart_add_get_offer_context_from_session')) {
    function bv_cart_add_get_offer_context_from_session(int $listingId = 0, int $offerId = 0): ?array
    {
        $candidates = [];

        if (!empty($_SESSION['offer_cart_context']) && is_array($_SESSION['offer_cart_context'])) {
            $candidates[] = $_SESSION['offer_cart_context'];
        }

        if ($listingId > 0 && !empty($_SESSION['offer_cart_context_by_listing'][$listingId]) && is_array($_SESSION['offer_cart_context_by_listing'][$listingId])) {
            $candidates[] = $_SESSION['offer_cart_context_by_listing'][$listingId];
        }

        if ($offerId > 0 && !empty($_SESSION['offer_cart_context_by_offer'][$offerId]) && is_array($_SESSION['offer_cart_context_by_offer'][$offerId])) {
            $candidates[] = $_SESSION['offer_cart_context_by_offer'][$offerId];
        }

        foreach ($candidates as $ctx) {
            if (!is_array($ctx)) {
                continue;
            }

            $ctxListingId = (int) ($ctx['listing_id'] ?? 0);
            $ctxOfferId = (int) ($ctx['offer_id'] ?? 0);

            if ($listingId > 0 && $ctxListingId > 0 && $ctxListingId !== $listingId) {
                continue;
            }

            if ($offerId > 0 && $ctxOfferId > 0 && $ctxOfferId !== $offerId) {
                continue;
            }

            return $ctx;
        }

        return null;
    }
}

if (!function_exists('bv_cart_add_validate_offer_context')) {
    function bv_cart_add_validate_offer_context(int $listingId, int $offerId, string $offerToken): ?array
    {
        $sessionCtx = bv_cart_add_get_offer_context_from_session($listingId, $offerId);

        if ($sessionCtx) {
            $ctxToken = trim((string) ($sessionCtx['offer_token'] ?? ''));
            if ($offerToken === '' || $ctxToken === '' || hash_equals($ctxToken, $offerToken)) {
                return $sessionCtx;
            }
        }

        if (
            function_exists('bv_offer_validate_checkout_token') &&
            $offerToken !== ''
        ) {
            try {
                $currentUserId = function_exists('bv_offer_current_user_id') ? (int) bv_offer_current_user_id() : 0;
                $tokenRow = bv_offer_validate_checkout_token($offerToken, $currentUserId);
                if (is_array($tokenRow)) {
                    return [
                        'offer_id' => (int) ($tokenRow['offer_id'] ?? $offerId),
                        'offer_token_id' => (int) ($tokenRow['id'] ?? 0),
                        'offer_token' => (string) ($tokenRow['token'] ?? $offerToken),
                        'listing_id' => (int) ($tokenRow['listing_id'] ?? $listingId),
                        'buyer_user_id' => (int) ($tokenRow['buyer_user_id'] ?? 0),
                        'seller_user_id' => (int) ($tokenRow['seller_user_id'] ?? 0),
                        'agreed_price' => round((float) ($tokenRow['agreed_price'] ?? 0), 2),
                        'currency' => strtoupper(trim((string) ($tokenRow['currency'] ?? 'USD'))),
                        'expires_at' => (string) ($tokenRow['expires_at'] ?? ''),
                        'source' => 'offer',
                    ];
                }
            } catch (Throwable $e) {
                return null;
            }
        }

        return null;
    }
}

if (!function_exists('bv_cart_add_cart_items')) {
    function bv_cart_add_cart_items(): array
    {
        foreach (['btv_cart_items', 'btv_cart_get_items', 'bv_cart_get_items', 'cart_get_items'] as $fn) {
            if (function_exists($fn)) {
                try {
                    $items = $fn();
                    if (is_array($items)) {
                        return $items;
                    }
                } catch (Throwable $e) {
                    // ignore
                }
            }
        }

        $sessionCandidates = [
            $_SESSION['cart_items'] ?? null,
            $_SESSION['cart'] ?? null,
            $_SESSION['shopping_cart'] ?? null,
        ];

        foreach ($sessionCandidates as $candidate) {
            if (is_array($candidate)) {
                return $candidate;
            }
        }

        return [];
    }
}

if (!function_exists('bv_cart_add_cart_store')) {
    function bv_cart_add_cart_store(array $items): void
    {
        if (function_exists('btv_cart_set_items')) {
            btv_cart_set_items($items);
            return;
        }

        if (isset($_SESSION['cart_items']) && is_array($_SESSION['cart_items'])) {
            $_SESSION['cart_items'] = $items;
            return;
        }

        if (isset($_SESSION['cart']) && is_array($_SESSION['cart'])) {
            $_SESSION['cart'] = $items;
            return;
        }

        $_SESSION['cart_items'] = $items;
    }
}

if (!function_exists('bv_cart_add_find_existing_index')) {
    function bv_cart_add_find_existing_index(array $items, int $listingId, string $source = '', int $offerId = 0): ?int
    {
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }

            $itemListingId = (int) ($item['listing_id'] ?? $item['id'] ?? 0);
            $itemSource = strtolower(trim((string) ($item['checkout_source'] ?? $item['source'] ?? '')));
            $itemOfferId = (int) ($item['offer_id'] ?? 0);

            if ($itemListingId !== $listingId) {
                continue;
            }

            if ($source === 'offer') {
                if ($itemSource === 'offer' && $itemOfferId === $offerId) {
                    return (int) $index;
                }
                continue;
            }

            if ($itemSource !== 'offer') {
                return (int) $index;
            }
        }

        return null;
    }
}

if (!function_exists('bv_cart_add_make_key')) {
    function bv_cart_add_make_key(int $listingId, string $source = '', int $offerId = 0): string
    {
        if ($source === 'offer' && $offerId > 0) {
            return 'offer_' . $offerId . '_' . $listingId;
        }

        return 'listing_' . $listingId;
    }
}

$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$redirect = bv_cart_add_safe_redirect_target($_POST['redirect'] ?? $_GET['redirect'] ?? '/cart.php', '/cart.php');

if ($requestMethod !== 'POST') {
    bv_cart_add_set_flash('error', 'Invalid request method.');
    bv_cart_add_redirect($redirect);
}

$csrfToken = (string) ($_POST['csrf_token'] ?? '');
if (!bv_cart_add_csrf_ok($csrfToken)) {
    bv_cart_add_set_flash('error', 'Security token mismatch. Please refresh the page and try again.');
    bv_cart_add_redirect($redirect);
}

$listingId = isset($_POST['listing_id']) && is_numeric($_POST['listing_id']) ? (int) $_POST['listing_id'] : 0;
$quantity = bv_cart_add_normalize_qty($_POST['quantity'] ?? $_POST['qty'] ?? 1);
$checkoutSource = strtolower(trim((string) ($_POST['checkout_source'] ?? '')));
$offerId = isset($_POST['offer_id']) && is_numeric($_POST['offer_id']) ? (int) $_POST['offer_id'] : 0;
$offerToken = trim((string) ($_POST['offer_token'] ?? ''));

if ($listingId <= 0) {
    bv_cart_add_set_flash('error', 'Invalid listing.');
    bv_cart_add_redirect($redirect);
}

$listing = bv_cart_add_listing_row($listingId);
if (!$listing) {
    bv_cart_add_set_flash('error', 'Listing not found.');
    bv_cart_add_redirect($redirect);
}

if (function_exists('seller_discount_apply_to_listing')) {
    $pdo = bv_cart_add_db();

    try {
        if ($pdo instanceof PDO) {
            $discountedListing = seller_discount_apply_to_listing($pdo, $listing);
        } else {
            $discountedListing = seller_discount_apply_to_listing($listing);
        }

        if (is_array($discountedListing)) {
            $listing = $discountedListing;
        }
    } catch (Throwable $e) {
        if ($pdo instanceof PDO) {
            try {
                $discountedListing = seller_discount_apply_to_listing($listing, $pdo);
                if (is_array($discountedListing)) {
                    $listing = $discountedListing;
                }
            } catch (Throwable $e2) {
                // ignore and keep original listing data
            }
        }
    }
}

$stock = bv_cart_add_stock_info($listing);
$availableQty = (int) ($stock['available'] ?? 0);
$isOfferFlow = ($checkoutSource === 'offer');

$offerContext = null;
if ($isOfferFlow) {
    $offerContext = bv_cart_add_validate_offer_context($listingId, $offerId, $offerToken);
    if (!$offerContext) {
        bv_cart_add_set_flash('error', 'Offer checkout context is invalid or expired.');
        bv_cart_add_redirect($redirect);
    }

    $contextListingId = (int) ($offerContext['listing_id'] ?? 0);
    if ($contextListingId > 0 && $contextListingId !== $listingId) {
        bv_cart_add_set_flash('error', 'Offer listing mismatch.');
        bv_cart_add_redirect($redirect);
    }
}

if (!$isOfferFlow) {
    if ($availableQty > 0 && $quantity > $availableQty) {
        $quantity = $availableQty;
    }

    if ($availableQty <= 0) {
        bv_cart_add_set_flash('error', 'This item is currently unavailable.');
        bv_cart_add_redirect($redirect);
    }
} else {
    if ($quantity < 1) {
        $quantity = 1;
    }
}

$items = bv_cart_add_cart_items();
$existingIndex = bv_cart_add_find_existing_index($items, $listingId, $isOfferFlow ? 'offer' : '', $offerId);

$itemPrice = $isOfferFlow
    ? round((float) ($offerContext['agreed_price'] ?? 0), 2)
    : bv_cart_add_listing_price($listing);

$itemCurrency = $isOfferFlow
    ? strtoupper(trim((string) (($offerContext['currency'] ?? '') ?: bv_cart_add_listing_currency($listing))))
    : bv_cart_add_listing_currency($listing);

if ($itemCurrency === '') {
    $itemCurrency = 'USD';
}

if ($itemPrice <= 0) {
    bv_cart_add_set_flash('error', 'Invalid item price.');
    bv_cart_add_redirect($redirect);
}

if ($isOfferFlow && $quantity > 1) {
    $quantity = 1;
}

if ($existingIndex !== null && isset($items[$existingIndex]) && is_array($items[$existingIndex])) {
    $existing = $items[$existingIndex];
    $newQty = $quantity;

    if (!$isOfferFlow) {
        $existingQty = bv_cart_add_normalize_qty($existing['quantity'] ?? $existing['qty'] ?? 1);
        $newQty = $existingQty + $quantity;

        if ($availableQty > 0 && $newQty > $availableQty) {
            $newQty = $availableQty;
        }
    }

    $existing['quantity'] = $newQty;
    $existing['qty'] = $newQty;
    $existing['price'] = $itemPrice;
    $existing['unit_price'] = $itemPrice;
    $existing['currency'] = $itemCurrency;
    $existing['line_total'] = round($itemPrice * $newQty, 2);
    $existing['listing_id'] = $listingId;
    $existing['title'] = bv_cart_add_listing_title($listing);
    $existing['slug'] = bv_cart_add_listing_slug($listing);
    $existing['cover_image'] = bv_cart_add_listing_image($listing);
    $existing['updated_at'] = date('Y-m-d H:i:s');

    if ($isOfferFlow) {
        $existing['checkout_source'] = 'offer';
        $existing['source'] = 'offer';
        $existing['offer_id'] = (int) ($offerContext['offer_id'] ?? $offerId);
        $existing['offer_token_id'] = (int) ($offerContext['offer_token_id'] ?? 0);
        $existing['offer_token'] = (string) ($offerContext['offer_token'] ?? $offerToken);
        $existing['offer_price'] = $itemPrice;
        $existing['offer_context'] = $offerContext;
    }

    $items[$existingIndex] = $existing;
} else {
    $newItem = [
        'cart_key' => bv_cart_add_make_key($listingId, $isOfferFlow ? 'offer' : '', (int) ($offerContext['offer_id'] ?? $offerId)),
        'listing_id' => $listingId,
        'title' => bv_cart_add_listing_title($listing),
        'slug' => bv_cart_add_listing_slug($listing),
        'cover_image' => bv_cart_add_listing_image($listing),
        'quantity' => $quantity,
        'qty' => $quantity,
        'price' => $itemPrice,
        'unit_price' => $itemPrice,
        'currency' => $itemCurrency,
        'line_total' => round($itemPrice * $quantity, 2),
        'created_at' => date('Y-m-d H:i:s'),
    ];

    if ($isOfferFlow) {
        $newItem['checkout_source'] = 'offer';
        $newItem['source'] = 'offer';
        $newItem['offer_id'] = (int) ($offerContext['offer_id'] ?? $offerId);
        $newItem['offer_token_id'] = (int) ($offerContext['offer_token_id'] ?? 0);
        $newItem['offer_token'] = (string) ($offerContext['offer_token'] ?? $offerToken);
        $newItem['offer_price'] = $itemPrice;
        $newItem['offer_context'] = $offerContext;
    }

    $items[] = $newItem;
}

bv_cart_add_cart_store(array_values($items));

if ($isOfferFlow && is_array($offerContext)) {
    $_SESSION['offer_cart_context'] = $offerContext;

    $ctxListingId = (int) ($offerContext['listing_id'] ?? 0);
    if ($ctxListingId > 0) {
        $_SESSION['offer_cart_context_by_listing'][$ctxListingId] = $offerContext;
    }

    $ctxOfferId = (int) ($offerContext['offer_id'] ?? 0);
    if ($ctxOfferId > 0) {
        $_SESSION['offer_cart_context_by_offer'][$ctxOfferId] = $offerContext;
    }
}

if ($isOfferFlow) {
    bv_cart_add_set_flash('success', 'Offer item added to cart successfully.');
} else {
    bv_cart_add_set_flash('success', $quantity > 1 ? 'Items added to cart successfully.' : 'Item added to cart successfully.');
}

bv_cart_add_redirect($redirect);