<?php /** @var array $rows */ ?>
<section class="section-tight"><div class="container">
    <div class="flex-between mb-4" style="flex-wrap: wrap; gap: .5rem;">
        <div><span class="eyebrow">Saved for later</span><h1 style="margin:0;">Shortlist</h1></div>
        <div class="flex gap-1 app-desktop-only" style="flex-wrap: wrap;">
            <a href="/browse" class="btn btn-ghost btn-sm">🔍 Browse Profiles</a>
            <a href="/dashboard" class="btn btn-ghost btn-sm">🏠 Dashboard</a>
        </div>
    </div>

    <?php include __DIR__ . '/../partials/activity_tabs.php'; ?>
    <?php if (!$rows): ?>
        <div class="admin-card text-center" style="padding: 3rem;">
            <p style="color: var(--c-muted); margin: 0;">No shortlisted profiles yet. ⭐ Shortlist any profile you'd like to revisit.</p>
        </div>
    <?php else: ?>
        <div class="profiles-grid">
            <?php $viewerId = Auth::id(); foreach ($rows as $idx => $m):
                $age = age_from_dob($m['dob']);
                $mName = display_member_name($m, $viewerId, (int)$m['id']);
                $av = member_avatar_info($m, $viewerId, (int)$m['id'], true);
                $imgAttr = $idx < 3 ? 'fetchpriority="high" decoding="async"' : 'loading="lazy" decoding="async"'; ?>
                <article class="profile-card">
                    <div class="profile-photo">
                        <?php if (!empty($av['locked'])): ?>
                            <div class="photo-locked-box">
                                <span class="lock-icon">🔒</span>
                                <strong>Photo Protected</strong>
                                <span>Visible to accepted matches</span>
                            </div>
                        <?php else: ?>
                            <img src="<?= e($av['url']) ?>" alt="<?= e($mName) ?>" <?= $imgAttr ?>>
                        <?php endif; ?>
                        <?php if ($m['spiritual_path']): ?><span class="profile-badge"><?= e($m['spiritual_path']) ?></span><?php endif; ?>
                    </div>
                    <div class="profile-body">
                        <h3><?= e($mName) ?><?php if ($age): ?>, <?= $age ?><?php endif; ?></h3>
                        <?= verified_badge($m['verified_tier'] ?? null, 'sm') ?>
                        <div class="profile-meta"><?= e($m['profession'] ?: 'Seeker') ?> · <?= e($m['city']) ?></div>
                        <p class="profile-about"><?= e($m['about_me'] ?? '') ?></p>
                        <a href="/member/<?= (int)$m['id'] ?>" class="btn btn-ghost btn-sm">View Profile</a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div></section>
