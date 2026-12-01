<?php
/** @var array $profile, $plan, $blockedUsers */
$u = Auth::user();
$profile = $profile ?? [];
$plan = $plan ?? current_plan(Auth::id());
$blockedUsers = $blockedUsers ?? [];
$vis = $profile['visibility'] ?? 'members';
$photoPrivacy = $profile['photo_privacy'] ?? 'all_members';
$contactPrivacy = $profile['contact_privacy'] ?? 'paid_members';
$sharePhone = array_key_exists('share_phone', $profile) ? (int)$profile['share_phone'] : 1;
$shareEmail = array_key_exists('share_email', $profile) ? (int)$profile['share_email'] : 1;
$hideLastName = !empty($profile['hide_last_name']);
$incognitoMode = !empty($profile['incognito_mode']);
$canIncognito = plan_can($plan, 'incognito');
?>
<section class="section-tight"><div class="container-sm">
    <div class="flex-between mb-4">
        <h1 style="margin: 0;">Settings &amp; Privacy</h1>
        <a href="/dashboard" class="btn btn-ghost btn-sm">← Dashboard</a>
    </div>

    <form method="post" action="/settings" class="admin-card mb-4">
        <?= csrf_field() ?>
        <h3>Account</h3>
        <div class="field"><label>Name</label><input type="text" name="name" value="<?= e($u['name']) ?>"></div>
        <div class="field"><label>Email</label><input type="email" value="<?= e($u['email']) ?>" disabled></div>
        <div class="field"><label>Phone</label><input type="tel" name="phone" value="<?= e($u['phone']) ?>"></div>

        <h3 class="mt-4">Change Password</h3>
        <div class="field"><label>Current password</label><input type="password" name="current_password" id="current_password"></div>
        <div class="field">
            <label>New password</label>
            <input type="password" name="new_password" id="new_password" minlength="6">
            <label class="show-password-label">
                <input type="checkbox" class="show-password-checkbox" data-targets="current_password,new_password">
                <span>Show passwords</span>
            </label>
        </div>
        <span class="field-help">Leave blank to keep your current password.</span>

        <button class="btn btn-primary mt-3">Save Changes</button>
    </form>

    <!-- PRIVACY & VISIBILITY CONTROLS (Free safety controls + plan-aligned perks) -->
    <form method="post" action="/settings/privacy" class="admin-card mb-4" id="privacy">
        <div class="flex-between mb-2" style="gap: 0.75rem;">
            <div>
                <span class="eyebrow">Safety &amp; Control</span>
                <h3 style="margin: 0;">Privacy &amp; Visibility</h3>
            </div>
            <span class="pill green">Free Safety Controls</span>
        </div>
        <p style="color: var(--c-muted); font-size: 0.94rem; margin-bottom: 1.4rem;">
            You are always in control of who sees your profile, photos, and contact information.
        </p>

        <?= csrf_field() ?>

        <!-- 1. Profile Visibility -->
        <div class="privacy-group mb-4">
            <label class="privacy-group-title">1. Who can discover my profile?</label>
            <div class="privacy-radio-list">
                <label class="privacy-option-card">
                    <input type="radio" name="visibility" value="members" <?= $vis === 'members' ? 'checked' : '' ?>>
                    <div class="privacy-option-body">
                        <strong>Registered Seekers Only <span class="pill green" style="font-size: 0.72rem; margin-left: 0.35rem;">Recommended</span></strong>
                        <span>Visible to signed-in members in Browse &amp; Matches. Hidden from public homepage visitors.</span>
                    </div>
                </label>
                <label class="privacy-option-card">
                    <input type="radio" name="visibility" value="public" <?= $vis === 'public' ? 'checked' : '' ?>>
                    <div class="privacy-option-body">
                        <strong>Public Showcase + Members</strong>
                        <span>Maximum reach — eligible to appear in the homepage "Recent seekers" showcase as well as Browse.</span>
                    </div>
                </label>
                <label class="privacy-option-card">
                    <input type="radio" name="visibility" value="hidden" <?= $vis === 'hidden' ? 'checked' : '' ?>>
                    <div class="privacy-option-body">
                        <strong>Hidden / Pause Profile (Stealth Mode)</strong>
                        <span>Hidden from Browse, search, and homepage. Only members you already sent an interest to or matched with can view your profile.</span>
                    </div>
                </label>
            </div>
        </div>

        <!-- 2. Photo Privacy -->
        <div class="privacy-group mb-4">
            <div class="flex-between mb-1" style="gap: 0.5rem;">
                <label class="privacy-group-title" style="margin: 0;">2. Photo Privacy</label>
                <a href="/profile/photos" style="font-size: 0.88rem; font-weight: 600;">Manage per-photo locks →</a>
            </div>
            <div class="privacy-radio-list">
                <label class="privacy-option-card">
                    <input type="radio" name="photo_privacy" value="all_members" <?= $photoPrivacy === 'all_members' ? 'checked' : '' ?>>
                    <div class="privacy-option-body">
                        <strong>Visible to Registered Seekers</strong>
                        <span>All seekers can see your primary photo (individual gallery photos can still be locked on the Photos page).</span>
                    </div>
                </label>
                <label class="privacy-option-card">
                    <input type="radio" name="photo_privacy" value="accepted_only" <?= $photoPrivacy === 'accepted_only' ? 'checked' : '' ?>>
                    <div class="privacy-option-body">
                        <strong>🔒 Protected — Accepted Matches Only</strong>
                        <span>All your photos stay hidden behind a privacy lock until you mutually accept an interest.</span>
                    </div>
                </label>
            </div>
        </div>

        <!-- 3. Contact Details Privacy -->
        <div class="privacy-group mb-4">
            <label class="privacy-group-title">3. Phone &amp; Email Sharing</label>
            <div class="privacy-radio-list mb-3">
                <label class="privacy-option-card">
                    <input type="radio" name="contact_privacy" value="paid_members" <?= $contactPrivacy === 'paid_members' ? 'checked' : '' ?>>
                    <div class="privacy-option-body">
                        <strong>Verified Paid Members (via Contact Unlock)</strong>
                        <span>Only active paid members (Starter Premium &amp; above) using their contact quota can unlock your selected contact details.</span>
                    </div>
                </label>
                <label class="privacy-option-card">
                    <input type="radio" name="contact_privacy" value="accepted_only" <?= $contactPrivacy === 'accepted_only' ? 'checked' : '' ?>>
                    <div class="privacy-option-body">
                        <strong>Accepted Matches Only (with Contact Unlock)</strong>
                        <span>Even paid members must wait until you accept their interest before unlocking your contact details.</span>
                    </div>
                </label>
                <label class="privacy-option-card">
                    <input type="radio" name="contact_privacy" value="hidden" <?= $contactPrivacy === 'hidden' ? 'checked' : '' ?>>
                    <div class="privacy-option-body">
                        <strong>Never Share — In-App Chat Only</strong>
                        <span>Keep phone and email completely private. Communicate solely through SpiritualShaadi messages.</span>
                    </div>
                </label>
            </div>

            <div class="privacy-checks-row">
                <label class="privacy-check-item">
                    <input type="checkbox" name="share_phone" value="1" <?= $sharePhone ? 'checked' : '' ?>>
                    <span>Allow sharing my phone number (when permitted above)</span>
                </label>
                <label class="privacy-check-item">
                    <input type="checkbox" name="share_email" value="1" <?= $shareEmail ? 'checked' : '' ?>>
                    <span>Allow sharing my email address (when permitted above)</span>
                </label>
            </div>
        </div>

        <!-- 4. Name Display -->
        <div class="privacy-group mb-4">
            <label class="privacy-group-title">4. Name Display</label>
            <label class="privacy-check-item">
                <input type="checkbox" name="hide_last_name" value="1" <?= $hideLastName ? 'checked' : '' ?>>
                <span>Show only my first name &amp; last initial (e.g. <strong>Anjali S.</strong>) until an interest is accepted</span>
            </label>
        </div>

        <!-- 5. Incognito Browsing (Soul Elite & Eternal Premium Perk) -->
        <div class="privacy-group mb-4">
            <div class="flex-between mb-1" style="gap: 0.5rem;">
                <label class="privacy-group-title" style="margin: 0;">5. Incognito Browsing</label>
                <span class="pill gold">Soul Elite &amp; Eternal</span>
            </div>
            <?php if ($canIncognito): ?>
                <label class="privacy-check-item">
                    <input type="checkbox" name="incognito_mode" value="1" <?= $incognitoMode ? 'checked' : '' ?>>
                    <span>Browse privately — don't appear in other members' <strong>Profile Visitors</strong> list</span>
                </label>
            <?php else: ?>
                <div class="privacy-upgrade-box">
                    <div>
                        <strong>Browse profiles discreetly</strong>
                        <p style="margin: 0.25rem 0 0; color: var(--c-muted); font-size: 0.9rem;">
                            Upgrade to <strong>Soul Elite</strong> or <strong>Eternal Premium</strong> to visit profiles without appearing in their Visitors list.
                        </p>
                    </div>
                    <a href="/packages" class="btn btn-gold btn-sm">Upgrade</a>
                </div>
            <?php endif; ?>
        </div>

        <button class="btn btn-primary">Save Privacy Settings</button>
    </form>

    <!-- BLOCKED MEMBERS LIST -->
    <div class="admin-card mb-4" id="blocked">
        <h3 style="margin-bottom: 0.4rem;">Blocked Members</h3>
        <p style="color: var(--c-muted); font-size: 0.92rem; margin-bottom: 1.2rem;">
            Blocked members cannot view your profile, see your photos, send interests, or message you.
        </p>
        <?php if (!$blockedUsers): ?>
            <p style="color: var(--c-muted); margin: 0;">You haven't blocked any members.</p>
        <?php else: ?>
            <div class="blocked-list">
                <?php foreach ($blockedUsers as $bu): ?>
                    <div class="flex-between">
                        <div>
                            <strong style="color: var(--c-ink);"><?= e(display_member_name($bu, Auth::id(), (int)$bu['id'])) ?></strong>
                            <div style="color: var(--c-muted); font-size: 0.86rem;">
                                <?= e($bu['city'] ?: 'Member') ?> · Blocked <?= e(date('M j, Y', strtotime($bu['blocked_at']))) ?>
                            </div>
                        </div>
                        <form method="post" action="/member/<?= (int)$bu['id'] ?>/unblock" style="margin: 0;">
                            <?= csrf_field() ?>
                            <button class="btn btn-ghost btn-sm">Unblock</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="admin-card mt-4" style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; flex-wrap: wrap;">
        <div>
            <h4 style="margin: 0 0 4px 0; color: var(--c-ink);">Sign Out of Your Account</h4>
            <small style="color: var(--c-muted);">Sign out on this device, or revoke "Keep me signed in" across all devices.</small>
        </div>
        <div class="flex gap-1" style="flex-wrap: wrap;">
            <form method="post" action="/logout-all" style="margin: 0;" onsubmit="return confirm('Sign out from all browsers and devices?')">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-ghost" style="color: var(--c-muted);">Sign Out All Devices</button>
            </form>
            <a href="/logout" class="btn btn-outline" style="color: var(--c-rose); border-color: rgba(212, 91, 122, 0.4); font-weight: 600;">🚪 Sign Out</a>
        </div>
    </div>
</div></section>
