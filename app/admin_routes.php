<?php
// Admin-only routes — all guarded by Auth::requireAdmin() inside each handler.
/** @var Router $r */

// Helper: require admin (used by every handler below)
$admin = function (callable $fn) {
    return function ($args = []) use ($fn) {
        Auth::require();
        Auth::requireAdmin();
        return $fn($args);
    };
};

// Dashboard
$r->get('/admin', $admin(function () {
    $stats = [
        'members'  => DB::val("SELECT COUNT(*) FROM users WHERE role='member'"),
        'active'   => DB::val("SELECT COUNT(*) FROM users WHERE role='member' AND status='active'"),
        'blocked'  => DB::val("SELECT COUNT(*) FROM users WHERE status='blocked'"),
        'posts'    => DB::val('SELECT COUNT(*) FROM blog_posts'),
        'stories'  => DB::val('SELECT COUNT(*) FROM happy_stories'),
        'packages' => DB::val('SELECT COUNT(*) FROM packages'),
        'messages' => DB::val('SELECT COUNT(*) FROM contact_messages WHERE is_read = 0'),
        'interests'=> DB::val('SELECT COUNT(*) FROM interests'),
        'subscribers' => DB::val("SELECT COUNT(*) FROM subscriptions WHERE status = 'active' AND ends_at >= NOW()"),
        'revenue' => DB::val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'paid' AND purchase_type = 'package'"),
    ];

    $activityStats = DB::one(
        "SELECT
            SUM(CASE WHEN COALESCE(last_active_at, last_login_at) >= DATE_SUB(NOW(), INTERVAL 15 MINUTE) THEN 1 ELSE 0 END) AS online_total,
            SUM(CASE WHEN COALESCE(last_active_at, last_login_at) >= DATE_SUB(NOW(), INTERVAL 15 MINUTE) AND last_platform = 'app' THEN 1 ELSE 0 END) AS online_app,
            SUM(CASE WHEN COALESCE(last_active_at, last_login_at) >= DATE_SUB(NOW(), INTERVAL 24 HOUR) THEN 1 ELSE 0 END) AS active_24h,
            SUM(CASE WHEN COALESCE(last_active_at, last_login_at) >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND last_platform = 'app' THEN 1 ELSE 0 END) AS active_24h_app,
            SUM(CASE WHEN COALESCE(last_active_at, last_login_at) >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS active_7d,
            SUM(CASE WHEN COALESCE(last_active_at, last_login_at) >= DATE_SUB(NOW(), INTERVAL 7 DAY) AND last_platform = 'app' THEN 1 ELSE 0 END) AS active_7d_app,
            SUM(CASE WHEN signup_platform = 'app' THEN 1 ELSE 0 END) AS signups_app,
            SUM(CASE WHEN signup_platform = 'web' THEN 1 ELSE 0 END) AS signups_web
           FROM users
          WHERE role = 'member' AND status = 'active'"
    ) ?: [];

    $recentlyActive = DB::all(
        "SELECT u.id, u.name, u.email, u.last_active_at, u.last_login_at, u.last_platform,
                TIMESTAMPDIFF(SECOND, COALESCE(u.last_active_at, u.last_login_at), NOW()) AS active_ago_sec,
                p.gender, p.city
           FROM users u
           LEFT JOIN profiles p ON p.user_id = u.id
          WHERE u.role = 'member'
            AND COALESCE(u.last_active_at, u.last_login_at) IS NOT NULL
          ORDER BY COALESCE(u.last_active_at, u.last_login_at) DESC
          LIMIT 12"
    );

    $signupSources = DB::all(
        "SELECT
            COALESCE(NULLIF(signup_source, ''), 'legacy') AS src,
            signup_platform AS platform,
            COUNT(*) AS total_cnt,
            SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN 1 ELSE 0 END) AS d30_cnt,
            SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS d7_cnt
           FROM users
          WHERE role = 'member'
          GROUP BY src, platform
          ORDER BY d30_cnt DESC, total_cnt DESC
          LIMIT 12"
    );

    $recent = DB::all(
        "SELECT u.id, u.name, u.email, u.created_at, u.signup_platform, u.signup_source, u.last_platform,
                p.gender, p.city
           FROM users u
           LEFT JOIN profiles p ON p.user_id = u.id
          WHERE u.role = 'member'
          ORDER BY u.created_at DESC
          LIMIT 8"
    );

    view('admin/dashboard', compact('stats', 'activityStats', 'recentlyActive', 'signupSources', 'recent'), 'admin');
}));

// ---------- USERS ----------
$r->get('/admin/users', $admin(function () {
    $q        = trim((string)($_GET['q'] ?? ''));
    $activity = (string)($_GET['activity'] ?? '');
    $platform = (string)($_GET['platform'] ?? '');
    $source   = trim((string)($_GET['source'] ?? ''));
    $sort     = ($_GET['sort'] ?? 'joined') === 'active' ? 'active' : 'joined';

    $where  = ["u.role = 'member'"];
    $params = [];

    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = "(u.name LIKE :q1 OR u.email LIKE :q2 OR u.signup_source LIKE :q3 OR u.signup_campaign LIKE :q4)";
        $params['q1'] = $like;
        $params['q2'] = $like;
        $params['q3'] = $like;
        $params['q4'] = $like;
    }
    if ($activity === 'online') {
        $where[] = "COALESCE(u.last_active_at, u.last_login_at) >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)";
    } elseif ($activity === '24h') {
        $where[] = "COALESCE(u.last_active_at, u.last_login_at) >= DATE_SUB(NOW(), INTERVAL 24 HOUR)";
    } elseif ($activity === '7d') {
        $where[] = "COALESCE(u.last_active_at, u.last_login_at) >= DATE_SUB(NOW(), INTERVAL 7 DAY)";
    } elseif ($activity === 'inactive_30d') {
        $where[] = "(COALESCE(u.last_active_at, u.last_login_at) IS NULL OR COALESCE(u.last_active_at, u.last_login_at) < DATE_SUB(NOW(), INTERVAL 30 DAY))";
    }
    if (in_array($platform, ['app', 'web'], true)) {
        $where[] = "(u.last_platform = :plat OR u.signup_platform = :plat2)";
        $params['plat']  = $platform;
        $params['plat2'] = $platform;
    }
    if ($source !== '') {
        if ($source === 'legacy') {
            $where[] = "(u.signup_source IS NULL OR u.signup_source = '')";
        } else {
            $where[] = "u.signup_source = :src";
            $params['src'] = $source;
        }
    }

    $orderSql = $sort === 'active'
        ? "COALESCE(u.last_active_at, u.last_login_at) DESC, u.created_at DESC"
        : "u.created_at DESC";

    $rows = DB::all(
        "SELECT u.*,
                TIMESTAMPDIFF(SECOND, COALESCE(u.last_active_at, u.last_login_at), NOW()) AS active_ago_sec,
                p.gender, p.dob, p.city
           FROM users u
           LEFT JOIN profiles p ON p.user_id = u.id
          WHERE " . implode(' AND ', $where) . "
          ORDER BY {$orderSql}
          LIMIT 200",
        $params
    );

    $availableSources = DB::all(
        "SELECT DISTINCT COALESCE(NULLIF(signup_source, ''), 'legacy') AS src
           FROM users
          WHERE role = 'member'
          ORDER BY src"
    );

    view('admin/users_index', compact('rows', 'q', 'activity', 'platform', 'source', 'sort', 'availableSources'), 'admin');
}));

$r->get('/admin/users/{id}', $admin(function ($a) {
    $u = DB::one(
        'SELECT *, TIMESTAMPDIFF(SECOND, COALESCE(last_active_at, last_login_at), NOW()) AS active_ago_sec FROM users WHERE id = ?',
        [$a['id']]
    );
    if (!$u) { http_response_code(404); view('errors/404'); return; }
    $p  = DB::one('SELECT * FROM profiles WHERE user_id = ?', [$a['id']]);
    $sp = DB::one('SELECT * FROM spiritual_details WHERE user_id = ?', [$a['id']]);
    $membership = $u['role'] === 'member' ? membership_summary((int)$u['id']) : null;
    $verification = DB::one("SELECT * FROM verification_requests WHERE user_id = ? ORDER BY id DESC LIMIT 1", [$a['id']]);
    view('admin/user_show', compact('u','p','sp','membership','verification'), 'admin');
}));

$r->post('/admin/users/{id}/toggle', $admin(function ($a) {
    $u = DB::one('SELECT * FROM users WHERE id = ?', [$a['id']]);
    if ($u) {
        $new = $u['status'] === 'blocked' ? 'active' : 'blocked';
        DB::update('users', ['status' => $new], ['id' => $a['id']]);
        if ($new === 'blocked') {
            Auth::revokeAllRememberTokens((int)$a['id']);
        }
        flash('success', "User marked $new.");
    }
    redirect('/admin/users');
}));

