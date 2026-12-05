<?php
$profileTabUri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
?>
<div class="activity-tab-pills" aria-label="Profile Sections">
    <a href="/profile/edit" class="activity-tab-pill <?= str_starts_with($profileTabUri, '/profile/edit') ? 'active' : '' ?>">✏️ Bio-Data</a>
    <a href="/profile/photos" class="activity-tab-pill <?= str_starts_with($profileTabUri, '/profile/photos') ? 'active' : '' ?>">📸 Photos</a>
    <a href="/verification" class="activity-tab-pill <?= str_starts_with($profileTabUri, '/verification') ? 'active' : '' ?>">🛡️ Verified Badge</a>
    <a href="/settings" class="activity-tab-pill <?= str_starts_with($profileTabUri, '/settings') ? 'active' : '' ?>">🔒 Privacy &amp; Settings</a>
</div>
