<?php
// View renderer + global helpers.

function view(string $template, array $data = [], ?string $layout = 'main'): void {
    extract($data, EXTR_SKIP);
    $viewFile = __DIR__ . '/../views/' . $template . '.php';
    if (!is_file($viewFile)) {
        http_response_code(500);
        echo "View not found: $template";
        return;
    }
    ob_start();
    include $viewFile;
    $content = ob_get_clean();
    if ($layout === null) {
        echo $content;
        return;
    }
    $layoutFile = __DIR__ . '/../views/layouts/' . $layout . '.php';
    include $layoutFile;
}

function e(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function url(string $path = '/'): string {
    return rtrim(($GLOBALS['CFG']['app']['url'] ?? ''), '/') . $path;
}

function is_native_app(): bool {
    $ua  = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $xrw = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
    return !empty($_COOKIE['is_native_app'])
        || !empty($_SERVER['HTTP_X_SPIRITUALSHAADI_APP'])
        || str_contains($ua, 'SpiritualShaadiApp')
        || str_contains($xrw, 'com.spiritualshaadi')
        || str_contains($xrw, 'spiritualshaadi')
        || (str_contains($ua, 'Android') && str_contains($ua, 'Version/') && str_contains($ua, 'Chrome/'))
        || (str_contains($ua, 'Android') && str_contains($ua, '; wv'));
}

function asset(string $path): string {
    $clean = ltrim($path, '/');
    $filePath = __DIR__ . '/../public/assets/' . $clean;
    $v = file_exists($filePath) ? (string)filemtime($filePath) : '1.0';
    return '/assets/' . $clean . '?v=' . $v;
}

function upload_url(?string $path): string {
    if (!$path) return '';
    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) return $path;
    $clean = ltrim($path, '/');
    if (str_starts_with($clean, 'uploads/')) {
        return '/' . $clean;
    }
    return '/uploads/' . $clean;
}

function redirect(string $path): void {
    header('Location: ' . $path);
    exit;
}

function flash(string $key, ?string $msg = null): ?string {
    if ($msg !== null) {
        $_SESSION['flash_' . $key] = $msg;
        return null;
    }
    $val = $_SESSION['flash_' . $key] ?? null;
    unset($_SESSION['flash_' . $key]);
    return $val;
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string {
    return '<input type="hidden" name="_csrf" value="' . csrf_token() . '">';
}

function csrf_check(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    // Webhook endpoints are authenticated via gateway HMAC signatures, not CSRF.
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $exempt = ['/razorpay/webhook', '/checkout/verify', '/youpi/webhook'];
    if (in_array($path, $exempt, true)) return;
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['_csrf'] ?? '')) {
        http_response_code(419);
        echo 'CSRF token mismatch. <a href="/">Go home</a>.';
        exit;
    }
}

/**
 * Resolves the true client IP address, handling Cloudflare,
 * Docker networks, and reverse proxies (Traefik, Nginx, Caddy).
 */
