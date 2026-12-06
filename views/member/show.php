<?php
/** @var array $u, $sp, $photos, $viewerPlan, $contactPermission; @var array|null $interest; @var bool $shortlisted, $canMessage, $isComplete, $contactUnlocked, $targetFeatured, $targetBoosted, $viewerIncomplete; @var int|null $contactsLeft; @var int $lockedPhotoCount, $lockedPlanCount, $prevId, $nextId; @var string|null $targetBadge; @var string $displayName */
$age = age_from_dob($u['dob']);
$viewerId = Auth::id();
$displayName = $displayName ?? display_member_name($u, $viewerId, (int)$u['id']);
$lockedPhotoCount = $lockedPhotoCount ?? 0;
$lockedPlanCount = $lockedPlanCount ?? 0;
$viewerIncomplete = $viewerIncomplete ?? false;
$contactPermission = $contactPermission ?? can_unlock_member_contact($viewerId, $u, $interest ?? null);
$canUnlockContact = plan_can($viewerPlan, 'view_contacts') && ($contactsLeft === null || $contactsLeft > 0);
?>
<section class="section-tight member-profile-section" data-prev-url="<?= !empty($prevId) ? '/member/' . (int)$prevId : '' ?>" data-next-url="<?= !empty($nextId) ? '/member/' . (int)$nextId : '' ?>">
<div class="container">
    <?php if ($viewerIncomplete): ?>
        <div class="browse-gate-banner is-compact">
            <div class="browse-gate-copy">
                <strong>Complete your profile to connect &amp; explore all pages</strong>
                <span>You can preview this match now. Finish your required details to send interests and unlock Page 2+.</span>
            </div>
            <a href="/profile/edit" class="btn btn-gold btn-sm">Complete Profile →</a>
        </div>
    <?php endif; ?>
    <!-- Top Profile Navigation Bar (Jeevansathi Style: Prev | Matches | Next + Mobile Swipe Hint) -->
    <div class="profile-nav-bar flex-between mb-3">
        <?php if (!empty($prevId)): ?>
            <a href="/member/<?= (int)$prevId ?>" class="btn btn-ghost btn-sm profile-nav-btn profile-nav-prev" title="Previous Profile (← Arrow / Swipe Right)">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
                <span>Prev Profile</span>
            </a>
        <?php else: ?>
            <span class="btn btn-ghost btn-sm profile-nav-btn disabled" style="opacity: 0.35; pointer-events: none;">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
                <span>Prev Profile</span>
            </span>
        <?php endif; ?>

        <div class="profile-nav-center text-center">
            <a href="/browse" class="btn btn-ghost btn-sm profile-nav-matches">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                <span>All Matches</span>
            </a>
            <div class="swipe-hint-pill">👈 Swipe to switch 👉</div>
        </div>

        <?php if (!empty($nextId)): ?>
            <a href="/member/<?= (int)$nextId ?>" class="btn btn-ghost btn-sm profile-nav-btn profile-nav-next" title="Next Profile (→ Arrow / Swipe Left)">
                <span>Next Profile</span>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg>
            </a>
        <?php else: ?>
            <span class="btn btn-ghost btn-sm profile-nav-btn disabled" style="opacity: 0.35; pointer-events: none;">
                <span>Next Profile</span>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg>
            </span>
        <?php endif; ?>
    </div>

    <!-- Floating Side Navigation Arrows (Desktop / Tablet) -->
    <?php if (!empty($prevId)): ?>
        <a href="/member/<?= (int)$prevId ?>" class="profile-float-arrow arrow-prev" title="Previous Profile (← Arrow / Swipe Right)" aria-label="Previous Profile">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
        </a>
    <?php endif; ?>
    <?php if (!empty($nextId)): ?>
        <a href="/member/<?= (int)$nextId ?>" class="profile-float-arrow arrow-next" title="Next Profile (→ Arrow / Swipe Left)" aria-label="Next Profile">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg>
        </a>
    <?php endif; ?>

    <?php
    $galleryItems = [];
    if ($photos) {
        $primaryIdx = 0;
        foreach ($photos as $ph) {
            $phUrl = $ph['view_url'] ?? member_photo_url($ph, $viewerId, $u);
            $phThumb = $ph['thumb_url'] ?? member_photo_url($ph, $viewerId, $u, true) ?? $phUrl;
            if (!$phUrl) continue;
            $galleryItems[] = [
                'full' => $phUrl,
                'thumb' => $phThumb ?: $phUrl,
                'is_primary' => !empty($ph['is_primary']),
            ];
        }
        foreach ($galleryItems as $idx => $gItem) {
            if ($gItem['is_primary']) {
                $primaryIdx = $idx;
                break;
            }
        }
        if ($primaryIdx > 0) {
            $primaryItem = $galleryItems[$primaryIdx];
            array_splice($galleryItems, $primaryIdx, 1);
            array_unshift($galleryItems, $primaryItem);
        }
    }
    $totalUnlockedPhotos = count($galleryItems);
    $totalAvailablePhotos = $totalUnlockedPhotos + (int)$lockedPlanCount;
    ?>
    <div class="profile-hero">
        <div class="profile-hero-media">
            <?php if ($galleryItems):
                $primary = $galleryItems[0]; ?>
                <button type="button" class="profile-hero-photo-btn" id="profileHeroPhotoBtn" data-gallery-open="0" aria-label="View full photo gallery">
                    <img src="<?= e($primary['full']) ?>" alt="<?= e($displayName) ?>" class="profile-main-photo" id="profileMainPhoto" fetchpriority="high" decoding="async">
                    <span class="profile-photo-count-pill">
                        <?php if ($totalAvailablePhotos > 1): ?>
                            1 / <?= (int)$totalAvailablePhotos ?> · View Gallery
                        <?php else: ?>
                            View Full Photo
                        <?php endif; ?>
                    </span>
                </button>
                <?php if ($totalUnlockedPhotos > 1 || $lockedPlanCount > 0): ?>
                    <div class="profile-thumb-strip">
                        <?php foreach ($galleryItems as $idx => $gItem): ?>
                            <button type="button" class="profile-thumb-btn<?= $idx === 0 ? ' is-active' : '' ?>" data-gallery-index="<?= (int)$idx ?>" data-full="<?= e($gItem['full']) ?>" aria-label="View photo <?= (int)$idx + 1 ?>">
                                <img src="<?= e($gItem['thumb']) ?>" alt="" loading="lazy" decoding="async">
                            </button>
                        <?php endforeach; ?>
                        <?php if ($lockedPlanCount > 0): ?>
                            <button type="button" class="profile-thumb-locked" data-gallery-open="<?= (int)$totalUnlockedPhotos ?>" aria-label="Unlock <?= (int)$lockedPlanCount ?> more photos">
                                <span class="lock-mini">🔒</span>
                                <span>+<?= (int)$lockedPlanCount ?></span>
                            </button>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php elseif ($lockedPhotoCount > 0): ?>
                <div class="profile-hero-locked">
                    <div class="lock-icon">🔒</div>
                    <strong>Photos Protected</strong>
                    <span>Visible once interest is accepted</span>
                </div>
            <?php else: ?>
                <img src="<?= e(avatar_url(['id' => $u['id'], 'name' => $displayName, 'hide_last_name' => $u['hide_last_name'] ?? 0])) ?>" alt="<?= e($displayName) ?>" class="profile-main-photo">
            <?php endif; ?>
            <?php if ($galleryItems && $lockedPlanCount > 0): ?>
                <div class="profile-locked-note is-upgrade">
                    <span>🔒 <?= (int)$lockedPlanCount ?> more photo<?= $lockedPlanCount > 1 ? 's' : '' ?> available on paid plans</span>
                    <a href="/membership">Upgrade to view →</a>
                </div>
            <?php endif; ?>
            <?php if ($galleryItems && $lockedPhotoCount > 0): ?>
                <div class="profile-locked-note">🔒 <?= (int)$lockedPhotoCount ?> private photo<?= $lockedPhotoCount > 1 ? 's' : '' ?> visible to accepted matches</div>
            <?php endif; ?>
        </div>

        <div>
            <div class="name-row">
                <h1><?= e($displayName) ?></h1>
                <span class="age"><?= $age ? ($age . ' years') : '' ?></span>
            </div>
            <p style="color: var(--c-ink-soft); font-size: 1.05rem;">
                <?= e($u['profession'] ?: 'Seeker') ?> -
                <?= e(trim(($u['city'] ?? '') . ', ' . ($u['state'] ?? ''), ', ')) ?> -
                <?= cm_to_feet((int)($u['height_cm'] ?? 0)) ?>
            </p>
            <div class="profile-status-row">
                <?php if ($targetBadge): ?><span class="pill gold"><?= e($targetBadge) ?></span><?php endif; ?>
                <?= verified_badge($u['verified_tier'] ?? null) ?>
                <?php if ($targetBoosted): ?><span class="pill green">Boosted</span><?php endif; ?>
                <?php if ($targetFeatured): ?><span class="pill gold">Featured</span><?php endif; ?>
                <?php if (!$isComplete): ?><span class="pill gold">Profile in progress</span><?php endif; ?>
            </div>
            <?php if ($sp && $sp['spiritual_path']): ?>
                <div style="margin-top: .5rem;">
                    <span class="tag tag-gold" style="font-size: .85rem;"><?= e($sp['spiritual_path']) ?></span>
                    <?php if ($sp['guru']): ?><span class="tag" style="font-size: .85rem;">Guru: <?= e($sp['guru']) ?></span><?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="actions">
                <!-- Pass Button -->
                <a href="/browse" class="btn btn-ghost" title="Pass / Not interested">✕ Pass</a>

                <!-- Shortlist Button -->
                <form method="post" action="/shortlist/<?= (int)$u['id'] ?>" style="display:inline;">
                    <?= csrf_field() ?><button class="btn btn-ghost"><?= $shortlisted ? '★ Shortlisted' : '☆ Shortlist' ?></button>
                </form>

                <?php if ($canMessage): ?>
                    <a href="/messages/<?= (int)$u['id'] ?>" class="btn btn-primary">Send a Message</a>
                <?php elseif ($interest && $interest['status'] === 'sent' && (int)$interest['receiver_id'] === Auth::id()): ?>
                    <form method="post" action="/interest/<?= (int)$interest['id'] ?>/accept" style="display:inline;">
                        <?= csrf_field() ?><button class="btn btn-primary">Accept Interest</button>
                    </form>
                    <form method="post" action="/interest/<?= (int)$interest['id'] ?>/decline" style="display:inline;">
                        <?= csrf_field() ?><button class="btn btn-ghost">Decline</button>
                    </form>
                <?php elseif (!$interest || $interest['status'] === 'cancelled' || $interest['status'] === 'declined'): ?>
                    <form method="post" action="/interest/send/<?= (int)$u['id'] ?>" style="display:inline;">
                        <?= csrf_field() ?><button class="btn btn-primary">💌 Interested</button>
                    </form>
                <?php elseif ($interest['status'] === 'sent'): ?>
                    <span class="pill gold" style="padding: .8rem 1.4rem;">Interest sent - awaiting response</span>
                <?php endif; ?>

                <button type="button" class="btn btn-ghost btn-sm" onclick="document.getElementById('reportProfileModal').style.display='flex';" title="Report profile or child safety concern" style="color: var(--c-muted); margin-left: 0.25rem;">
                    🚩 Report
                </button>
                <form method="post" action="/member/<?= (int)$u['id'] ?>/block" style="display:inline;" onsubmit="return confirm(<?= e(json_encode('Block ' . $displayName . '? They will no longer see your profile or contact you.')) ?>)">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-ghost btn-sm" title="Block this member" style="color: var(--c-muted);">🚫 Block</button>
                </form>
            </div>
        </div>
    </div>

    <div class="info-grid mb-4">
        <div class="info-card">
            <h3>Contact Details</h3>
            <?php if (!$contactPermission['allowed']): ?>
                <p style="color: var(--c-ink-soft);"><?= e($contactPermission['reason']) ?></p>
                <?php if ($canMessage): ?>
                    <a href="/messages/<?= (int)$u['id'] ?>" class="btn btn-primary btn-sm">Send a Message</a>
                <?php elseif (!$interest || in_array($interest['status'], ['cancelled', 'declined'], true)): ?>
                    <form method="post" action="/interest/send/<?= (int)$u['id'] ?>" style="margin-top: 0.75rem;">
                        <?= csrf_field() ?>
                        <button class="btn btn-primary btn-sm">💌 Express Interest</button>
                    </form>
                <?php endif; ?>
            <?php elseif ($contactUnlocked): ?>
                <?php if ($contactPermission['show_phone']): ?>
                    <div class="info-row"><span class="k">Phone</span><span class="v"><?= e($u['phone'] ?: '-') ?></span></div>
                <?php endif; ?>
                <?php if ($contactPermission['show_email']): ?>
                    <div class="info-row"><span class="k">Email</span><span class="v"><?= e($u['email'] ?: '-') ?></span></div>
                <?php endif; ?>
                <p style="margin-top: 1rem; color: var(--c-muted);">This contact unlock is saved for your current membership period.</p>
            <?php elseif ($canUnlockContact): ?>
                <p>Unlock contact details using your membership contact quota.</p>
                <p style="color: var(--c-muted);">Contacts remaining: <?= $contactsLeft === null ? 'Unlimited' : (int)$contactsLeft ?></p>
                <form method="post" action="/member/<?= (int)$u['id'] ?>/unlock-contact">
                    <?= csrf_field() ?>
                    <button class="btn btn-primary">Unlock Contact Details</button>
                </form>
            <?php else: ?>
                <p>Contact details are a premium feature.</p>
                <p style="color: var(--c-muted);">
                    <?= plan_can($viewerPlan, 'view_contacts')
                        ? 'You have reached your contact view limit for this membership.'
                        : 'Upgrade to Starter Premium or higher to view contact details.' ?>
                </p>
                <a href="/packages" class="btn btn-gold">Upgrade Plan</a>
            <?php endif; ?>
        </div>

        <div class="info-card">
            <h3>Membership Fit</h3>
            <div class="info-row"><span class="k">Your Plan</span><span class="v"><?= e($viewerPlan['name']) ?></span></div>
            <div class="info-row"><span class="k">Contact Limit</span><span class="v"><?= (float)$viewerPlan['price'] <= 0 ? '0' : ((int)$viewerPlan['contacts_limit'] === 0 ? 'Unlimited' : (int)$viewerPlan['contacts_limit']) ?></span></div>
            <div class="info-row"><span class="k">Search Priority</span><span class="v"><?= e(plan_priority_label($viewerPlan)) ?></span></div>
            <div class="info-row"><span class="k">Advanced Search</span><span class="v"><?= plan_can($viewerPlan, 'advanced_search') ? 'Yes' : 'No' ?></span></div>
        </div>
    </div>

    <?php if (!empty($u['about_me'])): ?>
    <div class="admin-card mb-4">
        <h3 style="color: var(--c-maroon);">About <?= e(explode(' ', $displayName)[0]) ?></h3>
        <p style="font-size: 1.05rem; line-height: 1.7;"><?= nl2br(e($u['about_me'])) ?></p>
        <?php if (!empty($u['partner_pref'])): ?>
            <h3 class="mt-3" style="color: var(--c-maroon);">Looking for</h3>
            <p style="font-size: 1.05rem; line-height: 1.7;"><?= nl2br(e($u['partner_pref'])) ?></p>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="info-grid">
        <div class="info-card">
            <h3>Basic Details</h3>
            <div class="info-row"><span class="k">Date of Birth</span><span class="v"><?= e($u['dob']) ?></span></div>
            <div class="info-row"><span class="k">Marital Status</span><span class="v"><?= e(ucfirst(str_replace('_',' ', $u['marital_status'] ?? ''))) ?></span></div>
            <div class="info-row"><span class="k">Religion</span><span class="v"><?= e($u['religion'] ?? '-') ?></span></div>
            <div class="info-row"><span class="k">Community</span><span class="v"><?= e($u['community'] ?? '-') ?></span></div>
            <div class="info-row"><span class="k">Mother Tongue</span><span class="v"><?= e($u['mother_tongue'] ?? '-') ?></span></div>
            <div class="info-row"><span class="k">Diet</span><span class="v"><?= e(ucfirst(str_replace('_',' ', $u['diet'] ?? '-'))) ?></span></div>
        </div>

        <div class="info-card">
            <h3>Education &amp; Career</h3>
            <div class="info-row"><span class="k">Education</span><span class="v"><?= e($u['education'] ?? '-') ?></span></div>
            <div class="info-row"><span class="k">Profession</span><span class="v"><?= e($u['profession'] ?? '-') ?></span></div>
            <div class="info-row"><span class="k">Income</span><span class="v"><?= e($u['annual_income'] ?? '-') ?></span></div>
            <div class="info-row"><span class="k">Location</span><span class="v"><?= e(trim(($u['city'] ?? '') . ', ' . ($u['state'] ?? '') . ', ' . ($u['country'] ?? ''), ', ')) ?></span></div>
            <div class="info-row"><span class="k">Family Type</span><span class="v"><?= e(ucfirst($u['family_type'] ?? '-')) ?></span></div>
        </div>

        <?php if ($sp): ?>
        <div class="info-card" style="grid-column: 1 / -1;">
            <h3>Spiritual Profile</h3>
            <div class="info-grid">
                <div>
                    <div class="info-row"><span class="k">Path</span><span class="v"><?= e($sp['spiritual_path'] ?? '-') ?></span></div>
                    <div class="info-row"><span class="k">Guru</span><span class="v"><?= e($sp['guru'] ?? '-') ?></span></div>
                    <div class="info-row"><span class="k">Ishta Devata</span><span class="v"><?= e($sp['ishta_devata'] ?? '-') ?></span></div>
                    <div class="info-row"><span class="k">Mantra</span><span class="v"><?= e($sp['mantra'] ?? '-') ?></span></div>
                    <div class="info-row"><span class="k">Organization</span><span class="v"><?= e($sp['spiritual_organization'] ?? '-') ?></span></div>
                </div>
                <div>
                    <div class="info-row"><span class="k">Daily Sadhana</span><span class="v"><?= e($sp['daily_sadhana'] ?? '-') ?></span></div>
                    <div class="info-row"><span class="k">Favorite Scripture</span><span class="v"><?= e($sp['favorite_scripture'] ?? '-') ?></span></div>
                    <div class="info-row"><span class="k">Fasting</span><span class="v"><?= e($sp['fasting_practice'] ?? '-') ?></span></div>
                    <div class="info-row"><span class="k">Lifestyle</span><span class="v"><?= e($sp['spiritual_lifestyle'] ?? '-') ?></span></div>
                </div>
            </div>
            <?php if (!empty($sp['pilgrimage_done'])): ?>
                <p style="margin-top: 1rem; padding: 1rem; background: var(--c-cream-2); border-radius: var(--r); font-style: italic;">
                    <strong>Pilgrimages:</strong> <?= e($sp['pilgrimage_done']) ?></p>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <div class="admin-card text-center mt-4" style="padding: 2rem;">
        <p style="font-family: var(--f-display); font-size: 1.3rem; margin: 0 0 .4rem; color: var(--c-maroon);">Keep exploring</p>
        <p style="color: var(--c-muted); margin: 0 0 1rem;">Every seeker is unique. Review more profiles that share your path.</p>
        <div class="flex gap-1" style="justify-content: center; flex-wrap: wrap;">
            <a href="/browse" class="btn btn-primary">See New Profiles</a>
            <a href="/dashboard" class="btn btn-ghost">Dashboard</a>
            <a href="/shortlist" class="btn btn-ghost">My Shortlist</a>
            <a href="/interests" class="btn btn-ghost">My Interests</a>
        </div>
    </div>
