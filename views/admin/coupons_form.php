<?php /** @var array|null $coupon @var array $plans @var array $selectedPlanIds */
$isEdit = $coupon !== null;
$hasRedemptions = $isEdit && (int)($coupon['used_count'] ?? 0) > 0;
$action = $isEdit ? '/admin/coupons/' . (int)$coupon['id'] : '/admin/coupons';
$planScope = $isEdit ? ((int)($coupon['apply_all_plans'] ?? 1) === 1 ? 'all' : 'selected') : 'all';
$defaultExpiry = $isEdit && !empty($coupon['expires_at'])
    ? date('Y-m-d', strtotime((string)$coupon['expires_at']))
    : date('Y-m-d', strtotime('+30 days'));
?>
<div class="admin-head">
    <div>
        <span class="eyebrow">Promotions</span>
        <h1><?= $isEdit ? 'Edit Coupon: ' . e($coupon['code']) : 'Create Promo Coupon' ?></h1>
    </div>
    <a href="/admin/coupons" class="btn btn-ghost btn-sm">← Back to Coupons</a>
</div>

<form method="post" action="<?= $action ?>" class="admin-card">
    <?= csrf_field() ?>

    <div class="form-grid">
        <div class="field">
            <label>Coupon Code</label>
            <div style="display:flex; gap:0.5rem;">
                <input type="text" id="adminCouponCode" name="code" value="<?= e($coupon['code'] ?? '') ?>"
                       placeholder="e.g. DIWALI20 or FREEVIP" maxlength="40"
                       style="text-transform: uppercase; font-weight: 700;"
                       <?= $hasRedemptions ? 'readonly' : 'required' ?>>
                <?php if (!$hasRedemptions): ?>
                    <button type="button" class="btn btn-ghost btn-sm" onclick="generateCouponCode()">Generate</button>
                <?php endif; ?>
            </div>
            <span class="field-help">
                <?= $hasRedemptions ? 'Code cannot be renamed after redemptions exist.' : 'Letters, numbers, hyphens, underscores (3–40 chars). Automatically uppercased.' ?>
            </span>
        </div>

        <div class="field">
            <label>Discount Percentage (%)</label>
            <input type="number" name="discount_percent" value="<?= e((string)($coupon['discount_percent'] ?? 20)) ?>" min="1" max="100" required>
            <span class="field-help">1% to 100%. Entering 100% lets members activate the selected plan(s) for ₹0 without paying.</span>
        </div>

        <div class="field">
            <label>Expiry Date</label>
            <input type="date" name="expiry_date" value="<?= e($defaultExpiry) ?>" required>
            <span class="field-help">Valid until 11:59 PM on the selected date.</span>
        </div>

        <div class="field">
            <label>Max Discount Cap (₹, optional)</label>
            <input type="number" name="max_discount_amount" value="<?= e($coupon['max_discount_amount'] ?? '') ?>" min="1" step="1" placeholder="Leave blank for no cap">
            <span class="field-help">Optional ceiling in ₹ (e.g., 25% off up to ₹500).</span>
        </div>

        <div class="field">
            <label>Total Usage Limit (optional)</label>
            <input type="number" name="max_uses" value="<?= e($coupon['max_uses'] ?? '') ?>" min="1" step="1" placeholder="Leave blank for unlimited">
            <span class="field-help">Every coupon is always limited to <strong>1 use per member</strong>.</span>
        </div>

        <div class="field">
            <label>Admin Note (optional)</label>
            <input type="text" name="notes" value="<?= e($coupon['notes'] ?? '') ?>" maxlength="255" placeholder="e.g. Navratri campaign / VIP invite">
        </div>
    </div>

    <h3 class="mt-4">Applicable Membership Plans</h3>
    <div style="display:flex; gap:1.5rem; flex-wrap:wrap; margin:0.5rem 0 1rem;">
        <label style="display:flex; align-items:center; gap:0.45rem; font-weight:600; cursor:pointer;">
            <input type="radio" name="plan_scope" value="all" <?= $planScope === 'all' ? 'checked' : '' ?> onchange="togglePlanCheckboxes()">
            All Paid Membership Plans
        </label>
        <label style="display:flex; align-items:center; gap:0.45rem; font-weight:600; cursor:pointer;">
            <input type="radio" name="plan_scope" value="selected" <?= $planScope === 'selected' ? 'checked' : '' ?> onchange="togglePlanCheckboxes()">
            Selected Plans Only
        </label>
    </div>

    <div id="planCheckWrap" class="admin-check-grid" style="<?= $planScope === 'all' ? 'opacity:0.55;' : '' ?>">
        <?php foreach ($plans as $p): ?>
            <label>
                <input type="checkbox" name="package_ids[]" value="<?= (int)$p['id'] ?>"
                    <?= in_array((int)$p['id'], $selectedPlanIds, true) ? 'checked' : '' ?>>
                <?= e($p['name']) ?> (₹<?= number_format((float)$p['price'], 0) ?>)
            </label>
        <?php endforeach; ?>
    </div>

    <div style="margin-top: 1.5rem; display: flex; gap: 0.75rem; flex-wrap: wrap;">
        <button class="btn btn-primary"><?= $isEdit ? 'Save Coupon Changes' : 'Create Coupon' ?></button>
        <a href="/admin/coupons" class="btn btn-ghost">Cancel</a>
    </div>
</form>

<script>
function togglePlanCheckboxes() {
    const selected = document.querySelector('input[name="plan_scope"][value="selected"]')?.checked;
    const wrap = document.getElementById('planCheckWrap');
    if (!wrap) return;
    wrap.style.opacity = selected ? '1' : '0.55';
    wrap.querySelectorAll('input[type="checkbox"]').forEach(cb => {
        cb.disabled = !selected;
    });
}
function generateCouponCode() {
    const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    let out = 'SS';
    for (let i = 0; i < 6; i++) {
        out += chars.charAt(Math.floor(Math.random() * chars.length));
    }
    const input = document.getElementById('adminCouponCode');
    if (input) input.value = out;
}
togglePlanCheckboxes();
</script>
