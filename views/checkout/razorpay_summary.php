<?php /** @var array $pkg @var array $user */
$finalPrice    = max(0.0, (float)($pkg['price'] ?? 0));
$originalPrice = (float)($pkg['original_price'] ?? $finalPrice);
$discountAmt   = (float)($pkg['discount_amount'] ?? 0);
$couponCode    = $pkg['coupon_code'] ?? null;
$couponPct     = (int)($pkg['coupon_percent'] ?? 0);
$isFreeCoupon  = ($finalPrice <= 0 && !empty($couponCode));

$flashSuccess = flash('success');
$flashError   = flash('error');
$flashInfo    = flash('info');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover, interactive-widget=resizes-content">
<meta name="theme-color" content="#FAF7F2">
<title><?= $isFreeCoupon ? 'Activate Free — ' . e($pkg['name']) : 'Checkout — ' . e($pkg['name']) ?> — <?= e(setting('site_name', 'SpiritualShaadi')) ?></title>
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
<style>
.checkout-wrap { min-height: 100vh; display: grid; place-items: center; padding: 1.5rem 1rem; background: var(--c-cream); }
.checkout-card { max-width: 480px; width: 100%; background: #ffffff; padding: 2rem 1.5rem; border-radius: 18px; box-shadow: 0 12px 40px rgba(0,0,0,.08); border: 1px solid var(--c-line); text-align: center; }
.checkout-card h1 { margin: .45rem 0 .25rem; font-size: 1.6rem; }
.pkg-meta { color: var(--c-ink-soft); font-size: 0.92rem; margin-bottom: 1.15rem; }
.amount-box { background: #FAF7F2; border: 1px solid var(--c-line); border-radius: 12px; padding: 0.9rem 1rem; margin-bottom: 1rem; }
.amount-val { font-size: 2.25rem; font-weight: 800; color: var(--c-maroon); line-height: 1.1; }
.price-breakdown { display: flex; flex-direction: column; gap: 0.35rem; padding-bottom: 0.5rem; margin-bottom: 0.5rem; border-bottom: 1px dashed var(--c-line); font-size: 0.88rem; color: var(--c-ink-soft); }
.price-row { display: flex; justify-content: space-between; align-items: center; }
.coupon-box { border: 1px dashed var(--c-line); border-radius: 12px; padding: 0.85rem; margin-bottom: 1.15rem; text-align: left; background: #fff; }
.coupon-row { display: flex; gap: 0.5rem; margin-top: 0.4rem; }
.coupon-row input { flex: 1; min-width: 0; font-size: 16px; text-transform: uppercase; font-weight: 600; padding: 0.65rem 0.8rem; border: 1.5px solid var(--c-line); border-radius: 10px; }
</style>
</head>
<body>
<div class="checkout-wrap">
    <div class="checkout-card">
        <?php if ($flashSuccess): ?><div class="flash flash-success" style="text-align:left;"><?= e($flashSuccess) ?></div><?php endif; ?>
        <?php if ($flashError): ?><div class="flash flash-error" style="text-align:left;"><?= e($flashError) ?></div><?php endif; ?>
        <?php if ($flashInfo): ?><div class="flash flash-success" style="text-align:left;"><?= e($flashInfo) ?></div><?php endif; ?>

        <span class="eyebrow">Order Summary</span>
        <h1><?= e($pkg['name']) ?></h1>
        <p class="pkg-meta"><?= (int)$pkg['duration_days'] ?> days<?= !empty($pkg['tagline']) ? ' · ' . e($pkg['tagline']) : '' ?></p>

        <div class="amount-box">
            <?php if (!empty($couponCode) && $discountAmt > 0): ?>
                <div class="price-breakdown">
                    <div class="price-row">
                        <span>Plan Price</span>
                        <span style="text-decoration: line-through; color: var(--c-muted);">₹<?= e(number_format($originalPrice, 0)) ?></span>
                    </div>
                    <div class="price-row">
                        <span>Coupon (<code><?= e($couponCode) ?></code> · <?= $couponPct ?>% OFF)</span>
                        <span style="color: #1B7A43; font-weight: 700;">−₹<?= e(number_format($discountAmt, 0)) ?></span>
                    </div>
                </div>
            <?php endif; ?>
            <div class="amount-val">₹<?= e(number_format($finalPrice, 0)) ?></div>
        </div>

        <div class="coupon-box">
            <?php if (!empty($couponCode)): ?>
                <div style="display:flex; align-items:center; justify-content:space-between; gap:0.5rem;">
                    <span style="color:#1B7A43; font-weight:600; font-size:0.9rem;">🎟️ <strong><?= e($couponCode) ?></strong> applied (−₹<?= e(number_format($discountAmt, 0)) ?>)</span>
                    <form method="post" action="/checkout/coupon" style="margin:0;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="package_id" value="<?= (int)$pkg['id'] ?>">
                        <input type="hidden" name="action" value="remove">
                        <button type="submit" class="btn btn-ghost btn-sm" style="color: var(--c-maroon);">Remove</button>
                    </form>
                </div>
            <?php else: ?>
                <label for="rzpCouponInput" style="font-size:0.84rem; font-weight:600; color:var(--c-ink);">Have a promo coupon code?</label>
                <form method="post" action="/checkout/coupon" class="coupon-row">
                    <?= csrf_field() ?>
                    <input type="hidden" name="package_id" value="<?= (int)$pkg['id'] ?>">
                    <input type="hidden" name="action" value="apply">
                    <input type="text" id="rzpCouponInput" name="coupon_code" placeholder="Enter coupon code" maxlength="40" autocomplete="off" autocapitalize="characters" required>
                    <button type="submit" class="btn btn-ghost">Apply</button>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($isFreeCoupon): ?>
            <form method="post" action="/checkout/redeem-free">
                <?= csrf_field() ?>
                <input type="hidden" name="package_id" value="<?= (int)$pkg['id'] ?>">
                <input type="hidden" name="coupon_code" value="<?= e($couponCode) ?>">
                <button type="submit" class="btn btn-primary btn-lg btn-block">Activate Membership Free (₹0) →</button>
            </form>
        <?php else: ?>
            <form method="post" action="/checkout/razorpay-order">
                <?= csrf_field() ?>
                <input type="hidden" name="package_id" value="<?= (int)$pkg['id'] ?>">
                <input type="hidden" name="coupon_code" value="<?= e((string)($couponCode ?? '')) ?>">
                <button type="submit" class="btn btn-gold btn-lg btn-block">Pay ₹<?= e(number_format($finalPrice, 0)) ?> with Razorpay →</button>
            </form>
        <?php endif; ?>

        <p style="margin-top: 1.25rem; font-size: .78rem; color: var(--c-ink-soft); line-height: 1.5;">
            By proceeding you accept our
            <a href="/page/terms" target="_blank" rel="noopener">Terms &amp; Conditions</a>,
            <a href="/page/refund-policy" target="_blank" rel="noopener">Refund &amp; Cancellation Policy</a>
            and <a href="/page/privacy" target="_blank" rel="noopener">Privacy Policy</a>.
        </p>
        <p style="margin-top: 0.75rem;"><a href="/packages" style="color: var(--c-ink-soft);">← Cancel and go back</a></p>
    </div>
</div>
</body>
</html>
