<?php /** @var array $packages @var bool $rzp_enabled @var array|null $me */
$loggedIn = Auth::check();
// A stable slug → row map so the comparison table + ordering can rely on
// the canonical five plans regardless of admin-edited display_order.
$bySlug = [];
foreach ($packages as $p) { if (!empty($p['slug'])) $bySlug[$p['slug']] = $p; }
$order = ['free', 'starter', 'divine', 'soul_elite', 'eternal'];
$ordered = [];
foreach ($order as $s) if (isset($bySlug[$s])) $ordered[] = $bySlug[$s];
foreach ($packages as $p) { if (empty($p['slug']) || !in_array($p['slug'], $order, true)) $ordered[] = $p; }

// Helper — renders a ✓ / ✗ / text cell for the comparison table.
$mark = function ($val) {
    if ($val === true  || $val === 1 || $val === '1') return '<span class="cmp-yes">✓</span>';
    if ($val === false || $val === 0 || $val === '0' || $val === null || $val === '') return '<span class="cmp-no">—</span>';
    return '<span class="cmp-text">' . e((string)$val) . '</span>';
};
$currentPlanSlug = $me['plan']['slug'] ?? null;
?>
<section class="pkg-hero">
    <div class="container text-center">
        <span class="eyebrow">Membership</span>
        <h1>Choose your <em style="color: var(--c-saffron); font-family: var(--f-display);">path</em></h1>
        <p class="pkg-hero-lead">Five plans. Real value. Cancel anytime. Profile verification is 100% free for all members to build authentic trust.</p>
        <?php if ($loggedIn && $me): ?>
            <div class="pkg-hero-meta desktop-membership-section">
                You are on <strong><?= e($me['plan']['name']) ?></strong>
                <?php if ($me['days_left'] !== null): ?>· <?= (int)$me['days_left'] ?> days remaining<?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php if ($loggedIn && $me):
    $contactsText = $me['contacts_left'] === null ? 'Unlimited' : (string)(int)$me['contacts_left'];
    $interestsText = $me['interests_left'] === null ? 'Unlimited' : (string)(int)$me['interests_left'];
    $shortlistsText = $me['shortlists_left'] === null ? 'Unlimited' : (string)(int)$me['shortlists_left'];