function client_ip(): string {
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        $ip = trim($_SERVER['HTTP_CF_CONNECTING_IP']);
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $ip = trim($ips[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
        $ip = trim($_SERVER['HTTP_X_REAL_IP']);
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/**
 * Ensures the auth_rate_limits table exists in the database.
 */
function ensure_auth_rate_limits_table(): void {
    static $checked = false;
    if ($checked) return;
    try {
        DB::q("CREATE TABLE IF NOT EXISTS `auth_rate_limits` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ip` VARCHAR(45) NOT NULL,
            `action` VARCHAR(30) NOT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `auth_rate_limits_idx` (`ip`, `action`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $checked = true;
    } catch (\Throwable $e) {
        // Fail silently if table already exists or DB read-only
    }
}

/**
 * Rate limits sensitive auth actions by IP address across sessions.
 * Returns true if allowed, false if limit exceeded.
 */
function check_ip_rate_limit(string $action, int $maxAttempts = 5, int $windowMinutes = 15): bool {
    $ip = client_ip();
    if (class_exists('Cache') && Cache::enabled()) {
        $hits = Cache::incrementWindow('rl_ip:' . $action . ':' . md5($ip), max(60, $windowMinutes * 60));
        if ($hits !== null) {
            return $hits <= $maxAttempts;
        }
    }
    ensure_auth_rate_limits_table();
    try {
        // 2% chance of self-pruning old rate limit records (older than 2 hours)
        if (random_int(1, 50) === 1) {
            DB::q('DELETE FROM `auth_rate_limits` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL 2 HOUR)');
        }

        $count = (int) DB::val(
            'SELECT COUNT(*) FROM `auth_rate_limits` WHERE `ip` = ? AND `action` = ? AND `created_at` > DATE_SUB(NOW(), INTERVAL ? MINUTE)',
            [$ip, $action, $windowMinutes]
        );

        if ($count >= $maxAttempts) {
            return false;
        }

        DB::insert('auth_rate_limits', [
            'ip'         => $ip,
            'action'     => $action,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return true;
    } catch (\Throwable $e) {
        return true; // Fail open if error
    }
}

/**
 * Detects automated bots submitting forms via invisible honeypot or impossibly fast submission.
 */
function is_bot_submission(): bool {
    // 1. Invisible honeypot field must remain empty
    if (!empty($_POST['b_hp_email'])) {
        return true;
    }
    // 2. Minimum submission delay (humans take > 1s to fill and submit)
    if (!empty($_POST['form_loaded_at'])) {
        $loadedAt = (int)$_POST['form_loaded_at'];
        if ($loadedAt > 0 && (time() - $loadedAt) < 1) {
            return true;
        }
    }
    return false;
}

/**
 * Generates/retrieves the session-bound human verification hash.
 */
function human_token_hash(): string {
    if (empty($_SESSION['human_seed'])) {
        $_SESSION['human_seed'] = bin2hex(random_bytes(16));
    }
    return hash('sha256', $_SESSION['human_seed'] . ':spiritual_shaadi_human_verified');
}

/**
 * Validates the dynamic cryptographic human verification token.
 * Automated headless scripts and HTTP POST bots that don't execute JS will fail this check.
 */
function verify_human_token(): bool {
    $seed = $_SESSION['human_seed'] ?? '';
    if (empty($seed)) return false;
    $token = trim($_POST['human_token'] ?? '');
    if (empty($token)) return false;
    $expected = hash('sha256', $seed . ':spiritual_shaadi_human_verified');
    return hash_equals($expected, $token);
}

/**
 * Checks if an email belongs to a disposable/temporary throwaway inbox service.
 */
function is_disposable_email(string $email): bool {
    $parts = explode('@', strtolower($email));
    if (count($parts) < 2) return true;
    $domain = trim($parts[1]);
    $disposableDomains = [
        'mailinator.com', 'guerrillamail.com', '10minutemail.com', 'tempmail.com',
        'temp-mail.org', 'yopmail.com', 'trashmail.com', 'dispostable.com',
        'sharklasers.com', 'guerrillamail.net', 'guerrillamail.org', 'fakeinbox.com',
        'getairmail.com', 'throwawaymail.com', 'generator.email', 'tempmail.net',
        'mohmal.com', 'mytemp.email', 'crazymailing.com', 'emailondeck.com',
        'trashmail.net', 'trashmail.me', 'temp-mail.io', 'inboxkitten.com'
    ];
    return in_array($domain, $disposableDomains, true);
}

/**
 * Global circuit breaker to prevent high-volume bot surges from exhausting SMTP quota.
 * Caps signup verification emails across the whole site at $maxPerHour.
 */
function check_global_signup_rate_limit(int $maxPerHour = 30): bool {
    try {
        $recent = class_exists('Cache')
            ? (int) Cache::remember('signup_global_1h', 30, fn() => (int) DB::val(
                'SELECT COUNT(*) FROM `signup_otps` WHERE `created_at` > DATE_SUB(NOW(), INTERVAL 1 HOUR)'
            ))
            : (int) DB::val('SELECT COUNT(*) FROM `signup_otps` WHERE `created_at` > DATE_SUB(NOW(), INTERVAL 1 HOUR)');
        return $recent < $maxPerHour;
    } catch (\Throwable $e) {
        return true;
    }
}

function clear_settings_cache(): void {
    if (class_exists('Cache')) {
        Cache::delete('site_settings_all');
    }
}

function setting(string $key, ?string $default = null): ?string {
    $cache = class_exists('Cache')
        ? Cache::remember('site_settings_all', 600, function () {
            $out = [];
            try {
                foreach (DB::all('SELECT setting_key, setting_value FROM site_settings') as $r) {
                    $out[$r['setting_key']] = $r['setting_value'];
                }
            } catch (\Throwable $e) {}
            return $out;
        })
        : null;
    if ($cache === null) {
        static $fallback = null;
        if ($fallback === null) {
            $fallback = [];
            foreach (DB::all('SELECT setting_key, setting_value FROM site_settings') as $r) {
                $fallback[$r['setting_key']] = $r['setting_value'];
            }
        }
        $cache = $fallback;
    }
    // An empty stored value ("") means "not configured yet" from the admin's point of
    // view — falling through to the default keeps the footer copyright / contact chips
    // from rendering as "© 2026 ." or a blank mailto: link.
    $val = $cache[$key] ?? null;
    return ($val === null || $val === '') ? $default : $val;
}

// Renders a CMS page body. If the admin pasted structured HTML we trust it and pass
// through unchanged. Otherwise the body is plain text (or Markdown-ish paste with
// escape artifacts like "1\.") — we clean the escapes, wrap paragraphs, and promote
// short "N. Heading" lines to <h3> so the page has visible hierarchy instead of one
// wall of text.
function format_page_body(string $body): string {
    // A common admin mistake is pasting an entire exported HTML document — <!DOCTYPE>,
    // <html>, <head> and all — into the body field. The nested </body> then closes the
    // real page's body prematurely and pushes the site footer out of the render tree.
    // Unwrap to just the inner <body> content, and drop any embedded <style>/<script>
    // that could stomp the site's own CSS.
    if (preg_match('/<body\b[^>]*>(.*?)<\/body>/is', $body, $m)) {
        $body = $m[1];
    }
    $body = preg_replace('/<!DOCTYPE[^>]*>/i', '', $body) ?? $body;
    $body = preg_replace('/<\/?(?:html|head|body|meta|link|title)\b[^>]*>/i', '', $body) ?? $body;
    $body = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', $body) ?? $body;
    $body = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $body) ?? $body;
    $body = trim($body);

    if (preg_match('/<(?:p|h[1-6]|ul|ol|li|div|table|section|article|blockquote)\b/i', $body)) {
        return $body;
    }
    $body = str_replace(["\r\n", "\r"], "\n", $body);
    // Strip Markdown-style backslash escapes on list/heading numerals.
    $body = preg_replace('/(\d+)\\\\\./', '$1.', $body);
    $paragraphs = preg_split('/\n{2,}/', trim($body));
    $out = [];
    foreach ($paragraphs as $para) {
        $para = trim($para);
        if ($para === '') continue;
        $lines = explode("\n", $para);

        // "1. Purpose of the Platform" as a single short line → treat as a section heading.
        if (count($lines) === 1 && preg_match('/^\d+\.\s+.{1,120}$/', $para)) {
            $out[] = '<h3>' . e($para) . '</h3>';
            continue;
        }

        // Bullet-style block ("- item" / "* item" on each line) → <ul>.
        $allBullets = true;
        foreach ($lines as $ln) {
            if (!preg_match('/^\s*[-*]\s+\S/', $ln)) { $allBullets = false; break; }
        }
        if ($allBullets) {
            $items = '';
            foreach ($lines as $ln) {
                $items .= '<li>' . e(preg_replace('/^\s*[-*]\s+/', '', $ln)) . '</li>';
            }
            $out[] = '<ul>' . $items . '</ul>';
            continue;
        }

        // Regular paragraph — keep intra-paragraph line breaks as <br>.
        $out[] = '<p>' . nl2br(e($para), false) . '</p>';
    }
    return implode("\n", $out);
}

function age_from_dob(?string $dob): ?int {
    if (!$dob) return null;
    try {
        $d = new DateTime($dob);
        return $d->diff(new DateTime('today'))->y;
    } catch (Throwable) { return null; }
}

function cm_to_feet(?int $cm): ?string {
    if (!$cm) return null;
    $inches = round($cm / 2.54);
    $ft = intdiv($inches, 12);
    $in = $inches % 12;
    return "{$ft}' {$in}\"";
}

function opposite_gender(?string $gender): ?string {
    return match ($gender) {
        'male' => 'female',
        'female' => 'male',
        default => null,
    };
}

const PROFILE_PHOTO_MIN = 1;
const PROFILE_PHOTO_MAX = 6;

// Fields that define core matching & verification (Shaadi/Jeevansathi model + Spiritual USP)
function profile_required_fields(): array {
    return [
        'name'           => 'Full name',
        'gender'         => 'Gender',
        'dob'            => 'Date of birth',
        'height_cm'      => 'Height',
        'marital_status' => 'Marital status',
        'religion'       => 'Religion',
        'mother_tongue'  => 'Mother tongue',
        'community'      => 'Caste / Community',
        'spiritual_path' => 'Spiritual path',
        'diet'           => 'Diet',
        'country'        => 'Country',
        'state'          => 'State',
        'city'           => 'City',
        'education'      => 'Highest education',
        'profession'     => 'Profession',
        'annual_income'  => 'Annual income',
        'about_me'       => 'About you',
        'photos'         => 'At least ' . PROFILE_PHOTO_MIN . ' profile photo',
    ];
}

function created_for_options(): array {
    return [
        'self'     => 'Myself',
        'parent'   => 'My Son / Daughter',
        'sibling'  => 'My Brother / Sister',
        'relative' => 'Relative / Friend',
    ];
}

function marital_status_options(): array {
    return [
        'never_married'    => 'Never Married',
        'divorced'         => 'Divorced',
        'widowed'          => 'Widowed',
        'awaiting_divorce' => 'Awaiting Divorce',
    ];
}

function diet_options(): array {
    return [
        'sattvic'        => 'Sattvic',
        'vegetarian'     => 'Vegetarian',
        'jain'           => 'Jain',
        'vegan'          => 'Vegan',
        'eggetarian'     => 'Eggetarian',
        'non_vegetarian' => 'Non-Vegetarian',
    ];
}

function annual_income_options(): array {
    return [
        'Under ₹3 Lakh'      => 'Under ₹3 Lakh',
        '₹3 - 5 Lakh'        => '₹3 - 5 Lakh',
        '₹5 - 7 Lakh'        => '₹5 - 7 Lakh',
        '₹7 - 10 Lakh'       => '₹7 - 10 Lakh',
        '₹10 - 15 Lakh'      => '₹10 - 15 Lakh',
        '₹15 - 20 Lakh'      => '₹15 - 20 Lakh',
        '₹20 - 30 Lakh'      => '₹20 - 30 Lakh',
        '₹30 - 50 Lakh'      => '₹30 - 50 Lakh',
        '₹50 Lakh - 1 Crore' => '₹50 Lakh - 1 Crore',
        '₹1 Crore & above'   => '₹1 Crore & above',
        'Prefer not to say'  => 'Prefer not to say',
    ];
}

function spiritual_paths_list(): array {
    return [
        'ISKCON',
        'Gaudiya Vaishnavism',
        'Art of Living',
        'Isha Yoga',
        'Ramakrishna Mission / Vedanta',
        'Vipassana',
        'Brahma Kumaris',
        'Swaminarayan',
        'Sahaja Yoga',
        'Chinmaya Mission',
        'Siddha Yoga',
        'Kriya Yoga',
        'Arya Samaj',
        'Self-Guided / Independent Sadhak',
        'Other',
    ];
}

// Returns [field_key => friendly_label] for every required piece still missing.
// Empty array means the profile is complete.
function profile_missing_fields(int $userId): array {
    $row = DB::one(
        "SELECT u.name,
                p.created_for, p.gender, p.dob, p.height_cm, p.marital_status, p.religion, p.mother_tongue,
                p.community, p.caste, p.country, p.state, p.city, p.education, p.profession, p.annual_income,
                p.diet, p.about_me,
                s.spiritual_path, s.guru, s.spiritual_organization, s.ishta_devata,
                (SELECT COUNT(*) FROM photos WHERE user_id = u.id AND status != 'rejected') AS photo_count
           FROM users u
           LEFT JOIN profiles p ON p.user_id = u.id
           LEFT JOIN spiritual_details s ON s.user_id = u.id
          WHERE u.id = ?",
        [$userId]
    );
    if (!$row) return profile_required_fields();

    $missing = [];
    foreach (profile_required_fields() as $key => $label) {
        if ($key === 'photos') {
            if ((int)($row['photo_count'] ?? 0) < PROFILE_PHOTO_MIN) $missing[$key] = $label;
        } elseif ($key === 'community') {
            // Community or caste counts as cultural background
            $hasComm = !empty($row['community']) || !empty($row['caste']);
            if (!$hasComm) $missing[$key] = $label;
        } elseif (empty($row[$key]) || trim((string)$row[$key]) === '') {
            $missing[$key] = $label;
        }
    }
    return $missing;
}

// Recompute and persist the profile_complete flag after any edit that could
// change completeness (bio save, photo upload, photo delete).
function recompute_profile_complete(int $userId): int {
    $complete = empty(profile_missing_fields($userId)) ? 1 : 0;
    DB::q('UPDATE profiles SET profile_complete = ? WHERE user_id = ?', [$complete, $userId]);
    return $complete;
}

// Friendly one-line success message after any profile-related save. If the
// profile is now complete we celebrate; otherwise we call out exactly what
// still needs doing so the user isn't left guessing.
function profile_save_flash(int $userId, string $verb = 'Profile saved'): string {
    $missing = profile_missing_fields($userId);
    if (!$missing) return $verb . '. Your profile is now complete — you can express interest and message other seekers.';
    return $verb . '. Still needed to unlock Express Interest: ' . implode(', ', array_values($missing)) . '.';
}

function active_member_profile(int $userId): ?array {
    // profession is read by views/messages/show.php in the chat header — keep it here
    // so the meta line ("Software Engineer · Pune") renders instead of a lonely divider.
    return DB::one(
        "SELECT u.id, u.name, u.email, u.phone, u.role, u.status,
                p.gender, p.dob, p.city, p.state, p.country, p.profession, p.profile_complete,
                p.visibility, p.contact_privacy, p.share_phone, p.share_email,
                p.photo_privacy, p.hide_last_name, p.incognito_mode
           FROM users u
           JOIN profiles p ON p.user_id = u.id
          WHERE u.id = ? AND u.role = 'member' AND u.status = 'active'",
        [$userId]
    );
}

function &_interest_pair_store(): array {
    static $store = [];
    return $store;
}

function &_accepted_pair_store(): array {
    static $store = [];
    return $store;
}

function &_primary_photo_store(): array {
    static $store = [];
    return $store;
}

function interest_between(int $viewerId, int $otherId): ?array {
    $store = &_interest_pair_store();
    $key = $viewerId . ':' . $otherId;
    if (array_key_exists($key, $store)) {
        return $store[$key];
    }
    $row = DB::one(
        "SELECT *
           FROM interests
          WHERE (sender_id = ? AND receiver_id = ?)
             OR (sender_id = ? AND receiver_id = ?)
          ORDER BY FIELD(status, 'accepted', 'sent', 'declined', 'cancelled'),
                   (receiver_id = ?) DESC,
                   updated_at DESC,
                   id DESC
          LIMIT 1",
        [$viewerId, $otherId, $otherId, $viewerId, $viewerId]
    );
    return $store[$key] = ($row ?: null);
}

function accepted_interest_between(int $userId, int $otherId): ?array {
    $store = &_accepted_pair_store();
    $lo = min($userId, $otherId);
    $hi = max($userId, $otherId);
    $key = $lo . ':' . $hi;
    if (array_key_exists($key, $store)) {
        return $store[$key];
    }
    $row = DB::one(
        "SELECT *
           FROM interests
          WHERE status = 'accepted'
            AND ((sender_id = ? AND receiver_id = ?)
              OR (sender_id = ? AND receiver_id = ?))
          ORDER BY updated_at DESC, id DESC
          LIMIT 1",
        [$userId, $otherId, $otherId, $userId]
    );
    return $store[$key] = ($row ?: null);
}

function can_message_member(int $userId, int $otherId): bool {
    return $userId !== $otherId && (bool) accepted_interest_between($userId, $otherId);
}

// All accepted-connection threads for a user, newest activity first, with last
// message preview and unread count from the other side. Shared by the inbox
// page and the in-chat sidebar so both stay consistent.
function message_threads(int $userId): array {
    $blocked = blocked_user_ids($userId);
    $blockFilter = $blocked ? ' AND u.id NOT IN (' . implode(',', array_map('intval', $blocked)) . ')' : '';
    return DB::all("SELECT
                      CASE WHEN i.sender_id = :u_case THEN i.receiver_id ELSE i.sender_id END AS other_id,
                      u.name AS other_name,
                      p.hide_last_name AS other_hide_last_name,
                      p.city AS other_city,
                      p.profession AS other_profession,
                      (SELECT body FROM messages mx
                        WHERE (mx.sender_id = :u_body_sender AND mx.receiver_id = u.id)
                           OR (mx.sender_id = u.id AND mx.receiver_id = :u_body_receiver)
                        ORDER BY mx.created_at DESC, mx.id DESC LIMIT 1) AS last_msg,
                      (SELECT created_at FROM messages mx
                        WHERE (mx.sender_id = :u_time_sender AND mx.receiver_id = u.id)
                           OR (mx.sender_id = u.id AND mx.receiver_id = :u_time_receiver)
                        ORDER BY mx.created_at DESC, mx.id DESC LIMIT 1) AS last_at,
                      (SELECT COUNT(*) FROM messages mu
                        WHERE mu.sender_id = u.id
                          AND mu.receiver_id = :u_unread
                          AND mu.read_at IS NULL) AS unread,
                      i.updated_at AS connected_at
                    FROM interests i
                    JOIN users u ON u.id = (CASE WHEN i.sender_id = :u_join THEN i.receiver_id ELSE i.sender_id END)
                    JOIN profiles p ON p.user_id = u.id
                    WHERE i.status = 'accepted'
                      AND (i.sender_id = :u_sender OR i.receiver_id = :u_receiver)
                      AND u.role = 'member' AND u.status = 'active'
                      {$blockFilter}
                    ORDER BY COALESCE(last_at, i.updated_at) DESC", [
        'u_case' => $userId,
        'u_body_sender' => $userId,
        'u_body_receiver' => $userId,
        'u_time_sender' => $userId,
        'u_time_receiver' => $userId,
        'u_unread' => $userId,
        'u_join' => $userId,
        'u_sender' => $userId,
        'u_receiver' => $userId,
    ]);
}

function clear_unread_messages_cache(int $userId): void {
    if ($userId > 0 && class_exists('Cache')) {
        Cache::delete('unread_msg:' . $userId);
    }
}

function unread_messages_count(int $userId): int {
    static $cache = [];
    if (isset($cache[$userId])) return $cache[$userId];
    $count = class_exists('Cache')
        ? (int) Cache::remember('unread_msg:' . $userId, 45, function () use ($userId) {
            try {
                return (int)(DB::val("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND read_at IS NULL", [$userId]) ?: 0);
            } catch (\Throwable $e) {
                return 0;
            }
        })
        : (int)(DB::val("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND read_at IS NULL", [$userId]) ?: 0);
    return $cache[$userId] = $count;
}

// =====================================================================
// Premium Membership helpers
//
// The single source of truth for "what plan does this user have and what
// are they allowed to do right now?" — used by both feature gates in
// routes and by the dashboard membership card.
// =====================================================================

function clear_packages_cache(): void {
    if (class_exists('Cache')) {
        Cache::delete('pkg_free', 'pkgs_by_id', 'pkgs_active');
    }
}

function clear_user_membership_cache(int $userId): void {
    if ($userId > 0 && class_exists('Cache')) {
        Cache::delete('user_sub:' . $userId);
    }
}

function all_active_packages(): array {
    $load = fn() => DB::all("SELECT * FROM packages WHERE is_active = 1 ORDER BY display_order, id");
    return class_exists('Cache') ? Cache::remember('pkgs_active', 600, $load) : $load();
}

function package_by_id(int $packageId): ?array {
    if ($packageId <= 0) return null;
    $map = class_exists('Cache')
        ? Cache::remember('pkgs_by_id', 600, function () {
            $out = [];
            foreach (DB::all('SELECT * FROM packages') as $p) {
                $out[(string)$p['id']] = $p;
            }
            return $out;
        })
        : null;
    if (is_array($map)) {
        return $map[(string)$packageId] ?? null;
    }
    return DB::one('SELECT * FROM packages WHERE id = ?', [$packageId]) ?: null;
}

// Canonical shape of the Free plan. Returned when a user has no active
// paid subscription so callers can always ->['contacts_limit'] etc.
function free_plan(): array {
    static $cached = null;
    if ($cached !== null) return $cached;

    $loader = function () {
        return DB::one("SELECT * FROM packages WHERE slug = 'free' LIMIT 1") ?: [
            // Hard-coded fallback if the seed never ran, so nothing crashes.
            'id' => 0, 'slug' => 'free', 'name' => 'Free',
            'price' => 0, 'currency' => 'INR', 'duration_days' => 0,
            'duration_months' => 0, 'priority_rank' => 1,
            'contacts_limit' => 0, 'interests_per_month' => 10,
            'shortlist_limit' => 20, 'boosts_per_month' => 0,
            'featured_days' => 0, 'always_featured' => 0,
            'advanced_search' => 0, 'see_who_viewed' => 0,
            'see_who_shortlisted' => 0, 'unlimited_photos' => 0,
            'unlimited_search' => 0, 'premium_badge' => 0, 'incognito_browsing' => 0,
            'match_suggestions' => 'Basic', 'support_tier' => 'Email',
        ];
    };
    return $cached = (class_exists('Cache') ? Cache::remember('pkg_free', 600, $loader) : $loader());
}

// The active subscription row for a user, or null. We opportunistically
// expire subscriptions here too, so nobody keeps benefits past ends_at
// even if the request-boot migration missed them.
function current_subscription(int $userId): ?array {
    static $reqCache = [];
    if (array_key_exists($userId, $reqCache)) {
        return $reqCache[$userId];
    }

    $loader = function () use ($userId) {
        return DB::one(
            "SELECT * FROM subscriptions
              WHERE user_id = ? AND status = 'active'
              ORDER BY ends_at DESC LIMIT 1",
            [$userId]
        ) ?: null;
    };
    $sub = class_exists('Cache') ? Cache::remember('user_sub:' . $userId, 60, $loader) : $loader();

    if ($sub && strtotime($sub['ends_at']) < time()) {
        DB::update('subscriptions', ['status' => 'expired'], ['id' => $sub['id']]);
        clear_user_membership_cache($userId);
        return $reqCache[$userId] = null;
    }
    return $reqCache[$userId] = ($sub ?: null);
}

// The full plan row for a user (Free if no active sub).
function current_plan(int $userId): array {
    $sub = current_subscription($userId);
    if (!$sub) return free_plan();
    $pkg = package_by_id((int)$sub['package_id']);
    return $pkg ?: free_plan();
}

// Feature check. Accepts short capability keys used across the app.
// Returns true if the plan allows the capability.
function plan_can(array $plan, string $capability): bool {
    return match ($capability) {
        'advanced_search'    => (bool)($plan['advanced_search'] ?? 0),
        'see_who_viewed'     => (bool)($plan['see_who_viewed'] ?? 0),
        'see_who_shortlisted'=> (bool)($plan['see_who_shortlisted'] ?? 0),
        'unlimited_shortlist'=> (int)($plan['shortlist_limit'] ?? 20) === 0,
        'unlimited_interests'=> (int)($plan['interests_per_month'] ?? 10) === 0,
        'unlimited_contacts' => (int)($plan['contacts_limit'] ?? 0) === 0
                                && ((int)($plan['price'] ?? 0) > 0),
        'view_contacts'      => (int)($plan['contacts_limit'] ?? 0) !== 0
                                || (int)($plan['price'] ?? 0) > 0,
        'view_all_photos'    => ((float)($plan['price'] ?? 0) > 0),
        'premium_badge'      => (bool)($plan['premium_badge'] ?? 0),
        'incognito'          => array_key_exists('incognito_browsing', $plan)
                                ? (bool)$plan['incognito_browsing']
                                : in_array($plan['slug'] ?? '', ['soul_elite', 'eternal'], true),
        default              => false,
    };
}

function plan_priority_label(array $plan): string {
    $labels = [1 => 'Lowest', 2 => 'Standard', 3 => 'Medium', 4 => 'High', 5 => 'Highest'];
    $rank = max(1, min(5, (int)($plan['priority_rank'] ?? 1)));
    return $labels[$rank];
}

function profile_priority_join_sql(): string {
    return "LEFT JOIN subscriptions sub ON sub.user_id = u.id AND sub.status = 'active' AND sub.ends_at >= NOW()
            LEFT JOIN packages planpkg ON planpkg.id = sub.package_id";
}

function profile_priority_select_sql(): string {
    return "COALESCE(planpkg.priority_rank, 1) AS plan_priority_rank,
            COALESCE(planpkg.name, 'Free') AS plan_name,
            COALESCE(planpkg.premium_badge, 0) AS premium_badge,
            COALESCE(planpkg.always_featured, 0) AS always_featured,
            CASE WHEN p.boost_until IS NOT NULL AND p.boost_until > NOW() THEN 1 ELSE 0 END AS is_boosted,
            CASE WHEN COALESCE(planpkg.always_featured, 0) = 1
                   OR (p.featured_until IS NOT NULL AND p.featured_until > NOW())
                 THEN 1 ELSE 0 END AS is_featured";
}

function profile_priority_order_sql(string $fallback = 'u.created_at DESC'): string {
    return "is_boosted DESC, is_featured DESC, plan_priority_rank DESC, p.profile_complete DESC, {$fallback}";
}

// How many interests the user has already sent this calendar month.
function interests_used_this_month(int $userId): int {
    $month = date('Y-m');
    $counter = 0;
    try {
        $counter = (int) DB::val(
            'SELECT `count_sent` FROM `interest_counters` WHERE `user_id` = ? AND `year_month` = ?',
            [$userId, $month]
        );
    } catch (Throwable $e) {
        // Fallback: if count_sent column doesn't exist (table created before migration),
        // try the legacy column name with backticks
        try {
            $counter = (int) DB::val(
                'SELECT `count` FROM `interest_counters` WHERE `user_id` = ? AND `year_month` = ?',
                [$userId, $month]
            );
        } catch (Throwable $e2) {
            // Table might not exist, return 0
        }
    }
    $legacy = (int) DB::val(
        "SELECT COUNT(*) FROM interests
          WHERE sender_id = ? AND created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')",
        [$userId]
    );
    return max($counter, $legacy);
}

// Remaining interests for the month — null means unlimited.
function interests_left(int $userId, ?array $plan = null): ?int {
    $plan = $plan ?? current_plan($userId);
    $cap = (int)($plan['interests_per_month'] ?? 10);
    if ($cap <= 0) return null; // unlimited
    return max(0, $cap - interests_used_this_month($userId));
}

function consume_interest_quota(int $userId, ?array $plan = null): bool {
    $plan = $plan ?? current_plan($userId);
    if (plan_can($plan, 'unlimited_interests')) return true;
    $left = interests_left($userId, $plan);
    if ($left !== null && $left <= 0) return false;
    $month = date('Y-m');
    DB::q(
        "INSERT INTO `interest_counters` (`user_id`, `year_month`, `count_sent`)
         VALUES (?, ?, 1)
         ON DUPLICATE KEY UPDATE `count_sent` = `count_sent` + 1",
        [$userId, $month]
    );
    return true;
}

function shortlists_used(int $userId): int {
    return (int) DB::val('SELECT COUNT(*) FROM shortlists WHERE user_id = ?', [$userId]);
}

function shortlists_left(int $userId, ?array $plan = null): ?int {
    $plan = $plan ?? current_plan($userId);
    $cap = (int)($plan['shortlist_limit'] ?? 20);
    if ($cap <= 0) return null;
    return max(0, $cap - shortlists_used($userId));
}

// Distinct people whose contact this user has already unlocked under
// their current subscription (or lifetime, for Free / one-off packs).
function contacts_viewed_count(int $userId, ?array $sub = null): int {
    $sub = $sub ?? current_subscription($userId);
    if ($sub) {
        return (int) DB::val(
            "SELECT COUNT(DISTINCT viewed_user_id) FROM contact_views
              WHERE viewer_user_id = ? AND subscription_id = ?",
            [$userId, $sub['id']]
        );
    }
    return (int) DB::val(
        "SELECT COUNT(DISTINCT viewed_user_id) FROM contact_views
          WHERE viewer_user_id = ? AND subscription_id IS NULL",
        [$userId]
    );
}

// Remaining contact unlocks. null = unlimited.
function contacts_left(int $userId, ?array $plan = null, ?array $sub = null): ?int {
    $plan = $plan ?? current_plan($userId);
    $sub  = $sub  ?? current_subscription($userId);
    $cap = (int)($plan['contacts_limit'] ?? 0);
    // Free plan cannot view contacts at all.
    if ($cap === 0 && (int)($plan['price'] ?? 0) === 0) return 0;
    // Extra credits from the Contact Pack add-on stack on top.
    $extra = (int) DB::val('SELECT extra_contact_credits FROM profiles WHERE user_id = ?', [$userId]);
    if ($cap === 0) return null; // unlimited paid plan
    return max(0, $cap + $extra - contacts_viewed_count($userId, $sub));
}

function contact_unlocked(int $viewerId, int $viewedId): bool {
    $sub = current_subscription($viewerId);
    return (bool) DB::val(
        'SELECT 1 FROM contact_views WHERE viewer_user_id = ? AND viewed_user_id = ? AND ' .
        ($sub ? 'subscription_id = ?' : 'subscription_id IS NULL'),
        $sub ? [$viewerId, $viewedId, $sub['id']] : [$viewerId, $viewedId]
    );
}

function profile_photo_limit(int $userId): ?int {
    $plan = current_plan($userId);
    return (int)($plan['unlimited_photos'] ?? 0) === 1 ? null : PROFILE_PHOTO_MAX;
}

// Boosts used this month by the plan-quota (add-on boosts don't count against the plan).
function boosts_used_this_month(int $userId): int {
    return (int) DB::val(
        "SELECT COUNT(*) FROM profile_boosts
          WHERE user_id = ? AND source = 'plan'
            AND created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')",
        [$userId]
    );
}

// Remaining plan-granted boosts this month.
function boosts_left(int $userId, ?array $plan = null): int {
    $plan = $plan ?? current_plan($userId);
    $per = (int)($plan['boosts_per_month'] ?? 0);
    if ($per <= 0) return 0;
    return max(0, $per - boosts_used_this_month($userId));
}

// Compact bundle for the dashboard card / API responses. Everything the
// membership widget renders comes from here, so the widget stays dumb.
function membership_summary(int $userId): array {
    $sub  = current_subscription($userId);
    $plan = $sub
        ? (package_by_id((int)$sub['package_id']) ?: free_plan())
        : free_plan();
    $daysLeft = null;
    if ($sub) {
        $secs = strtotime($sub['ends_at']) - time();
        $daysLeft = max(0, (int) ceil($secs / 86400));
    }
    $prof = DB::one('SELECT featured_until, boost_until, verified_tier FROM profiles WHERE user_id = ?', [$userId]);
    return [
        'plan'            => $plan,
        'subscription'    => $sub,
        'is_free'         => !$sub,
        'expires_at'      => $sub['ends_at'] ?? null,
        'days_left'       => $daysLeft,
        'interests_left'  => interests_left($userId, $plan),
        'contacts_left'   => contacts_left($userId, $plan, $sub),
        'shortlists_left' => shortlists_left($userId, $plan),
        'boosts_left'     => boosts_left($userId, $plan),
        'featured_until'  => $prof['featured_until'] ?? null,
        'boost_until'     => $prof['boost_until']    ?? null,
        'verified_tier'   => $prof['verified_tier']  ?? 'none',
        'priority_label'  => plan_priority_label($plan),
        'badge'           => (int)($plan['premium_badge'] ?? 0) ? $plan['name'] : null,
    ];
}

// Is this user's profile currently featured? (Always for Eternal, timed
// window for Divine / Soul Elite / Featured add-on.)
function is_featured(int $userId): bool {
    $plan = current_plan($userId);
    if ((int)($plan['always_featured'] ?? 0) === 1) return true;
    $until = DB::val('SELECT featured_until FROM profiles WHERE user_id = ?', [$userId]);
    return $until && strtotime($until) > time();
}

// Is this user's profile boosted right now?
function is_boosted(int $userId): bool {
    $until = DB::val('SELECT boost_until FROM profiles WHERE user_id = ?', [$userId]);
    return $until && strtotime($until) > time();
}

// Human-readable membership badge shown next to the user's name.
function membership_badge(int $userId): ?string {
    $plan = current_plan($userId);
    if ((int)($plan['premium_badge'] ?? 0) === 0) return null;
    return $plan['name'];
}

// Activate a paid membership after a successful payment. Kept as one
// function so the Razorpay verify + webhook paths agree on the record shape.
function activate_membership(int $userId, array $pkg, string $paymentRef, float $amount, ?int $paymentRowId = null): int {
    // A new subscription always supersedes any existing active one — otherwise upgrades
    // would leave two active rows and current_subscription() would pick the older ends_at.
    DB::q("UPDATE subscriptions SET status = 'cancelled', cancelled_at = NOW()
            WHERE user_id = ? AND status = 'active'", [$userId]);
    $days = max(1, (int)$pkg['duration_days']);
    $subId = DB::insert('subscriptions', [
        'user_id'      => $userId,
        'package_id'   => $pkg['id'],
        'starts_at'    => date('Y-m-d H:i:s'),
        'purchased_at' => date('Y-m-d H:i:s'),
        'ends_at'      => date('Y-m-d H:i:s', strtotime("+{$days} days")),
        'status'       => 'active',
        'payment_ref'  => $paymentRef,
        'payment_id'   => $paymentRef,
        'amount'       => $amount,
    ]);
    // Kick off any plan-included featured window.
    $featDays = (int)($pkg['featured_days'] ?? 0);
    if ($featDays > 0) {
        DB::q("UPDATE profiles SET featured_until = DATE_ADD(NOW(), INTERVAL ? DAY) WHERE user_id = ?", [$featDays, $userId]);
    }
    if ((int)($pkg['always_featured'] ?? 0) === 1) {
        DB::q('UPDATE profiles SET featured_until = NULL WHERE user_id = ?', [$userId]);
    }
    clear_user_membership_cache($userId);
    return (int) $subId;
}

function grant_manual_membership(int $userId, int $packageId, int $adminId, ?int $days = null): int {
    $pkg = package_by_id($packageId) ?: DB::one('SELECT * FROM packages WHERE id = ?', [$packageId]);
    if (!$pkg || (float)$pkg['price'] <= 0) {
        throw new RuntimeException('Choose a paid membership plan.');
    }
    if ($days !== null && $days > 0) {
        $pkg['duration_days'] = $days;
    }
    $subId = activate_membership($userId, $pkg, 'manual-admin-' . $adminId . '-' . time(), 0.0, null);
    DB::update('subscriptions', ['granted_by_admin_id' => $adminId], ['id' => $subId]);
    return $subId;
}

function extend_membership(int $subscriptionId, int $days): bool {
    $days = max(1, $days);
    $sub = DB::one('SELECT * FROM subscriptions WHERE id = ?', [$subscriptionId]);
    if (!$sub) return false;
    DB::q(
        "UPDATE subscriptions
            SET ends_at = DATE_ADD(GREATEST(ends_at, NOW()), INTERVAL ? DAY),
                status = 'active',
                cancelled_at = NULL
          WHERE id = ?",
        [$days, $subscriptionId]
    );
    clear_user_membership_cache((int)$sub['user_id']);
    return true;
}

function cancel_membership(int $subscriptionId): bool {
    $uid = (int)(DB::val('SELECT user_id FROM subscriptions WHERE id = ?', [$subscriptionId]) ?: 0);
    $ok = DB::update('subscriptions', [
        'status' => 'cancelled',
        'cancelled_at' => date('Y-m-d H:i:s'),
    ], ['id' => $subscriptionId]) > 0;
    if ($ok && $uid > 0) {
        clear_user_membership_cache($uid);
    }
    return $ok;
}

// Grant an add-on benefit after purchase (boost window, featured window, contacts, etc).
function activate_addon(int $userId, array $addon, ?int $paymentRowId = null): int {
    $starts = date('Y-m-d H:i:s');
    $ends   = null;
    if ((int)$addon['duration_days'] > 0) {
        $ends = date('Y-m-d H:i:s', strtotime("+{$addon['duration_days']} days"));
    }
    $id = DB::insert('addon_purchases', [
        'user_id'    => $userId,
        'addon_id'   => $addon['id'],
        'payment_id' => $paymentRowId,
        'starts_at'  => $starts,
        'ends_at'    => $ends,
        'status'     => 'active',
        'amount'     => $addon['price'],
    ]);
    switch ($addon['kind']) {
        case 'boost':
            DB::insert('profile_boosts', [
                'user_id'   => $userId, 'source' => 'addon',
                'starts_at' => $starts, 'ends_at' => $ends ?: $starts,
            ]);
            DB::q("UPDATE profiles SET boost_until = GREATEST(COALESCE(boost_until, NOW()), ?) WHERE user_id = ?", [$ends, $userId]);
            break;
        case 'spotlight':
            DB::q("UPDATE profiles SET spotlight_until = GREATEST(COALESCE(spotlight_until, NOW()), ?) WHERE user_id = ?", [$ends, $userId]);
            break;
        case 'featured':
            DB::q("UPDATE profiles SET featured_until = GREATEST(COALESCE(featured_until, NOW()), ?) WHERE user_id = ?", [$ends, $userId]);
            break;
        case 'contact_pack':
            $qty = max(0, (int)$addon['quantity']);
            DB::q("UPDATE profiles SET extra_contact_credits = extra_contact_credits + ? WHERE user_id = ?", [$qty, $userId]);
            break;
        case 'review':
            // Fulfilment happens off-platform; we just note it here.
            break;
    }
    return (int) $id;
}

// Use one plan boost — increments boost_until by ~7 days. Returns false if quota exhausted.
function consume_plan_boost(int $userId): bool {
    if (boosts_left($userId) <= 0) return false;
    $ends = date('Y-m-d H:i:s', strtotime('+7 days'));
    DB::insert('profile_boosts', [
        'user_id' => $userId, 'source' => 'plan',
        'starts_at' => date('Y-m-d H:i:s'), 'ends_at' => $ends,
    ]);
    DB::q("UPDATE profiles SET boost_until = GREATEST(COALESCE(boost_until, NOW()), ?) WHERE user_id = ?", [$ends, $userId]);
    return true;
}

function primary_photo_row(int $userId): ?array {
    if ($userId <= 0) return null;
    $store = &_primary_photo_store();
    if (array_key_exists($userId, $store)) {
        return $store[$userId];
    }
    $row = DB::one("SELECT id, user_id, path, is_private, status FROM photos WHERE user_id = ? AND status = 'approved' ORDER BY is_primary DESC, id ASC LIMIT 1", [$userId]);
    return $store[$userId] = ($row ?: null);
}

function primary_photo(int $userId): ?string {
    $row = primary_photo_row($userId);
    return $row ? (string)$row['path'] : null;
}

// Instant zero-network inline SVG initials avatar (avoids slow external avatar hops).
function initials_svg_markup(string $name): string {
    $clean = trim($name) ?: 'Seeker';
    $parts = preg_split('/\s+/', $clean, -1, PREG_SPLIT_NO_EMPTY);
    $initials = 'S';
    if ($parts) {
        $first = mb_strtoupper(mb_substr($parts[0], 0, 1));
        $second = count($parts) > 1 ? mb_strtoupper(mb_substr(end($parts), 0, 1)) : '';
        $initials = ($first . $second) ?: 'S';
    }
    $palettes = [
        ['#D99420', '#9E3558'],
        ['#D45B7A', '#482E63'],
        ['#B86B0A', '#D46A76'],
    ];
    $pal = $palettes[abs(crc32($clean)) % count($palettes)];
    $safeInit = htmlspecialchars($initials, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 120">'
         . '<defs><linearGradient id="g" x1="0%" y1="0%" x2="100%" y2="100%">'
         . '<stop offset="0%" stop-color="' . $pal[0] . '"/><stop offset="100%" stop-color="' . $pal[1] . '"/>'
         . '</linearGradient></defs>'
         . '<rect width="120" height="120" fill="url(#g)"/>'
         . '<text x="50%" y="54%" dominant-baseline="middle" text-anchor="middle" fill="#FFFDF9" '
         . 'font-family="Georgia,serif" font-size="44" font-weight="700">' . $safeInit . '</text>'
         . '</svg>';
}

function initials_svg_data_uri(string $name): string {
    static $uriCache = [];
    $key = trim($name) ?: 'Seeker';
    if (isset($uriCache[$key])) {
        return $uriCache[$key];
    }
    return $uriCache[$key] = 'data:image/svg+xml;charset=UTF-8,' . rawurlencode(initials_svg_markup($key));
}

function photo_thumb_rel(string $relPath, ?string $extOverride = null): string {
    $clean = ltrim($relPath, '/');
    if (str_starts_with($clean, 'uploads/')) {
        $clean = substr($clean, 8);
    }
    $dir  = dirname($clean);
    $name = pathinfo($clean, PATHINFO_FILENAME);
    $ext  = $extOverride ?: (function_exists('imagewebp') ? 'webp' : 'jpg');
    return ($dir !== '.' ? $dir . '/' : '') . $name . '_thumb.' . $ext;
}

function existing_photo_thumb_rel(string $relPath): ?string {
    $clean = ltrim($relPath, '/');
    if (str_starts_with($clean, 'uploads/')) {
        $clean = substr($clean, 8);
    }
    if (str_contains($clean, '_thumb.')) {
        return $clean;
    }
    $uploadsRoot = __DIR__ . '/../public/uploads/';
    foreach (['webp', 'jpg'] as $ext) {
        $cand = photo_thumb_rel($clean, $ext);
        if (@is_file($uploadsRoot . $cand)) {
            return $cand;
        }
    }
    return null;
}

function resize_save_image_gd(string $srcPath, string $dstPath, int $maxDim = 1280, int $quality = 82): bool {
    if (!function_exists('imagecreatetruecolor') || !@is_file($srcPath)) {
        return false;
    }
    $info = @getimagesize($srcPath);
    if (!$info || empty($info[0]) || empty($info[1])) {
        return false;
    }
    [$w, $h, $type] = [$info[0], $info[1], $info[2]];
    $src = match ($type) {
        IMAGETYPE_JPEG => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($srcPath) : false,
        IMAGETYPE_PNG  => function_exists('imagecreatefrompng')  ? @imagecreatefrompng($srcPath)  : false,
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($srcPath) : false,
        default        => false,
    };
    if (!$src) {
        return false;
    }

    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($srcPath);
        $ort  = (int)($exif['Orientation'] ?? 1);
        if ($ort === 3) {
            $rot = @imagerotate($src, 180, 0);
            if ($rot) { @imagedestroy($src); $src = $rot; }
        } elseif ($ort === 6) {
            $rot = @imagerotate($src, -90, 0);
            if ($rot) { @imagedestroy($src); $src = $rot; }
        } elseif ($ort === 8) {
            $rot = @imagerotate($src, 90, 0);
            if ($rot) { @imagedestroy($src); $src = $rot; }
        }
        $w = imagesx($src);
        $h = imagesy($src);
    }

    $scale = ($maxDim > 0 && max($w, $h) > $maxDim) ? ($maxDim / max($w, $h)) : 1.0;
    $newW  = max(1, (int)round($w * $scale));
    $newH  = max(1, (int)round($h * $scale));

    $dst = @imagecreatetruecolor($newW, $newH);
    if (!$dst) {
        @imagedestroy($src);
        return false;
    }

    $saveWebp = str_ends_with(strtolower($dstPath), '.webp') && function_exists('imagewebp');
    if ($saveWebp) {
        @imagealphablending($dst, false);
        @imagesavealpha($dst, true);
        $transparent = @imagecolorallocatealpha($dst, 0, 0, 0, 127);
        @imagefill($dst, 0, 0, $transparent);
    } else {
        $bg = @imagecolorallocate($dst, 255, 253, 249);
        @imagefill($dst, 0, 0, $bg);
    }

    @imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);
    @imagedestroy($src);

    $ok = $saveWebp
        ? @imagewebp($dst, $dstPath, $quality)
        : (function_exists('imagejpeg') ? @imagejpeg($dst, $dstPath, $quality) : false);
    @imagedestroy($dst);
    return (bool)$ok;
}

function process_and_save_profile_photo(string $tmpFile, string $origExt, string $destDir, string $baseName): ?string {
    $dir = rtrim($destDir, '/\\');
    $outExt = function_exists('imagewebp') ? 'webp' : 'jpg';
    $mainName = $baseName . '.' . $outExt;
    $thumbName = $baseName . '_thumb.' . $outExt;
    $mainFull = $dir . '/' . $mainName;
    $thumbFull = $dir . '/' . $thumbName;

    if (resize_save_image_gd($tmpFile, $mainFull, 1280, 82)) {
        resize_save_image_gd($tmpFile, $thumbFull, 520, 78);
        return $mainName;
    }

    // Fallback: move original safely if GD couldn't decode format
    $rawName = $baseName . '.' . strtolower($origExt);
    if (@move_uploaded_file($tmpFile, $dir . '/' . $rawName)) {
        return $rawName;
    }
    return null;
}

function ensure_photo_thumb(string $relPath, bool $lazyCap = false): ?string {
    $clean = ltrim($relPath, '/');
    if (str_starts_with($clean, 'uploads/')) {
        $clean = substr($clean, 8);
    }
    if ($clean === '') return null;

    if ($existing = existing_photo_thumb_rel($clean)) {
        return $existing;
    }

    static $generatedThisRequest = 0;
    if ($lazyCap && $generatedThisRequest >= 2) {
        return null;
    }

    $uploadsRoot = __DIR__ . '/../public/uploads/';
    $srcFull = $uploadsRoot . $clean;
    if (!@is_file($srcFull) || !function_exists('imagecreatetruecolor')) {
        return null;
    }

    $generatedThisRequest++;
    $thumbRel = photo_thumb_rel($clean);
    if (resize_save_image_gd($srcFull, $uploadsRoot . $thumbRel, 520, 78)) {
        return $thumbRel;
    }
    return null;
}

function delete_photo_files(string $relPath): void {
    $clean = ltrim($relPath, '/');
    if (str_starts_with($clean, 'uploads/')) {
        $clean = substr($clean, 8);
    }
    if ($clean === '') return;

    $uploadsRoot = realpath(__DIR__ . '/../public/uploads');
    if (!$uploadsRoot) return;

    $candidates = [
        $clean,
        photo_thumb_rel($clean, 'webp'),
        photo_thumb_rel($clean, 'jpg'),
    ];
    foreach ($candidates as $cand) {
        $full = realpath($uploadsRoot . '/' . $cand);
        if ($full && str_starts_with($full, $uploadsRoot) && is_file($full)) {
            @unlink($full);
        }
    }
}

function preload_member_card_data(array $rows, ?int $viewerId = null, string $idKey = 'id'): void {
    $ids = [];
    foreach ($rows as $row) {
        $id = (int)($row[$idKey] ?? $row['user_id'] ?? $row['id'] ?? $row['other_id'] ?? 0);
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    if (!$ids) return;
    $idList = array_values($ids);

    $photoStore = &_primary_photo_store();
    $missingPhotoIds = array_values(array_filter($idList, fn($id) => !array_key_exists($id, $photoStore)));
    if ($missingPhotoIds) {
        foreach ($missingPhotoIds as $id) {
            $photoStore[$id] = null;
        }
        $inSql = implode(',', array_map('intval', $missingPhotoIds));
        $photos = DB::all("SELECT id, user_id, path, is_private, status FROM photos WHERE user_id IN ({$inSql}) AND status = 'approved' ORDER BY is_primary DESC, id ASC");
        foreach ($photos as $ph) {
            $uid = (int)$ph['user_id'];
            if ($photoStore[$uid] === null) {
                $photoStore[$uid] = $ph;
            }
        }
    }

    if ($viewerId !== null && $viewerId > 0) {
        $intStore = &_interest_pair_store();
        $accStore = &_accepted_pair_store();
        $missingIntIds = [];
        foreach ($idList as $id) {
            if ($id === $viewerId) continue;
            $lo = min($viewerId, $id);
            $hi = max($viewerId, $id);
            if (!array_key_exists($viewerId . ':' . $id, $intStore) || !array_key_exists($lo . ':' . $hi, $accStore)) {
                $missingIntIds[] = $id;
                $intStore[$viewerId . ':' . $id] = null;
                $accStore[$lo . ':' . $hi] = null;
            }
        }
        if ($missingIntIds) {
            $inSql = implode(',', array_map('intval', $missingIntIds));
            $rowsInt = DB::all(
                "SELECT *
                   FROM interests
                  WHERE (sender_id = ? AND receiver_id IN ({$inSql}))
                     OR (receiver_id = ? AND sender_id IN ({$inSql}))
                  ORDER BY FIELD(status, 'accepted', 'sent', 'declined', 'cancelled'),
                           (receiver_id = ?) DESC,
                           updated_at DESC,
                           id DESC",
                [$viewerId, $viewerId, $viewerId]
            );
            foreach ($rowsInt as $ir) {
                $other = ((int)$ir['sender_id'] === $viewerId) ? (int)$ir['receiver_id'] : (int)$ir['sender_id'];
                if ($intStore[$viewerId . ':' . $other] === null) {
                    $intStore[$viewerId . ':' . $other] = $ir;
                }
                if (($ir['status'] ?? '') === 'accepted') {
                    $lo = min($viewerId, $other);
                    $hi = max($viewerId, $other);
                    if ($accStore[$lo . ':' . $hi] === null) {
                        $accStore[$lo . ':' . $hi] = $ir;
                    }
                }
            }
        }
    }
}

// ---------------------------------------------------------------------------
// Verification media (govt IDs, live selfies). These files carry PII, so they
// live in storage/verification (outside the web root), are validated by real
// MIME sniffing — not the client-supplied extension — and are only readable
// through the authenticated streaming routes below.
// ---------------------------------------------------------------------------

// Validate + move an uploaded verification file. $allowed maps sniffed MIME
// type => stored extension. Returns the path relative to verify_dir, or null.
function store_verification_upload(array $file, string $dir, string $prefix, array $allowed, int $maxBytes): ?string {
    if ($file['size'] > $maxBytes || $file['size'] <= 0) return null;
    $mime = mime_content_type($file['tmp_name']) ?: '';
    if (!isset($allowed[$mime])) return null;
    if (!is_dir($dir)) mkdir($dir, 0770, true);
    $name = $prefix . '_' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) return null;
    return basename($dir) . '/' . $name;
}

// Stream a verification document (already authorised by the caller — pass the
// request row only after checking ownership or admin role).
function stream_verification_media(?array $req, string $kind): void {
    $col = $kind === 'selfie' ? 'selfie_path' : 'id_doc_path';
    $rel = $req[$col] ?? null;
    $base = realpath($GLOBALS['CFG']['uploads']['verify_dir']);
    $full = $rel && $base ? realpath($base . '/' . $rel) : false;
    if (!$full || !str_starts_with($full, $base)) {
        http_response_code(404);
        view('errors/404');
        return;
    }
    $mime = mime_content_type($full) ?: 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($full));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($full);
    exit;
}

// Delete a request's stored documents. Called after an approve/reject decision
// (data-minimisation: we don't retain govt IDs longer than the review needs)
// and when a request is discarded.
function purge_verification_documents(array $req): void {
    $base = $GLOBALS['CFG']['uploads']['verify_dir'];
    foreach (['id_doc_path', 'selfie_path'] as $col) {
        if (!empty($req[$col])) @unlink($base . '/' . $req[$col]);
    }
    DB::update('verification_requests', ['id_doc_path' => null, 'selfie_path' => null], ['id' => $req['id']]);
}

// Small reusable checkmark badge. $tier: 'identity' | 'selfie'.
function verified_badge(?string $tier, string $extra = ''): string {
    if (!$tier || $tier === 'none') return '';
    $label = $tier === 'selfie' ? 'ID + Selfie Verified' : 'ID Verified';
    return '<span class="verified-badge' . ($extra ? ' ' . e($extra) : '') . '" title="' . $label . ' — reviewed by our team">'
         . '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 1.5l2.6 2 3.2-.3 1.2 3 3 1.2-.3 3.2 2 2.6-2 2.6.3 3.2-3 1.2-1.2 3-3.2-.3-2.6 2-2.6-2-3.2.3-1.2-3-3-1.2.3-3.2-2-2.6 2-2.6-.3-3.2 3-1.2 1.2-3 3.2.3z"/><path class="tick" d="M7.8 12.4l2.7 2.7 5.7-5.9" fill="none"/></svg>'
         . '<span>' . $label . '</span></span>';
}

function avatar_url(array $user): string {
    $uid = (int)($user['id'] ?? $user['user_id'] ?? 0);
    $viewerId = Auth::check() ? Auth::id() : null;
    if ($uid > 0) {
        $info = member_avatar_info($user, $viewerId, $uid, true);
        if (!empty($info['url'])) {
            return $info['url'];
        }
    }
    return initials_svg_data_uri(display_member_name($user, $viewerId, $uid));
}

// ---------------------------------------------------------------------------
// Member Privacy, Photo Protection, Contact Control & Blocking Helpers
// ---------------------------------------------------------------------------

function clear_blocked_cache(int ...$userIds): void {
    if (!class_exists('Cache')) return;
    $keys = [];
    foreach ($userIds as $uid) {
        if ($uid > 0) $keys[] = 'blocked:' . $uid;
    }
    if ($keys) Cache::delete(...$keys);
}

function blocked_user_ids(int $userId): array {
    static $cache = [];
    if ($userId <= 0) return [];
    if (isset($cache[$userId])) return $cache[$userId];
    $loader = function () use ($userId) {
        try {
            $rows = DB::all(
                'SELECT user_id, blocked_user_id FROM blocked_users WHERE user_id = ? OR blocked_user_id = ?',
                [$userId, $userId]
            );
            $ids = [];
            foreach ($rows as $r) {
                $other = ((int)$r['user_id'] === $userId) ? (int)$r['blocked_user_id'] : (int)$r['user_id'];
                if ($other > 0 && $other !== $userId) {
                    $ids[$other] = $other;
                }
            }
            return array_values($ids);
        } catch (Throwable $e) {
            return [];
        }
    };
    return $cache[$userId] = (class_exists('Cache') ? Cache::remember('blocked:' . $userId, 300, $loader) : $loader());
}

function is_blocked_between(int $userA, int $userB): bool {
    if ($userA <= 0 || $userB <= 0 || $userA === $userB) return false;
    return in_array($userB, blocked_user_ids($userA), true);
}

function display_member_name(array $member, ?int $viewerId = null, ?int $memberId = null): string {
    $fullName = trim((string)($member['name'] ?? $member['other_name'] ?? 'Seeker'));
    if ($fullName === '') return 'Seeker';

    $targetId = $memberId ?? (int)($member['id'] ?? $member['user_id'] ?? $member['other_id'] ?? 0);
    if (($viewerId !== null && $viewerId === $targetId) || Auth::isAdmin()) {
        return $fullName;
    }

    $hideLast = !empty($member['hide_last_name']);
    if (!$hideLast && $targetId > 0 && !array_key_exists('hide_last_name', $member)) {
        try {
            $hideLast = (bool) DB::val('SELECT hide_last_name FROM profiles WHERE user_id = ?', [$targetId]);
        } catch (Throwable $e) {
            $hideLast = false;
        }
    }
    if (!$hideLast) {
        return $fullName;
    }

    if ($viewerId !== null && $targetId > 0 && accepted_interest_between($viewerId, $targetId)) {
        return $fullName;
    }

    $parts = preg_split('/\s+/', $fullName, -1, PREG_SPLIT_NO_EMPTY);
    if (!$parts || count($parts) === 1) {
        return $fullName;
    }
    $first = $parts[0];
    $lastInitial = mb_strtoupper(mb_substr(end($parts), 0, 1));
    return $lastInitial !== '' ? ($first . ' ' . $lastInitial . '.') : $first;
}

function ensure_private_photo_dir(): string {
    $dir = $GLOBALS['CFG']['uploads']['private_dir'] ?? (__DIR__ . '/../public/uploads/private');
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    $htaccess = rtrim($dir, '/\\') . '/.htaccess';
    if (!is_file($htaccess)) {
        @file_put_contents($htaccess, "Require all denied\n");
    }
    return $dir;
}

function sync_member_photo_storage(int $userId): void {
    $photoPrivacy = 'all_members';
    try {
        $photoPrivacy = (string)(DB::val('SELECT photo_privacy FROM profiles WHERE user_id = ?', [$userId]) ?: 'all_members');
    } catch (Throwable $e) {}

    $avatarDir  = rtrim($GLOBALS['CFG']['uploads']['avatar_dir']  ?? (__DIR__ . '/../public/uploads/avatars'), '/\\');
    $privateDir = rtrim(ensure_private_photo_dir(), '/\\');
    if (!is_dir($avatarDir)) @mkdir($avatarDir, 0775, true);

    $photos = DB::all('SELECT id, path, is_private, status FROM photos WHERE user_id = ?', [$userId]);
    foreach ($photos as $ph) {
        $rel = ltrim((string)$ph['path'], '/');
        if (str_starts_with($rel, 'uploads/')) $rel = substr($rel, 8);
        $base = basename($rel);
        if ($base === '' || $base === '.' || $base === '..') continue;

        $wantPrivate = (($ph['status'] ?? 'approved') === 'rejected') || ($photoPrivacy === 'accepted_only') || !empty($ph['is_private']);
        $targetRel = ($wantPrivate ? 'private/' : 'avatars/') . $base;
        $srcFull   = __DIR__ . '/../public/uploads/' . $rel;
        $dstFull   = ($wantPrivate ? $privateDir : $avatarDir) . '/' . $base;

        if ($srcFull !== $dstFull && is_file($srcFull)) {
            if (@rename($srcFull, $dstFull)) {
                DB::update('photos', ['path' => $targetRel], ['id' => $ph['id']]);
            }
        } elseif ($rel !== $targetRel && is_file($dstFull)) {
            DB::update('photos', ['path' => $targetRel], ['id' => $ph['id']]);
        }

        // Keep any companion thumbnail aligned in the same avatars/ vs private/ directory.
        $nameOnly = pathinfo($base, PATHINFO_FILENAME);
        foreach (['webp', 'jpg'] as $thumbExt) {
            $tBase = $nameOnly . '_thumb.' . $thumbExt;
            $tSrc  = __DIR__ . '/../public/uploads/' . ($wantPrivate ? 'avatars/' : 'private/') . $tBase;
            $tDst  = ($wantPrivate ? $privateDir : $avatarDir) . '/' . $tBase;
            if ($tSrc !== $tDst && is_file($tSrc)) {
                @rename($tSrc, $tDst);
            }
        }
    }
}

function can_view_member_photos(int $ownerId, ?int $viewerId = null, ?array $ownerProfile = null): bool {
    if (($viewerId !== null && $viewerId === $ownerId) || Auth::isAdmin()) {
        return true;
    }
    if ($viewerId !== null && is_blocked_between($viewerId, $ownerId)) {
        return false;
    }
    if ($ownerProfile === null) {
        $ownerProfile = DB::one('SELECT visibility, photo_privacy FROM profiles WHERE user_id = ?', [$ownerId]) ?: [];
    }
    $visibility   = $ownerProfile['visibility'] ?? 'members';
    $photoPrivacy = $ownerProfile['photo_privacy'] ?? 'all_members';

    if ($viewerId === null && $visibility !== 'public') {
        return false;
    }
    if ($viewerId !== null && $visibility === 'hidden' && !interest_between($viewerId, $ownerId)) {
        return false;
    }
    if ($photoPrivacy === 'accepted_only') {
        return $viewerId !== null && (bool) accepted_interest_between($viewerId, $ownerId);
    }
    return true;
}

function can_view_photo_row(array $photoRow, ?int $viewerId = null, ?array $ownerProfile = null): bool {
    $ownerId = (int)($photoRow['user_id'] ?? 0);
    if ($ownerId <= 0) return false;
    if (($viewerId !== null && $viewerId === $ownerId) || Auth::isAdmin()) {
        return true;
    }
    if (($photoRow['status'] ?? 'approved') === 'rejected') {
        return false;
    }
    if ($viewerId !== null && is_blocked_between($viewerId, $ownerId)) {
        return false;
    }
    if ($ownerProfile === null) {
        $ownerProfile = DB::one('SELECT visibility, photo_privacy FROM profiles WHERE user_id = ?', [$ownerId]) ?: [];
    }
    $visibility   = $ownerProfile['visibility'] ?? 'members';
    $photoPrivacy = $ownerProfile['photo_privacy'] ?? 'all_members';
    $isPrivateRow = !empty($photoRow['is_private']) || str_starts_with(ltrim((string)($photoRow['path'] ?? ''), '/'), 'private/');

    if ($viewerId === null && $visibility !== 'public') {
        return false;
    }
    if ($viewerId !== null && $visibility === 'hidden' && !interest_between($viewerId, $ownerId)) {
        return false;
    }
    if ($photoPrivacy === 'accepted_only' || $isPrivateRow) {
        return $viewerId !== null && (bool) accepted_interest_between($viewerId, $ownerId);
    }
    return true;
}

function photo_allowed_for_plan(array $photoRow, ?int $viewerId = null, ?array $viewerPlan = null, ?array $ownerProfile = null): bool {
    if (!can_view_photo_row($photoRow, $viewerId, $ownerProfile)) {
        return false;
    }
    $ownerId = (int)($photoRow['user_id'] ?? 0);
    if (($viewerId !== null && $viewerId === $ownerId) || Auth::isAdmin()) {
        return true;
    }
    $plan = $viewerPlan ?? ($viewerId ? current_plan($viewerId) : free_plan());
    if (plan_can($plan, 'view_all_photos')) {
        return true;
    }
    if (!empty($photoRow['is_primary'])) {
        return true;
    }
    // Free tier sees at most 1 unlocked photo (primary, or first privacy-visible photo if primary is locked)
    $rows = DB::all("SELECT id, user_id, path, is_primary, is_private, status FROM photos WHERE user_id = ? AND status = 'approved' ORDER BY is_primary DESC, id ASC", [$ownerId]);
    foreach ($rows as $row) {
        if (can_view_photo_row($row, $viewerId, $ownerProfile)) {
            return (int)$row['id'] === (int)($photoRow['id'] ?? 0);
        }
    }
    return false;
}

function member_photo_url(array $photoRow, ?int $viewerId = null, ?array $ownerProfile = null, bool $preferThumb = false): ?string {
    if (!can_view_photo_row($photoRow, $viewerId, $ownerProfile)) {
        return null;
    }
    $rel = ltrim((string)($photoRow['path'] ?? ''), '/');
    if ($rel === '') return null;
    if (str_starts_with($rel, 'private/') || !empty($photoRow['is_private']) || (($photoRow['status'] ?? 'approved') === 'rejected') || empty($photoRow['is_primary'])) {
        $url = '/media/photo/' . (int)$photoRow['id'];
        return $preferThumb ? ($url . '?size=thumb') : $url;
    }
    if ($preferThumb) {
        $thumbRel = ensure_photo_thumb($rel, true);
        if ($thumbRel) {
            return upload_url($thumbRel);
        }
    }
    return upload_url($rel);
}

function member_avatar_info(array $member, ?int $viewerId = null, ?int $memberId = null, bool $preferThumb = true): array {
    $targetId = $memberId ?? (int)($member['id'] ?? $member['user_id'] ?? $member['other_id'] ?? 0);
    $displayName = display_member_name($member, $viewerId, $targetId);
    $fallback = initials_svg_data_uri($displayName);

    if ($targetId <= 0) {
        return ['url' => $fallback, 'locked' => false, 'has_photo' => false];
    }

    $photo = primary_photo_row($targetId);
    if (!$photo) {
        return ['url' => $fallback, 'locked' => false, 'has_photo' => false];
    }

    $ownerProfile = null;
    if (array_key_exists('visibility', $member) && array_key_exists('photo_privacy', $member)) {
        $ownerProfile = $member;
    }
    $url = member_photo_url($photo, $viewerId, $ownerProfile, $preferThumb);
    if ($url === null) {
        return ['url' => null, 'locked' => true, 'has_photo' => true];
    }
    return ['url' => $url, 'locked' => false, 'has_photo' => true];
}

function can_unlock_member_contact(int $viewerId, array $targetProfile, ?array $interest = null): array {
    $targetId = (int)($targetProfile['id'] ?? $targetProfile['user_id'] ?? 0);
    if ($viewerId === $targetId) {
        return ['allowed' => true, 'reason' => '', 'show_phone' => true, 'show_email' => true];
    }

    $contactPrivacy = $targetProfile['contact_privacy'] ?? 'paid_members';
    $sharePhone = array_key_exists('share_phone', $targetProfile) ? ((int)$targetProfile['share_phone'] === 1) : true;
    $shareEmail = array_key_exists('share_email', $targetProfile) ? ((int)$targetProfile['share_email'] === 1) : true;

    if ($contactPrivacy === 'hidden' || (!$sharePhone && !$shareEmail)) {
        return [
            'allowed'    => false,
            'reason'     => 'This member keeps phone and email private. Connect via in-app messages once your interest is accepted.',
            'show_phone' => false,
            'show_email' => false,
        ];
    }

    if ($contactPrivacy === 'accepted_only') {
        $accepted = ($interest && ($interest['status'] ?? '') === 'accepted')
            || ($targetId > 0 && accepted_interest_between($viewerId, $targetId));
        if (!$accepted) {
            return [
                'allowed'    => false,
                'reason'     => 'Contact details are visible only to accepted matches. Send an interest to connect first.',
                'show_phone' => $sharePhone,
                'show_email' => $shareEmail,
            ];
        }
    }

    return [
        'allowed'    => true,
        'reason'     => '',
        'show_phone' => $sharePhone,
        'show_email' => $shareEmail,
    ];
}

function slugify(string $s): string {
    $s = strtolower(trim($s));
    $s = preg_replace('~[^a-z0-9]+~', '-', $s) ?? $s;
    return trim($s, '-');
}

function generate_unique_blog_slug(string $title, ?string $customSlug = null, ?int $ignoreId = null): string {
    $candidate = trim($customSlug ?? '');
    if ($candidate === '') {
        $candidate = trim($title);
    }

    // Try transliterating unicode characters (e.g. Hindi, Sanskrit, accents) to Latin ASCII if available
    if (function_exists('transliterator_transliterate')) {
        $trans = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $candidate);
        if ($trans !== false && trim($trans) !== '') {
            $candidate = $trans;
        }
    } elseif (function_exists('iconv')) {
        $iconv = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $candidate);
        if ($iconv !== false && trim($iconv) !== '') {
            $candidate = $iconv;
        }
    }

    $slug = slugify($candidate);

    // If still empty (e.g. non-Latin characters where transliteration is unavailable), use clean random fallback
    if ($slug === '') {
        $slug = 'post-' . bin2hex(random_bytes(4));
    }

    // Cap length to 180 chars so suffix easily fits within VARCHAR(220)
    if (strlen($slug) > 180) {
        $slug = substr($slug, 0, 180);
        $slug = rtrim($slug, '-');
    }

    // Ensure database uniqueness
    $baseSlug = $slug;
    $suffix = 1;
    while (true) {
        try {
            if ($ignoreId) {
                $count = (int) DB::val('SELECT COUNT(*) FROM blog_posts WHERE slug = ? AND id != ?', [$slug, $ignoreId]);
            } else {
                $count = (int) DB::val('SELECT COUNT(*) FROM blog_posts WHERE slug = ?', [$slug]);
            }
            if ($count === 0) {
                return $slug;
            }
        } catch (Throwable $e) {
            // If table doesn't exist yet or query fails, return slug directly
            return $slug;
        }
        $suffix++;
        $slug = $baseSlug . '-' . $suffix;
    }
}

function paginate(int $total, int $perPage, int $page): array {
    $pages = max(1, (int) ceil($total / $perPage));
    $page  = max(1, min($pages, $page));
    return ['page' => $page, 'pages' => $pages, 'offset' => ($page - 1) * $perPage, 'limit' => $perPage];
}

function active(string $needle, string $haystack, string $cls = 'active'): string {
    return str_contains($haystack, $needle) ? $cls : '';
}

function nav_active(string $path): string {
    $cur = $_SERVER['REQUEST_URI'] ?? '/';
    if ($path === '/') {
        return ($cur === '/' || $cur === '') ? 'is-active' : '';
    }
    return str_starts_with($cur, $path) ? 'is-active' : '';
}

function send_transactional_mail(string $to, string $subject, string $body, ?string $replyTo = null): bool {
    $cfg = $GLOBALS['CFG']['mail'] ?? [];

    // Fall back to database site_settings if environment variables are not set
    $mailer     = setting('mail_mailer', $cfg['mailer'] ?? 'mail');
    $host       = setting('mail_host', $cfg['host'] ?? '');
    $port       = (int) setting('mail_port', $cfg['port'] ?? 587);
    $username   = setting('mail_username', $cfg['username'] ?? '');
    $password   = setting('mail_password', $cfg['password'] ?? '');
    $encryption = setting('mail_encryption', $cfg['encryption'] ?? 'tls');
    $timeout    = (int) setting('mail_timeout', $cfg['timeout'] ?? 15);

    $siteName = setting('site_name', $GLOBALS['CFG']['app']['name'] ?? 'SpiritualShaadi');
    $from = setting('mail_from_address', ($cfg['from'] ?? '') ?: setting('contact_email', 'no-reply@' . ($_SERVER['SERVER_NAME'] ?? 'localhost')));
    $fromName = setting('mail_from_name', ($cfg['from_name'] ?? '') ?: $siteName);
    $replyTo = $replyTo ?: $from;
    $GLOBALS['last_mail_error'] = null;

    $resolvedCfg = [
        'mailer'     => $mailer,
        'host'       => $host,
        'port'       => $port,
        'username'   => $username,
        'password'   => $password,
        'encryption' => $encryption,
        'timeout'    => $timeout,
        'from'       => $from,
        'from_name'  => $fromName,
    ];

    // If host is provided or mailer is smtp, use SMTP delivery
    $useSmtp = (strtolower((string)$mailer) === 'smtp' || !empty($host)) && !empty($host);
    if ($useSmtp) {
        try {
            return smtp_send_mail($resolvedCfg, $from, $fromName, $to, $subject, $body, $replyTo);
        } catch (Throwable $e) {
            $GLOBALS['last_mail_error'] = $e->getMessage();
            error_log('SMTP mail failed: ' . $e->getMessage());
            return false;
        }
    }

    $headers = [
        'From: ' . mail_address_header($from, $fromName),
        'Reply-To: ' . $replyTo,
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'X-Mailer: ' . $siteName,
    ];
    $sent = @mail($to, $subject, $body, implode("\r\n", $headers));
    if (!$sent) {
        $GLOBALS['last_mail_error'] = 'PHP mail() returned false (no local mail transfer agent configured on server)';
    }
    return $sent;
}

function smtp_send_mail(array $cfg, string $from, string $fromName, string $to, string $subject, string $body, string $replyTo): bool {
    $host = (string) $cfg['host'];
    $port = (int) ($cfg['port'] ?? 587);
    $encryption = strtolower((string) ($cfg['encryption'] ?? 'tls'));
    if ($port === 465) {
        $encryption = 'ssl';
    }
    $remote = ($encryption === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
    $timeout = (int) ($cfg['timeout'] ?? 15);

    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
        ]
    ]);

    $fp = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
    if (!$fp) {
        throw new RuntimeException("Could not connect to SMTP server {$host}:{$port} - {$errstr} ({$errno})");
    }
    stream_set_timeout($fp, $timeout);

    smtp_expect($fp, [220]);
    smtp_command($fp, 'EHLO ' . smtp_hostname(), [250]);

    if ($encryption === 'tls') {
        smtp_command($fp, 'STARTTLS', [220]);
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new RuntimeException('Could not start SMTP TLS encryption.');
        }
        smtp_command($fp, 'EHLO ' . smtp_hostname(), [250]);
    }

    if (!empty($cfg['username'])) {
        $user = trim((string) $cfg['username']);
        $pass = trim((string) $cfg['password']);

        // Strip enclosing quotes if copied with quotes (e.g. from .env or Coolify)
        if ((str_starts_with($pass, '"') && str_ends_with($pass, '"')) ||
            (str_starts_with($pass, "'") && str_ends_with($pass, "'"))) {
            $pass = substr($pass, 1, -1);
        }
        if ((str_starts_with($user, '"') && str_ends_with($user, '"')) ||
            (str_starts_with($user, "'") && str_ends_with($user, "'"))) {
            $user = substr($user, 1, -1);
        }

        // Google App Passwords are 16 characters, often copied with spaces, non-breaking spaces (\xc2\xa0), or quotes
        $passWithoutSpaces = preg_replace('/[\s\xc2\xa0]+/u', '', $pass);
        if (strlen($passWithoutSpaces) === 16 && preg_match('/^[a-zA-Z0-9]{16}$/', $passWithoutSpaces)) {
            $pass = $passWithoutSpaces;
        } else {
            $pass = trim($pass);
        }

        $user = trim($user);

        smtp_command($fp, 'AUTH LOGIN', [334]);
        smtp_command($fp, base64_encode($user), [334]);
        smtp_command($fp, base64_encode($pass), [235]);
    }

    $fromClean    = trim(preg_replace('/[<>"\'\s]/', '', $from));
    $toClean      = trim(preg_replace('/[<>"\'\s]/', '', $to));
    $replyToClean = trim(preg_replace('/[<>"\'\s]/', '', $replyTo ?: $fromClean));

    smtp_command($fp, 'MAIL FROM:<' . $fromClean . '>', [250]);
    smtp_command($fp, 'RCPT TO:<' . $toClean . '>', [250, 251]);
    smtp_command($fp, 'DATA', [354]);

    $domain = 'spiritualshaadi.com';
    if (str_contains($fromClean, '@')) {
        $parts = explode('@', $fromClean, 2);
        if (!empty($parts[1])) $domain = $parts[1];
    }
    $messageId = sprintf('<%s.%s@%s>', time(), bin2hex(random_bytes(8)), $domain);

    $headers = [
        'Date: ' . date(DATE_RFC2822),
        'From: ' . mail_address_header($fromClean, $fromName),
        'To: ' . mail_address_header($toClean, ''),
        'Reply-To: ' . mail_address_header($replyToClean, ''),
        'Subject: ' . smtp_header_encode($subject),
        'Message-ID: ' . $messageId,
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
    ];

    // Normalize all line endings to single \n first
    $normBody = str_replace(["\r\n", "\r"], "\n", $body);
    // Dot-stuffing per RFC 5321 (prevent premature termination if line begins with a dot)
    $normBody = preg_replace('/^\./m', '..', $normBody);

    // Build the raw message with single \n
    $rawMsg = implode("\n", $headers) . "\n\n" . $normBody;

    // Convert all \n to canonical SMTP CRLF (\r\n) exactly once to avoid \r\r\n header errors
    $networkMsg = str_replace("\n", "\r\n", $rawMsg) . "\r\n.\r\n";
    fwrite($fp, $networkMsg);

    smtp_expect($fp, [250]);
    smtp_command($fp, 'QUIT', [221]);
    fclose($fp);
    return true;
}