$r->post('/admin/users/{id}/delete', $admin(function ($a) {
    DB::q('DELETE FROM users WHERE id = ? AND role = "member"', [$a['id']]);
    flash('success', 'User deleted.');
    redirect('/admin/users');
}));

// Generate a single-use password reset link admin can share with the member
// (useful when email delivery fails — common on cheap shared hosting).
$r->post('/admin/users/{id}/reset-link', $admin(function ($a) {
    $u = DB::one('SELECT id, email FROM users WHERE id = ?', [$a['id']]);
    if (!$u) { http_response_code(404); view('errors/404'); return; }
    $token = bin2hex(random_bytes(32));
    DB::insert('password_resets', [
        'user_id'      => $u['id'],
        'token_hash'   => hash('sha256', $token),
        'expires_at'   => date('Y-m-d H:i:s', strtotime('+60 minutes')),
        'requested_ip' => $_SERVER['REMOTE_ADDR'] ?? null,
    ]);
    $url = rtrim($GLOBALS['CFG']['app']['url'] ?? '', '/') . '/reset-password/' . $token;
    // Stash the link in the flash so it renders once on the user page.
    flash('success', 'Reset link generated (valid 60 min, single-use). Copy and send to the member:|' . $url);
    redirect('/admin/users/' . (int)$a['id']);
}));

$r->post('/admin/test-mail', $admin(function () {
    $u = Auth::user();
    $to = $u['email'] ?? '';
    if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        flash('error', 'Your admin account does not have a valid email address.');
        redirect('/admin');
    }

    $siteName = setting('site_name', 'SpiritualShaadi');
    $sent = send_transactional_mail(
        $to,
        "Test email from {$siteName}",
        "This is a test email from {$siteName}.\n\nIf you received this, SMTP email delivery is working.\n",
        setting('contact_email', $GLOBALS['CFG']['mail']['from'] ?? null)
    );
    $error = $GLOBALS['last_mail_error'] ?? 'Unknown mail error.';
    flash($sent ? 'success' : 'error', $sent
        ? 'Test email sent to your admin email.'
        : 'Test email failed: ' . $error);
    redirect('/admin');
}));

// ---------- BLOG ----------
$r->get('/admin/blog', $admin(function () {
    try {
        $rows = DB::all('SELECT * FROM blog_posts ORDER BY id DESC');
    } catch (Throwable $e) {
        $rows = [];
    }
    view('admin/blog_index', ['rows' => $rows], 'admin');
}));

$r->get('/admin/blog/new', $admin(function () {
    view('admin/blog_form', ['post' => null], 'admin');
}));

$r->post('/admin/blog', $admin(function () {
    try {
        $title = trim($_POST['title'] ?? '');
        if ($title === '') {
            flash('error', 'Post title is required.');
            redirect('/admin/blog/new');
            return;
        }

        $data = admin_blog_data();
        $data['slug'] = generate_unique_blog_slug($data['title'], $_POST['slug'] ?? null);
        $data['published_at'] = $data['published'] ? date('Y-m-d H:i:s') : null;

        DB::insert('blog_posts', $data);
        flash('success', 'Post published successfully.');
        redirect('/admin/blog');
    } catch (Throwable $e) {
        error_log('Error creating blog post: ' . $e->getMessage());
        flash('error', 'Failed to publish post: ' . $e->getMessage());
        redirect('/admin/blog/new');
    }
}));

$r->get('/admin/blog/{id}/edit', $admin(function ($a) {
    try {
        $post = DB::one('SELECT * FROM blog_posts WHERE id = ?', [$a['id']]);
        if (!$post) { http_response_code(404); view('errors/404'); return; }
        view('admin/blog_form', ['post' => $post], 'admin');
    } catch (Throwable $e) {
        flash('error', 'Error loading post: ' . $e->getMessage());
        redirect('/admin/blog');
    }
}));

$r->post('/admin/blog/{id}', $admin(function ($a) {
    try {
        $post = DB::one('SELECT * FROM blog_posts WHERE id = ?', [$a['id']]);
        if (!$post) { http_response_code(404); view('errors/404'); return; }

        $title = trim($_POST['title'] ?? '');
        if ($title === '') {
            flash('error', 'Post title is required.');
            redirect('/admin/blog/' . (int)$a['id'] . '/edit');
            return;
        }

        $data = admin_blog_data();
        $data['slug'] = generate_unique_blog_slug($data['title'], $_POST['slug'] ?? null, (int)$a['id']);
        if ($data['published'] && empty($post['published_at'])) {
            $data['published_at'] = date('Y-m-d H:i:s');
        }

        DB::update('blog_posts', $data, ['id' => $a['id']]);
        flash('success', 'Post updated successfully.');
        redirect('/admin/blog');
    } catch (Throwable $e) {
        error_log('Error updating blog post: ' . $e->getMessage());
        flash('error', 'Failed to update post: ' . $e->getMessage());
        redirect('/admin/blog/' . (int)$a['id'] . '/edit');
    }
}));

$r->post('/admin/blog/{id}/delete', $admin(function ($a) {
    try {
        DB::q('DELETE FROM blog_posts WHERE id = ?', [$a['id']]);
        flash('success', 'Post deleted.');
    } catch (Throwable $e) {
        flash('error', 'Error deleting post: ' . $e->getMessage());
    }
    redirect('/admin/blog');
}));

function admin_blog_data(): array {
    $cover = trim($_POST['cover_image'] ?? '');
    $cover = $cover !== '' ? $cover : null;

    if (!empty($_FILES['cover']['name']) && $_FILES['cover']['error'] === UPLOAD_ERR_OK) {
        $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        $ext = strtolower(pathinfo($_FILES['cover']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, $allowedExts, true)) {
            $dir = $GLOBALS['CFG']['uploads']['blog_dir'] ?? (__DIR__ . '/../public/uploads/blog');
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $name = bin2hex(random_bytes(8)) . '.' . $ext;
            if (@move_uploaded_file($_FILES['cover']['tmp_name'], $dir . '/' . $name)) {
                $cover = 'blog/' . $name;
            }
        }
    }

    $title = trim($_POST['title'] ?? '');
    if (mb_strlen($title) > 200) {
        $title = mb_substr($title, 0, 200);
    }

    $category = trim($_POST['category'] ?? 'General');
    if ($category === '') $category = 'General';
    if (mb_strlen($category) > 80) $category = mb_substr($category, 0, 80);

    $author = trim($_POST['author_name'] ?? 'Editorial Team');
    if ($author === '') $author = 'Editorial Team';
    if (mb_strlen($author) > 120) $author = mb_substr($author, 0, 120);

    $excerpt = trim($_POST['excerpt'] ?? '');

    return [
        'title'       => $title,
        'excerpt'     => $excerpt !== '' ? $excerpt : null,
        'body'        => $_POST['body'] ?? '',
        'cover_image' => $cover,
        'category'    => $category,
        'author_name' => $author,
        'published'   => isset($_POST['published']) ? 1 : 0,
    ];
}

// ---------- PACKAGES ----------
$r->get('/admin/packages', $admin(function () {
    $rows = DB::all('SELECT * FROM packages ORDER BY display_order, id');
    view('admin/packages_index', ['rows' => $rows], 'admin');
}));

$r->get('/admin/packages/new', $admin(function () {
    view('admin/packages_form', ['pkg' => null], 'admin');
}));

$r->post('/admin/packages', $admin(function () {
    DB::insert('packages', admin_pkg_data());
    clear_packages_cache();
    flash('success','Package added.');
    redirect('/admin/packages');
}));

$r->get('/admin/packages/{id}/edit', $admin(function ($a) {
    $pkg = DB::one('SELECT * FROM packages WHERE id = ?', [$a['id']]);
    if (!$pkg) { http_response_code(404); view('errors/404'); return; }
    view('admin/packages_form', ['pkg' => $pkg], 'admin');
}));

$r->post('/admin/packages/{id}', $admin(function ($a) {
    DB::update('packages', admin_pkg_data(), ['id' => $a['id']]);
    clear_packages_cache();
    flash('success','Package updated.');
    redirect('/admin/packages');
}));

$r->post('/admin/packages/{id}/delete', $admin(function ($a) {
    try {
        DB::q('DELETE FROM packages WHERE id = ?', [$a['id']]);
        clear_packages_cache();
        flash('success','Package deleted.');
    } catch (Throwable $e) {
        DB::update('packages', ['is_active' => 0], ['id' => $a['id']]);
        clear_packages_cache();
        flash('success','Package has subscribers, so it was hidden instead of deleted.');
    }
    redirect('/admin/packages');
}));

