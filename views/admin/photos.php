<?php
/** @var array $rows, $stats, $presets */
/** @var string $status, $q */
/** @var int $page, $total, $totalPages */
$adminId = Auth::id();
$currentUri = $_SERVER['REQUEST_URI'] ?? '/admin/photos';
?>
<div class="admin-head">
    <div>
        <span class="eyebrow">Post-Publish Moderation</span>
        <h1>Member Photos</h1>
    </div>
</div>

<div class="stat-cards mb-4">
    <div class="stat-card">
        <div class="label">Active Photos</div>
        <div class="value"><?= number_format((int)$stats['approved']) ?></div>
    </div>
    <div class="stat-card">
        <div class="label">Rejected Photos</div>
        <div class="value"><?= number_format((int)$stats['rejected']) ?></div>
    </div>
</div>

<div class="admin-card mb-4">
    <div class="admin-photo-toolbar">
        <div class="flex gap-1" style="flex-wrap: wrap;">
            <a href="/admin/photos?status=approved<?= $q !== '' ? '&q=' . urlencode($q) : '' ?>"
               class="btn btn-sm <?= $status === 'approved' ? 'btn-primary' : 'btn-ghost' ?>">
                Active (<?= number_format((int)$stats['approved']) ?>)
            </a>
            <a href="/admin/photos?status=rejected<?= $q !== '' ? '&q=' . urlencode($q) : '' ?>"
               class="btn btn-sm <?= $status === 'rejected' ? 'btn-primary' : 'btn-ghost' ?>">
                Rejected (<?= number_format((int)$stats['rejected']) ?>)
            </a>
        </div>

        <form method="get" action="/admin/photos" class="admin-photo-search">
            <input type="hidden" name="status" value="<?= e($status) ?>">
            <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search member name, email, or reason...">
            <button class="btn btn-ghost btn-sm" type="submit">Search</button>
            <?php if ($q !== ''): ?>
                <a href="/admin/photos?status=<?= e($status) ?>" class="btn btn-ghost btn-sm">Clear</a>
            <?php endif; ?>
        </form>
    </div>
</div>

<?php if (!$rows): ?>
    <div class="admin-card text-center" style="padding: 3.5rem 1.5rem; color: var(--c-muted);">
        No <?= e($status) ?> photos found<?= $q !== '' ? ' matching "' . e($q) . '"' : '' ?>.
    </div>
<?php else: ?>
    <div class="admin-photo-grid">
        <?php foreach ($rows as $row):
            $thumbUrl = member_photo_url($row, $adminId, null, true) ?: upload_url($row['path']);
            $fullUrl  = member_photo_url($row, $adminId, null, false) ?: upload_url($row['path']);
        ?>
            <div class="admin-photo-card <?= $status === 'rejected' ? 'is-rejected' : '' ?>">
                <a href="<?= e($fullUrl) ?>" target="_blank" rel="noopener" class="admin-photo-media" title="Open full photo">
                    <img src="<?= e($thumbUrl) ?>" alt="Member photo #<?= (int)$row['id'] ?>" loading="lazy" decoding="async">
                    <div class="admin-photo-badges">
                        <span class="pill <?= $status === 'rejected' ? 'red' : 'green' ?>">
                            <?= $status === 'rejected' ? 'Rejected' : 'Active' ?>
                        </span>
                        <?php if (!empty($row['is_primary'])): ?>
                            <span class="pill gold">Primary</span>
                        <?php endif; ?>
                        <?php if (!empty($row['is_private'])): ?>
                            <span class="pill">Private</span>
                        <?php endif; ?>
                    </div>
                </a>

                <div class="admin-photo-meta">
                    <div class="admin-photo-user">
                        <a href="/admin/users/<?= (int)$row['user_id'] ?>"><strong><?= e($row['user_name']) ?></strong></a>
                        <span class="admin-photo-id">#<?= (int)$row['id'] ?></span>
                    </div>
                    <div class="admin-photo-sub">
                        <?= e($row['user_email']) ?>
                        <?php if (!empty($row['user_city'])): ?> · <?= e($row['user_city']) ?><?php endif; ?>
                    </div>
                    <div class="admin-photo-sub">
                        Uploaded <?= e(date('d M Y, H:i', strtotime((string)$row['created_at']))) ?>
                    </div>

                    <?php if ($status === 'rejected'): ?>
                        <div class="admin-photo-reason">
                            <strong>Reason:</strong> <?= e(trim((string)($row['rejection_reason'] ?? '')) ?: 'No reason recorded.') ?>
                        </div>
                    <?php endif; ?>

                    <div class="admin-photo-actions">
                        <?php if ($status === 'approved'): ?>
                            <button type="button"
                                    class="btn btn-sm btn-danger-outline"
                                    onclick="openRejectModal(<?= (int)$row['id'] ?>, <?= htmlspecialchars(json_encode((string)$row['user_name']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($thumbUrl), ENT_QUOTES, 'UTF-8') ?>)">
                                Reject with Message
                            </button>
                        <?php else: ?>
                            <form method="post" action="/admin/photos/<?= (int)$row['id'] ?>/restore">
                                <?= csrf_field() ?>
                                <input type="hidden" name="return_to" value="<?= e($currentUri) ?>">
                                <button type="submit" class="btn btn-primary btn-sm">Restore</button>
                            </form>
                            <form method="post" action="/admin/photos/<?= (int)$row['id'] ?>/delete" onsubmit="return confirm('Permanently delete this photo from disk?')">
                                <?= csrf_field() ?>
                                <input type="hidden" name="return_to" value="<?= e($currentUri) ?>">
                                <button type="submit" class="btn btn-ghost btn-sm">Delete</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($totalPages > 1): ?>
        <div class="admin-photo-pager mt-4">
            <?php
            $baseQuery = 'status=' . urlencode($status) . ($q !== '' ? '&q=' . urlencode($q) : '');
            ?>
            <?php if ($page > 1): ?>
                <a href="/admin/photos?<?= $baseQuery ?>&page=<?= $page - 1 ?>" class="btn btn-ghost btn-sm">← Previous</a>
            <?php endif; ?>
            <span style="color: var(--c-muted); font-size: .9rem;">Page <?= $page ?> of <?= $totalPages ?> (<?= number_format($total) ?> photos)</span>
            <?php if ($page < $totalPages): ?>
                <a href="/admin/photos?<?= $baseQuery ?>&page=<?= $page + 1 ?>" class="btn btn-ghost btn-sm">Next →</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>