function smtp_command($fp, string $command, array $expected): string {
    fwrite($fp, $command . "\r\n");
    return smtp_expect($fp, $expected);
}

function smtp_expect($fp, array $expected): string {
    $response = '';
    while (($line = fgets($fp, 515)) !== false) {
        $response .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') {
            break;
        }
    }
    $code = (int) substr($response, 0, 3);
    if (!in_array($code, $expected, true)) {
        throw new RuntimeException('Unexpected SMTP response: ' . trim($response));
    }
    return $response;
}

function smtp_hostname(): string {
    $host = $_SERVER['SERVER_NAME'] ?? 'localhost.localdomain';
    return preg_replace('/[^a-zA-Z0-9.-]/', '', $host) ?: 'localhost.localdomain';
}

function mail_address_header(string $email, string $name): string {
    $email = trim(preg_replace('/[<>"\'\s]/', '', $email));
    $name = trim(str_replace(["\r", "\n"], '', $name));
    if ($name === '') {
        return '<' . $email . '>';
    }
    if (preg_match('/[^\x20-\x7E]/', $name)) {
        return '=?UTF-8?B?' . base64_encode($name) . '?= <' . $email . '>';
    }
    $name = str_replace('"', '', $name);
    return '"' . $name . '" <' . $email . '>';
}