function admin_pkg_data(): array {
    $slug = trim((string)($_POST['slug'] ?? ''));
    if ($slug === '') $slug = slugify($_POST['name'] ?? '');
    $durationMonths = max(0, (int)($_POST['duration_months'] ?? 1));
    $durationDays = (int)($_POST['duration_days'] ?? 0);
    if ($durationDays <= 0) {
        $durationDays = $durationMonths > 0 ? $durationMonths * 30 : 36500;
    }
    return [
        'slug'           => $slug,
        'name'           => trim($_POST['name'] ?? ''),
        'tagline'        => $_POST['tagline'] ?? null,
        'price'          => (float)($_POST['price'] ?? 0),
        'currency'       => $_POST['currency'] ?? 'INR',
        'duration_days'  => $durationDays,
        'duration_months'=> $durationMonths,
        'monthly_display'=> ($_POST['monthly_display'] ?? '') === '' ? null : (float)$_POST['monthly_display'],
        'savings_badge'  => trim($_POST['savings_badge'] ?? '') ?: null,
        'ribbon'         => trim($_POST['ribbon'] ?? '') ?: null,
        'priority_rank'  => max(1, min(5, (int)($_POST['priority_rank'] ?? 1))),
        'contacts_limit' => (int)($_POST['contacts_limit'] ?? 0),
        'interests_per_month' => (int)($_POST['interests_per_month'] ?? 10),
        'shortlist_limit'=> (int)($_POST['shortlist_limit'] ?? 20),
        'boosts_per_month' => (int)($_POST['boosts_per_month'] ?? 0),
        'featured_days'  => (int)($_POST['featured_days'] ?? 0),
        'always_featured'=> isset($_POST['always_featured']) ? 1 : 0,
        'advanced_search'=> isset($_POST['advanced_search']) ? 1 : 0,
        'see_who_viewed' => isset($_POST['see_who_viewed']) ? 1 : 0,
        'see_who_shortlisted' => isset($_POST['see_who_shortlisted']) ? 1 : 0,
        'unlimited_photos' => isset($_POST['unlimited_photos']) ? 1 : 0,
        'unlimited_search' => isset($_POST['unlimited_search']) ? 1 : 0,
        'premium_badge'  => isset($_POST['premium_badge']) ? 1 : 0,
        'incognito_browsing' => isset($_POST['incognito_browsing']) ? 1 : 0,
        'match_suggestions' => trim($_POST['match_suggestions'] ?? 'Basic') ?: 'Basic',
        'support_tier'   => trim($_POST['support_tier'] ?? 'Email') ?: 'Email',
        'features'       => $_POST['features'] ?? '',
        'highlighted'    => isset($_POST['highlighted']) ? 1 : 0,
        'is_active'      => isset($_POST['is_active']) ? 1 : 0,
        'display_order'  => (int)($_POST['display_order'] ?? 0),
    ];
}

