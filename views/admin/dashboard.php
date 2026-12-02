<?php /** @var array $stats, $activityStats, $recentlyActive, $signupSources, $recent */
$activityStats  = $activityStats ?? [];
$recentlyActive = $recentlyActive ?? [];
$signupSources  = $signupSources ?? [];
$onlineTotal    = (int)($activityStats['online_total'] ?? 0);
$onlineApp      = (int)($activityStats['online_app'] ?? 0);
$active24h      = (int)($activityStats['active_24h'] ?? 0);
$active24hApp   = (int)($activityStats['active_24h_app'] ?? 0);
$active7d       = (int)($activityStats['active_7d'] ?? 0);
$active7dApp    = (int)($activityStats['active_7d_app'] ?? 0);
$signupsApp     = (int)($activityStats['signups_app'] ?? 0);
$signupsWeb     = (int)($activityStats['signups_web'] ?? 0);
?>
<div class="admin-head">
    <div>
        <span class="eyebrow">Overview</span>
        <h1>Dashboard</h1>
    </div>
    <div style="display: flex; align-items: center; gap: .75rem; flex-wrap: wrap;">
        <form method="post" action="/admin/test-mail" style="margin: 0;">
            <?= csrf_field() ?>
            <button class="btn btn-ghost btn-sm">Send test email</button>
        </form>
        <span style="color: var(--c-muted);"><?= date('l, F j, Y') ?></span>
    </div>
</div>

<div class="stat-cards mb-4">
    <div class="stat-card"><div class="label">Members</div><div class="value"><?= number_format((int)$stats['members']) ?></div></div>
    <div class="stat-card"><div class="label">Active</div><div class="value" style="color: #2E7D32;"><?= number_format((int)$stats['active']) ?></div></div>
    <div class="stat-card"><div class="label">Blocked</div><div class="value" style="color: var(--c-maroon);"><?= number_format((int)$stats['blocked']) ?></div></div>
    <div class="stat-card"><div class="label">Interests</div><div class="value"><?= number_format((int)$stats['interests']) ?></div></div>
</div>

<div class="stat-cards mb-4">
    <div class="stat-card">
        <div class="label">🟢 Online (15 min)</div>
        <div class="value" style="color: #15803d;"><?= number_format($onlineTotal) ?></div>
        <div class="stat-sub"><?= $onlineApp ?> App · <?= max(0, $onlineTotal - $onlineApp) ?> Web</div>
    </div>
    <div class="stat-card">
        <div class="label">Active Today (24h)</div>
        <div class="value"><?= number_format($active24h) ?></div>
        <div class="stat-sub"><?= $active24hApp ?> App · <?= max(0, $active24h - $active24hApp) ?> Web</div>
    </div>
    <div class="stat-card">
        <div class="label">Active This Week</div>
        <div class="value"><?= number_format($active7d) ?></div>
        <div class="stat-sub"><?= $active7dApp ?> App · <?= max(0, $active7d - $active7dApp) ?> Web</div>
    </div>
    <div class="stat-card">
        <div class="label">Tracked Signups</div>
        <div class="value"><?= number_format($signupsApp + $signupsWeb) ?></div>
        <div class="stat-sub"><?= $signupsApp ?> 📱 App · <?= $signupsWeb ?> 🌐 Web</div>
    </div>
</div>

<div class="stat-cards mb-4">
    <div class="stat-card"><div class="label">Blog Posts</div><div class="value"><?= (int)$stats['posts'] ?></div></div>
    <div class="stat-card"><div class="label">Happy Stories</div><div class="value"><?= (int)$stats['stories'] ?></div></div>
    <div class="stat-card"><div class="label">Packages</div><div class="value"><?= (int)$stats['packages'] ?></div></div>
    <div class="stat-card"><div class="label">Unread Mail</div><div class="value" style="color: var(--c-saffron);"><?= (int)$stats['messages'] ?></div></div>
</div>
<div class="stat-cards mb-4">
    <div class="stat-card"><div class="label">Active Subscribers</div><div class="value"><?= number_format((int)$stats['subscribers']) ?></div></div>
    <div class="stat-card"><div class="label">Plan Revenue</div><div class="value">Rs <?= number_format((float)$stats['revenue'], 0) ?></div></div>
    <div class="stat-card"><div class="label">Revenue Report</div><div class="value" style="font-size: 1rem;"><a href="/admin/revenue">View</a></div></div>
    <div class="stat-card"><div class="label">Pricing Matrix</div><div class="value" style="font-size: 1rem;"><a href="/admin/packages">Edit</a></div></div>