function smtp_header_encode(string $value): string {
    return preg_match('/[^\x20-\x7E]/', $value)
        ? '=?UTF-8?B?' . base64_encode($value) . '?='
        : str_replace(["\r", "\n"], '', $value);
}

/**
 * Predefined master list of verified spiritual organizations and traditions.
 *
 * @return array<string>
 */
function spiritual_organizations(): array {
    return [
        'All World Gayatri Pariwar (Shantikunj)',
        'Isha Foundation',
        'The Art of Living Foundation',
        'Ramakrishna Math and Ramakrishna Mission',
        'BAPS Swaminarayan Sanstha',
        'ISKCON (International Society for Krishna Consciousness)',
        'Brahma Kumaris World Spiritual University',
        'Chinmaya Mission',
        'Patanjali Yogpeeth',
        'Vipassana Research Institute',
        'Arya Samaj',
        'Swadhyay Parivar',
        'Radha Soami Satsang Beas (RSSB)',
        'Divine Life Society (Sivananda Ashram)',
        'Mata Amritanandamayi Math (Amma)',
        'Osho International Foundation',
        'Yogoda Satsanga Society of India / Self-Realization Fellowship (SRF)',
        'Sri Aurobindo Ashram',
        'Sathya Sai International Organisation',
        'Sant Nirankari Mission',
        'Bharat Sevashram Sangha',
        'Sahaja Yoga',
        'Ramana Ashram (Sri Ramana Maharshi)',
        'Divya Jyoti Jagrati Sansthan',
        'Geeta Pariwar',
        'Adhyatmik Ishwariya Vishwa Vidyalaya',
        'Kriya Yoga International Organizations',
        "Babaji's Kriya Yoga Order of Acharyas",
        'Ananda Sangha Worldwide',
        'Center for Spiritual Awareness',
        'Karar Ashram',
        'Aryya Mission Institution',
        'Kriya Yoga Institute',
        'SYDA Foundation (Siddha Yoga Dham Associates)',
        'Gurudev Siddha Peeth',
        'Shree Muktananda Ashram',
        'Shanti Mandir (Siddha Yoga tradition)',
        'Siddha Samadhi Yoga (Rishi Samskruti Vidya Kendra)',
        '3HO (Healthy, Happy, Holy Organization)',
        'Kundalini Research Institute (KRI)',
        'Guru Ram Das Center for Medicine & Humanology',
        'Vethathiri Maharishi Kundalini Yoga and Kayakalpa Research Foundation',
        'Devatma Shakti Society',
    ];
}

