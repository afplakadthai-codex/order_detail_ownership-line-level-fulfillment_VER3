<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/includes/db.php';

if (is_file(__DIR__ . '/includes/order_paid_handler.php')) {
    require_once __DIR__ . '/includes/order_paid_handler.php';
}
if (is_file(__DIR__ . '/includes/stripe_config.php')) {
    require_once __DIR__ . '/includes/stripe_config.php';
}
if (is_file(__DIR__ . '/includes/stripe_engine.php')) {
    require_once __DIR__ . '/includes/stripe_engine.php';
}

const BV_GA4_ID = 'G-1VN9CD69BB';

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function fmtMoney($amount, $currency = 'USD'): string
{
    return h((string) $currency) . ' ' . number_format((float) $amount, 2);
}

function ps_log(string $event, array $data = []): void
{
    $baseDir = dirname(__DIR__) . '/private_html/logs';
    if (!is_dir($baseDir)) {
        $baseDir = __DIR__ . '/logs';
    }

    if (!is_dir($baseDir)) {
        @mkdir($baseDir, 0775, true);
    }

    $payload = '[' . date('Y-m-d H:i:s') . '] ' . $event . ' ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    @file_put_contents(rtrim($baseDir, '/\\') . '/payment_success.log', $payload, FILE_APPEND);
    @error_log(trim($payload));
}

function ps_table_columns(PDO $pdo, string $tableName): array
{
    static $cache = [];

    if (isset($cache[$tableName])) {
        return $cache[$tableName];
    }

    $stmt = $pdo->prepare("
        SELECT COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
    ");
    $stmt->execute([$tableName]);

    $cols = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $col) {
        $cols[(string) $col] = true;
    }

    $cache[$tableName] = $cols;
    return $cols;
}

function ps_table_has_column(PDO $pdo, string $tableName, string $columnName): bool
{
    $cols = ps_table_columns($pdo, $tableName);
    return isset($cols[$columnName]);
}

function ps_orders_has_column(PDO $pdo, string $columnName): bool
{
    return ps_table_has_column($pdo, 'orders', $columnName);
}