</div>

<div class="admin-analytics-grid mb-4">
    <div class="admin-card">
        <div class="flex-between mb-3">
            <h3 style="margin: 0;">Recently Active Members</h3>
            <a href="/admin/users?sort=active" class="btn btn-ghost btn-sm">All Activity →</a>
        </div>
        <?php if (!$recentlyActive): ?>
            <p style="color: var(--c-muted); font-size: .9rem;">Activity timestamps will populate as members browse the app or website.</p>
        <?php else: ?>
            <div class="admin-table-wrap">
                <table class="tbl">
                    <thead><tr><th>Member</th><th>Platform</th><th>Last Seen</th></tr></thead>
                    <tbody>
                    <?php foreach ($recentlyActive as $ra):
                        $agoSec = isset($ra['active_ago_sec']) ? (int)$ra['active_ago_sec'] : null;
                        $isOnline = $agoSec !== null && $agoSec <= 900;
                        $activeTs = $ra['last_active_at'] ?: $ra['last_login_at'];
                    ?>
                        <tr>
                            <td>
                                <a href="/admin/users/<?= (int)$ra['id'] ?>"><strong><?= e($ra['name']) ?></strong></a>
                                <?php if (!empty($ra['city'])): ?>
                                    <div style="font-size: .78rem; color: var(--c-muted);"><?= e($ra['city']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= format_platform_badge($ra['last_platform'] ?? null) ?></td>
                            <td>
                                <?php if ($isOnline): ?><span class="online-dot" title="Active in last 15 min"></span><?php endif; ?>
                                <?= e(relative_time_label($activeTs, $agoSec)) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="admin-card">
        <div class="flex-between mb-3">
            <h3 style="margin: 0;">Where Users Register From</h3>
            <span style="font-size: .8rem; color: var(--c-muted);">Platform &amp; Source</span>
        </div>
        <?php if (!$signupSources): ?>
            <p style="color: var(--c-muted); font-size: .9rem;">No registrations yet.</p>
        <?php else: ?>
            <?php $maxSrc = max(1, (int)max(array_column($signupSources, 'total_cnt'))); ?>
            <div class="admin-table-wrap">
                <table class="tbl">
                    <thead><tr><th>Source</th><th>Platform</th><th>7d</th><th>30d</th><th>Total</th></tr></thead>
                    <tbody>
                    <?php foreach ($signupSources as $ss):
                        $srcKey = (string)$ss['src'];
                        $cnt    = (int)$ss['total_cnt'];
                        $pct    = min(100, (int)round(($cnt / $maxSrc) * 100));
                    ?>
                        <tr>
                            <td>
                                <a href="/admin/users?source=<?= urlencode($srcKey) ?>">
                                    <strong><?= e(format_signup_source_label($srcKey, $ss['platform'] ?? null)) ?></strong>
                                </a>
                                <div class="source-bar-track"><div class="source-bar-fill" style="width: <?= $pct ?>%;"></div></div>
                            </td>
                            <td><?= format_platform_badge($ss['platform'] ?? null) ?></td>
                            <td><?= number_format((int)$ss['d7_cnt']) ?></td>
                            <td><?= number_format((int)$ss['d30_cnt']) ?></td>
                            <td><strong><?= number_format($cnt) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="admin-card">
    <h3 style="margin-bottom: 1.2rem;">Recent registrations</h3>
    <div class="admin-table-wrap">
        <table class="tbl">
            <thead><tr><th>Name</th><th>Email</th><th>Gender</th><th>City</th><th>Source</th><th>Joined</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($recent as $r): ?>
                <tr>
                    <td><?= e($r['name']) ?></td>
                    <td><?= e($r['email']) ?></td>
                    <td><?= e($r['gender'] ?? '—') ?></td>
                    <td><?= e($r['city'] ?? '—') ?></td>
                    <td>
                        <?= format_platform_badge($r['signup_platform'] ?? null) ?>
                        <span style="font-size: .8rem; color: var(--c-muted); margin-left: .25rem;">
                            <?= e(format_signup_source_label($r['signup_source'] ?? null, $r['signup_platform'] ?? null)) ?>
                        </span>
                    </td>
                    <td><?= e(date('M j, Y', strtotime($r['created_at']))) ?></td>
                    <td><a href="/admin/users/<?= (int)$r['id'] ?>" class="btn btn-ghost btn-sm">View</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