/**
 * Predefined master list of verified spiritual paths and traditions.
 *
 * @return array<string>
 */
function spiritual_paths(): array {
    return [
        'Advaita Vedanta',
        'Akshar-Purushottam Darshan',
        'Ashtanga Yoga',
        'Atma Vichara (Self-Enquiry)',
        'Bhakti Yoga',
        'Brahm Gyan (Realization of Formless God)',
        'Dynamic / Cathartic Meditation',
        'Engaged Buddhism',
        'Gaudiya Vaishnavism',
        'Gayatri Mantra Sadhana',
        'Hatha Yoga',
        'Integral Yoga (Purna Yoga / Yoga of Synthesis)',
        'Jnana Yoga',
        'Karma Yoga',
        'Kashmir Shaivism',
        'Kayakalpa',
        'Kriya Yoga',
        'Kundalini Yoga',
        'Maha Yoga',
        'Mahamudra',
        'Mantra Meditation / Chanting',
        'Nichiren Buddhism',
        'Pranahuti (Yogic Transmission)',
        'Pranayama',
        'Raja Yoga',
        'Seva (Selfless Service)',
        'Shaktipat Initiation',
        'Siddha Yoga',
        'Sikh Dharma',
        'Supramental Consciousness',
        'Surat Shabd Yoga (Meditation on Inner Light and Sound)',
        'Syncretic Mysticism / Neo-Sannyas',
        'Tamil Siddhar Tradition',
        'Theravada Buddhism',
        'Tibetan Buddhism',
        'Vedic Philosophy',
        'Vipassana (Insight) Meditation',
        'Yagya / Homa (Fire Rituals)',
        'Zen Buddhism',
    ];
}