?>
<section class="section-tight" style="padding-bottom: 0;">
    <div class="container">
        <div class="mobile-membership-pill mb-3">
            <div class="m-pill-info">
                <span class="m-pill-badge">💎 <?= e($me['plan']['name']) ?></span>
                <span class="m-pill-expiry"><?= $me['days_left'] === null ? 'Lifetime' : (int)$me['days_left'] . ' days remaining' ?></span>
            </div>
            <div style="display: flex; gap: 0.45rem; align-items: center; flex-wrap: wrap;">
                <?php if ((int)$me['boosts_left'] > 0): ?>
                    <form method="post" action="/boost" style="margin:0; display:inline;">
                        <?= csrf_field() ?>
                        <button class="btn btn-primary btn-sm">Use Boost</button>
                    </form>
                <?php endif; ?>
                <a href="/billing" class="m-pill-link">Billing →</a>
            </div>
        </div>

        <div class="membership-card mb-4 desktop-membership-section">
            <div class="membership-main">
                <span class="eyebrow">Current Membership</span>
                <h2><?= e($me['plan']['name']) ?></h2>
                <p><?= e($me['plan']['tagline'] ?? 'Your current membership benefits') ?></p>
                <div class="membership-actions">
                    <a href="#plans" class="btn btn-gold btn-sm">Upgrade Plan</a>
                    <a href="/billing" class="btn btn-ghost btn-sm">Billing &amp; Invoices</a>
                    <?php if ((int)$me['boosts_left'] > 0): ?>
                        <form method="post" action="/boost" style="margin:0; display:inline;">
                            <?= csrf_field() ?>
                            <button class="btn btn-primary btn-sm">Use Boost</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
            <div class="membership-metrics">
                <div><span>Expiry</span><strong><?= $me['expires_at'] ? e(date('M j, Y', strtotime($me['expires_at']))) : 'Lifetime' ?></strong></div>
                <div><span>Days Left</span><strong><?= $me['days_left'] === null ? '-' : (int)$me['days_left'] ?></strong></div>
                <div><span>Contacts Left</span><strong><?= e($contactsText) ?></strong></div>
                <div><span>Interests Left</span><strong><?= e($interestsText) ?></strong></div>
                <div><span>Shortlists Left</span><strong><?= e($shortlistsText) ?></strong></div>
                <div><span>Boosts Left</span><strong><?= (int)$me['boosts_left'] ?></strong></div>
                <div><span>Priority</span><strong><?= e($me['priority_label']) ?></strong></div>
                <div><span>Badge</span><strong><?= $me['badge'] ? e($me['badge']) : 'None' ?></strong></div>
            </div>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="section" id="plans"><div class="container">
    <div class="pkg-grid-modern">
        <?php foreach ($ordered as $p):
            $isFree = ((float)$p['price']) <= 0;
            $isCurrent = $currentPlanSlug && $currentPlanSlug === $p['slug'];
            $classes = 'pkg-modern';
            if (!empty($p['ribbon'])) $classes .= ' has-ribbon';
            if (!empty($p['highlighted'])) $classes .= ' is-featured';
            if ($isCurrent) $classes .= ' is-current';
        ?>
            <div class="<?= $classes ?>">
                <?php if (!empty($p['ribbon'])): ?><div class="pkg-ribbon"><?= e($p['ribbon']) ?></div><?php endif; ?>
                <?php if (!empty($p['savings_badge'])): ?><div class="pkg-savings"><?= e($p['savings_badge']) ?></div><?php endif; ?>

                <div class="pkg-name-modern"><?= e($p['name']) ?></div>
                <?php if (!empty($p['tagline'])): ?><div class="pkg-tag-modern"><?= e($p['tagline']) ?></div><?php endif; ?>

                <div class="pkg-price-modern">
                    <?php if ($isFree): ?>
                        <span class="pkg-price-value">₹0</span>
                        <span class="pkg-price-note">Lifetime</span>
                    <?php else: ?>
                        <span class="pkg-price-value"><small>₹</small><?= number_format((float)$p['price'], 0) ?></span>
                        <span class="pkg-price-note">
                            <?= (int)$p['duration_months'] ?> month<?= ((int)$p['duration_months']) === 1 ? '' : 's' ?>
                            <?php if (!empty($p['monthly_display']) && (int)$p['duration_months'] > 1): ?>
                                · ₹<?= number_format((float)$p['monthly_display'], 0) ?>/mo
                            <?php endif; ?>
                        </span>
                    <?php endif; ?>
                </div>

                <?php
                $features = array_values(array_filter(array_map('trim', explode("\n", (string)($p['features'] ?? ''))), 'strlen'));
                ?>
                <div class="pkg-features-group">
                    <ul class="pkg-features-modern">
                        <?php foreach (array_slice($features, 0, 4) as $f): ?>
                            <li><?= e($f) ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if (count($features) > 4): ?>
                        <details class="pkg-more-features">
                            <summary>All benefits (<?= count($features) ?>)</summary>
                            <ul class="pkg-features-modern">
                                <?php foreach (array_slice($features, 4) as $f): ?>
                                    <li><?= e($f) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </details>
                    <?php endif; ?>
                </div>

                <div class="pkg-cta-modern">
                    <?php if ($isCurrent): ?>
                        <span class="btn btn-ghost btn-block" style="cursor:default;">Current Plan</span>
                    <?php elseif ($isFree): ?>
                        <a href="<?= $loggedIn ? '/dashboard' : '/register' ?>" class="btn btn-ghost btn-block">Start Free</a>
                    <?php elseif ($loggedIn): ?>
                        <a href="/checkout/<?= (int)$p['id'] ?>" class="btn <?= !empty($p['highlighted']) ? 'btn-primary' : 'btn-ghost' ?> btn-block">
                            Choose <?= e($p['name']) ?>
                        </a>
                    <?php else: ?>
                        <a href="/register" class="btn <?= !empty($p['highlighted']) ? 'btn-primary' : 'btn-ghost' ?> btn-block">
                            Get Started
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div></section>