function ps_fetch_order(PDO $pdo, int $orderId): ?array
{
    $wanted = [
        'id',
        'order_code',
        'status',
        'payment_status',
        'currency',
        'subtotal',
        'discount_amount',
        'shipping_amount',
        'total',
        'buyer_name',
        'buyer_email',
        'buyer_phone',
        'ship_name',
        'ship_email',
        'ship_phone',
        'trans_shipper',
        'payment_method',
        'payment_provider',
        'payment_reference',
        'stripe_session_id',
        'stripe_session_status',
        'stripe_session_expires_at',
        'stripe_payment_intent_id',
        'checkout_session_status',
        'paid_at',
        'paid_handler_done_at',
        'payment_confirmed_by',
        'confirmed_at',
        'processing_at',
        'completed_at',
        'cancelled_at',
        'refunded_at',
        'created_at',
        'updated_at',
    ];

    $available = ps_table_columns($pdo, 'orders');
    $selectCols = [];

    foreach ($wanted as $col) {
        if (isset($available[$col])) {
            $selectCols[] = "`{$col}`";
        }
    }

    if (empty($selectCols)) {
        return null;
    }

    $sql = "SELECT " . implode(', ', $selectCols) . " FROM orders WHERE id = ? LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$orderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function ps_fetch_order_items(PDO $pdo, int $orderId): array
{
    if (!ps_table_has_column($pdo, 'order_items', 'order_id')) {
        return [];
    }

    $wanted = [
        'id',
        'listing_id',
        'seller_id',
        'item_type',
        'item_title',
        'item_slug',
        'item_ref',
        'title_snapshot',
        'seller_name_snapshot',
        'currency',
        'qty',
        'unit_price',
        'quantity',
        'line_total',
        'cover_image_snapshot',
    ];

    $available = ps_table_columns($pdo, 'order_items');
    $selectCols = [];

    foreach ($wanted as $col) {
        if (isset($available[$col])) {
            $selectCols[] = "`{$col}`";
        }
    }

    if (empty($selectCols)) {
        return [];
    }

    $sql = "SELECT " . implode(', ', $selectCols) . " FROM order_items WHERE order_id = ? ORDER BY id ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$orderId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function ps_map_success_state(array $order): array
{
    $status = strtolower(trim((string) ($order['status'] ?? '')));
    $paymentStatus = strtolower(trim((string) ($order['payment_status'] ?? '')));
    $paidAt = trim((string) ($order['paid_at'] ?? ''));
    $paidHandlerDoneAt = trim((string) ($order['paid_handler_done_at'] ?? ''));

    if (
        in_array($status, ['paid', 'processing', 'confirmed', 'packing', 'shipped', 'completed'], true)
        || $paymentStatus === 'paid'
        || $paidAt !== ''
        || $paidHandlerDoneAt !== ''
    ) {
        return [
            'is_final_paid' => true,
            'badge_class'   => 'success',
            'badge_text'    => 'Payment confirmed',
            'title'         => 'Your payment has been confirmed',
            'message'       => 'Your payment has been confirmed by the system and your order is now moving to the next processing stage.',
        ];
    }

    if (
        in_array($status, ['paid-awaiting-verify', 'pending_payment', 'pending', 'reserved'], true)
        || in_array($paymentStatus, ['pending', 'pending_payment', 'unpaid'], true)
    ) {
        return [
            'is_final_paid' => false,
            'badge_class'   => 'warning',
            'badge_text'    => 'Waiting for confirmation',
            'title'         => 'We received your payment return',
            'message'       => 'The payment return was received, and the system is waiting for final confirmation from the secure payment handler.',
        ];
    }

    if (
        in_array($status, ['cancelled', 'refunded'], true)
        || in_array($paymentStatus, ['failed', 'refunded'], true)
    ) {
        return [
            'is_final_paid' => false,
            'badge_class'   => 'danger',
            'badge_text'    => 'Payment not completed',
            'title'         => 'This order is not in a paid state',
            'message'       => 'This order is currently cancelled, refunded, or otherwise not marked as successfully paid.',
        ];
    }

    return [
        'is_final_paid' => false,
        'badge_class'   => 'info',
        'badge_text'    => 'Order status received',
        'title'         => 'Your order status has been loaded',
        'message'       => 'This page shows the latest stored order status only. Final payment confirmation is never set by this page.',
    ];
}

function ps_premium_tone_from_view(array $view): array
{
    switch ($view['badge_class'] ?? 'info') {
        case 'success':
return [
    'eyebrow'       => 'Payment confirmed',
    'pill'          => 'Confirmed',
    'hero_title'    => 'Payment confirmed',
    'hero_desc'     => 'Your payment has been received successfully and your order is now being prepared for the next step.',
    'next_message'  => 'Your order is confirmed and safely recorded. You may continue normally.',
    'mini_note'     => 'Confirmation completed successfully.',
    'mode'          => 'confirmed',
];

        case 'warning':
            return [
                'eyebrow'       => 'Payment status',
                'pill'          => 'Checking payment',
                'hero_title'    => 'We’re checking your payment…',
                'hero_desc'     => 'Your order has been received. We’re verifying the payment status now and will update this page automatically.',
                'next_message'  => 'Please keep this page open for a moment. Once the payment is confirmed, the status will switch automatically.',
                'mini_note'     => 'Secure status sync in progress…',
                'mode'          => 'checking',
            ];

        case 'danger':
            return [
                'eyebrow'       => 'Payment status',
                'pill'          => 'Payment not completed',
                'hero_title'    => 'Payment was not completed',
                'hero_desc'     => 'This order is currently cancelled, refunded, or otherwise not marked as successfully paid.',
                'next_message'  => 'Please review the payment result and contact support if this seems incorrect.',
                'mini_note'     => 'The system reported a terminal unpaid state.',
                'mode'          => 'danger',
            ];

        default:
            return [
                'eyebrow'       => 'Payment status',
                'pill'          => 'Status loaded',
                'hero_title'    => 'Your order status has been loaded',
                'hero_desc'     => 'This page shows the latest stored order status only. Final payment confirmation is never set by this page.',
                'next_message'  => 'Please review the current status below while the system continues to sync updates if available.',
                'mini_note'     => 'Latest stored status loaded.',
                'mode'          => 'info',
            ];
    }
}

function ps_try_finalize_paid_order(PDO $pdo, int $orderId, string $sessionId = ''): array
{
    $result = [
        'ok' => false,
        'triggered' => false,
        'session_paid' => false,
        'handler_called' => false,
        'handler_result' => null,
        'message' => '',
    ];

    if (!function_exists('bv_stripe_retrieve_checkout_session')) {
        $result['message'] = 'Stripe session retriever not available.';
        return $result;
    }

    if (!function_exists('bv_run_order_paid_handler')) {
        $result['message'] = 'Order paid handler not available.';
        return $result;
    }

    $order = ps_fetch_order($pdo, $orderId);
    if (!$order) {
        $result['message'] = 'Order not found.';
        return $result;
    }

    if (!empty($order['paid_handler_done_at'])) {
        $result['ok'] = true;
        $result['message'] = 'Order already finalized.';
        return $result;
    }

    $storedSessionId = trim((string) ($order['stripe_session_id'] ?? ''));
    $effectiveSessionId = $sessionId !== '' ? $sessionId : $storedSessionId;

    if ($effectiveSessionId === '') {
        $result['message'] = 'No Stripe session id available.';
        return $result;
    }

    if ($storedSessionId !== '' && $sessionId !== '' && $storedSessionId !== $sessionId) {
        $result['message'] = 'Session id mismatch.';
        ps_log('payment_success_session_mismatch', [
            'order_id' => $orderId,
            'stored_session_id' => $storedSessionId,
            'return_session_id' => $sessionId,
        ]);
        return $result;
    }

    try {
        $session = bv_stripe_retrieve_checkout_session($effectiveSessionId);
    } catch (Throwable $e) {
        $result['message'] = 'Stripe session lookup failed: ' . $e->getMessage();
        ps_log('payment_success_session_lookup_failed', [
            'order_id' => $orderId,
            'session_id' => $effectiveSessionId,
            'error' => $e->getMessage(),
        ]);
        return $result;
    }

    $sessionStatus = trim((string) ($session['status'] ?? ''));
    $paymentStatus = trim((string) ($session['payment_status'] ?? ''));
    $paymentIntent = trim((string) ($session['payment_intent'] ?? ''));
    $sessionUrl = trim((string) ($session['url'] ?? ''));
    $expiresAtTs = isset($session['expires_at']) ? (int) $session['expires_at'] : 0;
    $expiresAtSql = $expiresAtTs > 0 ? date('Y-m-d H:i:s', $expiresAtTs) : null;

    if (strtolower($paymentStatus) !== 'paid') {
        $result['message'] = 'Stripe session is not paid yet.';
        ps_log('payment_success_not_paid_yet', [
            'order_id' => $orderId,
            'session_id' => $effectiveSessionId,
            'session_status' => $sessionStatus,
            'payment_status' => $paymentStatus,
        ]);
        return $result;
    }

    $result['session_paid'] = true;

    $startedTx = false;

    try {
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }

        $freshOrder = ps_fetch_order($pdo, $orderId);
        if (!$freshOrder) {
            throw new RuntimeException('Order not found during finalize.');
        }

        $patch = [];

        if (ps_orders_has_column($pdo, 'stripe_session_id')) {
            $patch['stripe_session_id'] = $effectiveSessionId;
        }
        if (ps_orders_has_column($pdo, 'stripe_session_status')) {
            $patch['stripe_session_status'] = ($sessionStatus !== '' ? $sessionStatus : null);
        }
        if (ps_orders_has_column($pdo, 'checkout_session_status')) {
            $patch['checkout_session_status'] = ($sessionStatus !== '' ? $sessionStatus : null);
        }
        if (ps_orders_has_column($pdo, 'stripe_checkout_url') && $sessionUrl !== '') {
            $patch['stripe_checkout_url'] = $sessionUrl;
        }
        if (ps_orders_has_column($pdo, 'stripe_session_expires_at')) {
            $patch['stripe_session_expires_at'] = $expiresAtSql;
        }
        if (ps_orders_has_column($pdo, 'stripe_payment_intent_id') && $paymentIntent !== '') {
            $patch['stripe_payment_intent_id'] = $paymentIntent;
        }
        if (ps_orders_has_column($pdo, 'payment_provider')) {
            $patch['payment_provider'] = 'stripe';
        }
        if (ps_orders_has_column($pdo, 'payment_method')) {
            $patch['payment_method'] = 'stripe_checkout';
        }
        if (ps_orders_has_column($pdo, 'payment_reference')) {
            $patch['payment_reference'] = $paymentIntent !== '' ? $paymentIntent : $effectiveSessionId;
        }
        if (ps_orders_has_column($pdo, 'payment_status')) {
            $patch['payment_status'] = 'paid';
        }
        if (
            ps_orders_has_column($pdo, 'status')
            && in_array(strtolower(trim((string) ($freshOrder['status'] ?? ''))), ['pending_payment', 'pending', 'reserved', 'paid-awaiting-verify'], true)
        ) {
            $patch['status'] = 'paid';
        }
        if (ps_orders_has_column($pdo, 'paid_at') && empty($freshOrder['paid_at'])) {
            $patch['paid_at'] = date('Y-m-d H:i:s');
        }
        if (ps_orders_has_column($pdo, 'payment_confirmed_by')) {
            $patch['payment_confirmed_by'] = 'payment_success';
        }

        if ($patch) {
            $sets = [];
            $params = [];

            foreach ($patch as $k => $v) {
                $sets[] = "`{$k}` = ?";
                $params[] = $v;
            }

            if (ps_orders_has_column($pdo, 'updated_at') && !array_key_exists('updated_at', $patch)) {
                $sets[] = "`updated_at` = ?";
                $params[] = date('Y-m-d H:i:s');
            }

            $params[] = $orderId;

            $upd = $pdo->prepare("UPDATE orders SET " . implode(', ', $sets) . " WHERE id = ? LIMIT 1");
            $upd->execute($params);
        }

        if ($startedTx && $pdo->inTransaction()) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $result['message'] = 'Order payment update failed: ' . $e->getMessage();
        ps_log('payment_success_order_update_failed', [
            'order_id' => $orderId,
            'session_id' => $effectiveSessionId,
            'error' => $e->getMessage(),
        ]);
        return $result;
    }

    $result['triggered'] = true;

    try {
        $handler = bv_run_order_paid_handler($pdo, $orderId, [
            'source' => 'payment_success',
            'actor_type' => 'system',
            'actor_name' => 'Payment Success Return',
            'actor_email' => null,
        ]);

        $result['ok'] = !empty($handler['ok']);
        $result['handler_called'] = true;
        $result['handler_result'] = $handler;
        $result['message'] = !empty($handler['ok']) ? 'Paid order handler executed.' : 'Paid order handler reported failure.';

        ps_log('payment_success_handler_result', [
            'order_id' => $orderId,
            'session_id' => $effectiveSessionId,
            'handler_result' => $handler,
        ]);
    } catch (Throwable $e) {
        $result['message'] = 'Paid order handler exception: ' . $e->getMessage();
        ps_log('payment_success_handler_exception', [
            'order_id' => $orderId,
            'session_id' => $effectiveSessionId,
            'error' => $e->getMessage(),
        ]);
    }

    return $result;
}

$orderId = isset($_GET['order_id']) ? (int) $_GET['order_id'] : 0;
$sessionId = isset($_GET['session_id']) ? trim((string) $_GET['session_id']) : '';

$order = null;
$orderItems = [];
$error = '';
$finalizeInfo = null;

try {
    if ($orderId <= 0) {
        $error = 'Invalid order reference.';
    } else {
        $finalizeInfo = ps_try_finalize_paid_order($pdo, $orderId, $sessionId);
        $order = ps_fetch_order($pdo, $orderId);

        if (!$order) {
            $error = 'Order not found.';
        } else {
            $orderItems = ps_fetch_order_items($pdo, $orderId);
        }
    }
} catch (Throwable $e) {
    $error = 'Unable to load payment success page.';
    ps_log('payment_success_fatal', [
        'order_id' => $orderId,
        'session_id' => $sessionId,
        'error' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
}

$view = $order ? ps_map_success_state($order) : null;
$premium = $view ? ps_premium_tone_from_view($view) : null;
$pollEnabled = ($error === '' && $order && $view && !$view['is_final_paid']);

$gaOrderCode = '';
$gaTotal = 0.0;
$gaCurrency = 'USD';
$gaItems = [];

if (isset($order) && is_array($order)) {
    $gaOrderCode = isset($order['order_code']) && $order['order_code'] !== ''
        ? (string) $order['order_code']
        : (isset($order['id']) ? (string) $order['id'] : '');

    $gaTotal = isset($order['total']) && is_numeric($order['total'])
        ? (float) $order['total']
        : 0.0;

    $gaCurrency = isset($order['currency']) && trim((string) $order['currency']) !== ''
        ? (string) $order['currency']
        : 'USD';
}

if (!empty($orderItems) && is_array($orderItems)) {
    foreach ($orderItems as $item) {
        $gaItems[] = [
            'item_id' => isset($item['listing_id']) && $item['listing_id'] !== ''
                ? (string) $item['listing_id']
                : (isset($item['id']) ? (string) $item['id'] : ''),
            'item_name' => isset($item['title_snapshot']) && $item['title_snapshot'] !== ''
                ? (string) $item['title_snapshot']
                : (isset($item['item_title']) && $item['item_title'] !== ''
                    ? (string) $item['item_title']
                    : 'Listing'),
            'price' => isset($item['unit_price']) && is_numeric($item['unit_price'])
                ? (float) $item['unit_price']
                : 0.0,
            'quantity' => isset($item['qty']) && is_numeric($item['qty'])
                ? (int) $item['qty']
                : (isset($item['quantity']) && is_numeric($item['quantity']) ? (int) $item['quantity'] : 1),
        ];
    }
}

$gaPurchaseSessionKey = 'ga4_purchase_sent_' . $gaOrderCode;
$gaShouldFirePurchase = $gaOrderCode !== '' && empty($_SESSION[$gaPurchaseSessionKey]);

if ($gaShouldFirePurchase) {
    $_SESSION[$gaPurchaseSessionKey] = 1;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Status | Bettavaro</title>
    <script>
      (function () {
        var GA_ID = <?= json_encode(BV_GA4_ID) ?>;
        if (!GA_ID || window.__BV_GA4_LOADED__) return;
        window.__BV_GA4_LOADED__ = true;
        window.dataLayer = window.dataLayer || [];
        window.gtag = window.gtag || function(){ dataLayer.push(arguments); };
        gtag('js', new Date());
        gtag('config', GA_ID, { send_page_view: true, anonymize_ip: true, transport_type: 'beacon' });
        var s = document.createElement('script');
        s.async = true;
        s.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(GA_ID);
        document.head.appendChild(s);
      })();
    </script>
    <style>
        :root{
            --bg1:#08111f;--bg2:#0d1b2f;--card:#101a2b;--card2:#132238;--text:#eef4ff;--muted:#aebed5;--soft:#d7e5f7;--gold:#e7c98b;--green:#35c98b;--red:#f87171;--blue:#69a8ff;--amber:#f5b041;--shadow:0 20px 70px rgba(0,0,0,.38);--radius:28px;
        }
        *{box-sizing:border-box}
        body{margin:0;min-height:100vh;background:radial-gradient(circle at top left, rgba(231,201,139,.08), transparent 28%),radial-gradient(circle at top right, rgba(105,168,255,.08), transparent 25%),linear-gradient(180deg, var(--bg1), var(--bg2));color:var(--text);font-family:Inter, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;}
        .wrap{max-width:1080px;margin:40px auto;padding:24px;}
        .success-card{position:relative;overflow:hidden;border:1px solid rgba(255,255,255,.08);border-radius:var(--radius);background:linear-gradient(180deg, rgba(255,255,255,.02), rgba(255,255,255,.01)),linear-gradient(180deg, var(--card), var(--card2));box-shadow:var(--shadow);padding:34px 30px 28px;}
        .success-flash{position:absolute;inset:auto -20% -60% auto;width:320px;height:320px;border-radius:50%;background:radial-gradient(circle, rgba(53,201,139,.14), transparent 62%);opacity:0;pointer-events:none;}
        .confirmed-mode .success-flash{animation:flashIn .9s ease forwards;}
        .danger-mode .success-flash{opacity:.75;background:radial-gradient(circle, rgba(248,113,113,.12), transparent 62%);}
        .hidden-status-source{display:none !important;}
        .success-top{display:flex;align-items:center;gap:22px;flex-wrap:wrap;}
        .status-orb{position:relative;width:104px;height:104px;flex:0 0 104px;}
        .status-orb .ring{position:absolute;inset:0;border-radius:50%;border:2px solid rgba(255,255,255,.08);box-shadow: inset 0 0 0 10px rgba(255,255,255,.02);}
        .status-orb .ring-progress{position:absolute;inset:0;border-radius:50%;border:2px solid transparent;border-top-color: var(--gold);border-right-color: rgba(231,201,139,.55);animation: spin 1.2s linear infinite;}
        .status-orb .center{position:absolute;inset:14px;border-radius:50%;display:flex;align-items:center;justify-content:center;background: radial-gradient(circle at 35% 30%, rgba(255,255,255,.06), rgba(255,255,255,.02));border:1px solid rgba(255,255,255,.05);}
        .status-orb svg{width:38px;height:38px;opacity:.92;position:absolute;color:var(--soft);}
        .checkmark,.crossmark{opacity:0;transform:scale(.65);transition:all .45s cubic-bezier(.22,1,.36,1);}
        .clockmark{opacity:1;transform:scale(1);transition:all .35s ease;}
        .success-title{flex:1 1 420px;min-width:280px;}
        .eyebrow{display:inline-flex;align-items:center;gap:8px;padding:8px 12px;border-radius:999px;border:1px solid rgba(231,201,139,.22);background:rgba(231,201,139,.08);color:var(--gold);font-size:12px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;margin-bottom:14px;}
        .success-title h1{margin:0 0 10px;font-size:clamp(28px, 4vw, 42px);line-height:1.06;letter-spacing:-.03em;color:#f5f8ff;}
        .success-title p{margin:0;color:var(--muted);font-size:15px;line-height:1.7;max-width:640px;}
        .state-pill{display:inline-flex;align-items:center;gap:10px;margin-top:18px;padding:10px 14px;border-radius:999px;border:1px solid rgba(255,255,255,.08);background:rgba(255,255,255,.04);color:#dfe8f8;font-size:14px;font-weight:600;}
        .state-dot{width:10px;height:10px;border-radius:50%;background:var(--gold);box-shadow:0 0 0 0 rgba(231,201,139,.5);animation:pulseGlow 1.6s infinite;}
        .progress-rail{position:relative;margin:28px 0 18px;height:10px;border-radius:999px;background:rgba(255,255,255,.06);overflow:hidden;}
        .progress-bar{position:absolute;inset:0 auto 0 0;width:42%;border-radius:999px;background:linear-gradient(90deg, rgba(231,201,139,.55), var(--gold), rgba(255,255,255,.88));box-shadow:0 0 18px rgba(231,201,139,.24);transition:width .75s cubic-bezier(.2,.9,.2,1), background .35s ease, box-shadow .35s ease;}
        .steps{display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin-top:10px;}
        .step{position:relative;padding:14px 14px 14px 42px;border-radius:16px;border:1px solid rgba(255,255,255,.06);background:rgba(255,255,255,.03);transition:all .35s ease;}
        .step::before{content:"";position:absolute;left:14px;top:16px;width:16px;height:16px;border-radius:50%;border:2px solid rgba(255,255,255,.18);background:transparent;transition:all .35s ease;}
        .step strong{display:block;font-size:13px;line-height:1.3;color:#f5f8ff;}
        .step span{display:block;margin-top:4px;color:var(--muted);font-size:12px;line-height:1.5;}
        .step.active{border-color:rgba(231,201,139,.28);background:rgba(231,201,139,.06);}
        .step.active::before{border-color:var(--gold);background:var(--gold);}
        .step.done{border-color:rgba(53,201,139,.22);background:rgba(53,201,139,.06);}
        .step.done::before{border-color:var(--green);background:var(--green);}
        .step.error-step{border-color:rgba(248,113,113,.22);background:rgba(248,113,113,.06);}
        .step.error-step::before{border-color:var(--red);background:var(--red);}
        .success-grid{display:grid;grid-template-columns:repeat(2, minmax(0,1fr));gap:18px;margin-top:24px;}
        .glass-box{border:1px solid rgba(255,255,255,.07);background:rgba(255,255,255,.035);border-radius:20px;padding:18px;}
        .glass-box h3{margin:0 0 12px;font-size:15px;color:#f5f8ff;}
        .glass-box p,.glass-box div{color:var(--muted);font-size:14px;line-height:1.7;}
        .summary-row{display:flex;justify-content:space-between;gap:12px;padding:8px 0;border-bottom:1px solid rgba(255,255,255,.06);}
        .summary-row:last-child{border-bottom:0;padding-bottom:0;}
        .summary-label{color:#c9d5e7;}
        .summary-value{color:#f5f8ff;font-weight:700;text-align:right;word-break:break-word;}
        .detail-section{margin-top:22px;border:1px solid rgba(255,255,255,.07);background:rgba(255,255,255,.03);border-radius:24px;overflow:hidden;}
        .detail-head{padding:18px 20px 14px;border-bottom:1px solid rgba(255,255,255,.06);}
        .detail-head h2{margin:0 0 6px;font-size:19px;color:#f5f8ff;}
        .detail-head p{margin:0;color:var(--muted);font-size:14px;line-height:1.6;}
        .detail-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;padding:18px 20px 6px;}
        .detail-item{background:rgba(255,255,255,.035);border:1px solid rgba(255,255,255,.07);border-radius:16px;padding:14px 16px;}
        .detail-item .label{font-size:11px;color:#8da4c0;text-transform:uppercase;letter-spacing:.1em;margin-bottom:7px;}
        .detail-item .value{font-size:15px;color:#f4f7fd;font-weight:700;word-break:break-word;}
        .note,.info-box{margin:18px 20px 0;padding:16px 18px;border-left:4px solid #3b82f6;background:rgba(59,130,246,.12);border-radius:14px;color:#dceafe;line-height:1.75;font-size:14px;}
        .info-box{border-left-color:#f5b041;background:rgba(245,176,65,.12);color:#ffddb0;}
        .poll-box{margin:14px 20px 0;padding:14px 16px;border-left:4px solid var(--amber);background:rgba(245,176,65,.12);border-radius:14px;color:#ffddb0;line-height:1.7;font-size:14px;}
        .poll-box.success{border-left-color:var(--green);background:rgba(53,201,139,.12);color:#dff8ee;}
        .poll-box.error{border-left-color:var(--red);background:rgba(239,68,68,.12);color:#ffd8d8;}
        .subhead{margin:24px 20px 12px;font-size:18px;font-weight:800;color:#f5f8ff;}
        .table-wrap{padding:0 20px 20px;}
        table{width:100%;border-collapse:collapse;border:1px solid rgba(255,255,255,.08);border-radius:16px;overflow:hidden;background:rgba(255,255,255,.025);}
        th,td{padding:13px 14px;border-bottom:1px solid rgba(255,255,255,.07);text-align:left;vertical-align:top;}
        th{background:rgba(255,255,255,.045);font-size:12px;text-transform:uppercase;letter-spacing:.08em;color:#c9d5e7;}
        td{color:#edf3fc;font-size:14px;}
        tr:last-child td{border-bottom:0;}
        .actions{margin-top:24px;display:flex;gap:12px;flex-wrap:wrap;}
        .btn{display:inline-flex;align-items:center;justify-content:center;min-height:46px;text-decoration:none;padding:12px 18px;border-radius:12px;font-weight:700;border:1px solid transparent;transition:transform .2s ease;}
        .btn:hover{transform:translateY(-1px);}
        .btn-primary{background:#0f1b31;border-color:rgba(255,255,255,.08);color:#fff;}
        .btn-light{background:rgba(255,255,255,.08);border-color:rgba(255,255,255,.08);color:#edf3fc;}
        .error-card{border:1px solid rgba(248,113,113,.18);background:rgba(248,113,113,.08);color:#ffe0e0;padding:18px 20px;border-radius:18px;font-weight:700;line-height:1.7;}
        .confirmed-mode .ring-progress{animation:none;border-color:rgba(53,201,139,.18);}
        .confirmed-mode .center{background: radial-gradient(circle at 35% 30%, rgba(53,201,139,.16), rgba(53,201,139,.05));}
        .confirmed-mode .state-dot{background:var(--green);animation:none;}
        .confirmed-mode .state-pill{border-color:rgba(53,201,139,.2);background:rgba(53,201,139,.08);color:#dff8ee;}
        .confirmed-mode .progress-bar{width:100%;background:linear-gradient(90deg, rgba(53,201,139,.65), var(--green), rgba(255,255,255,.92));}
        .confirmed-mode .checkmark{opacity:1;transform:scale(1);}
        .confirmed-mode .clockmark,.confirmed-mode .crossmark{opacity:0;transform:scale(.65);}
        .danger-mode .ring-progress{animation:none;border-color:rgba(248,113,113,.25);}
        .danger-mode .center{background: radial-gradient(circle at 35% 30%, rgba(248,113,113,.16), rgba(248,113,113,.05));}
        .danger-mode .state-dot{background:var(--red);animation:none;}
        .danger-mode .state-pill{border-color:rgba(248,113,113,.2);background:rgba(248,113,113,.08);color:#ffe4e4;}
        .danger-mode .progress-bar{width:100%;background:linear-gradient(90deg, rgba(248,113,113,.65), var(--red), rgba(255,255,255,.82));}
        .danger-mode .crossmark{opacity:1;transform:scale(1);}
        .danger-mode .clockmark,.danger-mode .checkmark{opacity:0;transform:scale(.65);}
        .info-mode .state-dot{background:var(--blue);animation:none;}
        .info-mode .state-pill{border-color:rgba(105,168,255,.22);background:rgba(105,168,255,.10);}
        .info-mode .progress-bar{width:62%;background:linear-gradient(90deg, rgba(105,168,255,.55), var(--blue), rgba(255,255,255,.88));}
        .info-mode .ring-progress{border-top-color: var(--blue);border-right-color: rgba(105,168,255,.55);}
        @keyframes spin{to{ transform:rotate(360deg); }}
        @keyframes pulseGlow{0%{ box-shadow:0 0 0 0 rgba(231,201,139,.45);}70%{ box-shadow:0 0 0 10px rgba(231,201,139,0);}100%{ box-shadow:0 0 0 0 rgba(231,201,139,0);}}
        @keyframes flashIn{0%{ opacity:0; transform:scale(.75);}40%{ opacity:1;}100%{ opacity:.95; transform:scale(1);}}
        @media (max-width: 768px){.wrap{ margin:16px auto; padding:14px; }.success-card{ padding:24px 18px 20px; border-radius:22px; }.success-grid,.detail-grid,.steps{ grid-template-columns:1fr; }.success-top{ align-items:flex-start; }.table-wrap{ overflow-x:auto; }table{ min-width:700px; }.actions .btn{ width:100%; }}
    </style>
</head>
<body>
<div class="wrap">
    <?php if ($error !== ''): ?>
        <div class="success-card danger-mode">
            <div class="success-flash"></div>
            <div class="error-card"><?php echo h($error); ?></div>
            <div class="actions">
                <a href="/" class="btn btn-primary">Back to Home</a>
            </div>
        </div>
    <?php else: ?>
        <div class="success-card <?php echo h(($premium['mode'] ?? 'checking') === 'confirmed' ? 'confirmed-mode' : (($premium['mode'] ?? 'checking') === 'danger' ? 'danger-mode' : (($premium['mode'] ?? 'checking') === 'info' ? 'info-mode' : ''))); ?>" id="premiumSuccessCard">
            <div class="success-flash"></div>
            <div id="payment-status-source" class="hidden-status-source"><?php echo h((string) ($order['status'] ?? 'checking')); ?></div>

            <div class="success-top">
                <div class="status-orb">
                    <div class="ring"></div>
                    <div class="ring-progress"></div>
                    <div class="center">
                        <svg class="clockmark" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="8.5"></circle><path d="M12 7.8v4.5l3 1.8"></path></svg>
                        <svg class="checkmark" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M5 12.5l4.2 4.2L19 7.5"></path></svg>
                        <svg class="crossmark" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M8 8l8 8"></path><path d="M16 8l-8 8"></path></svg>
                    </div>
                </div>

                <div class="success-title">
                    <div class="eyebrow" id="heroEyebrow"><?php echo h($premium['eyebrow'] ?? 'Payment status'); ?></div>
                    <h1 id="heroStateTitle"><?php echo h($premium['hero_title'] ?? $view['title']); ?></h1>
                    <p id="heroStateDesc"><?php echo h($premium['hero_desc'] ?? $view['message']); ?></p>

                    <div class="state-pill">
                        <span class="state-dot"></span>
                        <span id="heroStatePill"><?php echo h($premium['pill'] ?? $view['badge_text']); ?></span>
                    </div>
                </div>
            </div>

<?php if ($finalizeInfo && $finalizeInfo['session_paid'] && $finalizeInfo['handler_called']): ?>
    <div class="info-box">
        <strong>Payment verification completed.</strong><br>
        Your payment was confirmed successfully and your order has been synchronized with the system.
    </div>
<?php endif; ?>
            <div class="progress-rail">
                <div class="progress-bar" id="premiumProgressBar"></div>
            </div>

            <div class="steps">
                <div class="step done" id="stepOrderReceived">
                    <strong>Order received</strong>
                    <span>Your checkout was completed successfully.</span>
                </div>
                <div class="step <?php echo !($view['is_final_paid'] ?? false) ? 'active' : 'done'; ?>" id="stepPaymentCheck">
                    <strong>Payment checking</strong>
                    <span>We are syncing the payment result with the order.</span>
                </div>
                <div class="step <?php echo ($view['is_final_paid'] ?? false) ? 'done' : ''; ?>" id="stepConfirmed">
                    <strong>Payment confirmed</strong>
                    <span>Your order is now safely recorded in the system.</span>
                </div>
            </div>

            <div class="success-grid">
                <div class="glass-box">
                    <h3>Order summary</h3>
                    <div class="summary-row"><span class="summary-label">Order ID</span><span class="summary-value" id="orderIdValue">#<?php echo h($order['id'] ?? '-'); ?></span></div>
                    <div class="summary-row"><span class="summary-label">Order Code</span><span class="summary-value" id="orderCodeValue"><?php echo h($order['order_code'] ?? '-'); ?></span></div>
                    <div class="summary-row"><span class="summary-label">Total</span><span class="summary-value" id="totalValue"><?php echo fmtMoney($order['total'] ?? 0, $order['currency'] ?? 'USD'); ?></span></div>
                </div>
                <div class="glass-box">
                    <h3>What happens next</h3>
                    <p id="nextStepMessage"><?php echo h($premium['next_message'] ?? 'Please keep this page open for a moment.'); ?></p>
                </div>
            </div>

            <div class="detail-section">
<div class="detail-head">
    <h2>Order details</h2>
    <p>This page shows the latest confirmed payment and order information for your purchase.</p>
</div>

                <div class="detail-grid">
                    <div class="detail-item"><div class="label">Order status</div><div id="orderStatusValue" class="value"><?php echo h($order['status'] ?? '-'); ?></div></div>
                    <div class="detail-item"><div class="label">Payment status</div><div id="paymentStatusValue" class="value"><?php echo h($order['payment_status'] ?? '-'); ?></div></div>
                    <div class="detail-item"><div class="label">Buyer</div><div id="buyerNameValue" class="value"><?php echo h($order['buyer_name'] ?? '-'); ?></div></div>
                    <div class="detail-item"><div class="label">Buyer email</div><div id="buyerEmailValue" class="value"><?php echo h($order['buyer_email'] ?? '-'); ?></div></div>
                    <div class="detail-item"><div class="label">Payment provider</div><div id="paymentProviderValue" class="value"><?php echo h($order['payment_provider'] ?? '-'); ?></div></div>
                    <div class="detail-item"><div class="label">Session status</div><div id="sessionStatusValue" class="value"><?php echo h($order['stripe_session_status'] ?? ($order['checkout_session_status'] ?? '-')); ?></div></div>
                    <div class="detail-item"><div class="label">Stripe session ID</div><div id="sessionIdValue" class="value"><?php echo h($order['stripe_session_id'] ?? ($sessionId ?: '-')); ?></div></div>
                    <div class="detail-item"><div class="label">Paid at</div><div id="paidAtValue" class="value"><?php echo h($order['paid_at'] ?? '-'); ?></div></div>
                    <div class="detail-item"><div class="label">Confirmed by</div><div id="confirmedByValue" class="value"><?php echo h($order['payment_confirmed_by'] ?? '-'); ?></div></div>
                    <div class="detail-item"><div class="label">Payment reference</div><div id="paymentReferenceValue" class="value"><?php echo h($order['payment_reference'] ?? '-'); ?></div></div>
                </div>

<div class="note">
    Your payment result has been verified and the latest order information is shown above for your reference.
</div>

                <div id="pollBox" class="poll-box" <?php echo $pollEnabled ? '' : 'style="display:none;"'; ?>>
                    <strong>Checking payment confirmation...</strong><br>
                    Please keep this page open while we fetch the latest status automatically.
                </div>

                <?php if (!empty($orderItems)): ?>
                    <h2 class="subhead">Order Items</h2>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Item</th>
                                    <th>Ref</th>
                                    <th>Qty</th>
                                    <th>Unit Price</th>
                                    <th>Line Total</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($orderItems as $item): ?>
                                <tr>
                                    <td><?php echo h($item['title_snapshot'] ?? ($item['item_title'] ?? 'Item')); ?></td>
                                    <td><?php echo h($item['item_ref'] ?? '-'); ?></td>
                                    <td><?php echo h($item['qty'] ?? ($item['quantity'] ?? 1)); ?></td>
                                    <td><?php echo fmtMoney($item['unit_price'] ?? 0, $item['currency'] ?? 'USD'); ?></td>
                                    <td><?php echo fmtMoney($item['line_total'] ?? 0, $item['currency'] ?? 'USD'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <div class="actions">
                <a href="/" class="btn btn-primary">Back to Home</a>
                <a href="/payment-success.php?order_id=<?php echo urlencode((string) $orderId); ?><?php echo $sessionId !== '' ? '&session_id=' . urlencode($sessionId) : ''; ?>" class="btn btn-light">Reload Page</a>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php if ($pollEnabled): ?>
<script>
(function () {
    const orderId = <?php echo json_encode((int) $orderId); ?>;
    const pollUrl = '/payment-status-poll.php?order_id=' + encodeURIComponent(orderId);
    const pollBox = document.getElementById('pollBox');
    const orderStatusValue = document.getElementById('orderStatusValue');
    const paymentStatusValue = document.getElementById('paymentStatusValue');
    const paymentProviderValue = document.getElementById('paymentProviderValue');
    const sessionIdValue = document.getElementById('sessionIdValue');
    const sessionStatusValue = document.getElementById('sessionStatusValue');
    const paidAtValue = document.getElementById('paidAtValue');
    const confirmedByValue = document.getElementById('confirmedByValue');
    const paymentReferenceValue = document.getElementById('paymentReferenceValue');
    const pollEveryMs = 3500;
    const maxPollRounds = 12;
    let pollCount = 0;
    let stopped = false;

    function setPollBox(message, type) {
        if (!pollBox) return;
        pollBox.style.display = 'block';
        pollBox.className = 'poll-box' + (type ? ' ' + type : '');
        pollBox.innerHTML = message;
    }

    function stopPolling() {
        stopped = true;
    }

    function safeText(value) {
        return (value === null || value === undefined || value === '') ? '-' : String(value);
    }

    function applyOrderData(order) {
        if (orderStatusValue) orderStatusValue.textContent = safeText(order.status);
        if (paymentStatusValue) paymentStatusValue.textContent = safeText(order.payment_status);
        if (paymentProviderValue) paymentProviderValue.textContent = safeText(order.payment_provider);
        if (sessionIdValue) sessionIdValue.textContent = safeText(order.stripe_session_id);
        if (sessionStatusValue) sessionStatusValue.textContent = safeText(order.stripe_session_status || order.checkout_session_status);
        if (paidAtValue) paidAtValue.textContent = safeText(order.paid_at);
        if (confirmedByValue) confirmedByValue.textContent = safeText(order.payment_confirmed_by);
        if (paymentReferenceValue) paymentReferenceValue.textContent = safeText(order.payment_reference);
        if (typeof window.BVSuccessSetStatus === 'function') {
            window.BVSuccessSetStatus(order.status || order.payment_status || 'checking');
        }
    }

    function updateUI(data) {
        if (!data || !data.ok) return;
        const order = data.order || {};
        applyOrderData(order);

        if (data.is_final_paid) {
            setPollBox('<strong>Payment confirmed.</strong><br>Your order status has been updated successfully.', 'success');
            stopPolling();
            return;
        }

        if (data.is_terminal_unpaid) {
            setPollBox('<strong>Payment is not in a successful state.</strong><br>The system reported a cancelled, failed, or refunded result.', 'error');
            stopPolling();
            if (typeof window.BVSuccessSetStatus === 'function') {
                window.BVSuccessSetStatus(order.status || order.payment_status || 'failed');
            }
            return;
        }

        setPollBox('<strong>Checking payment confirmation...</strong><br>Please keep this page open while we fetch the latest status automatically. Attempt ' + pollCount + ' of ' + maxPollRounds + '.', '');
    }

    async function pollOnce() {
        if (stopped) return;
        pollCount += 1;

        try {
            const res = await fetch(pollUrl + '&_t=' + Date.now(), {
                method: 'GET',
                headers: { 'Accept': 'application/json' },
                cache: 'no-store',
                credentials: 'same-origin'
            });

            const data = await res.json();
            updateUI(data);

            if (stopped) return;

            if (pollCount >= maxPollRounds) {
                setPollBox('<strong>Automatic checking paused.</strong><br>We stopped polling for now. You can wait a few seconds and reload once if needed.', 'error');
                stopPolling();
                return;
            }
        } catch (err) {
            setPollBox('<strong>Temporary status check issue.</strong><br>We could not fetch the newest payment status just now. The page itself is still safe.', 'error');

            if (pollCount >= maxPollRounds) {
                stopPolling();
                return;
            }
        }

        if (!stopped) {
            setTimeout(pollOnce, pollEveryMs);
        }
    }

    setTimeout(pollOnce, 2000);
})();
</script>
<?php endif; ?>

<script>
(function () {
    const card = document.getElementById('premiumSuccessCard');
    const source = document.getElementById('payment-status-source');
    const heroEyebrow = document.getElementById('heroEyebrow');
    const heroStateTitle = document.getElementById('heroStateTitle');
    const heroStateDesc = document.getElementById('heroStateDesc');
    const heroStatePill = document.getElementById('heroStatePill');
    const nextStepMessage = document.getElementById('nextStepMessage');
    const stepPaymentCheck = document.getElementById('stepPaymentCheck');
    const stepConfirmed = document.getElementById('stepConfirmed');
    const progressBar = document.getElementById('premiumProgressBar');

    if (!card || !source) return;

    let lastMode = null;

    function normalizeStatus(raw) {
        const s = String(raw || '').trim().toLowerCase();
        if (['paid','confirmed','processing','packing','shipped','completed','success','payment_confirmed'].includes(s)) return 'confirmed';
        if (['cancelled','canceled','failed','refunded','payment_failed'].includes(s)) return 'danger';
        if (['order status received','loaded','info'].includes(s)) return 'info';
        return 'checking';
    }

    function resetCardModes() {
        card.classList.remove('confirmed-mode', 'danger-mode', 'info-mode');
        stepPaymentCheck.classList.remove('active', 'done', 'error-step');
        stepConfirmed.classList.remove('active', 'done', 'error-step');
    }

    function applyVisualState(mode) {
        if (mode === lastMode) return;
        lastMode = mode;
        resetCardModes();

        if (mode === 'confirmed') {
            card.classList.add('confirmed-mode');
            heroEyebrow.textContent = 'Payment confirmed';
            heroStateTitle.textContent = 'Payment confirmed';
            heroStateDesc.textContent = 'Your payment has been successfully verified. Your order is now recorded and ready for the next step.';
            heroStatePill.textContent = 'Confirmed';
            nextStepMessage.textContent = 'You may now continue normally. This order is already synced with the system.';
            stepPaymentCheck.classList.add('done');
            stepConfirmed.classList.add('done');
            if (progressBar) progressBar.style.width = '100%';
            return;
        }

        if (mode === 'danger') {
            card.classList.add('danger-mode');
            heroEyebrow.textContent = 'Payment status';
            heroStateTitle.textContent = 'Payment was not completed';
            heroStateDesc.textContent = 'This order is currently cancelled, refunded, or otherwise not marked as successfully paid.';
            heroStatePill.textContent = 'Payment not completed';
            nextStepMessage.textContent = 'Please review the payment result and contact support if this seems incorrect.';
            stepPaymentCheck.classList.add('error-step');
            stepConfirmed.classList.add('error-step');
            if (progressBar) progressBar.style.width = '100%';
            return;
        }

        if (mode === 'info') {
            card.classList.add('info-mode');
            heroEyebrow.textContent = 'Payment status';
            heroStateTitle.textContent = 'Your order status has been loaded';
            heroStateDesc.textContent = 'This page shows the latest stored order status only. Final payment confirmation is never set by this page.';
            heroStatePill.textContent = 'Status loaded';
            nextStepMessage.textContent = 'Please review the current status below while the system continues to sync updates if available.';
            stepPaymentCheck.classList.add('done');
            if (progressBar) progressBar.style.width = '62%';
            return;
        }

        heroEyebrow.textContent = 'Payment status';
        heroStateTitle.textContent = 'We’re checking your payment…';
        heroStateDesc.textContent = 'Your order has been received. We’re verifying the payment status now and will update this page automatically.';
        heroStatePill.textContent = 'Checking payment';
        nextStepMessage.textContent = 'Please keep this page open for a moment. Once the payment is confirmed, the status will switch automatically.';
        stepPaymentCheck.classList.add('active');
        if (progressBar) progressBar.style.width = '42%';
    }

    function syncVisualFromStatus() {
        const rawStatus = (source.textContent || source.innerText || 'checking').trim();
        applyVisualState(normalizeStatus(rawStatus));
    }

    syncVisualFromStatus();
    setInterval(syncVisualFromStatus, 800);

    window.BVSuccessSetStatus = function(status){
        source.textContent = status || 'checking';
        syncVisualFromStatus();
    };
})();
</script>

<?php if ($gaShouldFirePurchase): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (typeof gtag !== 'function') return;

    gtag('event', 'purchase', {
        transaction_id: <?= json_encode($gaOrderCode, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
        value: <?= json_encode($gaTotal) ?>,
        currency: <?= json_encode($gaCurrency, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
        items: <?= json_encode($gaItems, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>
    });

    console.log('GA4 purchase fired:', <?= json_encode($gaOrderCode, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>);
});
</script>
<?php endif; ?>

</body>
</html>