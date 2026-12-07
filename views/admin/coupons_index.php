<?php /** @var array $coupons, $stats, $recentRedemptions */ ?>
<div class="admin-head">
    <div>
        <span class="eyebrow">Promotions</span>
        <h1>Promo Coupons</h1>
    </div>
    <a href="/admin/coupons/new" class="btn btn-primary">+ Create Coupon</a>
</div>

<div class="stat-cards mb-4">
    <div class="stat-card"><div class="label">Active Coupons</div><div class="value" style="color:#1B7A43;"><?= number_format((int)$stats['active']) ?></div></div>
    <div class="stat-card"><div class="label">Expired</div><div class="value" style="color:var(--c-saffron-text);"><?= number_format((int)$stats['expired']) ?></div></div>
    <div class="stat-card"><div class="label">Cancelled</div><div class="value" style="color:var(--c-maroon);"><?= number_format((int)$stats['cancelled']) ?></div></div>
    <div class="stat-card">
        <div class="label">Redemptions</div>
        <div class="value"><?= number_format((int)$stats['redemptions']) ?></div>
        <div class="stat-sub">₹<?= number_format((float)$stats['discount_total'], 0) ?> total discount</div>
    </div>
</div>

<div class="admin-card mb-4">
    <h3 style="margin-bottom: 1rem;">All Coupons (1 Use Per Member)</h3>
    <?php if (!$coupons): ?>
        <p style="color: var(--c-muted);">No coupons created yet. Click <strong>+ Create Coupon</strong> to add your first promo code.</p>
    <?php else: ?>
        <table class="tbl">
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Discount</th>
                    <th>Applicable Plans</th>
                    <th>Uses</th>
                    <th>Expiry</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($coupons as $c):
                $isCancelled = ($c['status'] ?? '') === 'cancelled';
                $isExpired   = !$isCancelled && !empty($c['expires_at']) && strtotime((string)$c['expires_at']) < time();
                $statusLabel = $isCancelled ? 'Cancelled' : ($isExpired ? 'Expired' : 'Active');
                $statusClass = $isCancelled ? 'red' : ($isExpired ? 'gold' : 'green');
                $usedCount   = (int)($c['used_count'] ?? 0);
                $maxUses     = $c['max_uses'] !== null ? (int)$c['max_uses'] : null;
            ?>
                <tr>
                    <td>
                        <code style="font-size: 0.95rem; font-weight: 700; color: var(--c-ink);"><?= e($c['code']) ?></code>
                        <?php if (!empty($c['notes'])): ?>
                            <br><span style="color: var(--c-muted); font-size: .8rem;"><?= e($c['notes']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <strong><?= (int)$c['discount_percent'] ?>% OFF</strong>
                        <?php if ((int)$c['discount_percent'] >= 100 && ($c['max_discount_amount'] === null || (float)$c['max_discount_amount'] <= 0)): ?>
                            <br><span class="pill green" style="margin-top:2px;">100% Free</span>
                        <?php elseif ($c['max_discount_amount'] !== null && (float)$c['max_discount_amount'] > 0): ?>
                            <br><span style="color: var(--c-muted); font-size: .8rem;">Up to ₹<?= number_format((float)$c['max_discount_amount'], 0) ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ((int)$c['apply_all_plans'] === 1): ?>
                            <span class="pill">All Paid Plans</span>
                        <?php elseif (!empty($c['plan_names'])): ?>
                            <span style="font-size: .88rem; color: var(--c-ink);"><?= e($c['plan_names']) ?></span>
                        <?php else: ?>
                            <span style="color: var(--c-muted);">No plans selected</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <strong><?= number_format($usedCount) ?></strong><?= $maxUses ? ' / ' . number_format($maxUses) : ' / ∞' ?>
                        <br><span style="color: var(--c-muted); font-size: .78rem;">₹<?= number_format((float)($c['total_discount'] ?? 0), 0) ?> saved</span>
                    </td>
                    <td>
                        <?= e(date('M j, Y', strtotime((string)$c['expires_at']))) ?>
                        <?php if ($isExpired): ?>
                            <br><span style="color: var(--c-saffron-text); font-size: .78rem;">Ended</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="pill <?= $statusClass ?>"><?= $statusLabel ?></span>
                        <?php if ($isCancelled && !empty($c['cancelled_at'])): ?>
                            <br><span style="color: var(--c-muted); font-size: .75rem;"><?= e(date('M j', strtotime((string)$c['cancelled_at']))) ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="actions" style="flex-wrap: wrap;">
                        <a href="/admin/coupons/<?= (int)$c['id'] ?>/edit" class="btn btn-ghost btn-sm">Edit</a>
                        <?php if (!$isCancelled): ?>
                            <form method="post" action="/admin/coupons/<?= (int)$c['id'] ?>/cancel" onsubmit="return confirm('Cancel coupon <?= e(addslashes($c['code'])) ?>? Members will no longer be able to apply it.');">
                                <?= csrf_field() ?>
                                <button class="btn btn-ghost btn-sm" style="color: var(--c-maroon);">Cancel</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($usedCount === 0): ?>
                            <form method="post" action="/admin/coupons/<?= (int)$c['id'] ?>/delete" onsubmit="return confirm('Permanently delete unused coupon <?= e(addslashes($c['code'])) ?>?');">
                                <?= csrf_field() ?>
                                <button class="btn btn-ghost btn-sm" style="color: #64748b;">Delete</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<div class="admin-card">
    <h3 style="margin-bottom: 1rem;">Recent Redemptions</h3>
    <?php if (empty($recentRedemptions)): ?>
        <p style="color: var(--c-muted);">No coupons have been redeemed yet.</p>
    <?php else: ?>
        <table class="tbl">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Coupon</th>
                    <th>Member</th>
                    <th>Plan</th>
                    <th>Original</th>
                    <th>Discount</th>
                    <th>Paid</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($recentRedemptions as $r): ?>
                <tr>
                    <td><?= e(date('M j, Y H:i', strtotime($r['redeemed_at']))) ?></td>
                    <td><code><?= e($r['coupon_code']) ?></code></td>
                    <td>
                        <strong><?= e($r['user_name']) ?></strong>
                        <br><span style="color: var(--c-muted); font-size: .78rem;"><?= e($r['user_email']) ?></span>
                    </td>
                    <td><?= e($r['package_name'] ?? '—') ?></td>
                    <td>₹<?= number_format((float)$r['original_amount'], 0) ?></td>
                    <td style="color:#1B7A43; font-weight:600;">−₹<?= number_format((float)$r['discount_amount'], 0) ?></td>
                    <td><strong>₹<?= number_format((float)$r['final_amount'], 0) ?></strong></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