<!-- ================= COMPARISON TABLE ================= -->
<section class="section" style="padding-top: 0;">
<div class="container">
    <div class="text-center mb-3">
        <span class="eyebrow">Features</span>
        <h2>Compare all plans</h2>
    </div>
    <p class="pkg-cmp-hint">Scroll sideways to compare all plans.</p>
    <div class="pkg-cmp-wrap" role="region" aria-label="Compare membership plans" tabindex="0">
    <table class="pkg-cmp">
        <thead>
            <tr>
                <th class="cmp-row-label">&nbsp;</th>
                <?php foreach ($ordered as $p): ?>
                    <th class="<?= !empty($p['highlighted']) ? 'is-highlight' : '' ?>">
                        <?= e($p['name']) ?>
                        <?php if (!empty($p['ribbon'])): ?><div class="cmp-hd-ribbon"><?= e($p['ribbon']) ?></div><?php endif; ?>
                    </th>
                <?php endforeach; ?>
            </tr>
        </thead>
        <tbody>
            <?php
            $rows = [
                'Duration' => function($p) { $m = (int)$p['duration_months']; return $m === 0 ? 'Lifetime' : $m . ' month' . ($m === 1 ? '' : 's'); },
                'Send Interests' => function($p) { return (int)$p['interests_per_month'] === 0 ? 'Unlimited' : $p['interests_per_month'] . '/month'; },
                'View Profile Photos' => function($p) { return (int)$p['unlimited_photos'] === 1 ? 'Unlimited' : 'Limited'; },
                'View Contact Details' => function($p) { $c = (int)$p['contacts_limit']; return ((float)$p['price']) === 0.0 ? false : ($c === 0 ? 'Unlimited' : (string)$c); },
                'Chat with Accepted Matches' => function($p) { return true; },
                'Unlimited Search' => function($p) { return (int)$p['unlimited_search'] === 1; },
                'Basic Search Filters' => function($p) { return true; },
                'Advanced Search Filters' => function($p) { return (int)$p['advanced_search'] === 1; },
                'See Who Viewed Profile' => function($p) { return (int)$p['see_who_viewed'] === 1; },
                'See Who Shortlisted You' => function($p) { return (int)$p['see_who_shortlisted'] === 1; },
                'Incognito Browsing' => function($p) { return plan_can($p, 'incognito'); },
                'Shortlist Profiles' => function($p) { $s = (int)$p['shortlist_limit']; return $s === 0 ? 'Unlimited' : (string)$s; },
                'Priority in Search Results' => function($p) {
                    return ['Lowest','Standard','Medium','High','Highest'][max(0, min(4, ((int)$p['priority_rank']) - 1))];
                },
                'Featured Profile' => function($p) {
                    if ((int)$p['always_featured'] === 1) return 'Always';
                    return (int)$p['featured_days'] > 0 ? ((int)$p['featured_days'] . ' days') : false;
                },
                'Profile Boost' => function($p) { return (int)$p['boosts_per_month'] > 0 ? ($p['boosts_per_month'] . '/month') : false; },
                'Customer Support' => function($p) { return $p['support_tier'] ?: 'Email'; },
                'Match Suggestions' => function($p) { return $p['match_suggestions'] ?: 'Basic'; },
                'Premium Membership Badge' => function($p) { return (int)$p['premium_badge'] === 1; },
            ];
            foreach ($rows as $label => $fn): ?>
                <tr>
                    <td class="cmp-row-label"><?= e($label) ?></td>
                    <?php foreach ($ordered as $p): ?>
                        <td class="<?= !empty($p['highlighted']) ? 'is-highlight' : '' ?>"><?= $mark($fn($p)) ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
</section>

<section class="section-tight"><div class="container text-center">
    <p style="color: var(--c-ink-soft); max-width: 720px; margin: 0 auto 1rem;">
        Looking for a quick tune-up instead of a full plan?
        <a href="/addons">See add-ons →</a> or <a href="/verification">verify your profile →</a>.
    </p>
    <?php if ($rzp_enabled): ?>
        <p style="color: var(--c-muted);">🔒 Instant 0% fee payments via <strong>UPI</strong> (Google Pay, PhonePe, Paytm, BHIM). Or <a href="/payment-details"><strong>view bank transfer details →</strong></a></p>
    <?php else: ?>
        <p style="color: var(--c-muted);">Ready to upgrade? See <a href="/payment-details"><strong>payment details →</strong></a> for UPI ID and bank account.</p>
    <?php endif; ?>
</div></section>

<!-- Sticky mobile-only Upgrade CTA -->
<div class="pkg-sticky-mobile">
    <a href="#plans" class="btn btn-gold btn-block">Upgrade now</a>
</div>
