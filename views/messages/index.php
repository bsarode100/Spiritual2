<?php /** @var array $threads */ ?>
<section class="section-tight"><div class="container">
    <div class="flex-between mb-4" style="flex-wrap: wrap; gap: .5rem;">
        <div><span class="eyebrow">Conversations</span><h1 style="margin:0;">Messages</h1></div>
        <div class="flex gap-1 app-desktop-only" style="flex-wrap: wrap;">
            <a href="/browse" class="btn btn-ghost btn-sm">🔍 Browse Profiles</a>
            <a href="/dashboard" class="btn btn-ghost btn-sm">🏠 Dashboard</a>
        </div>
    </div>

    <?php if (!$threads): ?>
        <div class="admin-card text-center" style="padding: 4rem 2rem;">
            <p style="font-family: var(--f-display); font-size: 1.4rem;">No conversations yet.</p>
            <p style="color: var(--c-muted);">Once an interest is accepted, you can begin a conversation here.</p>
            <a href="/browse" class="btn btn-primary mt-2">Browse Profiles →</a>
        </div>
    <?php else: ?>
        <div class="admin-card" style="padding: 0;">
            <?php foreach ($threads as $t): ?>
                <a href="/messages/<?= (int)$t['other_id'] ?>" class="msg-thread" style="border-bottom: 1px solid var(--c-line);">
                    <div class="flex-between" style="gap: .8rem;">
                        <h4><?= e(display_member_name(['id' => $t['other_id'], 'name' => $t['other_name'], 'hide_last_name' => $t['other_hide_last_name'] ?? 0], Auth::id(), (int)$t['other_id'])) ?></h4>
                        <?php if ((int)$t['unread'] > 0): ?>
                            <span class="pill red" style="font-size: .72rem; padding: .15rem .55rem;"><?= (int)$t['unread'] ?> new</span>
                        <?php endif; ?>
                    </div>
                    <p><?= e($t['last_msg'] ? mb_substr($t['last_msg'], 0, 80) : 'Connected — start the conversation') ?></p>
                    <?php $threadTime = $t['last_at'] ?: $t['connected_at']; ?>
                    <div style="color: var(--c-muted); font-size: .76rem; margin-top: .3rem;"><?= date('M j · g:i a', strtotime($threadTime)) ?></div>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div></section>
