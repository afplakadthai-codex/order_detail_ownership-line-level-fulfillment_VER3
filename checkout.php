<?php
require_once __DIR__ . '/includes/cart_lib.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

function btv_checkout_offer_context_map(): array
{
    $map = $_SESSION['offer_cart_context'] ?? [];
    return is_array($map) ? $map : [];
}

function btv_checkout_offer_context_for_listing(int $listingId): ?array
{
    if ($listingId <= 0) {
        return null;
    }

    $map = btv_checkout_offer_context_map();
    if (!isset($map[$listingId]) || !is_array($map[$listingId])) {
        return null;
    }

    $ctx = $map[$listingId];
    $agreedPrice = isset($ctx['agreed_price']) && is_numeric($ctx['agreed_price'])
        ? round((float) $ctx['agreed_price'], 2)
        : 0.0;

    if ($agreedPrice <= 0) {
        return null;
    }

    return $ctx;
}

function btv_checkout_item_qty(array $item): int
{
    $keys = ['qty', 'quantity', 'count'];

    foreach ($keys as $key) {
        if (isset($item[$key]) && is_numeric($item[$key])) {
            $qty = (int) $item[$key];
            return $qty > 0 ? $qty : 1;
        }
    }

    return 1;
}

function btv_checkout_item_price(array $item, ?array $offerContext = null): float
{
    if (is_array($offerContext)) {
        $offerPrice = isset($offerContext['agreed_price']) && is_numeric($offerContext['agreed_price'])
            ? round((float) $offerContext['agreed_price'], 2)
            : 0.0;

        if ($offerPrice > 0) {
            return $offerPrice;
        }
    }

    $raw = $item['price'] ?? $item['unit_price'] ?? 0;
    return is_numeric($raw) ? round((float) $raw, 2) : 0.0;
}

function btv_checkout_item_currency(array $item, ?array $offerContext = null, string $fallback = 'USD'): string
{
    if (is_array($offerContext)) {
        $currency = strtoupper(trim((string) ($offerContext['currency'] ?? '')));
        if ($currency !== '') {
            return $currency;
        }
    }

    $currency = strtoupper(trim((string) ($item['currency'] ?? '')));
    return $currency !== '' ? $currency : $fallback;
}

function btv_checkout_money($amount, string $currency): string
{
    if (function_exists('btv_cart_money')) {
        return btv_cart_money((float) $amount, $currency);
    }

    return $currency . ' ' . number_format((float) $amount, 2);
}

function btv_checkout_enrich_items(array $cartItems, string $fallbackCurrency = 'USD'): array
{
    $result = [];

    foreach ($cartItems as $item) {
        if (!is_array($item)) {
            continue;
        }

        $listingId = (int) ($item['listing_id'] ?? 0);
        $offerContext = btv_checkout_offer_context_for_listing($listingId);
        $qty = btv_checkout_item_qty($item);
        $displayPrice = btv_checkout_item_price($item, $offerContext);
        $displayCurrency = btv_checkout_item_currency($item, $offerContext, $fallbackCurrency);
        $lineTotal = round($displayPrice * $qty, 2);

        $item['__offer_context'] = $offerContext;
        $item['__is_offer_priced'] = is_array($offerContext);
        $item['__qty'] = $qty;
        $item['__display_price'] = $displayPrice;
        $item['__display_currency'] = $displayCurrency;
        $item['__line_total'] = $lineTotal;

        $result[] = $item;
    }

    return $result;
}

function btv_checkout_compute_totals(array $items, string $fallbackCurrency = 'USD'): array
{
    $subtotal = 0.0;
    $itemsCount = 0;
    $currency = $fallbackCurrency;

    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }

        $qty = (int) ($item['__qty'] ?? 1);
        if ($qty <= 0) {
            $qty = 1;
        }

        $lineTotal = isset($item['__line_total']) && is_numeric($item['__line_total'])
            ? (float) $item['__line_total']
            : 0.0;

        $subtotal += $lineTotal;
        $itemsCount += $qty;

        $itemCurrency = strtoupper(trim((string) ($item['__display_currency'] ?? '')));
        if ($itemCurrency !== '') {
            $currency = $itemCurrency;
        }
    }

    $subtotal = round($subtotal, 2);

    return [
        'items_count' => $itemsCount,
        'subtotal' => $subtotal,
        'discount' => 0.0,
        'shipping' => 0.0,
        'total' => $subtotal,
        'currency' => $currency !== '' ? $currency : 'USD',
    ];
}

$cartItems = btv_cart_items();
$rawTotals = btv_cart_totals();
$flash = btv_cart_flash_get();
$csrfToken = btv_cart_csrf_token();