</div>

<!-- Mobile Sticky Bottom Action Bar (Shaadi/Jeevansathi style) -->
<div class="profile-sticky-actions">
    <a href="/browse" class="sticky-action-btn sticky-pass-btn" title="Pass / Browse others">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
        <span>Pass</span>
    </a>

    <form method="post" action="/shortlist/<?= (int)$u['id'] ?>" style="margin:0;">
        <?= csrf_field() ?>
        <button type="submit" class="sticky-action-btn sticky-shortlist-btn <?= $shortlisted ? 'is-shortlisted' : '' ?>" title="<?= $shortlisted ? 'Shortlisted' : 'Shortlist' ?>">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="<?= $shortlisted ? 'currentColor' : 'none' ?>" stroke="currentColor" stroke-width="2">
                <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>
            </svg>
            <span><?= $shortlisted ? 'Saved' : 'Shortlist' ?></span>
        </button>
    </form>

    <?php if ($canMessage): ?>
        <a href="/messages/<?= (int)$u['id'] ?>" class="sticky-action-btn sticky-primary-btn" style="flex: 1;">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"/>
            </svg>
            <span>Send Message</span>
        </a>
    <?php elseif ($interest && $interest['status'] === 'sent' && (int)$interest['receiver_id'] === Auth::id()): ?>
        <form method="post" action="/interest/<?= (int)$interest['id'] ?>/accept" style="flex:1; margin:0;">
            <?= csrf_field() ?>
            <button type="submit" class="sticky-action-btn sticky-primary-btn" style="width:100%;">
                <span>✓ Accept Interest</span>
            </button>
        </form>
        <form method="post" action="/interest/<?= (int)$interest['id'] ?>/decline" style="margin:0;">
            <?= csrf_field() ?>
            <button type="submit" class="sticky-action-btn sticky-secondary-btn">
                <span>Decline</span>
            </button>
        </form>
    <?php elseif (!$interest || $interest['status'] === 'cancelled' || $interest['status'] === 'declined'): ?>
        <form method="post" action="/interest/send/<?= (int)$u['id'] ?>" style="flex: 1; margin:0;">
            <?= csrf_field() ?>
            <button type="submit" class="sticky-action-btn sticky-primary-btn" style="width: 100%;">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
                    <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/>
                </svg>
                <span>Interested</span>
            </button>
        </form>
    <?php elseif ($interest['status'] === 'sent'): ?>
        <div class="sticky-action-status" style="flex: 1;">
            <span>⏳ Interest Sent · Awaiting Response</span>
        </div>
    <?php endif; ?>
