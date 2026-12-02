<?php
/** @var array $rows, $availableSources */
/** @var string $q, $activity, $platform, $source, $sort */
$activity = $activity ?? '';
$platform = $platform ?? '';
$source   = $source ?? '';
$sort     = $sort ?? 'joined';
$availableSources = $availableSources ?? [];
$hasFilters = $q !== '' || $activity !== '' || $platform !== '' || $source !== '' || $sort !== 'joined';
?>
<div class="admin-head">
    <div><span class="eyebrow">Community</span><h1>Members</h1></div>
</div>

<div class="admin-card mb-3">
    <form method="get" action="/admin/users" class="admin-user-filters">
        <input type="text" name="q" value="<?= e($q) ?>" placeholder="Search name, email, source, campaign...">
        <select name="activity" title="Activity filter">
            <option value="">Any Activity</option>
            <option value="online" <?= $activity === 'online' ? 'selected' : '' ?>>🟢 Online (15 min)</option>
            <option value="24h" <?= $activity === '24h' ? 'selected' : '' ?>>Active Today (24h)</option>
            <option value="7d" <?= $activity === '7d' ? 'selected' : '' ?>>Active Last 7d</option>
            <option value="inactive_30d" <?= $activity === 'inactive_30d' ? 'selected' : '' ?>>Inactive 30d+</option>
        </select>
        <select name="platform" title="Platform filter">
            <option value="">All Platforms</option>
            <option value="app" <?= $platform === 'app' ? 'selected' : '' ?>>📱 Android App</option>
            <option value="web" <?= $platform === 'web' ? 'selected' : '' ?>>🌐 Website</option>
        </select>
        <select name="source" title="Signup source">
            <option value="">All Signup Sources</option>
            <?php foreach ($availableSources as $as):
                $sKey = (string)$as['src'];
            ?>
                <option value="<?= e($sKey) ?>" <?= $source === $sKey ? 'selected' : '' ?>>
                    <?= e(format_signup_source_label($sKey)) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <select name="sort" title="Sort order">
            <option value="joined" <?= $sort === 'joined' ? 'selected' : '' ?>>Sort: Newest Joined</option>
            <option value="active" <?= $sort === 'active' ? 'selected' : '' ?>>Sort: Recently Active</option>
        </select>
        <button class="btn btn-primary btn-sm" type="submit">Apply</button>
        <?php if ($hasFilters): ?>
            <a href="/admin/users" class="btn btn-ghost btn-sm">Reset</a>
        <?php endif; ?>
    </form>
</div>

<div class="admin-card">
    <div class="admin-table-wrap">
        <table class="tbl">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Gender / City</th>
                    <th>Last Active</th>
                    <th>Registered From</th>
                    <th>Status</th>
                    <th>Joined</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="8" style="text-align: center; color: var(--c-muted); padding: 2rem;">No members matched those filters.</td></tr>
            <?php else: ?>
                <?php foreach ($rows as $r):
                    $agoSec = isset($r['active_ago_sec']) ? (int)$r['active_ago_sec'] : null;
                    $isOnline = $agoSec !== null && $agoSec <= 900;
                    $activeTs = $r['last_active_at'] ?: $r['last_login_at'];
                ?>
                    <tr>
                        <td><a href="/admin/users/<?= (int)$r['id'] ?>"><strong><?= e($r['name']) ?></strong></a></td>
                        <td><?= e($r['email']) ?></td>
                        <td>
                            <?= e($r['gender'] ?? '—') ?>
                            <?php if (!empty($r['city'])): ?> · <?= e($r['city']) ?><?php endif; ?>
                        </td>
                        <td>
                            <div style="display: flex; align-items: center; gap: .35rem; flex-wrap: wrap;">
                                <?php if ($isOnline): ?><span class="online-dot" title="Active in last 15 min"></span><?php endif; ?>
                                <span><?= e(relative_time_label($activeTs, $agoSec)) ?></span>
                                <?= format_platform_badge($r['last_platform'] ?? null) ?>
                            </div>
                        </td>
                        <td>
                            <div style="display: flex; flex-direction: column; gap: .2rem;">
                                <span><?= e(format_signup_source_label($r['signup_source'] ?? null, $r['signup_platform'] ?? null)) ?></span>
                                <?php if (!empty($r['signup_campaign'])): ?>
                                    <span style="font-size: .75rem; color: var(--c-muted);">cmp: <?= e($r['signup_campaign']) ?></span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td><span class="pill <?= $r['status']==='active'?'green':($r['status']==='blocked'?'red':'gold') ?>"><?= e($r['status']) ?></span></td>
                        <td><?= date('M j, Y', strtotime($r['created_at'])) ?></td>
                        <td class="actions">
                            <form method="post" action="/admin/users/<?= (int)$r['id'] ?>/toggle"><?= csrf_field() ?><button class="btn btn-ghost btn-sm"><?= $r['status']==='blocked' ? 'Unblock' : 'Block' ?></button></form>
                            <form method="post" action="/admin/users/<?= (int)$r['id'] ?>/delete" onsubmit="return confirm('Delete this member?')"><?= csrf_field() ?><button class="btn btn-ghost btn-sm" style="color: var(--c-maroon); border-color: var(--c-maroon);">Delete</button></form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
