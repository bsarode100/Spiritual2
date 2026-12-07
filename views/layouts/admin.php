<?php /** @var string $content */ ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover, interactive-widget=resizes-content">
<title>Admin — <?= e(setting('site_name','SpiritualShaadi')) ?></title>
<link rel="icon" type="image/png" href="<?= asset('images/logo.png') ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
</head>
<body class="<?= is_native_app() ? 'admin-body is-native-app is-authenticated' : 'admin-body is-authenticated' ?>" data-auth="1" data-role="admin">
<div class="admin-shell">
    <aside class="admin-side">
        <div class="admin-side-top">
            <a href="/admin" class="brand">
                <div class="brand-icon"><span style="font-family: serif;">ॐ</span></div>
                <span>Admin</span>
            </a>
            <button type="button" class="admin-menu-toggle" id="adminMenuToggle" aria-expanded="false" aria-controls="adminNav">
                <span aria-hidden="true">☰</span>
                <span>Menu</span>
            </button>
        </div>
        <?php $cur = $_SERVER['REQUEST_URI'] ?? ''; ?>
        <ul class="admin-nav" id="adminNav">
            <li><a href="/admin/subscribers" class="<?= str_contains($cur,'/admin/subscribers') ? 'is-active' : '' ?>">Subscribers</a></li>
            <li><a href="/admin/revenue" class="<?= str_contains($cur,'/admin/revenue') ? 'is-active' : '' ?>">💰 Revenue</a></li>
            <li><a href="/admin/verification" class="<?= str_contains($cur,'/admin/verification') ? 'is-active' : '' ?>">Verification</a></li>
            <li><a href="/admin/photos"       class="<?= str_contains($cur,'/admin/photos') ? 'is-active' : '' ?>">📸 Photos</a></li>
            <li><a href="/admin"          class="<?= $cur === '/admin' ? 'is-active' : '' ?>">📊 Dashboard</a></li>
            <li><a href="/admin/users"    class="<?= str_contains($cur,'/admin/users') ? 'is-active' : '' ?>">👥 Members</a></li>
            <li><a href="/admin/blog"     class="<?= str_contains($cur,'/admin/blog') ? 'is-active' : '' ?>">📝 Blog</a></li>
            <li><a href="/admin/stories"  class="<?= str_contains($cur,'/admin/stories') ? 'is-active' : '' ?>">💞 Happy Stories</a></li>
            <li><a href="/admin/packages" class="<?= str_contains($cur,'/admin/packages') ? 'is-active' : '' ?>">💎 Packages</a></li>
            <li><a href="/admin/coupons"  class="<?= str_contains($cur,'/admin/coupons') ? 'is-active' : '' ?>">🎟️ Coupons</a></li>
            <li><a href="/admin/youpi" class="<?= str_contains($cur,'/admin/youpi') ? 'is-active' : '' ?>">⚡ YouPI Gateway</a></li>
            <li><a href="/admin/payment-details" class="<?= str_contains($cur,'/admin/payment-details') ? 'is-active' : '' ?>">💳 Payment Details</a></li>
            <li><a href="/admin/razorpay" class="<?= str_contains($cur,'/admin/razorpay') ? 'is-active' : '' ?>">🪙 Razorpay Gateway</a></li>
            <li><a href="/admin/pages"    class="<?= str_contains($cur,'/admin/pages') ? 'is-active' : '' ?>">📄 Pages</a></li>
            <li><a href="/admin/settings" class="<?= str_contains($cur,'/admin/settings') ? 'is-active' : '' ?>">⚙️ Site Settings</a></li>
            <li><a href="/admin/messages" class="<?= str_contains($cur,'/admin/messages') ? 'is-active' : '' ?>">✉️ Contact Messages</a></li>
            <li style="margin-top: 2rem; border-top: 1px solid rgba(255,248,238,.2); padding-top: 1rem;">
                <a href="/admin/profile">👤 My Profile</a></li>
            <li><a href="/" target="_blank">🌐 View Site</a></li>
            <li><a href="/logout">🚪 Sign out</a></li>
        </ul>
    </aside>

    <main class="admin-main">
        <?php if ($msg = flash('success')): ?>
            <?php
            // Flash messages with a "|URL" suffix render the URL as a copyable code block.
            [$msgText, $msgUrl] = array_pad(explode('|', $msg, 2), 2, null);
            ?>
            <div class="flash flash-success">
                <?= e($msgText) ?>
                <?php if ($msgUrl): ?>
                    <div style="margin-top: .75rem; display:flex; gap:.5rem; align-items:center; flex-wrap: wrap;">
                        <input type="text" value="<?= e($msgUrl) ?>" readonly onclick="this.select()"
                               style="flex:1; min-width: 180px; padding:.5rem; border:1px solid var(--c-cream-2); border-radius:6px; font-family:monospace; font-size:.85rem;">
                        <button type="button" class="btn btn-ghost btn-sm"
                                onclick="navigator.clipboard.writeText('<?= e($msgUrl) ?>').then(()=>{this.textContent='Copied ✓'})">Copy</button>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($msg = flash('error')):   ?><div class="flash flash-error"><?= e($msg)   ?></div><?php endif; ?>
        <?= $content ?>
    </main>
</div>
<script src="<?= asset('js/app.js') ?>"></script>
<script>
(function () {
    const btn = document.getElementById('adminMenuToggle');
    const nav = document.getElementById('adminNav');
    if (!btn || !nav) return;
    const setOpen = (open) => {
        nav.classList.toggle('is-open', open);
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    };
    btn.addEventListener('click', (e) => {
        e.stopPropagation();
        setOpen(!nav.classList.contains('is-open'));
    });
    nav.addEventListener('click', (e) => {
        if (e.target.closest('a')) setOpen(false);
    });
    document.addEventListener('click', (e) => {
        if (nav.classList.contains('is-open') && !nav.contains(e.target) && !btn.contains(e.target)) {
            setOpen(false);
        }
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && nav.classList.contains('is-open')) setOpen(false);
    });
})();
</script>
</body>
</html>