/**
 * Standard list of Indian States and Union Territories.
 *
 * @return array<string>
 */
function indian_states(): array {
    return [
        'Andhra Pradesh',
        'Arunachal Pradesh',
        'Assam',
        'Bihar',
        'Chhattisgarh',
        'Goa',
        'Gujarat',
        'Haryana',
        'Himachal Pradesh',
        'Jharkhand',
        'Karnataka',
        'Kerala',
        'Madhya Pradesh',
        'Maharashtra',
        'Manipur',
        'Meghalaya',
        'Mizoram',
        'Nagaland',
        'Odisha',
        'Punjab',
        'Rajasthan',
        'Sikkim',
        'Tamil Nadu',
        'Telangana',
        'Tripura',
        'Uttar Pradesh',
        'Uttarakhand',
        'West Bengal',
        'Andaman and Nicobar Islands',
        'Chandigarh',
        'Dadra and Nagar Haveli and Daman and Diu',
        'Delhi (NCT)',
        'Jammu and Kashmir',
        'Ladakh',
        'Lakshadweep',
        'Puducherry',
    ];
}

function normalize_attr_token(?string $raw, int $maxLen = 80): string {
    $clean = strtolower(trim((string)$raw));
    $clean = preg_replace('/[^a-z0-9._-]+/', '_', $clean);
    $clean = trim((string)$clean, '_.-');
    return substr($clean, 0, $maxLen);
}