<dialog id="rejectPhotoModal" class="admin-photo-modal">
    <form method="post" id="rejectPhotoForm" action="">
        <?= csrf_field() ?>
        <input type="hidden" name="return_to" value="<?= e($currentUri) ?>">
        <div class="admin-photo-modal-head">
            <h3>Reject Photo</h3>
            <button type="button" class="btn btn-ghost btn-sm" onclick="closeRejectModal()">✕</button>
        </div>
        <div class="admin-photo-modal-preview">
            <img id="rejectModalImg" src="" alt="">
            <div>
                <div style="font-size: .85rem; color: var(--c-muted);">Member</div>
                <strong id="rejectModalUser"></strong>
                <p style="margin: .35rem 0 0; font-size: .85rem; color: var(--c-muted);">
                    This photo will immediately be hidden from seekers and the member will see your message on their dashboard and gallery.
                </p>
            </div>
        </div>
        <div class="field">
            <label for="rejectPresetSelect">Quick Reason</label>
            <select name="reason_preset" id="rejectPresetSelect" onchange="syncCustomReasonField()">
                <?php foreach ($presets as $p): ?>
                    <option value="<?= e($p) ?>"><?= e($p) ?></option>
                <?php endforeach; ?>
                <option value="__custom__">Write a custom message…</option>
            </select>
        </div>
        <div class="field">
            <label for="rejectCustomInput">Custom Message (optional override, max 250 chars)</label>
            <textarea name="reason_custom" id="rejectCustomInput" rows="3" maxlength="250" placeholder="Write a polite message explaining what photo the member should upload instead..."></textarea>
        </div>
        <div class="flex gap-1" style="justify-content: flex-end; margin-top: 1rem;">
            <button type="button" class="btn btn-ghost" onclick="closeRejectModal()">Cancel</button>
            <button type="submit" class="btn btn-primary" style="background: #b91c1c; border-color: #b91c1c;">Reject &amp; Notify Member</button>
        </div>
    </form>
</dialog>

<script>
const rejectModal = document.getElementById('rejectPhotoModal');
const rejectForm = document.getElementById('rejectPhotoForm');
const rejectImg = document.getElementById('rejectModalImg');
const rejectUser = document.getElementById('rejectModalUser');
const presetSelect = document.getElementById('rejectPresetSelect');
const customInput = document.getElementById('rejectCustomInput');

function syncCustomReasonField() {
    if (!presetSelect || !customInput) return;
    const isCustom = presetSelect.value === '__custom__';
    customInput.required = isCustom;
    if (isCustom) customInput.focus();
}

function openRejectModal(photoId, userName, thumbUrl) {
    rejectForm.action = '/admin/photos/' + photoId + '/reject';
    rejectUser.textContent = userName + ' (Photo #' + photoId + ')';
    rejectImg.src = thumbUrl;
    customInput.value = '';
    presetSelect.selectedIndex = 0;
    syncCustomReasonField();
    if (typeof rejectModal.showModal === 'function') {
        rejectModal.showModal();
    } else {
        rejectModal.setAttribute('open', 'open');
    }
}

function closeRejectModal() {
    if (typeof rejectModal.close === 'function') {
        rejectModal.close();
    } else {
        rejectModal.removeAttribute('open');
    }
}
</script>