</div>
</section>

<!-- Report Profile / Safety Concern Modal -->
<div id="reportProfileModal" class="modal-backdrop" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.55); z-index:9999; align-items:center; justify-content:center; padding:1rem;">
    <div class="card" style="background:#fff; max-width:480px; width:100%; border-radius:12px; padding:1.75rem; box-shadow:0 10px 30px rgba(0,0,0,0.25); position:relative;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
            <h3 style="margin:0; font-size:1.2rem; color:var(--c-ink);">Report Profile / Safety Concern</h3>
            <button type="button" onclick="document.getElementById('reportProfileModal').style.display='none';" style="background:none; border:none; font-size:1.5rem; cursor:pointer; color:var(--c-muted); line-height:1;">&times;</button>
        </div>
        <p style="font-size:0.94rem; color:var(--c-muted); margin-bottom:1.25rem;">
            SpiritualShaadi takes user trust and child protection very seriously. Reports involving child safety, underage accounts, or exploitation are prioritized immediately.
        </p>
        <form method="post" action="/member/<?= (int)$u['id'] ?>/report">
            <?= csrf_field() ?>
            <div style="margin-bottom:1rem;">
                <label style="display:block; font-weight:600; font-size:0.94rem; margin-bottom:0.4rem;">Reason for Report *</label>
                <select name="category" required style="width:100%; padding:0.7rem; border:1px solid var(--c-line); border-radius:8px; font-size:1rem;">
                    <option value="child_safety">🚨 Child Safety / Underage Concern (Zero Tolerance)</option>
                    <option value="inappropriate_content">Inappropriate / Obscene Photos or Content</option>
                    <option value="harassment">Harassment or Abusive Behavior</option>
                    <option value="fake_profile">Fake Profile or Impersonation</option>
                    <option value="scam">Scam / Financial Solicitation</option>
                    <option value="other">Other Community Guideline Violation</option>
                </select>
            </div>
            <div style="margin-bottom:1.25rem;">
                <label style="display:block; font-weight:600; font-size:0.94rem; margin-bottom:0.4rem;">Details (Optional)</label>
                <textarea name="details" rows="3" placeholder="Please describe your concern so our safety team can investigate..." style="width:100%; padding:0.7rem; border:1px solid var(--c-line); border-radius:8px; font-size:1rem; font-family:inherit;"></textarea>
            </div>
            <div style="display:flex; justify-content:flex-end; gap:0.75rem;">
                <button type="button" class="btn btn-ghost btn-sm" onclick="document.getElementById('reportProfileModal').style.display='none';">Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm" style="background:#b34a26; border-color:#b34a26;">Submit Report</button>
            </div>
        </form>
    </div>