function parse_external_referrer(?string $referer, string $ownHost): ?array {
    $raw = trim((string)$referer);
    if ($raw === '') return null;
    $host = strtolower((string)(parse_url($raw, PHP_URL_HOST) ?? ''));
    if ($host === '') return null;
    $host = preg_replace('/^www\./', '', $host);
    $own  = preg_replace('/^www\./', '', strtolower(preg_replace('/:\d+$/', '', $ownHost)));
    if ($own !== '' && $host === $own) {
        return null;
    }

    $source = $host;
    $medium = 'referral';
    if (str_contains($host, 'google.')) {
        $source = 'google';
        $medium = 'organic';
    } elseif (str_contains($host, 'instagram.')) {
        $source = 'instagram';
        $medium = 'social';
    } elseif (str_contains($host, 'facebook.') || $host === 'fb.com' || str_ends_with($host, '.fb.com')) {
        $source = 'facebook';
        $medium = 'social';
    } elseif (str_contains($host, 'youtube.') || $host === 'youtu.be') {
        $source = 'youtube';
        $medium = 'social';
    } elseif (str_contains($host, 'whatsapp.') || $host === 'wa.me') {
        $source = 'whatsapp';
        $medium = 'social';
    } elseif ($host === 't.co' || str_contains($host, 'twitter.') || $host === 'x.com') {
        $source = 'x';
        $medium = 'social';
    } elseif (str_contains($host, 'linkedin.') || $host === 'lnkd.in') {
        $source = 'linkedin';
        $medium = 'social';
    } elseif (str_contains($host, 'bing.com') || str_contains($host, 'duckduckgo.') || str_contains($host, 'yahoo.')) {
        $source = 'search';
        $medium = 'organic';
    }

    return [
        'source'   => substr($source, 0, 80),
        'medium'   => $medium,
        'referrer' => substr($raw, 0, 250),
    ];
}