// ---------- SUBSCRIBERS ----------
$r->get('/admin/subscribers', $admin(function () {
    $rows = DB::all("SELECT s.*, u.name AS user_name, u.email AS user_email, pk.name AS package_name, pk.slug AS package_slug,
                            pay.gateway_payment_id, pay.gateway_order_id
                       FROM subscriptions s
                       JOIN users u ON u.id = s.user_id
                       JOIN packages pk ON pk.id = s.package_id
                  LEFT JOIN payments pay ON pay.subscription_id = s.id
                   ORDER BY FIELD(s.status, 'active','pending','expired','cancelled'), s.ends_at DESC
                      LIMIT 300");
    $packages = DB::all("SELECT * FROM packages WHERE is_active = 1 AND price > 0 ORDER BY display_order, id");
    $members = DB::all("SELECT id, name, email FROM users WHERE role = 'member' ORDER BY name LIMIT 500");
    $stats = [
        'active' => DB::val("SELECT COUNT(*) FROM subscriptions WHERE status = 'active' AND ends_at >= NOW()"),
        'expired' => DB::val("SELECT COUNT(*) FROM subscriptions WHERE status = 'expired'"),
        'revenue' => DB::val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'paid' AND purchase_type = 'package'"),
        'paid_payments' => DB::val("SELECT COUNT(*) FROM payments WHERE status = 'paid' AND purchase_type = 'package'"),
    ];
    view('admin/subscribers', compact('rows','packages','members','stats'), 'admin');
}));

$r->post('/admin/subscribers/grant', $admin(function () {
    $userId = (int)($_POST['user_id'] ?? 0);
    $packageId = (int)($_POST['package_id'] ?? 0);
    $days = (int)($_POST['days'] ?? 0);
    try {
        grant_manual_membership($userId, $packageId, Auth::id(), $days > 0 ? $days : null);
        flash('success','Manual membership granted.');
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect('/admin/subscribers');
}));

$r->post('/admin/subscribers/{id}/cancel', $admin(function ($a) {
    cancel_membership((int)$a['id']);
    flash('success','Membership cancelled. The member will use the Free plan.');
    redirect('/admin/subscribers');
}));

$r->post('/admin/subscribers/{id}/extend', $admin(function ($a) {
    $days = max(1, (int)($_POST['days'] ?? 30));
    extend_membership((int)$a['id'], $days);
    flash('success','Membership extended by ' . $days . ' days.');
    redirect('/admin/subscribers');
}));

// ---------- REVENUE ----------
$r->get('/admin/revenue', $admin(function () {
    ensure_coupons_schema();
    $totals = [
        'all'             => (float) DB::val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'paid'"),
        'package'         => (float) DB::val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'paid' AND purchase_type = 'package'"),
        'addon'           => (float) DB::val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'paid' AND purchase_type = 'addon'"),
        'verification'    => (float) DB::val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'paid' AND purchase_type = 'verification'"),
        'this_month'      => (float) DB::val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'paid' AND created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')"),
        'coupon_discount' => (float) DB::val("SELECT COALESCE(SUM(discount_amount), 0) FROM payments WHERE status = 'paid'"),
        'coupon_orders'   => (int)   DB::val("SELECT COUNT(*) FROM payments WHERE status = 'paid' AND coupon_id IS NOT NULL"),
    ];
    // Revenue by plan.
    $byPlan = DB::all("SELECT pk.id, pk.slug, pk.name, pk.price,
                              COUNT(pay.id) AS paid_orders,
                              COALESCE(SUM(pay.amount), 0) AS revenue,
                              (SELECT COUNT(*) FROM subscriptions s
                                WHERE s.package_id = pk.id AND s.status = 'active' AND s.ends_at >= NOW()) AS active_subs
                         FROM packages pk
                    LEFT JOIN payments pay ON pay.package_id = pk.id AND pay.status = 'paid' AND pay.purchase_type = 'package'
                        WHERE pk.price > 0
                     GROUP BY pk.id, pk.slug, pk.name, pk.price
                     ORDER BY pk.display_order, pk.id");
    // Revenue by add-on.
    $byAddon = DB::all("SELECT ad.id, ad.slug, ad.name,
                               COUNT(pay.id) AS paid_orders,
                               COALESCE(SUM(pay.amount), 0) AS revenue
                          FROM addons ad
                     LEFT JOIN payments pay ON pay.item_id = ad.id AND pay.status = 'paid' AND pay.purchase_type = 'addon'
                      GROUP BY ad.id, ad.slug, ad.name
                      ORDER BY ad.display_order, ad.id");
    // Monthly rollup (last 12 months).
    $monthly = DB::all("SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym,
                               COUNT(*) AS orders,
                               COALESCE(SUM(amount), 0) AS revenue
                          FROM payments
                         WHERE status = 'paid'
                           AND created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
                      GROUP BY ym
                      ORDER BY ym DESC");
    view('admin/revenue', compact('totals','byPlan','byAddon','monthly'), 'admin');
}));

// ---------- VERIFICATION ----------
$r->get('/admin/verification', $admin(function () {
    $filter = $_GET['status'] ?? '';
    $where = '';
    $params = [];
    if (in_array($filter, ['pending_review','pending_upload','pending_payment','approved','rejected'], true)) {
        $where = 'WHERE vr.status = ?';
        $params[] = $filter;
    }
    $rows = DB::all("SELECT vr.*, u.name AS user_name, u.email AS user_email,
                            p.verified_tier AS current_verified_tier, p.verified_at,
                            pay.gateway_payment_id, pay.gateway_order_id
                       FROM verification_requests vr
                       JOIN users u ON u.id = vr.user_id
                  LEFT JOIN profiles p ON p.user_id = vr.user_id
                  LEFT JOIN payments pay ON pay.id = vr.payment_id
                     $where
                   ORDER BY FIELD(vr.status, 'pending_review','pending_upload','pending_payment','rejected','approved'),
                            vr.created_at DESC
                      LIMIT 300", $params);
    $stats = [
        'pending'  => DB::val("SELECT COUNT(*) FROM verification_requests WHERE status = 'pending_review'"),
        'awaiting' => DB::val("SELECT COUNT(*) FROM verification_requests WHERE status IN ('pending_payment','pending_upload')"),
        'approved' => DB::val("SELECT COUNT(*) FROM verification_requests WHERE status = 'approved'"),
        'rejected' => DB::val("SELECT COUNT(*) FROM verification_requests WHERE status = 'rejected'"),
        'revenue'  => DB::val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'paid' AND purchase_type = 'verification'"),
    ];
    $prices = [
        'identity' => setting('verify_identity_price', '0'),
        'selfie'   => setting('verify_selfie_price', '0'),
    ];
    view('admin/verification', compact('rows','stats','prices','filter'), 'admin');
}));

// Review one request: submitted ID + selfie side by side with the member's
// profile photos, so the admin can genuinely compare before deciding.
$r->get('/admin/verification/{id}', $admin(function ($a) {
    $req = DB::one("SELECT vr.*, u.name AS user_name, u.email AS user_email, u.phone AS user_phone,
                           u.created_at AS user_joined,
                           p.dob, p.city, p.state, p.gender, p.verified_tier AS current_verified_tier,
                           pay.gateway_payment_id,
                           rev.name AS reviewer_name
                      FROM verification_requests vr
                      JOIN users u ON u.id = vr.user_id
                 LEFT JOIN profiles p ON p.user_id = vr.user_id
                 LEFT JOIN payments pay ON pay.id = vr.payment_id
                 LEFT JOIN users rev ON rev.id = vr.reviewed_by
                     WHERE vr.id = ?", [$a['id']]);
    if (!$req) { http_response_code(404); view('errors/404'); return; }
    $photos = DB::all('SELECT * FROM photos WHERE user_id = ? ORDER BY is_primary DESC, id LIMIT 6', [$req['user_id']]);
    $history = DB::all('SELECT * FROM verification_requests WHERE user_id = ? AND id != ? ORDER BY id DESC', [$req['user_id'], $req['id']]);
    view('admin/verification_show', compact('req','photos','history'), 'admin');
}));

// Stream a submitted document to the reviewing admin.
$r->get('/admin/verification/{id}/media/{kind}', $admin(function ($a) {
    $req = DB::one('SELECT * FROM verification_requests WHERE id = ?', [$a['id']]);
    stream_verification_media($req, $a['kind']);
}));

$r->post('/admin/verification/pricing', $admin(function () {
    foreach ([
        'verify_identity_price' => max(0, (int)($_POST['verify_identity_price'] ?? 0)),
        'verify_selfie_price'   => max(0, (int)($_POST['verify_selfie_price'] ?? 0)),
    ] as $key => $value) {
        if (DB::val('SELECT 1 FROM site_settings WHERE setting_key = ?', [$key])) {
            DB::update('site_settings', ['setting_value' => (string)$value], ['setting_key' => $key]);
        } else {
            DB::insert('site_settings', ['setting_key' => $key, 'setting_value' => (string)$value]);
        }
    }
    clear_settings_cache();
    flash('success','Verification pricing updated.');
    redirect('/admin/verification');
}));

$r->post('/admin/verification/{id}/approve', $admin(function ($a) {
    $req = DB::one('SELECT * FROM verification_requests WHERE id = ?', [$a['id']]);
    if (!$req) { http_response_code(404); view('errors/404'); return; }
    $notes = trim((string)($_POST['admin_notes'] ?? ''));
    DB::update('verification_requests', [
        'status'      => 'approved',
        'admin_notes' => $notes ?: null,
        'reviewed_at' => date('Y-m-d H:i:s'),
        'reviewed_by' => Auth::id(),
    ], ['id' => $req['id']]);
    DB::update('profiles', [
        'verified_tier' => $req['tier'],
        'verified_at'   => date('Y-m-d H:i:s'),
    ], ['user_id' => $req['user_id']]);

    // Decision made — the govt ID has served its purpose, don't retain it.
    purge_verification_documents($req);
    DB::insert('audit_log', [
        'actor_id' => Auth::id(), 'action' => 'verification.approve',
        'target_type' => 'verification_request', 'target_id' => $req['id'],
        'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
    ]);

    $user = DB::one('SELECT name, email FROM users WHERE id = ?', [$req['user_id']]);
    if ($user) {
        $badge = $req['tier'] === 'selfie' ? 'ID + Selfie Verified' : 'ID Verified';
        send_transactional_mail($user['email'], 'Your profile is now verified 🎉',
            "Namaste {$user['name']},\n\nGreat news — your verification has been approved. The \"$badge\" badge now appears on your profile, in search results and on the homepage.\n\nYour submitted documents have been permanently deleted from our systems.\n\nWith gratitude,\n" . setting('site_name', 'SpiritualShaadi'));
    }
    flash('success','Verification approved — member notified and documents purged.');
    redirect('/admin/verification');
}));

$r->post('/admin/verification/{id}/reject', $admin(function ($a) {
    $req = DB::one('SELECT * FROM verification_requests WHERE id = ?', [$a['id']]);
    if (!$req) { http_response_code(404); view('errors/404'); return; }
    $reason = trim((string)($_POST['reject_reason'] ?? ''));
    if ($reason === '') $reason = trim((string)($_POST['reject_reason_custom'] ?? ''));
    if ($reason === '') {
        flash('error', 'Please give the member a reason — it shows on their verification page so they can fix and resubmit.');
        redirect('/admin/verification/' . (int)$req['id']);
    }
    DB::update('verification_requests', [
        'status'        => 'rejected',
        'reject_reason' => $reason,
        'admin_notes'   => trim((string)($_POST['admin_notes'] ?? '')) ?: null,
        'reviewed_at'   => date('Y-m-d H:i:s'),
        'reviewed_by'   => Auth::id(),
    ], ['id' => $req['id']]);

    purge_verification_documents($req);
    DB::insert('audit_log', [
        'actor_id' => Auth::id(), 'action' => 'verification.reject',
        'target_type' => 'verification_request', 'target_id' => $req['id'],
        'meta' => $reason,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
    ]);

    $user = DB::one('SELECT name, email FROM users WHERE id = ?', [$req['user_id']]);
    if ($user) {
        send_transactional_mail($user['email'], 'Verification — action needed',
            "Namaste {$user['name']},\n\nWe couldn't approve your verification this time.\n\nReason: $reason\n\nYou can resubmit your documents from the Verification page — no additional payment is needed. Your previous documents have been deleted from our systems.\n\nWith gratitude,\n" . setting('site_name', 'SpiritualShaadi'));
    }
    flash('success','Verification rejected — member notified with the reason.');
    redirect('/admin/verification');
}));

// ---------- HAPPY STORIES ----------
$r->get('/admin/stories', $admin(function () {
    $rows = DB::all('SELECT * FROM happy_stories ORDER BY is_featured DESC, id DESC');
    view('admin/stories_index', ['rows' => $rows], 'admin');
}));

$r->get('/admin/stories/new', $admin(function () { view('admin/stories_form', ['story' => null], 'admin'); }));

$r->post('/admin/stories', $admin(function () {
    DB::insert('happy_stories', admin_story_data());
    flash('success','Story added.');
    redirect('/admin/stories');
}));

$r->get('/admin/stories/{id}/edit', $admin(function ($a) {
    $story = DB::one('SELECT * FROM happy_stories WHERE id = ?', [$a['id']]);
    view('admin/stories_form', ['story' => $story], 'admin');
}));

$r->post('/admin/stories/{id}', $admin(function ($a) {
    DB::update('happy_stories', admin_story_data(), ['id' => $a['id']]);
    flash('success','Story updated.');
    redirect('/admin/stories');
}));

$r->post('/admin/stories/{id}/delete', $admin(function ($a) {
    DB::q('DELETE FROM happy_stories WHERE id = ?', [$a['id']]);
    flash('success','Story deleted.');
    redirect('/admin/stories');
}));

function admin_story_data(): array {
    $photo = $_POST['photo'] ?? null;
    if (!empty($_FILES['photo_file']['name']) && $_FILES['photo_file']['error'] === UPLOAD_ERR_OK) {
        $dir = $GLOBALS['CFG']['uploads']['site_dir'];
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $ext = strtolower(pathinfo($_FILES['photo_file']['name'], PATHINFO_EXTENSION));
        $name = 'story_' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (move_uploaded_file($_FILES['photo_file']['tmp_name'], $dir . '/' . $name)) {
            $photo = 'site/' . $name;
        }
    }
    return [
        'couple_name' => trim($_POST['couple_name'] ?? ''),
        'story'       => $_POST['story'] ?? '',
        'photo'       => $photo,
        'married_on'  => $_POST['married_on'] ?: null,
        'is_featured' => isset($_POST['is_featured']) ? 1 : 0,
    ];
}

// ---------- CMS PAGES ----------
$r->get('/admin/pages', $admin(function () {
    $rows = DB::all('SELECT * FROM pages ORDER BY slug');
    view('admin/pages_index', ['rows' => $rows], 'admin');
}));

$r->get('/admin/pages/new', $admin(function () {
    view('admin/pages_form', ['page' => null], 'admin');
}));

$r->post('/admin/pages', $admin(function () {
    $slug = slugify(trim($_POST['slug'] ?? '') ?: ($_POST['title'] ?? ''));
    $title = trim($_POST['title'] ?? '');
    if (!$slug || !$title) {
        flash('error', 'Title and slug are required.');
        redirect('/admin/pages/new');
    }
    if (DB::val('SELECT 1 FROM pages WHERE slug = ?', [$slug])) {
        flash('error', "A page with slug '{$slug}' already exists.");
        redirect('/admin/pages/new');
    }
    DB::insert('pages', [
        'slug'      => $slug,
        'title'     => $title,
        'body'      => $_POST['body'] ?? '',
        'published' => isset($_POST['published']) ? 1 : 0,
    ]);
    flash('success', "Page created. Live at /page/{$slug}");
    redirect('/admin/pages');
}));

$r->get('/admin/pages/{id}/edit', $admin(function ($a) {
    $page = DB::one('SELECT * FROM pages WHERE id = ?', [$a['id']]);
    if (!$page) { http_response_code(404); view('errors/404'); return; }
    view('admin/pages_form', ['page' => $page], 'admin');
}));

$r->post('/admin/pages/{id}', $admin(function ($a) {
    DB::update('pages', [
        'title'     => trim($_POST['title'] ?? ''),
        'body'      => $_POST['body'] ?? '',
        'published' => isset($_POST['published']) ? 1 : 0,
    ], ['id' => $a['id']]);
    flash('success','Page updated.');
    redirect('/admin/pages');
}));

$r->post('/admin/pages/{id}/delete', $admin(function ($a) {
    $p = DB::one('SELECT slug FROM pages WHERE id = ?', [$a['id']]);
    // Protect the pages with hard-coded short URLs
    // (/about, /privacy, /terms, /contact, /refund-policy, /cookies)
    $protected = ['about','privacy','terms','contact','refund-policy','cookie-policy'];
    if ($p && in_array($p['slug'], $protected, true)) {
        flash('error', "The '{$p['slug']}' page is built-in and cannot be deleted (you can unpublish it instead).");
    } else {
        DB::q('DELETE FROM pages WHERE id = ?', [$a['id']]);
        flash('success','Page deleted.');
    }
    redirect('/admin/pages');
}));

// ---------- SITE SETTINGS ----------
$r->get('/admin/settings', $admin(function () {
    $rows = DB::all('SELECT * FROM site_settings ORDER BY setting_key');
    view('admin/settings', ['rows' => $rows], 'admin');
}));

$r->post('/admin/settings', $admin(function () {
    foreach ($_POST['settings'] ?? [] as $k => $v) {
        $exists = DB::val('SELECT 1 FROM site_settings WHERE setting_key = ?', [$k]);
        if ($exists) {
            DB::update('site_settings', ['setting_value' => $v], ['setting_key' => $k]);
        } else {
            DB::insert('site_settings', ['setting_key' => $k, 'setting_value' => $v]);
        }
    }
    clear_settings_cache();
    flash('success','Settings saved.');
    redirect('/admin/settings');
}));

// ---------- PAYMENT DETAILS ----------
// Dedicated page for UPI ID, bank account, QR image and contact info. Stored
// in site_settings under payment_* keys so the public /payment-details page
// and footer/setting() helper can read them with no extra schema.
$PAYMENT_KEYS = [
    'payment_payee_name',
    'payment_upi_id',
    'payment_upi_qr_url',
    'payment_bank_name',
    'payment_account_name',
    'payment_account_number',
    'payment_ifsc',
    'payment_branch',
    'payment_contact_phone',
    'payment_contact_email',
    'payment_instructions',
];

$r->get('/admin/payment-details', $admin(function () use ($PAYMENT_KEYS) {
    $values = [];
    foreach ($PAYMENT_KEYS as $k) {
        $values[$k] = (string) DB::val('SELECT setting_value FROM site_settings WHERE setting_key = ?', [$k]);
    }
    view('admin/payment_details', ['values' => $values], 'admin');
}));

$r->post('/admin/payment-details', $admin(function () use ($PAYMENT_KEYS) {
    // Clean UPI ID if full URI pasted
    $rawUpi = trim((string)($_POST['payment_upi_id'] ?? ''));
    if (preg_match('/[?&]pa=([^&]+)/i', $rawUpi, $m)) {
        $_POST['payment_upi_id'] = urldecode($m[1]);
    }
    if (preg_match('/[?&]pn=([^&]+)/i', $rawUpi, $m) && empty($_POST['payment_payee_name'])) {
        $_POST['payment_payee_name'] = urldecode($m[1]);
    }

    foreach ($PAYMENT_KEYS as $k) {
        $v = trim((string)($_POST[$k] ?? ''));
        if ($k === 'payment_upi_id') {
            $v = preg_replace('/^(upi:\/\/pay\?pa=|pa=|upi:|vpa:|id:)[\s\/]*/i', '', $v);
            $v = explode('?', $v)[0];
            $v = explode('&', $v)[0];
            $v = preg_replace('/\s+/', '', $v);
        }
        $exists = DB::val('SELECT 1 FROM site_settings WHERE setting_key = ?', [$k]);
        if ($exists) {
            DB::update('site_settings', ['setting_value' => $v], ['setting_key' => $k]);
        } else {
            DB::insert('site_settings', ['setting_key' => $k, 'setting_value' => $v]);
        }
    }
    clear_settings_cache();
    flash('success','Payment details saved. Members will see them on /payment-details.');
    redirect('/admin/payment-details');
}));

// ---------- RAZORPAY ----------
$RAZORPAY_KEYS = ['razorpay_enabled','razorpay_mode','razorpay_key_id','razorpay_key_secret','razorpay_webhook_secret'];

$r->get('/admin/razorpay', $admin(function () use ($RAZORPAY_KEYS) {
    $values = [];
    foreach ($RAZORPAY_KEYS as $k) {
        $values[$k] = (string) DB::val('SELECT setting_value FROM site_settings WHERE setting_key = ?', [$k]);
    }
    $recent = DB::all("SELECT p.*, u.name AS user_name, u.email AS user_email,
                              COALESCE(
                                  pk.name,
                                  ad.name,
                                  CASE
                                      WHEN vr.tier = 'selfie' THEN 'Selfie + Identity Verification'
                                      WHEN vr.tier = 'identity' THEN 'Identity Verification'
                                      ELSE NULL
                                  END
                              ) AS package_name
                       FROM payments p
                       LEFT JOIN users u ON u.id = p.user_id
                       LEFT JOIN packages pk ON pk.id = p.package_id
                       LEFT JOIN addons ad ON ad.id = p.item_id AND p.purchase_type = 'addon'
                       LEFT JOIN verification_requests vr ON vr.id = p.item_id AND p.purchase_type = 'verification'
                       ORDER BY p.created_at DESC LIMIT 25");
    view('admin/razorpay', ['values' => $values, 'recent' => $recent], 'admin');
}));

$r->post('/admin/razorpay', $admin(function () use ($RAZORPAY_KEYS) {
    foreach ($RAZORPAY_KEYS as $k) {
        $v = trim((string)($_POST[$k] ?? ''));
        if ($k === 'razorpay_enabled') $v = isset($_POST[$k]) ? '1' : '0';
        if ($k === 'razorpay_mode')    $v = in_array($v, ['test','live'], true) ? $v : 'test';
        $exists = DB::val('SELECT 1 FROM site_settings WHERE setting_key = ?', [$k]);
        if ($exists) {
            DB::update('site_settings', ['setting_value' => $v], ['setting_key' => $k]);
        } else {
            DB::insert('site_settings', ['setting_key' => $k, 'setting_value' => $v]);
        }
    }
    clear_settings_cache();
    flash('success','Razorpay settings saved.');
    redirect('/admin/razorpay');
}));

// ---------- YOUPI UPI GATEWAY ----------
$YOUPI_KEYS = [
    'youpi_enabled',
    'youpi_portal_url',
    'youpi_admin_url',
    'youpi_webhook_secret',
    'payment_upi_id',
    'payment_payee_name',
    'payment_upi_type',
    'payment_upi_mcc',
    'payment_upi_qr_url'
];

$r->get('/admin/youpi', $admin(function () use ($YOUPI_KEYS) {
    $values = [];
    foreach ($YOUPI_KEYS as $k) {
        $values[$k] = (string) DB::val('SELECT setting_value FROM site_settings WHERE setting_key = ?', [$k]);
    }
    if (empty($values['youpi_portal_url'])) {
        $values['youpi_portal_url'] = 'http://66.116.241.172:7000';
    }
    if (empty($values['youpi_admin_url'])) {
        $values['youpi_admin_url'] = 'http://66.116.241.172:7010';
    }
    if (!isset($values['youpi_enabled']) || $values['youpi_enabled'] === '') {
        $values['youpi_enabled'] = '1';
    }
    if (empty($values['payment_upi_type'])) {
        $values['payment_upi_type'] = 'merchant'; // Default to merchant mode
    }
    if (empty($values['payment_upi_mcc'])) {
        $values['payment_upi_mcc'] = '5499';
    }

    $recent = DB::all("SELECT p.*, u.name AS user_name, u.email AS user_email,
                              COALESCE(
                                  pk.name,
                                  ad.name,
                                  CASE
                                      WHEN vr.tier = 'selfie' THEN 'Selfie + Identity Verification'
                                      WHEN vr.tier = 'identity' THEN 'Identity Verification'
                                      ELSE NULL
                                  END
                              ) AS package_name
                       FROM payments p
                       LEFT JOIN users u ON u.id = p.user_id
                       LEFT JOIN packages pk ON pk.id = p.package_id
                       LEFT JOIN addons ad ON ad.id = p.item_id AND p.purchase_type = 'addon'
                       LEFT JOIN verification_requests vr ON vr.id = p.item_id AND p.purchase_type = 'verification'
                       WHERE p.gateway = 'youpi'
                       ORDER BY p.created_at DESC LIMIT 25");
    view('admin/youpi', ['values' => $values, 'recent' => $recent], 'admin');
}));

$r->post('/admin/youpi', $admin(function () use ($YOUPI_KEYS) {
    // If user pasted a full upi:// URI, extract pa, mc, pn automatically
    $rawUpi = trim((string)($_POST['payment_upi_id'] ?? ''));
    if (preg_match('/[?&]pa=([^&]+)/i', $rawUpi, $m)) {
        $_POST['payment_upi_id'] = urldecode($m[1]);
    }
    if (empty($_POST['payment_upi_mcc']) && preg_match('/[?&]mc=([^&]+)/i', $rawUpi, $m)) {
        $_POST['payment_upi_mcc'] = urldecode($m[1]);
    }
    if (empty($_POST['payment_payee_name']) && preg_match('/[?&]pn=([^&]+)/i', $rawUpi, $m)) {
        $_POST['payment_payee_name'] = urldecode($m[1]);
    }

    foreach ($YOUPI_KEYS as $k) {
        $v = trim((string)($_POST[$k] ?? ''));
        if ($k === 'youpi_enabled') $v = isset($_POST[$k]) ? '1' : '0';
        if ($k === 'payment_upi_id') {
            $v = preg_replace('/^(upi:\/\/pay\?pa=|pa=|upi:|vpa:|id:)[\s\/]*/i', '', $v);
            $v = explode('?', $v)[0];
            $v = explode('&', $v)[0];
            $v = preg_replace('/\s+/', '', $v);
        }
        $exists = DB::val('SELECT 1 FROM site_settings WHERE setting_key = ?', [$k]);
        if ($exists) {
            DB::update('site_settings', ['setting_value' => $v], ['setting_key' => $k]);
        } else {
            DB::insert('site_settings', ['setting_key' => $k, 'setting_value' => $v]);
        }
    }
    clear_settings_cache();
    flash('success', 'YouPI UPI Gateway settings saved.');
    redirect('/admin/youpi');
}));

$r->post('/admin/youpi/approve/{id}', $admin(function ($a) {
    $id = (int)($a['id'] ?? 0);
    $pmt = DB::one('SELECT * FROM payments WHERE id = ?', [$id]);
    if (!$pmt) {
        flash('error', 'Payment record not found.');
        redirect('/admin/youpi');
        return;
    }
    if ($pmt['status'] === 'paid') {
        flash('info', 'This payment is already marked as paid.');
        redirect('/admin/youpi');
        return;
    }
    $utr = $pmt['gateway_payment_id'] ?: ('MANUAL_OK_' . time());
    grant_purchase_by_payment($pmt, $utr);
    DB::update('payments', [
        'status'             => 'paid',
        'gateway_payment_id' => $utr,
        'notes'              => trim(($pmt['notes'] ?? '') . ' | Manually approved by admin on ' . date('Y-m-d H:i:s')),
    ], ['id' => $id]);
    flash('success', "Payment #{$id} approved! Plan activated for user #{$pmt['user_id']}.");
    redirect('/admin/youpi');
}));

// ---------- CONTACT MESSAGES ----------
$r->get('/admin/messages', $admin(function () {
    $rows = DB::all('SELECT * FROM contact_messages ORDER BY created_at DESC');
    DB::q('UPDATE contact_messages SET is_read = 1 WHERE is_read = 0');
    view('admin/messages_index', ['rows' => $rows], 'admin');
}));

$r->post('/admin/messages/{id}/delete', $admin(function ($a) {
    DB::q('DELETE FROM contact_messages WHERE id = ?', [$a['id']]);
    redirect('/admin/messages');
}));

// ---------- ADMIN PROFILE / CHANGE PASSWORD ----------
$r->get('/admin/profile', $admin(function () {
    view('admin/profile', ['u' => Auth::user()], 'admin');
}));

$r->post('/admin/profile', $admin(function () {
    $u = Auth::user();
    $data = ['name' => trim($_POST['name'] ?? $u['name']), 'email' => trim($_POST['email'] ?? $u['email'])];
    DB::update('users', $data, ['id' => Auth::id()]);
    if (!empty($_POST['new_password']) && password_verify($_POST['current_password'] ?? '', $u['password_hash'])) {
        DB::update('users', ['password_hash' => password_hash($_POST['new_password'], PASSWORD_BCRYPT)], ['id' => Auth::id()]);
        Auth::revokeAllRememberTokens(Auth::id());
        flash('success','Password updated.');
    } else {
        flash('success','Profile updated.');
    }
    redirect('/admin/profile');
}));

// ---------- PHOTO MODERATION (POST-PUBLISH REJECT WITH MESSAGE) ----------
$r->get('/admin/photos', $admin(function () {
    $status = ($_GET['status'] ?? 'approved') === 'rejected' ? 'rejected' : 'approved';
    $q = trim((string)($_GET['q'] ?? ''));
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 24;
    $offset = ($page - 1) * $perPage;

    $stats = [
        'approved' => (int) DB::val("SELECT COUNT(*) FROM photos WHERE status = 'approved'"),
        'rejected' => (int) DB::val("SELECT COUNT(*) FROM photos WHERE status = 'rejected'"),
    ];

    $where = ['ph.status = :status'];
    $params = ['status' => $status];
    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = '(u.name LIKE :q1 OR u.email LIKE :q2 OR ph.rejection_reason LIKE :q3)';
        $params['q1'] = $like;
        $params['q2'] = $like;
        $params['q3'] = $like;
    }
    $whereSql = implode(' AND ', $where);

    $total = (int) DB::val(
        "SELECT COUNT(*) FROM photos ph JOIN users u ON u.id = ph.user_id WHERE {$whereSql}",
        $params
    );
    $totalPages = max(1, (int) ceil($total / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
        $offset = ($page - 1) * $perPage;
    }

    $rows = DB::all(
        "SELECT ph.*, u.name AS user_name, u.email AS user_email, pr.city AS user_city, pr.gender AS user_gender
           FROM photos ph
           JOIN users u ON u.id = ph.user_id
           LEFT JOIN profiles pr ON pr.user_id = u.id
          WHERE {$whereSql}
          ORDER BY ph.id DESC
          LIMIT {$perPage} OFFSET {$offset}",
        $params
    );

    $presets = [
        'Please upload a clear portrait photo of yourself (no deities, idols, celebrities, or cartoons).',
        'Non-human object or scenery detected. Only real photos of yourself are permitted.',
        'Face is unclear, too dark, cropped, or covered. Please upload a clear front-facing photo.',
        'Screenshots, text quotes, or promotional banners are not allowed as profile photos.',
    ];

    view('admin/photos', compact('rows', 'stats', 'status', 'q', 'page', 'total', 'totalPages', 'presets'), 'admin');
}));

$safeAdminPhotoReturn = static function (string $fallback = '/admin/photos'): string {
    $ret = trim((string)($_POST['return_to'] ?? ''));
    if ($ret !== '' && str_starts_with($ret, '/admin/photos') && !str_contains($ret, '://')) {
        return $ret;
    }
    return $fallback;
};

$r->post('/admin/photos/{id}/reject', $admin(function ($a) use ($safeAdminPhotoReturn) {
    $photo = DB::one('SELECT * FROM photos WHERE id = ?', [(int)$a['id']]);
    if (!$photo) {
        flash('error', 'Photo not found.');
        redirect($safeAdminPhotoReturn());
    }

    $preset = trim((string)($_POST['reason_preset'] ?? ''));
    $custom = trim((string)($_POST['reason_custom'] ?? ''));
    $reason = ($preset === '__custom__' || $preset === '') ? $custom : ($custom !== '' ? $custom : $preset);
    if ($reason === '') {
        flash('error', 'Please select or enter a rejection message so the member knows what to fix.');
        redirect($safeAdminPhotoReturn());
    }
    if (function_exists('mb_substr')) {
        $reason = mb_substr($reason, 0, 250);
    } else {
        $reason = substr($reason, 0, 250);
    }

    $ownerId = (int)$photo['user_id'];
    DB::update('photos', [
        'status'           => 'rejected',
        'rejection_reason' => $reason,
        'is_primary'       => 0,
    ], ['id' => (int)$photo['id']]);

    if ((int)$photo['is_primary'] === 1) {
        $next = DB::val("SELECT id FROM photos WHERE user_id = ? AND status = 'approved' ORDER BY id ASC LIMIT 1", [$ownerId]);
        if ($next) {
            DB::q('UPDATE photos SET is_primary = 1 WHERE id = ?', [(int)$next]);
        }
    }

    sync_member_photo_storage($ownerId);
    recompute_profile_complete($ownerId);

    try {
        DB::insert('audit_log', [
            'actor_id'    => Auth::id(),
            'action'      => 'photo.reject',
            'target_type' => 'photo',
            'target_id'   => (int)$photo['id'],
            'ip'          => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {}

    $owner = DB::one('SELECT name, email FROM users WHERE id = ?', [$ownerId]);
    if ($owner && !empty($owner['email'])) {
        try {
            $siteName = setting('site_name', 'SpiritualShaadi');
            $siteUrl  = rtrim(setting('site_url', ''), '/');
            $photosLink = ($siteUrl !== '' ? $siteUrl : '') . '/profile/photos';
            send_transactional_mail(
                $owner['email'],
                'Action needed: Your profile photo was removed — ' . $siteName,
                "Namaste {$owner['name']},\n\nOne of your profile photos was hidden by our moderation team.\n\nReason: {$reason}\n\nPlease upload a clear, front-facing photo of yourself so your profile stays active and visible to matches:\n{$photosLink}\n\nWarm regards,\n{$siteName}"
            );
        } catch (Throwable $e) {}
    }

    flash('success', 'Photo #' . (int)$photo['id'] . ' rejected and member notified.');
    redirect($safeAdminPhotoReturn());
}));

$r->post('/admin/photos/{id}/restore', $admin(function ($a) use ($safeAdminPhotoReturn) {
    $photo = DB::one('SELECT * FROM photos WHERE id = ?', [(int)$a['id']]);
    if (!$photo) {
        flash('error', 'Photo not found.');
        redirect($safeAdminPhotoReturn('/admin/photos?status=rejected'));
    }

    $ownerId = (int)$photo['user_id'];
    $hasPrimary = (bool) DB::val("SELECT 1 FROM photos WHERE user_id = ? AND is_primary = 1 AND status = 'approved'", [$ownerId]);

    DB::update('photos', [
        'status'           => 'approved',
        'rejection_reason' => null,
        'is_primary'       => $hasPrimary ? (int)$photo['is_primary'] : 1,
    ], ['id' => (int)$photo['id']]);

    sync_member_photo_storage($ownerId);
    recompute_profile_complete($ownerId);

    try {
        DB::insert('audit_log', [
            'actor_id'    => Auth::id(),
            'action'      => 'photo.restore',
            'target_type' => 'photo',
            'target_id'   => (int)$photo['id'],
            'ip'          => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {}

    flash('success', 'Photo #' . (int)$photo['id'] . ' restored to approved.');
    redirect($safeAdminPhotoReturn('/admin/photos?status=rejected'));
}));

$r->post('/admin/photos/{id}/delete', $admin(function ($a) use ($safeAdminPhotoReturn) {
    $photo = DB::one('SELECT * FROM photos WHERE id = ?', [(int)$a['id']]);
    if (!$photo) {
        flash('error', 'Photo not found.');
        redirect($safeAdminPhotoReturn());
    }

    $ownerId = (int)$photo['user_id'];
    delete_photo_files((string)$photo['path']);
    DB::q('DELETE FROM photos WHERE id = ?', [(int)$photo['id']]);

    if ((int)$photo['is_primary'] === 1) {
        $next = DB::val("SELECT id FROM photos WHERE user_id = ? AND status = 'approved' ORDER BY id ASC LIMIT 1", [$ownerId]);
        if ($next) {
            DB::q('UPDATE photos SET is_primary = 1 WHERE id = ?', [(int)$next]);
        }
    }

    recompute_profile_complete($ownerId);

    try {
        DB::insert('audit_log', [
            'actor_id'    => Auth::id(),
            'action'      => 'photo.delete',
            'target_type' => 'photo',
            'target_id'   => (int)$photo['id'],
            'ip'          => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {}

    flash('success', 'Photo #' . (int)$photo['id'] . ' permanently deleted.');
    redirect($safeAdminPhotoReturn());
}));

// ---------- COUPONS ----------
function admin_coupon_paid_plans(): array {
    return DB::all('SELECT id, name, price, duration_months FROM packages WHERE is_active = 1 AND price > 0 ORDER BY display_order, id');
}

function admin_parse_coupon_input(?array $existing = null): array {
    $code = $existing && !empty($existing['used_count'])
        ? (string)$existing['code']
        : normalize_coupon_code($_POST['code'] ?? '');
    if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) {
        throw new RuntimeException('Coupon code must be 3–40 characters using letters, numbers, hyphens, or underscores.');
    }

    $dupQuery = $existing
        ? DB::val('SELECT id FROM coupons WHERE code = ? AND id != ? LIMIT 1', [$code, (int)$existing['id']])
        : DB::val('SELECT id FROM coupons WHERE code = ? LIMIT 1', [$code]);
    if ($dupQuery) {
        throw new RuntimeException('A coupon with code "' . $code . '" already exists.');
    }

    $discountPercent = (int)($_POST['discount_percent'] ?? 0);
    if ($discountPercent < 1 || $discountPercent > 100) {
        throw new RuntimeException('Discount percentage must be between 1% and 100%.');
    }

    $rawMaxDisc = trim((string)($_POST['max_discount_amount'] ?? ''));
    $maxDiscount = null;
    if ($rawMaxDisc !== '') {
        $maxDiscount = round((float)$rawMaxDisc, 2);
        if ($maxDiscount <= 0) {
            throw new RuntimeException('Max discount cap must be greater than 0, or leave blank.');
        }
    }

    $applyAllPlans = ($_POST['plan_scope'] ?? 'all') === 'all' ? 1 : 0;
    $planIds = [];
    if ($applyAllPlans === 0) {
        $rawIds = $_POST['package_ids'] ?? [];
        if (is_array($rawIds)) {
            $validIds = array_map(static fn($p) => (int)$p['id'], admin_coupon_paid_plans());
            foreach ($rawIds as $pid) {
                $pid = (int)$pid;
                if ($pid > 0 && in_array($pid, $validIds, true) && !in_array($pid, $planIds, true)) {
                    $planIds[] = $pid;
                }
            }
        }
        if (!$planIds) {
            throw new RuntimeException('Please select at least one applicable membership plan, or choose All Paid Plans.');
        }
    }

    $rawMaxUses = trim((string)($_POST['max_uses'] ?? ''));
    $maxUses = null;
    if ($rawMaxUses !== '') {
        $maxUses = (int)$rawMaxUses;
        if ($maxUses < 1) {
            throw new RuntimeException('Total usage limit must be at least 1, or leave blank for unlimited.');
        }
    }

    $expiryDate = trim((string)($_POST['expiry_date'] ?? ''));
    $dt = DateTime::createFromFormat('Y-m-d', $expiryDate);
    if (!$dt || $dt->format('Y-m-d') !== $expiryDate) {
        throw new RuntimeException('Please choose a valid expiry date.');
    }
    $expiresAt = $expiryDate . ' 23:59:59';

    $notes = trim((string)($_POST['notes'] ?? ''));
    $notes = $notes !== '' ? mb_substr($notes, 0, 255) : null;

    return [
        'data' => [
            'code'                => $code,
            'discount_percent'    => $discountPercent,
            'max_discount_amount' => $maxDiscount,
            'apply_all_plans'     => $applyAllPlans,
            'max_uses'            => $maxUses,
            'expires_at'          => $expiresAt,
            'notes'               => $notes,
        ],
        'plan_ids' => $planIds,
    ];
}

$r->get('/admin/coupons', $admin(function () {
    ensure_coupons_schema();
    $coupons = DB::all("SELECT c.*,
                               (SELECT COUNT(*) FROM coupon_redemptions cr WHERE cr.coupon_id = c.id) AS used_count,
                               (SELECT COALESCE(SUM(cr.discount_amount), 0) FROM coupon_redemptions cr WHERE cr.coupon_id = c.id) AS total_discount,
                               (SELECT GROUP_CONCAT(pk.name ORDER BY pk.display_order, pk.id SEPARATOR ', ')
                                  FROM coupon_packages cp
                                  JOIN packages pk ON pk.id = cp.package_id
                                 WHERE cp.coupon_id = c.id) AS plan_names
                          FROM coupons c
                         ORDER BY FIELD(c.status, 'active', 'cancelled'), c.expires_at DESC, c.id DESC");
    $stats = [
        'active'         => (int)   DB::val("SELECT COUNT(*) FROM coupons WHERE status = 'active' AND expires_at >= NOW()"),
        'expired'        => (int)   DB::val("SELECT COUNT(*) FROM coupons WHERE status = 'active' AND expires_at < NOW()"),
        'cancelled'      => (int)   DB::val("SELECT COUNT(*) FROM coupons WHERE status = 'cancelled'"),
        'redemptions'    => (int)   DB::val("SELECT COUNT(*) FROM coupon_redemptions"),
        'discount_total' => (float) DB::val("SELECT COALESCE(SUM(discount_amount), 0) FROM coupon_redemptions"),
    ];
    $recentRedemptions = DB::all("SELECT cr.*, c.code AS coupon_code, u.name AS user_name, u.email AS user_email, pk.name AS package_name
                                    FROM coupon_redemptions cr
                                    JOIN coupons c ON c.id = cr.coupon_id
                                    JOIN users u ON u.id = cr.user_id
                               LEFT JOIN packages pk ON pk.id = cr.package_id
                                   ORDER BY cr.redeemed_at DESC
                                   LIMIT 20");
    view('admin/coupons_index', compact('coupons', 'stats', 'recentRedemptions'), 'admin');
}));

$r->get('/admin/coupons/new', $admin(function () {
    ensure_coupons_schema();
    $plans = admin_coupon_paid_plans();
    view('admin/coupons_form', ['coupon' => null, 'plans' => $plans, 'selectedPlanIds' => []], 'admin');
}));

$r->post('/admin/coupons', $admin(function () {
    ensure_coupons_schema();
    try {
        $parsed = admin_parse_coupon_input();
        $pdo = DB::pdo();
        $pdo->beginTransaction();
        $data = $parsed['data'] + [
            'status'     => 'active',
            'created_by' => Auth::id(),
        ];
        $couponId = DB::insert('coupons', $data);
        foreach ($parsed['plan_ids'] as $pid) {
            DB::insert('coupon_packages', ['coupon_id' => $couponId, 'package_id' => $pid]);
        }
        $pdo->commit();
        try {
            DB::insert('audit_log', [
                'actor_id'    => Auth::id(),
                'action'      => 'coupon.create',
                'target_type' => 'coupon',
                'target_id'   => $couponId,
                'meta'        => json_encode(['code' => $data['code'], 'discount_percent' => $data['discount_percent']]),
                'ip'          => $_SERVER['REMOTE_ADDR'] ?? null,
            ]);
        } catch (Throwable $e) {}
        flash('success', 'Coupon "' . $data['code'] . '" created (' . $data['discount_percent'] . '% OFF).');
        redirect('/admin/coupons');
    } catch (Throwable $e) {
        if (DB::pdo()->inTransaction()) DB::pdo()->rollBack();
        flash('error', $e->getMessage());
        redirect('/admin/coupons/new');
    }
}));

$r->get('/admin/coupons/{id}/edit', $admin(function ($a) {
    ensure_coupons_schema();
    $id = (int)$a['id'];
    $coupon = DB::one('SELECT c.*, (SELECT COUNT(*) FROM coupon_redemptions cr WHERE cr.coupon_id = c.id) AS used_count FROM coupons c WHERE c.id = ?', [$id]);
    if (!$coupon) {
        flash('error', 'Coupon not found.');
        redirect('/admin/coupons');
    }
    $plans = admin_coupon_paid_plans();
    $selectedPlanIds = coupon_package_ids($id);
    view('admin/coupons_form', compact('coupon', 'plans', 'selectedPlanIds'), 'admin');
}));

$r->post('/admin/coupons/{id}', $admin(function ($a) {
    ensure_coupons_schema();
    $id = (int)$a['id'];
    $coupon = DB::one('SELECT c.*, (SELECT COUNT(*) FROM coupon_redemptions cr WHERE cr.coupon_id = c.id) AS used_count FROM coupons c WHERE c.id = ?', [$id]);
    if (!$coupon) {
        flash('error', 'Coupon not found.');
        redirect('/admin/coupons');
    }
    try {
        $parsed = admin_parse_coupon_input($coupon);
        $pdo = DB::pdo();
        $pdo->beginTransaction();
        DB::update('coupons', $parsed['data'], ['id' => $id]);
        DB::q('DELETE FROM coupon_packages WHERE coupon_id = ?', [$id]);
        foreach ($parsed['plan_ids'] as $pid) {
            DB::insert('coupon_packages', ['coupon_id' => $id, 'package_id' => $pid]);
        }
        $pdo->commit();
        flash('success', 'Coupon "' . $parsed['data']['code'] . '" updated.');
        redirect('/admin/coupons');
    } catch (Throwable $e) {
        if (DB::pdo()->inTransaction()) DB::pdo()->rollBack();
        flash('error', $e->getMessage());
        redirect('/admin/coupons/' . $id . '/edit');
    }
}));

$r->post('/admin/coupons/{id}/cancel', $admin(function ($a) {
    ensure_coupons_schema();
    $id = (int)$a['id'];
    $coupon = DB::one('SELECT * FROM coupons WHERE id = ?', [$id]);
    if (!$coupon) {
        flash('error', 'Coupon not found.');
        redirect('/admin/coupons');
    }
    DB::update('coupons', [
        'status'       => 'cancelled',
        'cancelled_by' => Auth::id(),
        'cancelled_at' => date('Y-m-d H:i:s'),
    ], ['id' => $id]);
    try {
        DB::insert('audit_log', [
            'actor_id'    => Auth::id(),
            'action'      => 'coupon.cancel',
            'target_type' => 'coupon',
            'target_id'   => $id,
            'meta'        => json_encode(['code' => $coupon['code']]),
            'ip'          => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {}
    flash('success', 'Coupon "' . $coupon['code'] . '" has been cancelled.');
    redirect('/admin/coupons');
}));

$r->post('/admin/coupons/{id}/delete', $admin(function ($a) {
    ensure_coupons_schema();
    $id = (int)$a['id'];
    $coupon = DB::one('SELECT * FROM coupons WHERE id = ?', [$id]);
    if (!$coupon) {
        flash('error', 'Coupon not found.');
        redirect('/admin/coupons');
    }
    $used = (int)DB::val('SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id = ?', [$id]);
    if ($used > 0) {
        flash('error', 'This coupon has already been redeemed by members. Cancel it instead so receipt history stays intact.');
        redirect('/admin/coupons');
    }
    DB::q('DELETE FROM coupons WHERE id = ?', [$id]);
    flash('success', 'Unused coupon "' . $coupon['code'] . '" deleted.');
    redirect('/admin/coupons');
}));