</div>

<?php if ($galleryItems):
    $galleryPayload = [
        'memberName' => $displayName,
        'photos' => array_map(fn($g) => ['full' => $g['full'], 'thumb' => $g['thumb']], $galleryItems),
        'lockedPlanCount' => (int)$lockedPlanCount,
        'upgradeUrl' => '/membership',
    ];
?>
<div class="profile-gallery-modal" id="profileGalleryModal" role="dialog" aria-modal="true" aria-hidden="true" aria-label="<?= e($displayName) ?> photo gallery">
    <div class="profile-gallery-header">
        <span class="profile-gallery-counter" id="profileGalleryCounter">1 / <?= max(1, $totalAvailablePhotos) ?></span>
        <span class="profile-gallery-name"><?= e($displayName) ?></span>
        <button type="button" class="profile-gallery-close" data-gallery-close aria-label="Close photo gallery">✕ Close</button>
    </div>
    <div class="profile-gallery-stage" id="profileGalleryStage">
        <button type="button" class="profile-gallery-nav is-prev" id="profileGalleryPrev" aria-label="Previous photo">‹</button>
        <img src="<?= e($galleryItems[0]['full']) ?>" alt="<?= e($displayName) ?>" class="profile-gallery-img" id="profileGalleryImg">
        <?php if ($lockedPlanCount > 0): ?>
            <div class="profile-gallery-locked-card" id="profileGalleryLockedCard" hidden>
                <div class="lock-icon-lg">🔒</div>
                <h3>+<?= (int)$lockedPlanCount ?> More Photo<?= $lockedPlanCount > 1 ? 's' : '' ?> Available</h3>
                <p>Free members can view 1 profile photo. Upgrade to any paid membership (Starter or above) to unlock all uploaded photos.</p>
                <a href="/membership" class="btn btn-gold">View Plans &amp; Unlock →</a>
            </div>
        <?php endif; ?>
        <button type="button" class="profile-gallery-nav is-next" id="profileGalleryNext" aria-label="Next photo">›</button>
    </div>
    <?php if ($totalUnlockedPhotos > 1 || $lockedPlanCount > 0): ?>
        <div class="profile-gallery-thumbs" id="profileGalleryThumbs">
            <?php foreach ($galleryItems as $idx => $gItem): ?>
                <button type="button" class="profile-gallery-thumb<?= $idx === 0 ? ' is-active' : '' ?>" data-modal-slide="<?= (int)$idx ?>" aria-label="Photo <?= (int)$idx + 1 ?>">
                    <img src="<?= e($gItem['thumb']) ?>" alt="" loading="lazy" decoding="async">
                </button>
            <?php endforeach; ?>
            <?php if ($lockedPlanCount > 0): ?>
                <button type="button" class="profile-gallery-thumb is-locked" data-modal-slide="<?= (int)$totalUnlockedPhotos ?>" aria-label="Unlock <?= (int)$lockedPlanCount ?> more photos">
                    <span>🔒 +<?= (int)$lockedPlanCount ?></span>
                </button>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <script type="application/json" id="profileGalleryData"><?= json_encode($galleryPayload, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
</div>
<?php endif; ?>