function capture_visitor_attribution(): void {
    $cookieRaw = (string)($_COOKIE['ss_attr'] ?? '');
    $existing = is_array($_SESSION['visitor_attr'] ?? null) ? $_SESSION['visitor_attr'] : null;
    if (!$existing && $cookieRaw !== '') {
        $decoded = json_decode($cookieRaw, true);
        if (is_array($decoded)) {
            $existing = $decoded;
        }
    }

    $utmSource   = normalize_attr_token($_GET['utm_source'] ?? null, 80);
    $utmMedium   = normalize_attr_token($_GET['utm_medium'] ?? null, 60);
    $utmCampaign = normalize_attr_token($_GET['utm_campaign'] ?? null, 100);
    if ($utmSource === '' && !empty($_GET['gclid'])) {
        $utmSource = 'google';
        $utmMedium = $utmMedium ?: 'cpc';
    } elseif ($utmSource === '' && !empty($_GET['fbclid'])) {
        $utmSource = 'facebook';
        $utmMedium = $utmMedium ?: 'cpc';
    } elseif ($utmSource === '' && !empty($_GET['igshid'])) {
        $utmSource = 'instagram';
        $utmMedium = $utmMedium ?: 'social';
    }

    $extRef = parse_external_referrer($_SERVER['HTTP_REFERER'] ?? null, (string)($_SERVER['HTTP_HOST'] ?? ''));

    // Preserve first-touch source unless explicit campaign tags arrive or no prior non-direct source exists
    $hasPriorExternal = !empty($existing['source']) && !in_array($existing['source'], ['direct', 'android_app'], true);
    if ($utmSource === '' && $hasPriorExternal) {
        $_SESSION['visitor_attr'] = $existing;
        return;
    }

    $next = $existing ?: [];
    if ($utmSource !== '') {
        $next['source']   = $utmSource;
        $next['medium']   = $utmMedium !== '' ? $utmMedium : 'campaign';
        $next['campaign'] = $utmCampaign !== '' ? $utmCampaign : ($next['campaign'] ?? null);
        if ($extRef && empty($next['referrer'])) {
            $next['referrer'] = $extRef['referrer'];
        }
    } elseif ($extRef) {
        $next['source']   = $extRef['source'];
        $next['medium']   = $extRef['medium'];
        $next['referrer'] = $extRef['referrer'];
    } elseif (!$existing) {
        $next['source'] = is_native_app() ? 'android_app' : 'direct';
        $next['medium'] = is_native_app() ? 'app' : 'none';
    } else {
        $_SESSION['visitor_attr'] = $existing;
        return;
    }

    $_SESSION['visitor_attr'] = $next;
    $json = json_encode($next, JSON_UNESCAPED_SLASHES);
    if ($json !== false && !headers_sent()) {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        setcookie('ss_attr', $json, [
            'expires'  => time() + (30 * 86400),
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}

function current_visitor_attribution(): array {
    $data = is_array($_SESSION['visitor_attr'] ?? null) ? $_SESSION['visitor_attr'] : null;
    if (!$data && !empty($_COOKIE['ss_attr'])) {
        $decoded = json_decode((string)$_COOKIE['ss_attr'], true);
        if (is_array($decoded)) {
            $data = $decoded;
        }
    }
    $platform = is_native_app() ? 'app' : 'web';
    $source   = trim((string)($data['source'] ?? ''));
    $medium   = trim((string)($data['medium'] ?? ''));
    if ($source === '' || ($platform === 'app' && $source === 'direct')) {
        $source = $platform === 'app' ? 'android_app' : 'direct';
    }
    if ($medium === '' || ($platform === 'app' && $medium === 'none')) {
        $medium = $platform === 'app' ? 'app' : 'none';
    }
    $campaign = trim((string)($data['campaign'] ?? ''));
    $referrer = trim((string)($data['referrer'] ?? ''));

    return [
        'signup_platform' => $platform,
        'signup_source'   => substr($source, 0, 80),
        'signup_medium'   => substr($medium, 0, 60),
        'signup_campaign' => $campaign !== '' ? substr($campaign, 0, 100) : null,
        'signup_referrer' => $referrer !== '' ? substr($referrer, 0, 255) : null,
    ];
}

function relative_time_label(?string $dt, ?int $secondsAgo = null): string {
    if (!$dt && $secondsAgo === null) return 'Never';
    $diff = $secondsAgo;
    if ($diff === null) {
        $ts = strtotime((string)$dt);
        if (!$ts) return 'Never';
        $diff = time() - $ts;
    }
    if ($diff < 90) return 'Just now';
    if ($diff < 3600) return (int)floor($diff / 60) . 'm ago';
    if ($diff < 86400) return (int)floor($diff / 3600) . 'h ago';
    if ($diff < 30 * 86400) return (int)floor($diff / 86400) . 'd ago';
    return $dt ? date('M j, Y', strtotime($dt)) : '30d+ ago';
}

function format_platform_badge(?string $platform): string {
    if ($platform === 'app') {
        return '<span class="pill plat-app">📱 App</span>';
    }
    if ($platform === 'web') {
        return '<span class="pill plat-web">🌐 Web</span>';
    }
    return '<span class="pill plat-unknown">—</span>';
}

function format_signup_source_label(?string $source, ?string $platform = null): string {
    $src = strtolower(trim((string)$source));
    $labels = [
        'android_app' => '📱 Android App',
        'google'      => '🔍 Google',
        'instagram'   => '📸 Instagram',
        'facebook'    => '👥 Facebook',
        'youtube'     => '▶️ YouTube',
        'whatsapp'    => '💬 WhatsApp',
        'x'           => 'X / Twitter',
        'linkedin'    => 'LinkedIn',
        'search'      => '🔍 Search',
        'direct'      => '🌐 Direct',
        'legacy'      => 'Before tracking',
    ];
    if ($src !== '' && isset($labels[$src])) {
        return $labels[$src];
    }
    if ($src !== '') {
        return ucfirst($src);
    }
    return $platform === 'app' ? '📱 Android App' : 'Before tracking';
}

// ============================================================
// Promo Coupons & Discount Helpers
// ============================================================

function ensure_coupons_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        DB::pdo()->exec("CREATE TABLE IF NOT EXISTS `coupons` (
            `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `code`                VARCHAR(40) NOT NULL,
            `discount_percent`    TINYINT UNSIGNED NOT NULL,
            `max_discount_amount` DECIMAL(10,2) DEFAULT NULL,
            `apply_all_plans`     TINYINT(1) NOT NULL DEFAULT 1,
            `max_uses`            INT UNSIGNED DEFAULT NULL,
            `expires_at`          DATETIME NOT NULL,
            `status`              ENUM('active','cancelled') NOT NULL DEFAULT 'active',
            `notes`               VARCHAR(255) DEFAULT NULL,
            `created_by`          BIGINT UNSIGNED DEFAULT NULL,
            `cancelled_by`        BIGINT UNSIGNED DEFAULT NULL,
            `cancelled_at`        DATETIME DEFAULT NULL,
            `created_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `coupons_code_unique` (`code`),
            KEY `coupons_status_exp_idx` (`status`, `expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        DB::pdo()->exec("CREATE TABLE IF NOT EXISTS `coupon_packages` (
            `coupon_id`  BIGINT UNSIGNED NOT NULL,
            `package_id` BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (`coupon_id`, `package_id`),
            CONSTRAINT `coupon_pkg_coupon_fk` FOREIGN KEY (`coupon_id`)  REFERENCES `coupons`  (`id`) ON DELETE CASCADE,
            CONSTRAINT `coupon_pkg_pkg_fk`    FOREIGN KEY (`package_id`) REFERENCES `packages` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        DB::pdo()->exec("CREATE TABLE IF NOT EXISTS `coupon_redemptions` (
            `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `coupon_id`       BIGINT UNSIGNED NOT NULL,
            `user_id`         BIGINT UNSIGNED NOT NULL,
            `payment_id`      BIGINT UNSIGNED DEFAULT NULL,
            `package_id`      BIGINT UNSIGNED DEFAULT NULL,
            `original_amount` DECIMAL(10,2) NOT NULL DEFAULT 0,
            `discount_amount` DECIMAL(10,2) NOT NULL DEFAULT 0,
            `final_amount`    DECIMAL(10,2) NOT NULL DEFAULT 0,
            `redeemed_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `coupon_user_unique` (`coupon_id`, `user_id`),
            KEY `coupon_redemptions_user_idx` (`user_id`),
            KEY `coupon_redemptions_payment_idx` (`payment_id`),
            CONSTRAINT `coupon_redemp_coupon_fk` FOREIGN KEY (`coupon_id`) REFERENCES `coupons` (`id`) ON DELETE CASCADE,
            CONSTRAINT `coupon_redemp_user_fk`   FOREIGN KEY (`user_id`)   REFERENCES `users`   (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        foreach ([
            "ALTER TABLE `payments` ADD COLUMN `original_amount` DECIMAL(10,2) DEFAULT NULL AFTER `amount`",
            "ALTER TABLE `payments` ADD COLUMN `discount_amount` DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER `original_amount`",
            "ALTER TABLE `payments` ADD COLUMN `coupon_id` BIGINT UNSIGNED DEFAULT NULL AFTER `discount_amount`",
            "ALTER TABLE `payments` ADD COLUMN `coupon_code` VARCHAR(40) DEFAULT NULL AFTER `coupon_id`",
            "ALTER TABLE `payments` ADD KEY `payments_coupon_idx` (`coupon_id`)",
        ] as $stmt) {
            try { DB::pdo()->exec($stmt); } catch (\Throwable $e) { /* already migrated */ }
        }
    } catch (\Throwable $e) {
        // Safe best-effort migration
    }
}

function normalize_coupon_code(?string $code): string {
    return strtoupper(trim((string)$code));
}

function coupon_package_ids(int $couponId): array {
    if ($couponId <= 0) return [];
    $rows = DB::all('SELECT package_id FROM coupon_packages WHERE coupon_id = ?', [$couponId]);
    return array_map(static fn($r) => (int)$r['package_id'], $rows);
}

function calculate_coupon_discount(array $coupon, float $originalAmount): array {
    $original = max(0.0, round($originalAmount, 2));
    $pct = max(0, min(100, (int)($coupon['discount_percent'] ?? 0)));
    $discount = $pct >= 100 ? $original : round(($original * $pct) / 100, 0);

    if (isset($coupon['max_discount_amount']) && $coupon['max_discount_amount'] !== null && (float)$coupon['max_discount_amount'] > 0) {
        $discount = min($discount, round((float)$coupon['max_discount_amount'], 0));
    }

    $discount = max(0.0, min($original, (float)$discount));
    $final = max(0.0, round($original - $discount, 2));

    return [
        'original_amount' => $original,
        'discount_amount' => $discount,
        'final_amount'    => $final,
    ];
}

function validate_coupon_for_package(string $rawCode, array $pkg, int $userId): array {
    ensure_coupons_schema();
    $code = normalize_coupon_code($rawCode);
    $original = max(0.0, round((float)($pkg['price'] ?? 0), 2));
    $basePricing = [
        'original_amount' => $original,
        'discount_amount' => 0.0,
        'final_amount'    => $original,
    ];

    if ($code === '' || !preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) {
        return ['ok' => false, 'error' => 'Please enter a valid coupon code.', 'coupon' => null, 'pricing' => $basePricing];
    }

    $coupon = DB::one('SELECT * FROM coupons WHERE code = ? LIMIT 1', [$code]);
    if (!$coupon) {
        return ['ok' => false, 'error' => 'Coupon code "' . $code . '" does not exist.', 'coupon' => null, 'pricing' => $basePricing];
    }

    if (($coupon['status'] ?? '') !== 'active') {
        return ['ok' => false, 'error' => 'This coupon code has been cancelled.', 'coupon' => null, 'pricing' => $basePricing];
    }

    if (!empty($coupon['expires_at']) && strtotime((string)$coupon['expires_at']) < time()) {
        return ['ok' => false, 'error' => 'This coupon code expired on ' . date('M j, Y', strtotime((string)$coupon['expires_at'])) . '.', 'coupon' => null, 'pricing' => $basePricing];
    }

    if ((int)($coupon['apply_all_plans'] ?? 1) !== 1) {
        $allowedIds = coupon_package_ids((int)$coupon['id']);
        if (!in_array((int)$pkg['id'], $allowedIds, true)) {
            $planNames = [];
            if ($allowedIds) {
                $placeholders = implode(',', array_fill(0, count($allowedIds), '?'));
                $planRows = DB::all("SELECT name FROM packages WHERE id IN ($placeholders) ORDER BY display_order, id", $allowedIds);
                $planNames = array_map(static fn($r) => $r['name'], $planRows);
            }
            $hint = $planNames ? (' Valid for: ' . implode(', ', $planNames) . '.') : '';
            return ['ok' => false, 'error' => 'This coupon is not applicable to ' . ($pkg['name'] ?? 'this plan') . '.' . $hint, 'coupon' => null, 'pricing' => $basePricing];
        }
    }

    if ($userId > 0) {
        $alreadyUsed = DB::val('SELECT 1 FROM coupon_redemptions WHERE coupon_id = ? AND user_id = ? LIMIT 1', [(int)$coupon['id'], $userId]);
        if ($alreadyUsed) {
            return ['ok' => false, 'error' => 'You have already used this coupon code (limit: 1 use per member).', 'coupon' => null, 'pricing' => $basePricing];
        }
    }

    if ($coupon['max_uses'] !== null && (int)$coupon['max_uses'] > 0) {
        $totalUsed = (int)DB::val('SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id = ?', [(int)$coupon['id']]);
        if ($totalUsed >= (int)$coupon['max_uses']) {
            return ['ok' => false, 'error' => 'This coupon has reached its maximum usage limit.', 'coupon' => null, 'pricing' => $basePricing];
        }
    }

    $pricing = calculate_coupon_discount($coupon, $original);
    return [
        'ok'      => true,
        'error'   => null,
        'coupon'  => $coupon,
        'pricing' => $pricing,
    ];
}

function record_coupon_redemption(array $pmt, bool $strict = false): void {
    if (empty($pmt['coupon_id']) || empty($pmt['user_id'])) return;
    ensure_coupons_schema();

    $original = isset($pmt['original_amount']) && $pmt['original_amount'] !== null
        ? (float)$pmt['original_amount']
        : (float)($pmt['amount'] ?? 0);
    $discount = (float)($pmt['discount_amount'] ?? 0);
    $final    = (float)($pmt['amount'] ?? 0);
    $now      = date('Y-m-d H:i:s');

    if ($strict) {
        DB::insert('coupon_redemptions', [
            'coupon_id'       => (int)$pmt['coupon_id'],
            'user_id'         => (int)$pmt['user_id'],
            'payment_id'      => !empty($pmt['id']) ? (int)$pmt['id'] : null,
            'package_id'      => !empty($pmt['package_id']) ? (int)$pmt['package_id'] : null,
            'original_amount' => $original,
            'discount_amount' => $discount,
            'final_amount'    => $final,
            'redeemed_at'     => $now,
        ]);
        return;
    }

    try {
        DB::q(
            'INSERT IGNORE INTO coupon_redemptions (coupon_id, user_id, payment_id, package_id, original_amount, discount_amount, final_amount, redeemed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                (int)$pmt['coupon_id'],
                (int)$pmt['user_id'],
                !empty($pmt['id']) ? (int)$pmt['id'] : null,
                !empty($pmt['package_id']) ? (int)$pmt['package_id'] : null,
                $original,
                $discount,
                $final,
                $now,
            ]
        );
    } catch (\Throwable $e) {
        // Best-effort idempotent logging for already-captured gateway payments
    }
}