$fallbackCurrency = isset($rawTotals['currency']) && $rawTotals['currency'] !== ''
    ? (string) $rawTotals['currency']
    : 'USD';

$cartItems = btv_checkout_enrich_items(is_array($cartItems) ? $cartItems : [], $fallbackCurrency);
$totals = btv_checkout_compute_totals($cartItems, $fallbackCurrency);

if (empty($cartItems)) {
    btv_cart_flash_set('error', 'Your cart is empty. Add at least one listing before checkout.');
    header('Location: cart.php');
    exit;
}

function btv_checkout_prefill($keys, $default = '')
{
    foreach ((array) $keys as $key) {
        if (isset($_POST[$key]) && is_scalar($_POST[$key])) {
            return trim((string) $_POST[$key]);
        }
    }

    $sources = array(
        $_SESSION['user'] ?? array(),
        $_SESSION['member'] ?? array(),
    );

    foreach ($sources as $src) {
        if (!is_array($src)) {
            continue;
        }
        foreach ((array) $keys as $key) {
            if (!empty($src[$key]) && is_scalar($src[$key])) {
                return trim((string) $src[$key]);
            }
        }
    }

    return $default;
}

$buyerName = btv_checkout_prefill(array('buyer_name', 'name', 'full_name', 'display_name'));
$buyerEmail = btv_checkout_prefill(array('buyer_email', 'email'));
$buyerPhone = btv_checkout_prefill(array('buyer_phone', 'phone', 'mobile'));
$buyerLineId = btv_checkout_prefill(array('buyer_line_id', 'line_id'));
$buyerWhatsapp = btv_checkout_prefill(array('buyer_whatsapp', 'whatsapp'));
$country = btv_checkout_prefill(array('country'));
$shipName = btv_checkout_prefill(array('ship_name', 'buyer_name', 'name', 'full_name', 'display_name'));
$shipAddress = btv_checkout_prefill(array('ship_address', 'address', 'full_address'));
$shipPhone = btv_checkout_prefill(array('ship_phone', 'buyer_phone', 'phone', 'mobile'));
$shipEmail = btv_checkout_prefill(array('ship_email', 'buyer_email', 'email'));
$transShipper = btv_checkout_prefill(array('trans_shipper'));
$note = btv_checkout_prefill(array('note'));

$pageTitle = 'Checkout';

