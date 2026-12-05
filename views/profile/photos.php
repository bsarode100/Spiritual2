<?php
/** @var array $photos, $profile */
/** @var array $missing */
/** @var int|null $photoLimit */
/** @var array $plan */
$missing = $missing ?? [];
$profile = $profile ?? [];
$photoPrivacy = $profile['photo_privacy'] ?? 'all_members';
$activePhotos = array_values(array_filter($photos, fn($p) => ($p['status'] ?? 'approved') !== 'rejected'));
$rejectedPhotos = array_values(array_filter($photos, fn($p) => ($p['status'] ?? 'approved') === 'rejected'));
$count = count($activePhotos);
$photoLimit = $photoLimit ?? PROFILE_PHOTO_MAX;
$atMax = $photoLimit !== null && $count >= $photoLimit;
$belowMin = $count < PROFILE_PHOTO_MIN;
$needed = max(0, PROFILE_PHOTO_MIN - $count);
// Missing bio fields (everything except the photo requirement itself) — we
// surface these here too, so the user always sees the full "what's blocking
// Express Interest" picture even when they're only on the gallery page.
$bioMissing = array_diff_key($missing, ['photos' => true]);
?>
<section class="section-tight"><div class="container">
    <div class="flex-between mb-3">
        <div><span class="eyebrow">Your gallery</span><h1 style="margin:0;">Photos</h1></div>
        <a href="/dashboard" class="btn btn-ghost btn-sm app-desktop-only">← Dashboard</a>
    </div>

    <?php include __DIR__ . '/../partials/profile_tabs.php'; ?>

    <?php if ($rejectedPhotos): ?>
        <?php $latestRejectedReason = trim((string)($rejectedPhotos[0]['rejection_reason'] ?? '')); ?>
        <div class="photo-reject-banner mb-3" role="alert">
            <div class="photo-reject-banner-title">⚠ <?= count($rejectedPhotos) === 1 ? 'A photo was removed from your public profile' : count($rejectedPhotos) . ' photos were removed from your public profile' ?></div>
            <p class="photo-reject-banner-msg">
                <strong>Reason:</strong> <?= e($latestRejectedReason ?: 'Does not show a clear photo of yourself.') ?>
                — Please upload a clear front-facing photo showing your own face below.
            </p>
        </div>
    <?php endif; ?>

    <?php if ($bioMissing): ?>
        <div class="profile-missing-banner mb-3">
            <strong>Your bio-data also needs a few things.</strong> Photos alone aren't enough to unlock Express Interest — please also complete:
            <ul>
                <?php foreach ($bioMissing as $label): ?>
                    <li><?= e($label) ?></li>
                <?php endforeach; ?>
            </ul>
            <p style="margin: .5rem 0 0;"><a href="/profile/edit">Finish your bio-data →</a></p>
        </div>
    <?php endif; ?>

    <div class="photo-status <?= $belowMin ? 'below-min' : ($atMax ? 'at-max' : 'ok') ?> mb-3">
        <div class="photo-status-count">
            <?= $count ?> of <?= $photoLimit === null ? 'unlimited' : (int)$photoLimit ?> photos uploaded
        </div>
        <?php if ($belowMin): ?>
            <p><strong>At least <?= PROFILE_PHOTO_MIN ?> photos are required</strong> before you can express interest in other seekers. Please add <?= $needed ?> more.</p>
        <?php elseif ($atMax): ?>
            <p>You've reached the photo limit for <?= e($plan['name'] ?? 'your plan') ?>. Upgrade for unlimited profile photos.</p>
        <?php elseif ($photoLimit === null): ?>
            <p>Your current plan includes unlimited profile photos.</p>
        <?php else: ?>
            <p>You have the minimum required. Add up to <?= (int)$photoLimit - $count ?> more if you'd like.</p>
        <?php endif; ?>
    </div>

    <div class="admin-card mb-3">
        <div class="flex-between mb-2" style="gap: 0.75rem;">
            <div>
                <h3 style="margin: 0;">🔒 Photo Privacy</h3>
                <p style="color: var(--c-muted); font-size: 0.92rem; margin: 0.2rem 0 0;">
                    Choose whether registered seekers can view your photos, or protect them for accepted matches only.
                </p>
            </div>
            <a href="/settings#privacy" class="btn btn-ghost btn-sm">All Privacy Settings</a>
        </div>
        <form method="post" action="/profile/photos/privacy" style="display: flex; gap: 0.85rem; flex-wrap: wrap; align-items: center; margin-top: 0.85rem;">
            <?= csrf_field() ?>
            <label class="privacy-check-item" style="margin: 0;">
                <input type="radio" name="photo_privacy" value="all_members" <?= $photoPrivacy === 'all_members' ? 'checked' : '' ?>>
                <span>Visible to Registered Seekers</span>
            </label>
            <label class="privacy-check-item" style="margin: 0;">
                <input type="radio" name="photo_privacy" value="accepted_only" <?= $photoPrivacy === 'accepted_only' ? 'checked' : '' ?>>
                <span>🔒 Accepted Matches Only</span>
            </label>
            <button class="btn btn-primary btn-sm">Save Photo Privacy</button>
        </form>
    </div>

    <div class="admin-card mb-3">
        <?php if ($atMax): ?>
            <p style="color: var(--c-muted); margin: 0;">Photo limit reached. Delete a photo below to add a new one.</p>
        <?php else: ?>
            <form method="post" action="/profile/photos" enctype="multipart/form-data" style="display: flex; gap: 1rem; align-items: end; flex-wrap: wrap;">
                <?= csrf_field() ?>
                <div class="field" style="flex:1; margin-bottom:0;">
                    <label>Add a new photo</label>
                    <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required data-face-check="true" data-face-status="#profileFaceStatus">
                    <span class="field-help">JPG, PNG, or WEBP up to 4MB. Please upload a clear photo showing your own face (no deities, celebrities, or objects).</span>
                </div>
                <button class="btn btn-primary">Upload</button>
            </form>
            <div id="profileFaceStatus" class="face-check-status" role="status" aria-live="polite" style="display: none;"></div>
        <?php endif; ?>
    </div>

    <?php if (!$photos): ?>
        <div class="admin-card text-center" style="padding: 4rem 2rem;">
            <p style="color: var(--c-muted);">No photos yet. Add at least <?= PROFILE_PHOTO_MIN ?> so other seekers can see who you are.</p>
        </div>
    <?php else: ?>
        <div class="photo-grid">
            <?php foreach ($photos as $p):
                $ownerUrl = member_photo_url($p, Auth::id(), $profile, true) ?: upload_url($p['path']);
                $isLocked = ($photoPrivacy === 'accepted_only') || !empty($p['is_private']);
                $isRejected = ($p['status'] ?? 'approved') === 'rejected';
            ?>
                <div class="photo-tile <?= $p['is_primary'] && !$isRejected ? 'primary' : '' ?> <?= $isRejected ? 'is-rejected' : '' ?>">
                    <img src="<?= e($ownerUrl) ?>" alt="" loading="lazy" decoding="async">
                    <?php if ($isRejected): ?>
                        <span class="photo-rejected-pill">✕ Rejected</span>
                        <div class="photo-reject-reason"><?= e(trim((string)($p['rejection_reason'] ?? '')) ?: 'Photo hidden by admin moderation.') ?></div>
                    <?php elseif ($isLocked): ?>
                        <span class="photo-lock-pill">🔒 Protected</span>
                    <?php endif; ?>
                    <div class="photo-actions">
                        <?php if (!$isRejected): ?>
                            <?php if (!$p['is_primary']): ?>
                                <form method="post" action="/profile/photos/<?= (int)$p['id'] ?>/primary">
                                    <?= csrf_field() ?>
                                    <button>Set primary</button>
                                </form>
                            <?php else: ?>
                                <span class="pill gold" style="background: var(--c-saffron-text); color: white;">Primary</span>
                            <?php endif; ?>
                            <?php if ($photoPrivacy !== 'accepted_only'): ?>
                                <form method="post" action="/profile/photos/<?= (int)$p['id'] ?>/toggle-private">
                                    <?= csrf_field() ?>
                                    <button title="<?= !empty($p['is_private']) ? 'Unlock photo for registered members' : 'Lock photo for accepted matches only' ?>">
                                        <?= !empty($p['is_private']) ? '🔓 Unlock' : '🔒 Lock' ?>
                                    </button>
                                </form>
                            <?php endif; ?>
                        <?php endif; ?>
                        <form method="post" action="/profile/photos/<?= (int)$p['id'] ?>/delete" onsubmit="return confirm('Delete this photo?')">
                            <?= csrf_field() ?>
                            <button>Delete</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div></section>
<script type="module" src="<?= asset('js/photo-face-check.js') ?>"></script>
