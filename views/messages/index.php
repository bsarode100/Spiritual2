<?php /** @var array $threads */
$viewerId = Auth::id();
if ($threads) preload_member_card_data($threads, $viewerId, 'other_id');
?>
<style>
    .messages-inbox-list { padding: 0; overflow: hidden; }
    .messages-inbox-thread {
        display: grid;
        grid-template-columns: 3.1rem minmax(0, 1fr) auto;
        align-items: center;
        gap: .9rem;
        padding: 1rem 1.15rem;
        color: inherit;
        text-decoration: none;
        border-bottom: 1px solid var(--c-line);
        transition: background-color .16s ease;
    }
    .messages-inbox-thread:last-child { border-bottom: 0; }
    .messages-inbox-thread:hover { background: var(--c-surface, rgba(0, 0, 0, .025)); }
    .messages-inbox-thread:focus-visible { outline: 3px solid var(--c-rose); outline-offset: -3px; }
    .messages-inbox-avatar {
        width: 3.1rem;
        height: 3.1rem;
        overflow: hidden;
        border: 1px solid var(--c-line);
        border-radius: 50%;
        background: var(--c-bg);
    }
    .messages-inbox-avatar img { display: block; width: 100%; height: 100%; object-fit: cover; }
    .messages-inbox-content { min-width: 0; }
    .messages-inbox-heading { display: flex; align-items: baseline; gap: .65rem; min-width: 0; }
    .messages-inbox-name { margin: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .messages-inbox-time { margin-left: auto; flex: 0 0 auto; color: var(--c-muted); font-size: .76rem; white-space: nowrap; }
    .messages-inbox-preview { display: block; margin: .24rem 0 0; overflow: hidden; color: var(--c-muted); font-size: .9rem; line-height: 1.35; text-overflow: ellipsis; white-space: nowrap; }
    .messages-inbox-affordance {
        display: grid;
        width: 2rem;
        height: 2rem;
        place-items: center;
        border: 1px solid var(--c-line);
        border-radius: 50%;
        color: var(--c-rose);
        font-size: 1.35rem;
        line-height: 1;
    }
    .messages-inbox-thread:hover .messages-inbox-affordance { background: var(--c-rose); border-color: var(--c-rose); color: #fff; }
    .messages-inbox-unread { flex: 0 0 auto; font-size: .72rem; padding: .15rem .55rem; }
    @media (max-width: 560px) {
        .messages-inbox-thread { grid-template-columns: 2.7rem minmax(0, 1fr) 1.8rem; gap: .7rem; padding: .85rem .8rem; }
        .messages-inbox-avatar { width: 2.7rem; height: 2.7rem; }
        .messages-inbox-heading { gap: .4rem; }
        .messages-inbox-time { font-size: .7rem; }
        .messages-inbox-preview { font-size: .84rem; }
        .messages-inbox-affordance { width: 1.8rem; height: 1.8rem; font-size: 1.15rem; }
    }
    @media (prefers-reduced-motion: reduce) { .messages-inbox-thread { transition: none; } }
</style>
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
        <div class="admin-card messages-inbox-list">
            <?php foreach ($threads as $t):
                $otherId = (int)$t['other_id'];
                $other = ['id' => $otherId, 'name' => $t['other_name'], 'hide_last_name' => $t['other_hide_last_name'] ?? 0];
                $otherName = display_member_name($other, $viewerId, $otherId);
                $avatar = member_avatar_info($other, $viewerId, $otherId, true);
                $avatarUrl = $avatar['url'] ?? initials_svg_data_uri($otherName);
                $threadTime = $t['last_at'] ?: $t['connected_at'];
            ?>
                <a href="/messages/<?= $otherId ?>" class="messages-inbox-thread">
                    <span class="messages-inbox-avatar" aria-hidden="true">
                        <img src="<?= e($avatarUrl) ?>" alt="" loading="lazy" decoding="async">
                    </span>
                    <span class="messages-inbox-content">
                        <span class="messages-inbox-heading">
                            <strong class="messages-inbox-name"><?= e($otherName) ?></strong>
                            <time class="messages-inbox-time" datetime="<?= e(date('c', strtotime($threadTime))) ?>"><?= e(date('M j · g:i a', strtotime($threadTime))) ?></time>
                            <?php if ((int)$t['unread'] > 0): ?>
                                <span class="pill red messages-inbox-unread"><?= (int)$t['unread'] ?> new</span>
                            <?php endif; ?>
                        </span>
                        <span class="messages-inbox-preview"><?= e($t['last_msg'] ? mb_substr($t['last_msg'], 0, 80) : 'Connected — start the conversation') ?></span>
                    </span>
                    <span class="messages-inbox-affordance" aria-hidden="true">›</span>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div></section>