@include_once __DIR__ . '/includes/head.php';
@include_once __DIR__ . '/includes/menu.php';
?>
<style>
.btv-checkout-shell{max-width:1180px;margin:30px auto;padding:0 16px;color:#e5e7eb}
.btv-checkout-top{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;margin-bottom:18px}
.btv-checkout-top h1{margin:0 0 6px;font-size:34px;line-height:1.1;color:#fff}
.btv-checkout-sub{color:#cbd5e1;font-size:15px}
.btv-link-btn{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:10px 16px;border:1px solid rgba(255,255,255,.28);border-radius:12px;text-decoration:none;background:rgba(255,255,255,.03);color:#fff;font-weight:700}
.btv-link-btn:hover{background:rgba(255,255,255,.08)}
.btv-flash{margin-bottom:16px;padding:14px 16px;border-radius:14px;font-weight:700}
.btv-flash-success{border:1px solid #86efac;background:#ecfdf5;color:#166534}
.btv-flash-error{border:1px solid #fda4af;background:#fff1f2;color:#be123c}
.btv-layout{display:grid;grid-template-columns:minmax(0,1fr) 360px;gap:24px;align-items:start}
.btv-blocks{display:grid;gap:18px}
.btv-panel,.btv-summary{background:linear-gradient(180deg,#ffffff,#f8fafc);color:#111827;border:1px solid #e5e7eb;border-radius:18px;box-shadow:0 14px 36px rgba(0,0,0,.14)}
.btv-panel{padding:20px}
.btv-summary{padding:20px;position:sticky;top:18px}
.btv-panel h2,.btv-summary h2{margin:0 0 14px;color:#111827}
.btv-form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.btv-field label{display:block;margin-bottom:6px;font-weight:700;color:#374151}
.btv-input,.btv-textarea{width:100%;padding:12px;border:1px solid #cbd5e1;border-radius:10px;background:#fff;color:#111827}
.btv-textarea{resize:vertical}
.btv-input::placeholder,.btv-textarea::placeholder{color:#94a3b8}
.btv-summary-list{display:grid;gap:14px;color:#334155}
.btv-summary-item{display:flex;justify-content:space-between;gap:12px;align-items:flex-start}
.btv-summary-item span{color:#334155}
.btv-summary-item strong{color:#111827 !important}
.btv-summary-item-title{font-weight:800;color:#111827;word-break:break-word}
.btv-summary-item-meta{color:#64748b;font-size:13px}
.btv-summary-item-sub{margin-top:4px;font-size:12px;color:#166534;font-weight:800}
.btv-summary-item-regular{margin-top:4px;font-size:12px;color:#64748b;text-decoration:line-through;font-weight:700}
.btv-summary hr{border:none;border-top:1px solid #e5e7eb;margin:2px 0}
.btv-summary-row{display:flex;justify-content:space-between;gap:12px}
.btv-summary-row span{color:#334155}
.btv-summary-row strong{color:#111827 !important}
.btv-summary-total{font-size:22px;font-weight:900;color:#111827}
.btv-summary-total strong:first-child{color:#111827 !important}
.btv-summary-total strong:last-child{color:#065f46 !important}
.btv-btn-primary{width:100%;margin-top:18px;padding:14px 16px;border:0;border-radius:12px;background:#0f172a;color:#fff;text-decoration:none;font-weight:800;cursor:pointer}
.btv-btn-primary:hover{background:#020617}
.btv-note{margin-top:12px;font-size:13px;color:#64748b;line-height:1.6}
@media (max-width: 900px){
  .btv-layout{grid-template-columns:1fr}
  .btv-summary{position:relative;top:auto}
}
@media (max-width: 680px){
  .btv-checkout-shell{padding:0 12px}
  .btv-form-grid{grid-template-columns:1fr}
}
</style>
<div class="btv-checkout-shell">
    <div class="btv-checkout-top">
        <div>
            <h1>Checkout</h1>
            <div class="btv-checkout-sub">Foundation mode — clean handoff from cart to order draft, now with text humans can actually read.</div>
        </div>
        <a href="cart.php" class="btv-link-btn">Back to Cart</a>
    </div>

    <?php if ($flash): ?>
        <div class="btv-flash <?= $flash['type'] === 'success' ? 'btv-flash-success' : 'btv-flash-error' ?>">
            <?= htmlspecialchars($flash['message']) ?>
        </div>
    <?php endif; ?>

    <form method="post" action="checkout_confirm.php" class="btv-layout">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <input type="hidden" name="action" value="review">

        <div class="btv-blocks">
            <section class="btv-panel">
                <h2>Buyer Contact</h2>
                <div class="btv-form-grid">
                    <div class="btv-field">
                        <label>Full Name *</label>
                        <input type="text" name="buyer_name" value="<?= htmlspecialchars($buyerName) ?>" required class="btv-input">
                    </div>
                    <div class="btv-field">
                        <label>Email *</label>
                        <input type="email" name="buyer_email" value="<?= htmlspecialchars($buyerEmail) ?>" required class="btv-input">
                    </div>
                    <div class="btv-field">
                        <label>Phone</label>
                        <input type="text" name="buyer_phone" value="<?= htmlspecialchars($buyerPhone) ?>" class="btv-input">
                    </div>
                    <div class="btv-field">
                        <label>Country *</label>
                        <input type="text" name="country" value="<?= htmlspecialchars($country) ?>" required class="btv-input">
                    </div>
                    <div class="btv-field">
                        <label>LINE ID</label>
                        <input type="text" name="buyer_line_id" value="<?= htmlspecialchars($buyerLineId) ?>" class="btv-input">
                    </div>
                    <div class="btv-field">
                        <label>WhatsApp</label>
                        <input type="text" name="buyer_whatsapp" value="<?= htmlspecialchars($buyerWhatsapp) ?>" class="btv-input">
                    </div>
                </div>
            </section>

            <section class="btv-panel">
                <h2>Shipping / Receiving Details</h2>
                <div class="btv-form-grid">
                    <div class="btv-field">
                        <label>Receiver Name *</label>
                        <input type="text" name="ship_name" value="<?= htmlspecialchars($shipName) ?>" required class="btv-input">
                    </div>
                    <div class="btv-field">
                        <label>Receiver Email</label>
                        <input type="email" name="ship_email" value="<?= htmlspecialchars($shipEmail) ?>" class="btv-input">
                    </div>
                    <div class="btv-field">
                        <label>Receiver Phone *</label>
                        <input type="text" name="ship_phone" value="<?= htmlspecialchars($shipPhone) ?>" required class="btv-input">
                    </div>
                    <div class="btv-field">
                        <label>Trans-shipper</label>
                        <input type="text" name="trans_shipper" value="<?= htmlspecialchars($transShipper) ?>" placeholder="Example: Tucky Hama / Edy Tamtama" class="btv-input">
                    </div>
                </div>
                <div class="btv-field" style="margin-top:14px;">
                    <label>Shipping Address *</label>
                    <textarea name="ship_address" required rows="5" class="btv-textarea"><?= htmlspecialchars($shipAddress) ?></textarea>
                </div>
                <div class="btv-field" style="margin-top:14px;">
                    <label>Order Note</label>
                    <textarea name="note" rows="4" class="btv-textarea" placeholder="Special handling, preferred contact method, shipping note, etc."><?= htmlspecialchars($note) ?></textarea>
                </div>
            </section>
        </div>

        <aside class="btv-summary">
            <h2>Order Summary</h2>
            <div class="btv-summary-list">
                <?php foreach ($cartItems as $item): ?>
                    <?php
                    $displayPrice = isset($item['__display_price']) && is_numeric($item['__display_price'])
                        ? (float) $item['__display_price']
                        : (float) ($item['price'] ?? 0);
                    $displayCurrency = (string) ($item['__display_currency'] ?? ($item['currency'] ?? 'USD'));
                    $regularPrice = isset($item['price']) && is_numeric($item['price']) ? (float) $item['price'] : 0.0;
                    $isOfferPriced = !empty($item['__is_offer_priced']);
                    ?>
                    <div class="btv-summary-item">
                        <div style="min-width:0;">
                            <div class="btv-summary-item-title"><?= htmlspecialchars($item['title']) ?></div>
                            <div class="btv-summary-item-meta">Listing #<?= (int) $item['listing_id'] ?></div>
                            <?php if ($isOfferPriced): ?>
                                <div class="btv-summary-item-sub">Accepted offer price applied</div>
                            <?php endif; ?>
                            <?php if ($isOfferPriced && $regularPrice > 0 && abs($regularPrice - $displayPrice) > 0.00001): ?>
                                <div class="btv-summary-item-regular"><?= htmlspecialchars(btv_checkout_money($regularPrice, $displayCurrency)) ?></div>
                            <?php endif; ?>
                        </div>
                        <strong><?= htmlspecialchars(btv_checkout_money($displayPrice, $displayCurrency)) ?></strong>
                    </div>
                <?php endforeach; ?>
                <hr>
                <div class="btv-summary-row">
                    <span>Items</span>
                    <strong><?= (int) $totals['items_count'] ?></strong>
                </div>
                <div class="btv-summary-row">
                    <span>Subtotal</span>
                    <strong><?= htmlspecialchars(btv_checkout_money((float) $totals['subtotal'], (string) $totals['currency'])) ?></strong>
                </div>
                <div class="btv-summary-row">
                    <span>Shipping</span>
                    <span>To be confirmed</span>
                </div>
                <div class="btv-summary-row btv-summary-total">
                    <strong>Total</strong>
                    <strong><?= htmlspecialchars(btv_checkout_money((float) $totals['total'], (string) $totals['currency'])) ?></strong>
                </div>
            </div>

            <button type="submit" class="btv-btn-primary">Review Order</button>
            <div class="btv-note">
                ฟอร์มยังเป็น foundation เหมือนเดิม แต่ตอนนี้รองรับ accepted offer price โดยไม่กระทบรายการปกติแล้วครับ
            </div>
        </aside>
    </form>
</div>

<?php
$gaCheckoutItems = [];

if (!empty($cartItems) && is_array($cartItems)) {
    foreach ($cartItems as $item) {
        $gaCheckoutItems[] = [
            'item_id' => isset($item['listing_id']) ? (string) $item['listing_id'] : '',
            'item_name' => isset($item['title']) ? (string) $item['title'] : 'Listing',
            'price' => isset($item['__display_price']) && is_numeric($item['__display_price'])
                ? (float) $item['__display_price']
                : (isset($item['price']) && is_numeric($item['price']) ? (float) $item['price'] : 0),
            'quantity' => 1,
        ];
    }
}

$gaCheckoutCurrency = isset($totals['currency']) && $totals['currency'] !== ''
    ? (string) $totals['currency']
    : 'USD';

$gaCheckoutValue = isset($totals['total']) && is_numeric($totals['total'])
    ? (float) $totals['total']
    : 0;
?>

<script>
document.addEventListener('DOMContentLoaded', function () {
  if (typeof gtag !== 'function') return;

  gtag('event', 'begin_checkout', {
    currency: <?= json_encode($gaCheckoutCurrency) ?>,
    value: <?= json_encode($gaCheckoutValue) ?>,
    items: <?= json_encode($gaCheckoutItems, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>
  });

  console.log('GA4 begin_checkout fired');
});
</script>

<?php @include_once __DIR__ . '/includes/footer.php'; ?>