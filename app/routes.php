<?php
// Public + member routes (admin routes live in admin_routes.php).
/** @var Router $r */

// ------------------- GOOGLE VERIFICATION -------------------
$r->get('/google81d45da2403fa41d.html', function () {
    header('Content-Type: text/html; charset=utf-8');
    echo "google-site-verification: google81d45da2403fa41d.html\n";
    exit;
});

// ------------------- UPLOADS / AVATARS STREAMING & FALLBACK -------------------
$r->get('/uploads/avatars/{file}', function ($a) {
    $filename = basename($a['file']);
    $full = __DIR__ . '/../public/uploads/avatars/' . $filename;
    if (file_exists($full) && is_file($full)) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $mime = mime_content_type($full) ?: 'image/jpeg';
        header('Content-Type: ' . $mime);
        header('Cache-Control: public, max-age=2592000');
        readfile($full);
        exit;
    }
    // Graceful inline SVG fallback if image is missing on disk (zero external redirect/latency)
    $viewerId = Auth::check() ? Auth::id() : null;
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $parts = explode('_', $filename, 2);
    $userName = 'Seeker';
    if (!empty($parts[0]) && is_numeric($parts[0])) {
        $uid = (int)$parts[0];
        $row = DB::one('SELECT u.id, u.name, p.hide_last_name FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ?', [$uid]);
        if ($row) {
            $userName = display_member_name($row, $viewerId, $uid);
        }
    }
    header('Content-Type: image/svg+xml; charset=UTF-8');
    header('Cache-Control: public, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    echo initials_svg_markup($userName);
    exit;
});

// Authenticated streaming endpoint for private/protected member photos
$r->get('/media/photo/{id}', function ($a) {
    $viewerId = Auth::check() ? Auth::id() : null;
    $isAdmin  = Auth::isAdmin();
    // Release PHP session lock immediately so parallel avatar requests never block navigation
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $photo = DB::one('SELECT * FROM photos WHERE id = ?', [(int)$a['id']]);
    if (!$photo) {
        http_response_code(404);
        exit;
    }
    if (!$isAdmin && !can_view_photo_row($photo, $viewerId)) {
        http_response_code(403);
        exit;
    }
    if (!$isAdmin && ($viewerId === null || $viewerId !== (int)$photo['user_id'])) {
        $mediaViewerPlan = $viewerId ? current_plan($viewerId) : free_plan();
        if (!photo_allowed_for_plan($photo, $viewerId, $mediaViewerPlan)) {
            http_response_code(403);
            exit;
        }
    }

    $rel = ltrim((string)$photo['path'], '/');
    if (str_starts_with($rel, 'uploads/')) {
        $rel = substr($rel, 8);
    }
    if (($_GET['size'] ?? '') === 'thumb') {
        $thumbRel = ensure_photo_thumb($rel, true);
        if ($thumbRel) {
            $rel = $thumbRel;
        }
    }
    $uploadsRoot = realpath(__DIR__ . '/../public/uploads');
    $full = $uploadsRoot ? realpath($uploadsRoot . '/' . $rel) : false;
    if (!$full || !$uploadsRoot || !str_starts_with($full, $uploadsRoot) || !is_file($full)) {
        http_response_code(404);
        exit;
    }

    $mtime = @filemtime($full) ?: 0;
    $size  = @filesize($full) ?: 0;
    $etag  = '"' . md5($full . '|' . $mtime . '|' . $size) . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: private, max-age=300');
    header('X-Content-Type-Options: nosniff');
    if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }

    $mime = mime_content_type($full) ?: 'image/jpeg';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $size);
    readfile($full);
    exit;
});

// ------------------- HOME -------------------
$r->get('/', function () {
    if (Auth::check() && is_native_app()) {
        redirect(Auth::isAdmin() ? '/admin' : '/browse');
    }
    $priorityJoin = profile_priority_join_sql();
    $prioritySelect = profile_priority_select_sql();
    $homeViewerId = Auth::check() ? Auth::id() : null;
    $homeWhere = ["u.role = 'member'", "u.status = 'active'", "p.profile_complete = 1"];
    if ($homeViewerId !== null) {
        $homeWhere[] = "COALESCE(p.visibility, 'members') IN ('public', 'members')";
        $blocked = blocked_user_ids($homeViewerId);
        if ($blocked) {
            $homeWhere[] = 'u.id NOT IN (' . implode(',', array_map('intval', $blocked)) . ')';
        }
    } else {
        $homeWhere[] = "COALESCE(p.visibility, 'members') = 'public'";
    }
    $featured = DB::all("SELECT u.*, p.gender, p.dob, p.city, p.state, p.country, p.profession, p.about_me, p.education, p.height_cm, p.verified_tier,
                                p.visibility, p.photo_privacy, p.hide_last_name, s.spiritual_path,
                                {$prioritySelect}
                          FROM users u
                          JOIN profiles p ON p.user_id = u.id
                     LEFT JOIN spiritual_details s ON s.user_id = u.id
                     {$priorityJoin}
                         WHERE " . implode(' AND ', $homeWhere) . "
                      ORDER BY " . profile_priority_order_sql('u.created_at DESC') . " LIMIT 6");
    preload_member_card_data($featured, $homeViewerId);
    $stories  = DB::all("SELECT * FROM happy_stories ORDER BY is_featured DESC, id DESC LIMIT 3");
    $packages = all_active_packages();
    try {
        $posts = DB::all("SELECT * FROM blog_posts WHERE published = 1 ORDER BY published_at DESC LIMIT 3");
    } catch (Throwable $e) {
        $posts = [];
    }
    view('home', compact('featured','stories','packages','posts'));
});

// ------------------- CMS PAGES -------------------
$r->get('/page/{slug}', function ($a) {
    $page = DB::one('SELECT * FROM pages WHERE slug = ? AND published = 1', [$a['slug']]);
    if (!$page) {
        if ($a['slug'] === 'child-safety' || $a['slug'] === 'safety-standards' || $a['slug'] === 'csae-policy') {
            view('child_safety');
            return;
        }
        http_response_code(404); view('errors/404'); return;
    }
    view('page', ['page' => $page]);
});

$r->get('/child-safety',     function () { header('Location: /page/child-safety', true, 301); exit; });
$r->get('/safety-standards', function () { header('Location: /page/child-safety', true, 301); exit; });
$r->get('/about',          function () { $page = DB::one("SELECT * FROM pages WHERE slug IN ('about', 'about-us') AND published=1 ORDER BY slug='about' DESC, id DESC LIMIT 1"); if (!$page) { http_response_code(404); view('errors/404'); return; } view('page', ['page' => $page]); });
$r->get('/privacy',        function () { $page = DB::one("SELECT * FROM pages WHERE slug='privacy' AND published=1"); if (!$page) { http_response_code(404); view('errors/404'); return; } view('page', ['page' => $page]); });
$r->get('/terms',          function () { $page = DB::one("SELECT * FROM pages WHERE slug='terms' AND published=1"); if (!$page) { http_response_code(404); view('errors/404'); return; } view('page', ['page' => $page]); });
// Legacy shortcuts — kept alive as 301 redirects so old bookmarks and outbound
// links still land on the canonical /page/{slug} version the admin now edits.
$r->get('/refund-policy',  function () { header('Location: /page/refund-policy', true, 301); exit; });
$r->get('/cookies',        function () { header('Location: /page/cookie-policy', true, 301); exit; });
// Handle old URL variants people may have shared or that other views mistakenly linked to.
$r->get('/page/privacy-policy',      function () { header('Location: /page/privacy',       true, 301); exit; });
$r->get('/page/terms-and-condition', function () { header('Location: /page/terms',         true, 301); exit; });
$r->get('/page/cookies',             function () { header('Location: /page/cookie-policy', true, 301); exit; });

// ------------------- PAYMENT DETAILS (public) -------------------
$r->get('/payment-details', function () {
    $details = [
        'payee_name'      => setting('payment_payee_name', ''),
        'upi_id'          => setting('payment_upi_id', ''),
        'upi_qr_url'      => setting('payment_upi_qr_url', ''),
        'bank_name'       => setting('payment_bank_name', ''),
        'account_name'    => setting('payment_account_name', ''),
        'account_number'  => setting('payment_account_number', ''),
        'ifsc'            => setting('payment_ifsc', ''),
        'branch'          => setting('payment_branch', ''),
        'contact_phone'   => setting('payment_contact_phone', ''),
        'contact_email'   => setting('payment_contact_email', ''),
        'instructions'    => setting('payment_instructions', ''),
    ];
    view('payment_details', ['details' => $details]);
});

// ------------------- CONTACT -------------------
$r->get('/contact', function () { view('contact'); });

$r->post('/contact', function () {
    $data = [
        'name'    => trim($_POST['name']    ?? ''),
        'email'   => trim($_POST['email']   ?? ''),
        'phone'   => trim($_POST['phone']   ?? ''),
        'subject' => trim($_POST['subject'] ?? ''),
        'message' => trim($_POST['message'] ?? ''),
    ];
    if (!$data['name'] || !filter_var($data['email'], FILTER_VALIDATE_EMAIL) || !$data['message']) {
        flash('error', 'Please fill name, valid email, and message.');
        redirect('/contact');
    }
    DB::insert('contact_messages', $data);
    flash('success', 'Thank you — we received your message and will write back soon.');
    redirect('/contact');
});

// ------------------- BLOG -------------------
$r->get('/blog', function () {
    try {
        $posts = DB::all('SELECT * FROM blog_posts WHERE published = 1 ORDER BY published_at DESC');
    } catch (Throwable $e) {
        $posts = [];
    }
    view('blog/index', ['posts' => $posts]);
});

$r->get('/blog/{slug}', function ($a) {
    try {
        $post = DB::one('SELECT * FROM blog_posts WHERE slug = ? AND published = 1', [$a['slug']]);
        if (!$post) { http_response_code(404); view('errors/404'); return; }
        $more = DB::all('SELECT * FROM blog_posts WHERE published = 1 AND id != ? ORDER BY published_at DESC LIMIT 3', [$post['id']]);
        view('blog/show', ['post' => $post, 'more' => $more]);
    } catch (Throwable $e) {
        http_response_code(404); view('errors/404'); return;
    }
});

// ------------------- PACKAGES -------------------
$r->get('/packages', function () {
    $packages = all_active_packages();
    $youpi_enabled = setting('youpi_enabled', '1') === '1';
    $rzp_enabled = (setting('razorpay_enabled') === '1'
                && setting('razorpay_key_id') !== ''
                && setting('razorpay_key_secret') !== '');
    $online_enabled = $youpi_enabled || $rzp_enabled;
    $me = Auth::check() ? membership_summary(Auth::id()) : null;
    view('packages/index', ['packages' => $packages, 'rzp_enabled' => $online_enabled, 'me' => $me]);
});

// ------------------- ADD-ONS -------------------
$r->get('/addons', function () {
    $addons = DB::all('SELECT * FROM addons WHERE is_active = 1 ORDER BY display_order, id');
    $youpi_enabled = setting('youpi_enabled', '1') === '1';
    $rzp_enabled = (setting('razorpay_enabled') === '1'
                && setting('razorpay_key_id') !== ''
                && setting('razorpay_key_secret') !== '');
    $online_enabled = $youpi_enabled || $rzp_enabled;
    view('addons/index', ['addons' => $addons, 'rzp_enabled' => $online_enabled]);
});

// ------------------- VERIFICATION -------------------
$r->get('/verification', function () {
    $identity = (int) setting('verify_identity_price', '0');
    $selfie   = (int) setting('verify_selfie_price', '0');
    $me = null; $existing = null;
    if (Auth::check()) {
        $me = membership_summary(Auth::id());
        $existing = DB::one("SELECT * FROM verification_requests WHERE user_id = ? ORDER BY id DESC LIMIT 1", [Auth::id()]);
        // If an existing request was stuck in pending_payment, upgrade to pending_upload
        if ($existing && $existing['status'] === 'pending_payment' && $identity === 0 && $selfie === 0) {
            DB::update('verification_requests', ['status' => 'pending_upload', 'amount' => 0], ['id' => $existing['id']]);
            $existing['status'] = 'pending_upload';
            $existing['amount'] = 0;
        }
    }
    view('verification/index', ['identity_price' => $identity, 'selfie_price' => $selfie, 'me' => $me, 'existing' => $existing]);
});

$r->post('/verification/start', function () {
    Auth::require();
    $uid = Auth::id();

    $tier = ($_POST['tier'] ?? '') === 'selfie' ? 'selfie' : 'identity';
    $amount = $tier === 'selfie'
        ? (int) setting('verify_selfie_price', '0')
        : (int) setting('verify_identity_price', '0');

    // One request in flight at a time; approved members don't need to submit again
    // unless they're upgrading identity -> selfie.
    $open = DB::one("SELECT * FROM verification_requests
                      WHERE user_id = ? AND status IN ('pending_payment','pending_upload','pending_review')
                      ORDER BY id DESC LIMIT 1", [$uid]);
    if ($open) {
        if ($open['status'] === 'pending_payment') {
            if ($amount === 0) {
                DB::update('verification_requests', ['status' => 'pending_upload', 'amount' => 0], ['id' => $open['id']]);
                flash('success', 'Verification is free — please submit your documents below.');
                redirect('/verification');
            }
            redirect('/checkout/verification/' . (int)$open['id']);
        }
        flash('error', 'You already have a verification request in progress.');
        redirect('/verification');
    }

    $current = DB::val('SELECT verified_tier FROM profiles WHERE user_id = ?', [$uid]) ?: 'none';
    if ($current === 'selfie' || $current === $tier) {
        flash('success', 'Your profile is already ' . $current . ' verified.');
        redirect('/verification');
    }

    $vid = DB::insert('verification_requests', [
        'user_id' => $uid,
        'tier'    => $tier,
        'amount'  => $amount,
        'status'  => $amount > 0 ? 'pending_payment' : 'pending_upload',
    ]);
    if ($amount > 0) {
        redirect('/checkout/verification/' . (int)$vid);
    }
    flash('success', 'Verification started — please submit your documents below.');
    redirect('/verification');
});

// Document submission — govt ID (+ live selfie photo/video for the selfie tier).
// Allowed while awaiting upload, and again after a rejection (resubmission).
$r->post('/verification/{id}/documents', function ($a) {
    Auth::require();
    $uid = Auth::id();
    $req = DB::one('SELECT * FROM verification_requests WHERE id = ? AND user_id = ?', [(int)$a['id'], $uid]);
    if (!$req || !in_array($req['status'], ['pending_upload', 'rejected'], true)) {
        flash('error', 'This verification request is not open for document submission.');
        redirect('/verification');
    }

    $cfg = $GLOBALS['CFG']['uploads'];
    $dir = $cfg['verify_dir'] . '/' . $uid;

    $idDocTypes = ['aadhaar','pan','passport','driving_licence','voter_id'];
    $idDocType = in_array($_POST['id_doc_type'] ?? '', $idDocTypes, true) ? $_POST['id_doc_type'] : null;
    if (!$idDocType) { flash('error', 'Please select which government ID you are submitting.'); redirect('/verification'); }

    if (empty($_FILES['id_doc']['name']) || $_FILES['id_doc']['error'] !== UPLOAD_ERR_OK) {
        flash('error', 'Please attach a clear photo or PDF of your government ID.');
        redirect('/verification');
    }
    $idPath = store_verification_upload($_FILES['id_doc'], $dir, 'id',
        ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'],
        (int)$cfg['max_bytes']);
    if (!$idPath) { flash('error', 'Government ID must be a JPG, PNG, WEBP or PDF under 4MB.'); redirect('/verification'); }

    $selfiePath = null; $selfieIsVideo = 0;
    if ($req['tier'] === 'selfie') {
        if (empty($_FILES['selfie']['name']) || $_FILES['selfie']['error'] !== UPLOAD_ERR_OK) {
            flash('error', 'Please capture a live selfie photo or short video.');
            redirect('/verification');
        }
        $selfiePath = store_verification_upload($_FILES['selfie'], $dir, 'selfie',
            ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'video/webm' => 'webm', 'video/mp4' => 'mp4'],
            (int)$cfg['verify_video_max_bytes']);
        if (!$selfiePath) { flash('error', 'Selfie must be a JPG/PNG/WEBP photo or a WEBM/MP4 clip under 15MB.'); redirect('/verification'); }
        $selfieIsVideo = (int) (bool) preg_match('/\.(webm|mp4)$/', $selfiePath);
    }

    // Replace any previous submission's files (resubmission after rejection).
    foreach (['id_doc_path' => $idPath, 'selfie_path' => $selfiePath] as $col => $new) {
        if ($new && !empty($req[$col]) && $req[$col] !== $new) {
            @unlink($cfg['verify_dir'] . '/' . $req[$col]);
        }
    }

    DB::update('verification_requests', [
        'id_doc_type'     => $idDocType,
        'id_doc_path'     => $idPath,
        'selfie_path'     => $selfiePath,
        'selfie_is_video' => $selfieIsVideo,
        'status'          => 'pending_review',
        'reject_reason'   => null,
        'submitted_at'    => date('Y-m-d H:i:s'),
    ], ['id' => $req['id']]);

    flash('success', 'Documents submitted. Our team will review them within 24–48 hours.');
    redirect('/verification');
});

// Stream a verification document to its owner (admins use /admin/verification/{id}/media/{kind}).
// Documents live outside public/ so this authenticated route is the only way in.
$r->get('/verification/{id}/media/{kind}', function ($a) {
    Auth::require();
    $req = DB::one('SELECT * FROM verification_requests WHERE id = ? AND user_id = ?', [(int)$a['id'], Auth::id()]);
    stream_verification_media($req, $a['kind']);
});

// ------------------- BOOST (consume plan boost) -------------------
$r->post('/boost', function () {
    Auth::require();
    if (!consume_plan_boost(Auth::id())) {
        flash('error', 'You have no plan boosts left this month. Upgrade or buy the Profile Boost add-on.');
        redirect('/addons');
    }
    flash('success', 'Profile boosted for 7 days — you will appear higher in search results.');
    redirect('/dashboard');
});

// ------------------- UNLOCK CONTACT -------------------
$r->post('/member/{id}/unlock-contact', function ($a) {
    Auth::require();
    $me = Auth::id();
    $targetId = (int) $a['id'];
    if ($me === $targetId) redirect('/member/' . $targetId);

    if (is_blocked_between($me, $targetId)) {
        flash('error', 'This profile is not available.');
        redirect('/browse');
    }

    $target = active_member_profile($targetId);
    if (!$target) {
        flash('error', 'This profile is not available.');
        redirect('/browse');
    }

    $interest = interest_between($me, $targetId);
    if (($target['visibility'] ?? 'members') === 'hidden' && !$interest) {
        flash('error', 'This profile is currently hidden by the member.');
        redirect('/browse');
    }

    $contactPerm = can_unlock_member_contact($me, $target, $interest);
    if (!$contactPerm['allowed']) {
        flash('error', $contactPerm['reason']);
        redirect('/member/' . $targetId);
    }

    $plan = current_plan($me);
    if (!plan_can($plan, 'view_contacts')) {
        flash('error', 'Contact details are a premium feature. Upgrade to unlock.');
        redirect('/packages');
    }
    // Already unlocked? just bounce back.
    $sub = current_subscription($me);
    $already = contact_unlocked($me, $targetId);
    if (!$already) {
        $left = contacts_left($me, $plan, $sub);
        if ($left !== null && $left <= 0) {
            flash('error', 'You have reached your contact unlock limit. Upgrade your plan to view more contact details.');
            redirect('/packages');
        }
        DB::insert('contact_views', [
            'viewer_user_id' => $me,
            'viewed_user_id' => $targetId,
            'subscription_id'=> $sub['id'] ?? null,
        ]);
    }
    redirect('/member/' . $targetId);
});

// ------------------- BLOCK / UNBLOCK MEMBER -------------------
$r->post('/member/{id}/block', function ($a) {
    Auth::require();
    $me = Auth::id();
    $targetId = (int) $a['id'];
    if ($targetId <= 0 || $targetId === $me) {
        redirect('/browse');
    }
    $target = DB::one("SELECT id FROM users WHERE id = ? AND role = 'member'", [$targetId]);
    if (!$target) {
        redirect('/browse');
    }
    try {
        DB::q('INSERT IGNORE INTO blocked_users (user_id, blocked_user_id) VALUES (?, ?)', [$me, $targetId]);
        DB::q('DELETE FROM shortlists WHERE (user_id = ? AND target_user_id = ?) OR (user_id = ? AND target_user_id = ?)',
            [$me, $targetId, $targetId, $me]);
        clear_blocked_cache($me, $targetId);
    } catch (Throwable $e) {}
    flash('success', 'Member blocked. They can no longer view your profile or contact you.');
    redirect('/browse');
});

$r->post('/member/{id}/unblock', function ($a) {
    Auth::require();
    $me = Auth::id();
    $targetId = (int) $a['id'];
    try {
        DB::q('DELETE FROM blocked_users WHERE user_id = ? AND blocked_user_id = ?', [$me, $targetId]);
        clear_blocked_cache($me, $targetId);
    } catch (Throwable $e) {}
    flash('success', 'Member unblocked.');
    redirect('/settings#blocked');
});

// ------------------- CHECKOUT (Razorpay & YouPI) -------------------
$r->get('/checkout/pending', function () {
    Auth::require();
    $pid = (int)($_GET['p'] ?? 0);
    $pmt = DB::one('SELECT p.*, pk.name AS package_name, pk.price AS package_price 
                    FROM payments p 
                    LEFT JOIN packages pk ON pk.id = p.package_id 
                    WHERE p.id = ? AND p.user_id = ?', [$pid, Auth::id()]);
    if (!$pmt) {
        redirect('/dashboard');
        return;
    }
    if ($pmt['status'] === 'paid') {
        redirect('/checkout/success?p=' . $pmt['id']);
        return;
    }
    view('checkout/pending', ['payment' => $pmt, 'user' => Auth::user()], null);
});

// One entrypoint per purchase kind so notes/receipts stay honest.
$r->get('/checkout/{id}', function ($a) { checkout_start('package', (int)$a['id']); });
$r->get('/checkout/addon/{id}', function ($a) { checkout_start('addon', (int)$a['id']); });
$r->get('/checkout/verification/{id}', function ($a) { checkout_start('verification', (int)$a['id']); });

$r->post('/checkout/coupon', function () {
    Auth::require();
    ensure_coupons_schema();
    $packageId = (int)($_POST['package_id'] ?? 0);
    $action = ($_POST['action'] ?? 'apply') === 'remove' ? 'remove' : 'apply';

    $pkg = DB::one('SELECT * FROM packages WHERE id = ? AND is_active = 1', [$packageId]);
    if (!$pkg || (float)$pkg['price'] <= 0) {
        flash('error', 'Selected plan is unavailable.');
        redirect('/packages');
    }

    if ($action === 'remove') {
        unset($_SESSION['checkout_coupons'][$packageId]);
        flash('info', 'Coupon removed.');
        redirect('/checkout/' . $packageId);
    }

    $code = normalize_coupon_code($_POST['coupon_code'] ?? '');
    $res = validate_coupon_for_package($code, $pkg, Auth::id());
    if (!$res['ok']) {
        flash('error', $res['error']);
        redirect('/checkout/' . $packageId);
    }

    $_SESSION['checkout_coupons'][$packageId] = $res['coupon']['code'];
    $disc  = (float)$res['pricing']['discount_amount'];
    $final = (float)$res['pricing']['final_amount'];
    if ($final <= 0) {
        flash('success', 'Coupon ' . $res['coupon']['code'] . ' applied! 100% discount — your plan is ₹0.');
    } else {
        flash('success', 'Coupon ' . $res['coupon']['code'] . ' applied! You save ₹' . number_format($disc, 0) . '.');
    }
    redirect('/checkout/' . $packageId);
});

$r->post('/checkout/redeem-free', function () {
    Auth::require();
    ensure_coupons_schema();
    $packageId = (int)($_POST['package_id'] ?? 0);
    $code = normalize_coupon_code($_POST['coupon_code'] ?? ($_SESSION['checkout_coupons'][$packageId] ?? ''));

    $pkg = DB::one('SELECT * FROM packages WHERE id = ? AND is_active = 1', [$packageId]);
    if (!$pkg || (float)$pkg['price'] <= 0) {
        flash('error', 'Selected plan is unavailable.');
        redirect('/packages');
    }

    $res = validate_coupon_for_package($code, $pkg, Auth::id());
    if (!$res['ok']) {
        unset($_SESSION['checkout_coupons'][$packageId]);
        flash('error', $res['error']);
        redirect('/checkout/' . $packageId);
    }

    if ((float)$res['pricing']['final_amount'] > 0) {
        flash('error', 'This coupon requires completing payment for the remaining balance.');
        redirect('/checkout/' . $packageId);
    }

    $pdo = DB::pdo();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM coupons WHERE id = ? FOR UPDATE');
        $stmt->execute([(int)$res['coupon']['id']]);
        $lockedCoupon = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$lockedCoupon || ($lockedCoupon['status'] ?? '') !== 'active' || strtotime((string)$lockedCoupon['expires_at']) < time()) {
            throw new RuntimeException('This coupon is no longer active.');
        }
        if ($lockedCoupon['max_uses'] !== null && (int)$lockedCoupon['max_uses'] > 0) {
            $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id = ?');
            $cntStmt->execute([(int)$lockedCoupon['id']]);
            if ((int)$cntStmt->fetchColumn() >= (int)$lockedCoupon['max_uses']) {
                throw new RuntimeException('This coupon has reached its maximum usage limit.');
            }
        }

        $originalAmount = (float)$res['pricing']['original_amount'];
        $discountAmount = (float)$res['pricing']['discount_amount'];
        $orderRef = 'CPN_' . Auth::id() . '_' . time();
        $txnRef   = 'COUPON_' . $lockedCoupon['code'] . '_' . Auth::id();

        $redempStmt = $pdo->prepare(
            'INSERT INTO coupon_redemptions (coupon_id, user_id, payment_id, package_id, original_amount, discount_amount, final_amount, redeemed_at) VALUES (?, ?, NULL, ?, ?, ?, 0, ?)'
        );
        $redempStmt->execute([
            (int)$lockedCoupon['id'],
            Auth::id(),
            $packageId,
            $originalAmount,
            $discountAmount,
            date('Y-m-d H:i:s'),
        ]);
        $redempId = (int)$pdo->lastInsertId();

        DB::q(
            "DELETE FROM payments WHERE user_id = ? AND purchase_type = 'package' AND package_id = ? AND status = 'created' AND (gateway_payment_id IS NULL OR gateway_payment_id = '')",
            [Auth::id(), $packageId]
        );

        $paymentId = DB::insert('payments', [
            'user_id'            => Auth::id(),
            'package_id'         => $packageId,
            'purchase_type'      => 'package',
            'item_id'            => $packageId,
            'gateway'            => 'coupon',
            'gateway_order_id'   => $orderRef,
            'gateway_payment_id' => $txnRef,
            'amount'             => 0,
            'original_amount'    => $originalAmount,
            'discount_amount'    => $discountAmount,
            'coupon_id'          => (int)$lockedCoupon['id'],
            'coupon_code'        => $lockedCoupon['code'],
            'currency'           => 'INR',
            'status'             => 'paid',
            'notes'              => json_encode([
                'user_id' => (string)Auth::id(),
                'kind'    => 'package',
                'item_id' => (string)$packageId,
                'coupon'  => $lockedCoupon['code'],
            ]),
        ]);

        DB::update('coupon_redemptions', ['payment_id' => $paymentId], ['id' => $redempId]);

        $subId = activate_membership(Auth::id(), $pkg, $txnRef, 0.0, $paymentId);
        DB::update('payments', ['subscription_id' => $subId], ['id' => $paymentId]);

        $pdo->commit();
        clear_user_membership_cache(Auth::id());
        unset($_SESSION['checkout_coupons'][$packageId]);
        redirect('/checkout/success?p=' . $paymentId);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        unset($_SESSION['checkout_coupons'][$packageId]);
        $msg = (str_contains($e->getMessage(), 'Duplicate') || str_contains($e->getMessage(), '1062'))
            ? 'You have already used this coupon code.'
            : $e->getMessage();
        flash('error', $msg ?: 'Could not redeem coupon. Please try again.');
        redirect('/checkout/' . $packageId);
    }
});

$r->post('/checkout/razorpay-order', function () {
    Auth::require();
    ensure_coupons_schema();
    $packageId = (int)($_POST['package_id'] ?? 0);
    $pkg = DB::one('SELECT * FROM packages WHERE id = ? AND is_active = 1', [$packageId]);
    if (!$pkg || (float)$pkg['price'] <= 0) {
        flash('error', 'Selected plan is unavailable.');
        redirect('/packages');
    }

    $originalAmount = round((float)$pkg['price'], 2);
    $amount         = $originalAmount;
    $discountAmount = 0.0;
    $coupon         = null;

    $sessionCode = normalize_coupon_code($_SESSION['checkout_coupons'][$packageId] ?? ($_POST['coupon_code'] ?? ''));
    if ($sessionCode !== '') {
        $res = validate_coupon_for_package($sessionCode, $pkg, Auth::id());
        if (!$res['ok']) {
            unset($_SESSION['checkout_coupons'][$packageId]);
            flash('error', $res['error']);
            redirect('/checkout/' . $packageId);
        }
        $coupon         = $res['coupon'];
        $originalAmount = (float)$res['pricing']['original_amount'];
        $discountAmount = (float)$res['pricing']['discount_amount'];
        $amount         = (float)$res['pricing']['final_amount'];
    }

    if ($amount <= 0) {
        redirect('/checkout/' . $packageId);
    }

    $notes = [
        'user_id' => (string)Auth::id(),
        'kind'    => 'package',
        'item_id' => (string)$packageId,
    ];
    if ($coupon) {
        $notes['coupon'] = $coupon['code'];
    }

    launch_razorpay_order('package', $pkg, $pkg['name'], $amount, $originalAmount, $discountAmount, $coupon, $notes);
});

function launch_razorpay_order(
    string $kind,
    array $item,
    string $label,
    float $amount,
    float $originalAmount,
    float $discountAmount,
    ?array $coupon,
    array $notes
): void {
    $enabled = setting('razorpay_enabled') === '1';
    $keyId   = setting('razorpay_key_id');
    $secret  = setting('razorpay_key_secret');
    if (!$enabled || !$keyId || !$secret) {
        flash('error', 'Online payment is currently unavailable. Please use UPI/bank details on /payment-details.');
        redirect('/payment-details');
    }

    $amountPaise = (int) round($amount * 100);
    $receipt = 'spm_' . Auth::id() . '_' . time();
    $payload = [
        'amount'   => $amountPaise,
        'currency' => 'INR',
        'receipt'  => $receipt,
        'notes'    => $notes,
    ];

    $ch = curl_init('https://api.razorpay.com/v1/orders');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_USERPWD        => $keyId . ':' . $secret,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 30,
    ]);
    $resp = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http !== 200 || !$resp) {
        flash('error', 'Could not start checkout. Please try again or use UPI/bank transfer.');
        redirect($kind === 'package' ? '/packages' : ($kind === 'addon' ? '/addons' : '/verification'));
    }
    $order = json_decode($resp, true);
    if (empty($order['id'])) {
        flash('error', 'Razorpay order creation failed. Please try again.');
        redirect($kind === 'package' ? '/packages' : ($kind === 'addon' ? '/addons' : '/verification'));
    }

    DB::insert('payments', [
        'user_id'          => Auth::id(),
        'package_id'       => $kind === 'package' ? (int)$item['id'] : null,
        'purchase_type'    => $kind,
        'item_id'          => (int)($item['id'] ?? 0),
        'gateway'          => 'razorpay',
        'gateway_order_id' => $order['id'],
        'amount'           => $amount,
        'original_amount'  => $originalAmount,
        'discount_amount'  => $discountAmount,
        'coupon_id'        => $coupon ? (int)$coupon['id'] : null,
        'coupon_code'      => $coupon ? $coupon['code'] : null,
        'currency'         => 'INR',
        'status'           => 'created',
        'notes'            => json_encode($payload['notes']),
    ]);

    view('checkout/razorpay', [
        'pkg'      => [
            'name'            => $label,
            'price'           => $amount,
            'original_price'  => $originalAmount,
            'discount_amount' => $discountAmount,
            'coupon_code'     => $coupon ? $coupon['code'] : null,
            'currency'        => 'INR',
            'duration_days'   => (int)($item['duration_days'] ?? 0),
            'tagline'         => $item['tagline'] ?? ($kind === 'verification' ? 'Independent trust verification' : ''),
        ],
        'order'    => $order,
        'key_id'   => $keyId,
        'user'     => Auth::user(),
    ], null);
}

function checkout_start(string $kind, int $itemId): void {
    Auth::require();
    ensure_coupons_schema();

    // Resolve the item + amount for this purchase kind.
    $item = null;
    $amount = 0.0;
    $originalAmount = 0.0;
    $discountAmount = 0.0;
    $coupon = null;
    $label = '';
    $notes = ['user_id' => (string) Auth::id(), 'kind' => $kind, 'item_id' => (string)$itemId];

    if ($kind === 'package') {
        $item = DB::one('SELECT * FROM packages WHERE id = ? AND is_active = 1', [$itemId]);
        if (!$item) { http_response_code(404); view('errors/404'); return; }
        if ((float)$item['price'] <= 0) {
            flash('success', 'You are already on the free plan.');
            redirect('/dashboard');
        }
        $originalAmount = round((float)$item['price'], 2);
        $amount = $originalAmount;
        $label = $item['name'];

        if (!empty($_GET['coupon'])) {
            $qCode = normalize_coupon_code((string)$_GET['coupon']);
            $res = validate_coupon_for_package($qCode, $item, Auth::id());
            if ($res['ok']) {
                $_SESSION['checkout_coupons'][$itemId] = $res['coupon']['code'];
            } else {
                flash('error', $res['error']);
            }
        }

        $sessionCode = normalize_coupon_code($_SESSION['checkout_coupons'][$itemId] ?? '');
        if ($sessionCode !== '') {
            $res = validate_coupon_for_package($sessionCode, $item, Auth::id());
            if ($res['ok']) {
                $coupon         = $res['coupon'];
                $originalAmount = (float)$res['pricing']['original_amount'];
                $discountAmount = (float)$res['pricing']['discount_amount'];
                $amount         = (float)$res['pricing']['final_amount'];
                $notes['coupon'] = $coupon['code'];
            } else {
                unset($_SESSION['checkout_coupons'][$itemId]);
                flash('error', $res['error']);
            }
        }
    } elseif ($kind === 'addon') {
        $item = DB::one('SELECT * FROM addons WHERE id = ? AND is_active = 1', [$itemId]);
        if (!$item) { http_response_code(404); view('errors/404'); return; }
        $amount = round((float)$item['price'], 2);
        $originalAmount = $amount;
        $label = $item['name'];
    } else { // verification
        $item = DB::one('SELECT * FROM verification_requests WHERE id = ? AND user_id = ?', [$itemId, Auth::id()]);
        if (!$item) { http_response_code(404); view('errors/404'); return; }
        if ((float)$item['amount'] <= 0 || $item['status'] !== 'pending_payment') {
            DB::update('verification_requests', ['status' => 'pending_upload', 'amount' => 0], ['id' => $item['id']]);
            flash('success', 'Verification is free — please submit your documents below.');
            redirect('/verification');
        }
        $amount = round((float)$item['amount'], 2);
        $originalAmount = $amount;
        $label = $item['tier'] === 'selfie' ? 'Selfie + Identity Verification' : 'Identity Verification';
    }

    // Prioritize YouPI UPI Gateway if enabled (default on)
    $youpiEnabled = setting('youpi_enabled', '1') === '1';
    if ($youpiEnabled) {
        $payment = null;
        if ($kind === 'package' && $amount <= 0) {
            DB::q(
                "DELETE FROM payments WHERE user_id = ? AND purchase_type = 'package' AND package_id = ? AND status = 'created' AND (gateway_payment_id IS NULL OR gateway_payment_id = '')",
                [Auth::id(), $itemId]
            );
        } else {
            if ($kind === 'package') {
                // Reuse the user's active un-submitted checkout payment so coupon changes keep YouPI QR and webhook amounts synced.
                $existingPmt = DB::one(
                    "SELECT * FROM payments
                      WHERE user_id = ? AND purchase_type = 'package' AND item_id = ? AND gateway = 'youpi'
                        AND status = 'created' AND (gateway_payment_id IS NULL OR gateway_payment_id = '')
                        AND created_at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE)
                      ORDER BY id DESC LIMIT 1",
                    [Auth::id(), (int)$item['id']]
                );
                if ($existingPmt) {
                    DB::update('payments', [
                        'amount'          => $amount,
                        'original_amount' => $originalAmount,
                        'discount_amount' => $discountAmount,
                        'coupon_id'       => $coupon ? (int)$coupon['id'] : null,
                        'coupon_code'     => $coupon ? $coupon['code'] : null,
                        'notes'           => json_encode($notes),
                    ], ['id' => $existingPmt['id']]);
                    $payment = DB::one('SELECT * FROM payments WHERE id = ?', [$existingPmt['id']]);
                }
            }
            if (!$payment) {
                $paymentId = DB::insert('payments', [
                    'user_id'          => Auth::id(),
                    'package_id'       => $kind === 'package' ? (int)$item['id'] : null,
                    'purchase_type'    => $kind,
                    'item_id'          => (int)($item['id'] ?? 0),
                    'gateway'          => 'youpi',
                    'gateway_order_id' => 'SS_' . Auth::id() . '_' . time(),
                    'amount'           => $amount,
                    'original_amount'  => $originalAmount,
                    'discount_amount'  => $discountAmount,
                    'coupon_id'        => $coupon ? (int)$coupon['id'] : null,
                    'coupon_code'      => $coupon ? $coupon['code'] : null,
                    'currency'         => 'INR',
                    'status'           => 'created',
                    'notes'            => json_encode($notes),
                ]);
                $payment = DB::one('SELECT * FROM payments WHERE id = ?', [$paymentId]);
            }
        }

        view('checkout/youpi', [
            'pkg'        => [
                'id'              => (int)($item['id'] ?? 0),
                'name'            => $label,
                'price'           => $amount,
                'original_price'  => $originalAmount,
                'discount_amount' => $discountAmount,
                'coupon_code'     => $coupon ? $coupon['code'] : null,
                'coupon_percent'  => $coupon ? (int)$coupon['discount_percent'] : 0,
                'currency'        => 'INR',
                'duration_days'   => (int)($item['duration_days'] ?? 0),
                'tagline'         => $item['tagline'] ?? ($kind === 'verification' ? 'Independent trust verification' : ''),
            ],
            'payment'    => $payment,
            'portal_url' => setting('youpi_portal_url', 'http://66.116.241.172:7000'),
            'user'       => Auth::user(),
            'kind'       => $kind,
        ], null);
        return;
    }

    if ($kind === 'package') {
        $enabled = setting('razorpay_enabled') === '1';
        $keyId   = setting('razorpay_key_id');
        $secret  = setting('razorpay_key_secret');
        if (!$enabled || !$keyId || !$secret) {
            flash('error', 'Online payment is currently unavailable. Please use UPI/bank details on /payment-details.');
            redirect('/payment-details');
        }
        view('checkout/razorpay_summary', [
            'pkg' => [
                'id'              => (int)$item['id'],
                'name'            => $label,
                'price'           => $amount,
                'original_price'  => $originalAmount,
                'discount_amount' => $discountAmount,
                'coupon_code'     => $coupon ? $coupon['code'] : null,
                'coupon_percent'  => $coupon ? (int)$coupon['discount_percent'] : 0,
                'currency'        => 'INR',
                'duration_days'   => (int)($item['duration_days'] ?? 0),
                'tagline'         => $item['tagline'] ?? '',
            ],
            'user' => Auth::user(),
        ], null);
        return;
    }

    launch_razorpay_order($kind, $item, $label, $amount, $originalAmount, $discountAmount, $coupon, $notes);
}

$r->post('/checkout/verify', function () {
    Auth::require();
    $orderId   = $_POST['razorpay_order_id']   ?? '';
    $paymentId = $_POST['razorpay_payment_id'] ?? '';
    $signature = $_POST['razorpay_signature']  ?? '';

    if (!$orderId || !$paymentId || !$signature) {
        flash('error', 'Missing payment details. If money was deducted, contact support — we will activate manually.');
        redirect('/checkout/failed');
    }

    $secret = setting('razorpay_key_secret');
    $expected = hash_hmac('sha256', $orderId . '|' . $paymentId, $secret);

    $pmt = DB::one('SELECT * FROM payments WHERE gateway_order_id = ? AND user_id = ?', [$orderId, Auth::id()]);
    if (!$pmt) {
        flash('error', 'Payment record not found.');
        redirect('/checkout/failed');
    }

    if (!hash_equals($expected, $signature)) {
        DB::update('payments', [
            'gateway_payment_id' => $paymentId,
            'gateway_signature'  => $signature,
            'status'             => 'failed',
        ], ['id' => $pmt['id']]);
        flash('error', 'Payment signature mismatch — payment marked failed for safety. If money was deducted, contact support.');
        redirect('/checkout/failed');
    }

    // Idempotent: if webhook fired first, don't double-activate.
    if ($pmt['status'] === 'paid') {
        redirect('/checkout/success?p=' . (int)$pmt['id']);
    }

    // Fulfil the right kind of purchase.
    grant_purchase_by_payment($pmt, $paymentId);

    DB::update('payments', [
        'gateway_payment_id' => $paymentId,
        'gateway_signature'  => $signature,
        'status'             => 'paid',
    ], ['id' => $pmt['id']]);

    redirect('/checkout/success?p=' . (int)$pmt['id']);
});

// Fulfilment fan-out — kept here so /razorpay/webhook and /checkout/verify
// agree on what "paid" means for each purchase type.
function grant_purchase_by_payment(array $pmt, string $paymentId): void {
    $kind = $pmt['purchase_type'] ?? 'package';
    if ($kind === 'package') {
        $pkg = DB::one('SELECT * FROM packages WHERE id = ?', [$pmt['package_id']]);
        if ($pkg) {
            $subId = activate_membership((int)$pmt['user_id'], $pkg, $paymentId, (float)$pmt['amount'], (int)$pmt['id']);
            DB::update('payments', ['subscription_id' => $subId], ['id' => $pmt['id']]);
        }
    } elseif ($kind === 'addon') {
        $addon = DB::one('SELECT * FROM addons WHERE id = ?', [$pmt['item_id']]);
        if ($addon) activate_addon((int)$pmt['user_id'], $addon, (int)$pmt['id']);
    } elseif ($kind === 'verification') {
        // Paid — now waiting on the member to submit their govt ID / live selfie.
        DB::update('verification_requests', [
            'status'     => 'pending_upload',
            'payment_id' => $pmt['id'],
        ], ['id' => $pmt['item_id']]);
    }
    if (!empty($pmt['coupon_id'])) {
        record_coupon_redemption($pmt, false);
        if (session_status() === PHP_SESSION_ACTIVE && !empty($pmt['package_id'])) {
            unset($_SESSION['checkout_coupons'][(int)$pmt['package_id']]);
        }
    }
}

$r->get('/checkout/success', function () {
    Auth::require();
    $pid = (int)($_GET['p'] ?? 0);
    $pmt = DB::one('SELECT p.*, pk.name AS package_name, pk.duration_days
                    FROM payments p LEFT JOIN packages pk ON pk.id = p.package_id
                    WHERE p.id = ? AND p.user_id = ?', [$pid, Auth::id()]);
    // Enrich the success view with the right label + follow-up CTA for addons / verification.
    if ($pmt) {
        if (($pmt['purchase_type'] ?? 'package') === 'addon') {
            $addon = DB::one('SELECT * FROM addons WHERE id = ?', [$pmt['item_id']]);
            if ($addon) { $pmt['package_name'] = $addon['name']; $pmt['duration_days'] = (int)$addon['duration_days']; }
        } elseif (($pmt['purchase_type'] ?? 'package') === 'verification') {
            $v = DB::one('SELECT * FROM verification_requests WHERE id = ?', [$pmt['item_id']]);
            if ($v) { $pmt['package_name'] = $v['tier'] === 'selfie' ? 'Selfie + Identity Verification' : 'Identity Verification'; $pmt['duration_days'] = 0; }
        }
    }
    view('checkout/success', ['pmt' => $pmt]);
});

$r->get('/checkout/failed', function () {
    Auth::require();
    view('checkout/failed');
});

$r->get('/checkout/status/{id}', function ($a) {
    Auth::require();
    $pid = (int)($a['id'] ?? 0);
    $pmt = DB::one('SELECT id, status, gateway_payment_id FROM payments WHERE id = ? AND user_id = ?', [$pid, Auth::id()]);
    header('Content-Type: application/json');
    if (!$pmt) {
        http_response_code(404);
        echo json_encode(['error' => 'Payment not found']);
        return;
    }
    echo json_encode([
        'status' => $pmt['status'],
        'is_paid' => $pmt['status'] === 'paid',
        'payment_id' => (int)$pmt['id'],
    ]);
});

$r->post('/checkout/verify-utr', function () {
    Auth::require();
    $pid = (int)($_POST['payment_id'] ?? 0);
    $utr = trim((string)($_POST['utr'] ?? ''));
    $pmt = DB::one('SELECT * FROM payments WHERE id = ? AND user_id = ?', [$pid, Auth::id()]);
    if (!$pmt) {
        flash('error', 'Payment not found.');
        redirect('/packages');
        return;
    }
    if ($pmt['status'] === 'paid') {
        redirect('/checkout/success?p=' . $pmt['id']);
        return;
    }

    $cleanUtr = preg_replace('/[^a-zA-Z0-9]/', '', $utr);
    if (strlen($cleanUtr) < 8 || strlen($cleanUtr) > 30) {
        flash('error', 'Please enter a valid 12-digit UPI Reference Number (UTR).');
        redirect('/checkout/' . (int)($pmt['package_id'] ?? 1));
        return;
    }

    // Check if this UTR was already approved on another payment
    $duplicate = DB::one('SELECT id FROM payments WHERE gateway_payment_id = ? AND status = "paid" AND id != ?', [$cleanUtr, $pmt['id']]);
    if ($duplicate) {
        flash('error', 'This UPI Reference Number (UTR) has already been used for another transaction.');
        redirect('/checkout/' . (int)($pmt['package_id'] ?? 1));
        return;
    }

    // Record the submitted UTR and set to pending review without activating the plan
    $existingNotes = trim((string)($pmt['notes'] ?? ''));
    $noteEntry = "Manual UTR submitted: {$cleanUtr} on " . date('Y-m-d H:i:s');
    $updatedNotes = $existingNotes ? ($existingNotes . " | " . $noteEntry) : $noteEntry;

    DB::update('payments', [
        'gateway'            => 'youpi',
        'gateway_payment_id' => $cleanUtr,
        'notes'              => $updatedNotes,
    ], ['id' => $pmt['id']]);

    flash('info', 'Your UPI Reference Number (UTR: ' . htmlspecialchars($cleanUtr) . ') has been submitted. Your membership will activate automatically as soon as our banking system verifies the credit (usually 5–15 minutes).');
    redirect('/checkout/pending?p=' . $pmt['id']);
});

// ------------------- RAZORPAY WEBHOOK -------------------
$r->post('/razorpay/webhook', function () {
    $secret = setting('razorpay_webhook_secret');
    if (!$secret) { http_response_code(400); echo 'webhook secret not configured'; return; }

    $body = file_get_contents('php://input');
    $sig  = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';
    $expected = hash_hmac('sha256', $body, $secret);
    if (!hash_equals($expected, $sig)) {
        http_response_code(401); echo 'invalid signature'; return;
    }

    $event = json_decode($body, true);
    $type  = $event['event'] ?? '';

    if ($type === 'payment.captured') {
        $p = $event['payload']['payment']['entity'] ?? [];
        $orderId   = $p['order_id'] ?? '';
        $paymentId = $p['id'] ?? '';
        $pmt = DB::one('SELECT * FROM payments WHERE gateway_order_id = ?', [$orderId]);
        if ($pmt && $pmt['status'] !== 'paid') {
            grant_purchase_by_payment($pmt, $paymentId);
            DB::update('payments', [
                'gateway_payment_id' => $paymentId,
                'status'             => 'paid',
            ], ['id' => $pmt['id']]);
        }
    } elseif ($type === 'payment.failed') {
        $p = $event['payload']['payment']['entity'] ?? [];
        $orderId = $p['order_id'] ?? '';
        DB::q('UPDATE payments SET status = "failed", gateway_payment_id = ? WHERE gateway_order_id = ? AND status = "created"',
              [$p['id'] ?? '', $orderId]);
    }

    http_response_code(200); echo 'ok';
});

// ------------------- YOUPI UPI GATEWAY WEBHOOK -------------------
$r->get('/youpi/webhook', function () {
    header('Content-Type: application/json');
    echo json_encode([
        'status'       => 'active',
        'service'      => 'YouPI UPI Webhook Gateway',
        'timestamp'    => date('Y-m-d H:i:s'),
        'message'      => 'Webhook endpoint is active and listening for bank credit notifications (JSON or Form POST).',
    ]);
});

$r->post('/youpi/webhook', function () {
    $body = (string)file_get_contents('php://input');
    $payload = json_decode($body, true);

    // Support Form POST data if not JSON
    if (!is_array($payload)) {
        if (!empty($_POST)) {
            $payload = $_POST;
        } elseif (!empty($body)) {
            parse_str($body, $parsed);
            if (!empty($parsed) && is_array($parsed)) {
                $payload = $parsed;
            }
        }
    }

    if (empty($payload) || !is_array($payload)) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'No payload received. Send JSON or Form POST with payment details.']);
        return;
    }

    // Webhook signature verification (if secret configured)
    $secret = setting('youpi_webhook_secret');
    $sig = $_SERVER['HTTP_X_YOUPI_SIGNATURE'] ?? $_SERVER['HTTP_X_GATEWAY_SIGNATURE'] ?? $_SERVER['HTTP_X_SIGNATURE'] ?? $_SERVER['HTTP_SIGNATURE'] ?? '';
    if (!empty($secret) && !empty($sig)) {
        // Support "sha256=..." prefix if present
        $cleanSig = str_starts_with($sig, 'sha256=') ? substr($sig, 7) : $sig;
        $expected = hash_hmac('sha256', $body, $secret);
        if (!hash_equals($expected, $cleanSig) && !hash_equals($expected, $sig)) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Invalid signature']);
            return;
        }
    }

    $data = $payload['data'] ?? $payload;
    $status = strtoupper((string)($data['status'] ?? $payload['event'] ?? ''));
    $orderId = $data['order_id'] ?? $data['orderId'] ?? ($data['metadata']['payment_id'] ?? null);
    $utr = $data['utr'] ?? $data['reference'] ?? ($data['id'] ?? null);
    $amount = (float)($data['amount'] ?? $payload['amount'] ?? 0);

    // If UTR or amount not parsed by observer, try extracting from all common text field names
    $rawMsg = (string)($data['message'] ?? $data['sms_body'] ?? $data['body'] ?? $data['content'] ?? $data['text'] ?? $data['msg'] ?? $data['sms'] ?? $payload['message'] ?? $payload['text'] ?? '');
    if (empty($utr) && !empty($rawMsg)) {
        if (preg_match('/(?:ref(?:erence)?|utr|rrn|txn|upi)[\s\/:]*([0-9]{12})/i', $rawMsg, $um)) {
            $utr = $um[1];
        }
    }
    if ($amount <= 0 && !empty($rawMsg)) {
        if (preg_match('/(?:rs\.?|inr)\s*([0-9]+(?:\.[0-9]{2})?)/i', $rawMsg, $am)) {
            $amount = (float)$am[1];
        }
    }

    if (empty($utr)) {
        $utr = 'UPI_' . time();
    }

    $isSuccess = in_array($status, ['SUCCESS', 'PAID', 'PAYMENT.SUCCESS', 'COMPLETED', 'SESSION.COMPLETED', 'CREDITED'], true)
                 || str_contains($status, 'SUCCESS')
                 || str_contains($status, 'CREDIT')
                 || (!empty($rawMsg) && stripos($rawMsg, 'credited') !== false);

    if ($isSuccess || $amount > 0) {
        $pmt = null;

        // 1. Match by Order ID if present
        if ($orderId) {
            $pmt = is_numeric($orderId)
                ? DB::one('SELECT * FROM payments WHERE id = ?', [(int)$orderId])
                : DB::one('SELECT * FROM payments WHERE gateway_order_id = ? OR id = ?', [$orderId, (int)$orderId]);
        }

        // 2. Match by exact UTR if user submitted it on page
        if (!$pmt && !empty($utr) && !str_starts_with($utr, 'UPI_')) {
            $pmt = DB::one('SELECT * FROM payments WHERE gateway_payment_id = ? AND status != "paid"', [(string)$utr]);
        }

        // 3. Match by exact Amount for the most recent pending checkout session (auto-confirmation)
        if (!$pmt && $amount > 0) {
            $pmt = DB::one('SELECT * FROM payments WHERE amount = ? AND status != "paid" ORDER BY id DESC LIMIT 1', [$amount]);
        }

        if ($pmt && $pmt['status'] !== 'paid') {
            grant_purchase_by_payment($pmt, (string)$utr);
            DB::update('payments', [
                'status'             => 'paid',
                'gateway'            => 'youpi',
                'gateway_payment_id' => (string)$utr,
                'notes'              => trim(($pmt['notes'] ?? '') . ' | Auto-confirmed by YouPI observer at ' . date('Y-m-d H:i:s')),
            ], ['id' => $pmt['id']]);
        }
    }

    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode(['received' => true]);
});

// ------------------- HAPPY STORIES -------------------
$r->get('/happy-stories', function () {
    $stories = DB::all('SELECT * FROM happy_stories ORDER BY is_featured DESC, id DESC');
    view('happy_stories', ['stories' => $stories]);
});

// ------------------- AUTH -------------------
$r->get('/login', function () {
    if (Auth::check()) redirect('/dashboard');
    view('auth/login', [], 'auth');
});

$r->post('/login', function () {
    $email = trim($_POST['email'] ?? '');
    $pass  = $_POST['password'] ?? '';
    $u = DB::one('SELECT * FROM users WHERE email = ?', [$email]);
    if (!$u || !password_verify($pass, $u['password_hash'])) {
        flash('error', 'Invalid email or password.');
        redirect('/login');
    }
    if ($u['status'] === 'blocked') {
        flash('error', 'Your account is blocked. Please contact support.');
        redirect('/login');
    }
    $remember = !empty($_POST['remember']);
    Auth::login((int)$u['id'], $remember);
    redirect($u['role'] === 'admin' ? '/admin' : '/dashboard');
});

$r->get('/register', function () {
    if (Auth::check()) redirect('/dashboard');
    view('auth/register', [], 'auth');
});

$r->post('/register', function () {
    // 1. Bot Honeypot and speed check
    if (is_bot_submission()) {
        flash('error', 'Automated submission detected. Please submit the form normally.');
        redirect('/register');
    }

    // 2. Cryptographic Human Interaction Check (stops headless curl/python scripts)
    if (!verify_human_token()) {
        flash('error', 'Security verification failed. Please submit the form directly from your browser.');
        redirect('/register');
    }

    // 3. IP Rate Limit: max 5 registration attempts per IP per 15 minutes
    if (!check_ip_rate_limit('register', 5, 15)) {
        flash('error', 'Too many registration attempts from this network. Please wait 15 minutes before trying again.');
        redirect('/register');
    }

    // 4. Global Circuit Breaker: prevents bot floods from exhausting daily SMTP quota
    if (!check_global_signup_rate_limit(30)) {
        flash('error', 'High registration traffic detected. For security, please wait a few minutes before trying again or contact support.');
        redirect('/register');
    }

    $created_for = trim($_POST['created_for'] ?? 'self');
    $name   = trim($_POST['name'] ?? '');
    $email  = trim($_POST['email'] ?? '');
    $phone  = trim($_POST['phone'] ?? '');
    $pass   = $_POST['password'] ?? '';
    $gender = $_POST['gender'] ?? '';
    $dob    = $_POST['dob'] ?? '';

    if (!$name || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 6
            || !in_array($gender, ['male','female']) || !$dob) {
        flash('error', 'Please fill all fields. Password must be at least 6 characters.');
        redirect('/register');
    }

    // 5. Disposable/Temporary Email Filter
    if (is_disposable_email($email)) {
        flash('error', 'Temporary or disposable email addresses are not permitted. Please use a personal email like Gmail, Yahoo, or Outlook.');
        redirect('/register');
    }

    // 6. Strict Indian Mobile Number Validation (6-9 followed by 9 digits)
    $phoneDigits = preg_replace('/\D/', '', $phone);
    if (!preg_match('/^[6-9]\d{9}$/', $phoneDigits)) {
        flash('error', 'Please enter a valid 10-digit Indian mobile number.');
        redirect('/register');
    }
    // Block obvious dummy repetitions (e.g. 9999999999, 1234567890)
    if (preg_match('/^(\d)\1{9}$/', $phoneDigits) || in_array($phoneDigits, ['9876543210', '9898989898', '9000000000', '9123456789', '9988776655'])) {
        flash('error', 'Please enter a valid personal mobile number.');
        redirect('/register');
    }
    if (DB::val('SELECT 1 FROM users WHERE phone = ?', [$phoneDigits])) {
        flash('error', 'An account with this mobile number already exists. Please sign in.');
        redirect('/register');
    }

    // Legal consent — client-side checkbox can be bypassed, so re-check here.
    if (empty($_POST['agree'])) {
        flash('error', 'Please accept the Terms, Privacy Policy, Refund Policy and Cookie Policy to continue.');
        redirect('/register');
    }
    if (DB::val('SELECT 1 FROM users WHERE email = ?', [$email])) {
        flash('error', 'An account with this email already exists.');
        redirect('/register');
    }
    $_SESSION['pending_signup'] = [
        'created_for'   => $created_for,
        'name'          => $name,
        'email'         => $email,
        'phone'         => $phoneDigits,
        'password_hash' => password_hash($pass, PASSWORD_BCRYPT),
        'gender'        => $gender,
        'dob'           => $dob,
        'created_at'    => time(),
        'attribution'   => current_visitor_attribution(),
    ];
    $_SESSION['signup_otp_email'] = $email;
    if (!issue_signup_otp($_SESSION['pending_signup'])) {
        clear_signup_otp_session();
        $mailErr = !empty($GLOBALS['last_mail_error']) ? ': ' . $GLOBALS['last_mail_error'] : '.';
        flash('error', 'Could not send the verification email' . $mailErr . ' Please check SMTP settings or contact support.');
        redirect('/register');
    }
    $_SESSION['signup_otp_last_sent'] = time();
    flash('success', 'We sent a 6-digit code to your email. Enter it to create your account.');
    redirect('/verify-signup-otp');
});

$r->get('/verify-signup-otp', function () {
    if (Auth::check()) redirect('/dashboard');
    if (empty($_SESSION['pending_signup']['email'])) redirect('/register');
    $email = $_SESSION['pending_signup']['email'];
    $last = $_SESSION['signup_otp_last_sent'] ?? 0;
    $cooldown = max(0, 60 - (time() - (int)$last));

    // Check 60-minute limit (max 5 requests per hour)
    $hourlyWaitMins = 0;
    $hourlyCount = (int) DB::val(
        'SELECT COUNT(*) FROM signup_otps 
         WHERE email = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)',
        [$email]
    );
    if ($hourlyCount >= 5) {
        $oldestSignup = DB::one(
            'SELECT TIMESTAMPDIFF(MINUTE, NOW(), DATE_ADD(created_at, INTERVAL 1 HOUR)) AS mins_left
             FROM signup_otps 
             WHERE email = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)
             ORDER BY id ASC LIMIT 1',
            [$email]
        );
        $hourlyWaitMins = max(1, (int)($oldestSignup['mins_left'] ?? 60));
    }

    view('auth/verify_otp', [
        'email'          => $email,
        'mode'           => 'signup',
        'cooldown'       => $cooldown,
        'hourlyWaitMins' => $hourlyWaitMins,
    ], 'auth');
});

$r->post('/verify-signup-otp', function () {
    if (empty($_SESSION['pending_signup']['email'])) redirect('/register');
    $pending = $_SESSION['pending_signup'];
    $email   = $pending['email'];
    $otp     = preg_replace('/\D/', '', $_POST['otp'] ?? '');

    if (strlen($otp) !== 6) {
        flash('error', 'Please enter the 6-digit code from your email.');
        redirect('/verify-signup-otp');
    }
    if (time() - (int)($pending['created_at'] ?? 0) > 1800) {
        clear_signup_otp_session();
        flash('error', 'Your signup verification expired. Please register again.');
        redirect('/register');
    }
    if (DB::val('SELECT 1 FROM users WHERE email = ?', [$email])) {
        clear_signup_otp_session();
        flash('error', 'An account with this email already exists. Please sign in.');
        redirect('/login');
    }

    $row = latest_signup_otp($email);
    if (!$row) {
        flash('error', 'Invalid or expired code. Please request a new one.');
        redirect('/verify-signup-otp');
    }
    if ((int) $row['attempts'] >= 5) {
        DB::update('signup_otps', ['used_at' => date('Y-m-d H:i:s')], ['id' => $row['id']]);
        flash('error', 'Too many wrong attempts. Please request a new code.');
        redirect('/verify-signup-otp');
    }
    if (!hash_equals($row['otp_hash'], hash('sha256', $otp))) {
        DB::q('UPDATE signup_otps SET attempts = attempts + 1 WHERE id = ?', [$row['id']]);
        flash('error', 'Invalid code. ' . (4 - (int) $row['attempts']) . ' attempts left.');
        redirect('/verify-signup-otp');
    }

    DB::update('signup_otps', ['used_at' => date('Y-m-d H:i:s')], ['id' => $row['id']]);
    DB::q('UPDATE signup_otps SET used_at = NOW() WHERE email = ? AND used_at IS NULL', [$email]);

    $attr = is_array($pending['attribution'] ?? null)
        ? $pending['attribution']
        : current_visitor_attribution();

    $uid = DB::insert('users', [
        'name'              => $pending['name'],
        'email'             => $email,
        'phone'             => $pending['phone'],
        'password_hash'     => $pending['password_hash'],
        'role'              => 'member',
        'status'            => 'active',
        'email_verified_at' => date('Y-m-d H:i:s'),
        'signup_platform'   => $attr['signup_platform'] ?? (is_native_app() ? 'app' : 'web'),
        'signup_source'     => $attr['signup_source'] ?? null,
        'signup_medium'     => $attr['signup_medium'] ?? null,
        'signup_campaign'   => $attr['signup_campaign'] ?? null,
        'signup_referrer'   => $attr['signup_referrer'] ?? null,
    ]);
    DB::insert('profiles', [
        'user_id'          => $uid,
        'created_for'      => $pending['created_for'] ?? 'self',
        'gender'           => $pending['gender'],
        'dob'              => $pending['dob'],
        'profile_complete' => 0,
    ]);

    clear_signup_otp_session();
    Auth::login($uid, true);
    flash('success', 'Account verified! Complete your profile to discover compatible seekers.');
    redirect('/onboarding');
});

// ------------------- ONBOARDING QUESTIONNAIRE WIZARD -------------------
$r->get('/onboarding', function () {
    Auth::require();
    $uid = Auth::id();
    $user = Auth::user();
    $profile = DB::one('SELECT * FROM profiles WHERE user_id = ?', [$uid]) ?: [];
    $spiritual = DB::one('SELECT * FROM spiritual_details WHERE user_id = ?', [$uid]) ?: [];
    $photoCount = (int) DB::val("SELECT COUNT(*) FROM photos WHERE user_id = ? AND status != 'rejected'", [$uid]);

    // If profile is already 100% complete, redirect to browse
    if (!empty($profile['profile_complete'])) {
        redirect('/browse');
    }

    $currentStep = 2; // Default to Step 2 (Physical, Cultural & Spiritual)
    view('auth/onboarding', compact('profile', 'spiritual', 'user', 'photoCount', 'currentStep'), 'auth');
});

$r->post('/onboarding', function () {
    Auth::require();
    $uid = Auth::id();

    // 1. Save Profiles table fields
    $profileFields = [
        'height_cm', 'marital_status', 'religion', 'mother_tongue', 'community',
        'country', 'state', 'city', 'education', 'profession', 'annual_income',
        'diet', 'about_me'
    ];
    $pData = [];
    foreach ($profileFields as $f) {
        if (isset($_POST[$f])) {
            $pData[$f] = trim((string)$_POST[$f]) === '' ? null : trim((string)$_POST[$f]);
        }
    }

    // If state is Other or non-India and state_other is provided, save that
    if ((($pData['state'] ?? '') === 'Other' || ($pData['country'] ?? '') !== 'India') && !empty($_POST['state_other'])) {
        $pData['state'] = trim((string)$_POST['state_other']);
    }

    $profileExists = DB::val('SELECT id FROM profiles WHERE user_id = ?', [$uid]);
    if ($profileExists) {
        DB::update('profiles', $pData, ['user_id' => $uid]);
    } else {
        $pData['user_id'] = $uid;
        DB::insert('profiles', $pData);
    }

    // 2. Save Spiritual Details (Platform Core USP)
    $spiritualFields = ['spiritual_path', 'guru', 'spiritual_organization'];
    $sData = [];
    foreach ($spiritualFields as $f) {
        if (isset($_POST[$f])) {
            $sData[$f] = trim((string)$_POST[$f]) === '' ? null : trim((string)$_POST[$f]);
        }
    }

    // If spiritual_path is Other and spiritual_path_other is provided
    if (($sData['spiritual_path'] ?? '') === 'Other' && !empty($_POST['spiritual_path_other'])) {
        $sData['spiritual_path'] = trim((string)$_POST['spiritual_path_other']);
    }
    // If spiritual_organization is Other and spiritual_organization_other is provided
    if (($sData['spiritual_organization'] ?? '') === 'Other' && !empty($_POST['spiritual_organization_other'])) {
        $sData['spiritual_organization'] = trim((string)$_POST['spiritual_organization_other']);
    }

    if (!empty($sData)) {
        $spExists = DB::val('SELECT id FROM spiritual_details WHERE user_id = ?', [$uid]);
        if ($spExists) {
            DB::update('spiritual_details', $sData, ['user_id' => $uid]);
        } else {
            $sData['user_id'] = $uid;
            DB::insert('spiritual_details', $sData);
        }
    }

    // 3. Handle Photo Upload (Minimum 1 Photo Verification)
    if (!empty($_FILES['photo']['name']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
        $tmp = $_FILES['photo']['tmp_name'];
        $ext = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
            $avatarDir = $GLOBALS['CFG']['uploads']['avatar_dir'] ?? (__DIR__ . '/../public/uploads/avatars');
            if (!is_dir($avatarDir)) @mkdir($avatarDir, 0775, true);
            $baseName = 'user_' . $uid . '_' . time();
            $savedName = process_and_save_profile_photo($tmp, $ext, $avatarDir, $baseName);
            if ($savedName) {
                $relPath = 'avatars/' . $savedName;
                $hasPrimary = (bool) DB::val("SELECT 1 FROM photos WHERE user_id = ? AND is_primary = 1 AND status = 'approved'", [$uid]);
                DB::insert('photos', [
                    'user_id'    => $uid,
                    'path'       => $relPath,
                    'is_primary' => $hasPrimary ? 0 : 1,
                    'status'     => 'approved',
                ]);
            }
        }
    }

    // 4. Recompute profile completeness
    $isComplete = recompute_profile_complete($uid);
    if ($isComplete) {
        flash('success', '🪷 Haribol! Your profile is 100% complete. Discover your spiritual match!');
        redirect('/browse');
    } else {
        $missing = profile_missing_fields($uid);
        if ($missing) {
            flash('success', 'Details saved! Please finish the remaining required fields to complete your profile.');
        }
        redirect('/onboarding');
    }
});

$r->post('/resend-signup-otp', function () {
    if (empty($_SESSION['pending_signup']['email'])) redirect('/register');

    // IP rate limit on resending signup OTP
    if (!check_ip_rate_limit('resend_signup_otp', 5, 15)) {
        flash('error', 'Too many OTP requests from this network. Please wait 15 minutes.');
        redirect('/verify-signup-otp');
    }

    $email = $_SESSION['pending_signup']['email'];
    $last = $_SESSION['signup_otp_last_sent'] ?? 0;
    $elapsed = time() - (int)$last;
    if ($elapsed < 60) {
        $wait = 60 - $elapsed;
        flash('error', "Please wait {$wait} seconds before requesting another code.");
        redirect('/verify-signup-otp');
    }
    if (DB::val('SELECT 1 FROM users WHERE email = ?', [$email])) {
        clear_signup_otp_session();
        flash('error', 'An account with this email already exists. Please sign in.');
        redirect('/login');
    }

    // Check 60-minute rate limit (max 5 OTP requests per hour)
    $hourlyCount = (int) DB::val(
        'SELECT COUNT(*) FROM signup_otps 
         WHERE email = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)',
        [$email]
    );
    if ($hourlyCount >= 5) {
        $oldestSignup = DB::one(
            'SELECT TIMESTAMPDIFF(MINUTE, NOW(), DATE_ADD(created_at, INTERVAL 1 HOUR)) AS mins_left
             FROM signup_otps 
             WHERE email = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)
             ORDER BY id ASC LIMIT 1',
            [$email]
        );
        $waitMins = max(1, (int)($oldestSignup['mins_left'] ?? 60));
        flash('error', "Too many OTP requests. For security, please wait {$waitMins} minute" . ($waitMins > 1 ? 's' : '') . " before requesting another code, or contact support.");
        redirect('/verify-signup-otp');
    }

    $lastSignupOtp = DB::one(
        'SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) AS sec_ago 
         FROM signup_otps 
         WHERE email = ? 
         ORDER BY id DESC LIMIT 1',
        [$email]
    );
    if ($lastSignupOtp && $lastSignupOtp['sec_ago'] !== null && (int)$lastSignupOtp['sec_ago'] < 60) {
        $wait = 60 - (int)$lastSignupOtp['sec_ago'];
        flash('error', "Please wait {$wait} seconds before requesting another code.");
        redirect('/verify-signup-otp');
    }
    if (!issue_signup_otp($_SESSION['pending_signup'])) {
        $mailErr = !empty($GLOBALS['last_mail_error']) ? ': ' . $GLOBALS['last_mail_error'] : '.';
        flash('error', 'Could not send the verification email' . $mailErr . ' Please check SMTP settings or contact support.');
        redirect('/verify-signup-otp');
    }
    $_SESSION['signup_otp_last_sent'] = time();
    flash('success', 'A fresh signup code has been sent.');
    redirect('/verify-signup-otp');
});

$r->post('/logout', function () {
    Auth::logout();
    redirect('/');
});
// also allow GET for convenience
$r->get('/logout', function () { Auth::logout(); redirect('/'); });

$r->post('/logout-all', function () {
    Auth::require();
    Auth::revokeAllRememberTokens(Auth::id());
    Auth::logout();
    redirect('/login');
});

// ------------------- FORGOT / RESET PASSWORD (Email OTP) -------------------
$r->get('/forgot-password', function () {
    if (Auth::check()) redirect('/dashboard');
    $last = $_SESSION['otp_last_sent'] ?? 0;
    $cooldown = max(0, 60 - (time() - (int)$last));
    $email = $_SESSION['otp_email'] ?? '';

    // Check if currently under 60-minute limit
    $hourlyWaitMins = 0;
    if ($email) {
        $u = DB::one('SELECT id FROM users WHERE email = ? AND status != "blocked"', [$email]);
        if ($u) {
            $hourlyCount = (int) DB::val(
                'SELECT COUNT(*) FROM password_resets 
                 WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)',
                [$u['id']]
            );
            if ($hourlyCount >= 5) {
                $oldestInHour = DB::one(
                    'SELECT TIMESTAMPDIFF(MINUTE, NOW(), DATE_ADD(created_at, INTERVAL 1 HOUR)) AS mins_left
                     FROM password_resets 
                     WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)
                     ORDER BY id ASC LIMIT 1',
                    [$u['id']]
                );
                $hourlyWaitMins = max(1, (int)($oldestInHour['mins_left'] ?? 60));
            }
        }
    }

    view('auth/forgot', [
        'cooldown'       => $cooldown,
        'hourlyWaitMins' => $hourlyWaitMins,
        'email'          => $email,
    ], 'auth');
});

$r->post('/forgot-password', function () {
    // 1. Bot Honeypot & Timing Check
    if (is_bot_submission()) {
        flash('error', 'Automated request detected. Please submit the form normally.');
        redirect('/forgot-password');
    }

    // 2. Cryptographic Human Interaction Check
    if (!verify_human_token()) {
        flash('error', 'Security verification failed. Please submit the form directly from your browser.');
        redirect('/forgot-password');
    }

    // 3. IP Rate Limit: max 5 forgot-password attempts per IP per 15 minutes
    if (!check_ip_rate_limit('forgot_password', 5, 15)) {
        flash('error', 'Too many password reset requests from your network. Please wait 15 minutes before trying again.');
        redirect('/forgot-password');
    }

    $email = trim($_POST['email'] ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash('error', 'Please enter a valid email address.');
        redirect('/forgot-password');
    }

    // 4. User Existence Verification (Pre-check registered accounts):
    // If not registered with SpiritualShaadi, reject immediately without issuing or sending any OTP!
    $u = DB::one('SELECT id, name, email FROM users WHERE email = ? AND status != "blocked"', [$email]);
    if (!$u) {
        $blocked = DB::one('SELECT id FROM users WHERE email = ? AND status = "blocked"', [$email]);
        if ($blocked) {
            flash('error', 'Your account is blocked. Please contact customer support.');
        } else {
            flash('error', 'This email address is not registered with SpiritualShaadi. Please check your spelling or register for an account.');
        }
        redirect('/forgot-password');
    }

    // 4. Session-level 60-second cooldown check
    $last = $_SESSION['otp_last_sent'] ?? 0;
    $elapsed = time() - (int)$last;
    if (!empty($_SESSION['otp_email']) && strtolower($_SESSION['otp_email']) === strtolower($email) && $elapsed < 60) {
        $wait = 60 - $elapsed;
        flash('error', "Please wait {$wait} seconds before requesting another code.");
        redirect('/verify-otp');
    }

    // 5. Hourly limit (max 5 requests per hour per user)
    $hourlyCount = (int) DB::val(
        'SELECT COUNT(*) FROM password_resets 
         WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)',
        [$u['id']]
    );
    if ($hourlyCount >= 5) {
        $oldestInHour = DB::one(
            'SELECT TIMESTAMPDIFF(MINUTE, NOW(), DATE_ADD(created_at, INTERVAL 1 HOUR)) AS mins_left
             FROM password_resets 
             WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)
             ORDER BY id ASC LIMIT 1',
            [$u['id']]
        );
        $waitMins = max(1, (int)($oldestInHour['mins_left'] ?? 60));
        $_SESSION['otp_email'] = $email;
        flash('error', "Too many OTP requests. For security, please wait {$waitMins} minute" . ($waitMins > 1 ? 's' : '') . " before requesting another code, or contact support.");
        redirect('/verify-otp');
    }

    // 6. DB-level 60-second cooldown check across browsers/sessions
    $lastReset = DB::one(
        'SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) AS sec_ago 
         FROM password_resets 
         WHERE user_id = ? 
         ORDER BY id DESC LIMIT 1',
        [$u['id']]
    );
    if ($lastReset && $lastReset['sec_ago'] !== null && (int)$lastReset['sec_ago'] < 60) {
        $_SESSION['otp_email'] = $email;
        $_SESSION['otp_last_sent'] = time() - (int)$lastReset['sec_ago'];
        $wait = 60 - (int)$lastReset['sec_ago'];
        flash('error', "Please wait {$wait} seconds before requesting another code.");
        redirect('/verify-otp');
    }

    // 7. Issue and send OTP email only for verified registered users
    if (!issue_password_otp($u)) {
        $mailErr = !empty($GLOBALS['last_mail_error']) ? ': ' . $GLOBALS['last_mail_error'] : '.';
        flash('error', 'Could not send the verification email' . $mailErr . ' Please check SMTP settings or contact support.');
        redirect('/forgot-password');
    }

    $_SESSION['otp_email'] = $email;
    $_SESSION['otp_last_sent'] = time();
    flash('success', 'A 6-digit verification code has been sent to ' . e($email) . '. Please check your inbox (and spam folder).');
    redirect('/verify-otp');
});

$r->get('/verify-otp', function () {
    if (Auth::check()) redirect('/dashboard');
    if (empty($_SESSION['otp_email'])) redirect('/forgot-password');
    $email = $_SESSION['otp_email'];
    $last = $_SESSION['otp_last_sent'] ?? 0;
    $cooldown = max(0, 60 - (time() - (int)$last));

    // Check 60-minute limit (max 5 requests per hour)
    $hourlyWaitMins = 0;
    $u = DB::one('SELECT id FROM users WHERE email = ? AND status != "blocked"', [$email]);
    if ($u) {
        $hourlyCount = (int) DB::val(
            'SELECT COUNT(*) FROM password_resets 
             WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)',
            [$u['id']]
        );
        if ($hourlyCount >= 5) {
            $oldestInHour = DB::one(
                'SELECT TIMESTAMPDIFF(MINUTE, NOW(), DATE_ADD(created_at, INTERVAL 1 HOUR)) AS mins_left
                 FROM password_resets 
                 WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)
                 ORDER BY id ASC LIMIT 1',
                [$u['id']]
            );
            $hourlyWaitMins = max(1, (int)($oldestInHour['mins_left'] ?? 60));
        }
    }

    view('auth/verify_otp', [
        'email'          => $email,
        'cooldown'       => $cooldown,
        'hourlyWaitMins' => $hourlyWaitMins,
        'mode'           => 'reset',
    ], 'auth');
});

$r->post('/verify-otp', function () {
    if (empty($_SESSION['otp_email'])) redirect('/forgot-password');
    $email = $_SESSION['otp_email'];
    $otp   = preg_replace('/\D/', '', $_POST['otp'] ?? '');

    if (strlen($otp) !== 6) {
        flash('error', 'Please enter the 6-digit code from your email.');
        redirect('/verify-otp');
    }

    $u = DB::one('SELECT id, name, email FROM users WHERE email = ? AND status != "blocked"', [$email]);
    if (!$u) {
        // Burn a moment of time even when the user doesn't exist, then show the same generic error
        // a real wrong-code attempt would show — avoids being a probe oracle.
        usleep(200000);
        flash('error', 'Invalid or expired code. Please request a new one.');
        redirect('/verify-otp');
    }

    $row = DB::one(
        'SELECT * FROM password_resets
         WHERE user_id = ? AND otp_hash IS NOT NULL AND used_at IS NULL AND expires_at > NOW()
         ORDER BY id DESC LIMIT 1',
        [$u['id']]
    );

    if (!$row) {
        flash('error', 'Invalid or expired code. Please request a new one.');
        redirect('/verify-otp');
    }
    if ((int) $row['attempts'] >= 5) {
        DB::update('password_resets', ['used_at' => date('Y-m-d H:i:s')], ['id' => $row['id']]);
        flash('error', 'Too many wrong attempts. Please request a new code.');
        redirect('/forgot-password');
    }

    if (!hash_equals($row['otp_hash'], hash('sha256', $otp))) {
        DB::q('UPDATE password_resets SET attempts = attempts + 1 WHERE id = ?', [$row['id']]);
        flash('error', 'Invalid code. ' . (4 - (int) $row['attempts']) . ' attempts left.');
        redirect('/verify-otp');
    }

    // Success: consume the OTP and authorize a short reset window via session.
    DB::update('password_resets', ['used_at' => date('Y-m-d H:i:s')], ['id' => $row['id']]);
    DB::q('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL', [$u['id']]);
    $_SESSION['reset_authorized_user_id'] = (int) $u['id'];
    $_SESSION['reset_authorized_until']   = time() + 600; // 10 minutes to choose a password
    unset($_SESSION['otp_email'], $_SESSION['otp_last_sent']);
    redirect('/reset-password');
});

$r->post('/resend-otp', function () {
    if (empty($_SESSION['otp_email'])) redirect('/forgot-password');

    // IP rate limit: max 5 resend attempts per IP per 15 minutes
    if (!check_ip_rate_limit('resend_otp', 5, 15)) {
        flash('error', 'Too many requests from this network. Please wait 15 minutes.');
        redirect('/verify-otp');
    }

    $email = $_SESSION['otp_email'];
    $last = $_SESSION['otp_last_sent'] ?? 0;
    $elapsed = time() - (int)$last;
    if ($elapsed < 60) {
        $wait = 60 - $elapsed;
        flash('error', "Please wait {$wait} seconds before requesting another code.");
        redirect('/verify-otp');
    }
    $u = DB::one('SELECT id, name, email FROM users WHERE email = ? AND status != "blocked"', [$email]);
    if (!$u) {
        unset($_SESSION['otp_email'], $_SESSION['otp_last_sent']);
        flash('error', 'This email address is not registered with us.');
        redirect('/forgot-password');
    }

    // Check 60-minute rate limit (max 5 OTP requests per hour)
    $hourlyCount = (int) DB::val(
        'SELECT COUNT(*) FROM password_resets 
         WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)',
        [$u['id']]
    );
    if ($hourlyCount >= 5) {
        $oldestInHour = DB::one(
            'SELECT TIMESTAMPDIFF(MINUTE, NOW(), DATE_ADD(created_at, INTERVAL 1 HOUR)) AS mins_left
             FROM password_resets 
             WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)
             ORDER BY id ASC LIMIT 1',
            [$u['id']]
        );
        $waitMins = max(1, (int)($oldestInHour['mins_left'] ?? 60));
        flash('error', "Too many OTP requests. For security, please wait {$waitMins} minute" . ($waitMins > 1 ? 's' : '') . " before requesting another code, or contact support.");
        redirect('/verify-otp');
    }

    // DB-level 60-second cooldown check
    $lastReset = DB::one(
        'SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) AS sec_ago 
         FROM password_resets 
         WHERE user_id = ? 
         ORDER BY id DESC LIMIT 1',
        [$u['id']]
    );
    if ($lastReset && $lastReset['sec_ago'] !== null && (int)$lastReset['sec_ago'] < 60) {
        $wait = 60 - (int)$lastReset['sec_ago'];
        flash('error', "Please wait {$wait} seconds before requesting another code.");
        redirect('/verify-otp');
    }

    if (!issue_password_otp($u)) {
        flash('error', 'Could not send the verification email. Please check SMTP settings or contact support.');
        redirect('/verify-otp');
    }

    $_SESSION['otp_last_sent'] = time();
    flash('success', 'A fresh 6-digit code has been sent to ' . e($email) . '.');
    redirect('/verify-otp');
});

$r->get('/reset-password/{token}', function ($a) {
    if (Auth::check()) redirect('/dashboard');
    $token = $a['token'] ?? '';
    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
        flash('error', 'Invalid or expired reset link. Please request a new one.');
        redirect('/forgot-password');
    }

    $row = DB::one(
        'SELECT * FROM password_resets
         WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()
         ORDER BY id DESC LIMIT 1',
        [hash('sha256', $token)]
    );
    if (!$row) {
        flash('error', 'Invalid or expired reset link. Please request a new one.');
        redirect('/forgot-password');
    }

    DB::update('password_resets', ['used_at' => date('Y-m-d H:i:s')], ['id' => $row['id']]);
    $_SESSION['reset_authorized_user_id'] = (int) $row['user_id'];
    $_SESSION['reset_authorized_until'] = time() + 600;
    redirect('/reset-password');
});

$r->get('/reset-password', function () {
    if (!reset_session_valid()) {
        flash('error', 'Your verification has expired. Please start again.');
        redirect('/forgot-password');
    }
    view('auth/reset', [], 'auth');
});

$r->post('/reset-password', function () {
    if (!reset_session_valid()) {
        flash('error', 'Your verification has expired. Please start again.');
        redirect('/forgot-password');
    }
    $pass    = $_POST['password'] ?? '';
    $confirm = $_POST['password_confirm'] ?? '';
    if (strlen($pass) < 6) {
        flash('error', 'Password must be at least 6 characters.');
        redirect('/reset-password');
    }
    if ($pass !== $confirm) {
        flash('error', 'Passwords do not match.');
        redirect('/reset-password');
    }

    $uid = (int) $_SESSION['reset_authorized_user_id'];
    DB::update('users', ['password_hash' => password_hash($pass, PASSWORD_BCRYPT)], ['id' => $uid]);
    Auth::revokeAllRememberTokens($uid);
    unset($_SESSION['reset_authorized_user_id'], $_SESSION['reset_authorized_until'], $_SESSION['otp_last_sent']);

    flash('success', 'Password updated. Please sign in with your new password.');
    redirect('/login');
});

// Issues a fresh OTP for the user, stores its hash, and sends the email.
function issue_password_otp(array $user): bool {
    $otp  = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $hash = hash('sha256', $otp);
    DB::q(
        'UPDATE password_resets SET used_at = NOW()
         WHERE user_id = ? AND otp_hash IS NOT NULL AND used_at IS NULL',
        [$user['id']]
    );
    DB::insert('password_resets', [
        'user_id'      => $user['id'],
        'otp_hash'     => $hash,
        'expires_at'   => date('Y-m-d H:i:s', strtotime('+10 minutes')),
        'requested_ip' => client_ip(),
    ]);
    return send_password_reset_email($user, $otp);
}

function issue_signup_otp(array $pending): bool {
    DB::q(
        'UPDATE signup_otps SET used_at = NOW()
         WHERE email = ? AND used_at IS NULL',
        [$pending['email']]
    );
    $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    DB::insert('signup_otps', [
        'email'        => $pending['email'],
        'otp_hash'     => hash('sha256', $otp),
        'expires_at'   => date('Y-m-d H:i:s', strtotime('+10 minutes')),
        'requested_ip' => client_ip(),
    ]);
    return send_signup_otp_email($pending, $otp);
}

function latest_signup_otp(string $email): ?array {
    return DB::one(
        'SELECT * FROM signup_otps
         WHERE email = ? AND used_at IS NULL AND expires_at > NOW()
         ORDER BY id DESC LIMIT 1',
        [$email]
    );
}

function clear_signup_otp_session(): void {
    unset($_SESSION['pending_signup'], $_SESSION['signup_otp_email'], $_SESSION['signup_otp_last_sent']);
}

function reset_session_valid(): bool {
    return !empty($_SESSION['reset_authorized_user_id'])
        && !empty($_SESSION['reset_authorized_until'])
        && time() < (int) $_SESSION['reset_authorized_until'];
}

// Helper: send the OTP email via PHP mail(). Best-effort — fails silently if mail() is unavailable.
function send_password_reset_email(array $user, string $otp): bool {
    $siteName = setting('site_name', 'SpiritualShaadi');
    $replyTo = setting('contact_email', $GLOBALS['CFG']['mail']['from'] ?? null);

    $subject = "Your {$siteName} password reset code";
    $body = "Namaste {$user['name']},\n\n"
          . "Your password reset code is:\n\n"
          . "    {$otp}\n\n"
          . "This code is valid for 10 minutes and can be used only once. Do not share it with anyone — our team will never ask for it.\n\n"
          . "If you did not request this, simply ignore this email — your password will not change.\n\n"
          . "With sincerity,\n"
          . $siteName . " team\n";

    return send_transactional_mail($user['email'], $subject, $body, $replyTo);
}

function send_signup_otp_email(array $pending, string $otp): bool {
    $siteName = setting('site_name', 'SpiritualShaadi');
    $replyTo = setting('contact_email', $GLOBALS['CFG']['mail']['from'] ?? null);

    $subject = "Your {$siteName} signup code";
    $body = "Namaste {$pending['name']},\n\n"
          . "Your signup verification code is:\n\n"
          . "    {$otp}\n\n"
          . "This code is valid for 10 minutes and can be used only once. Do not share it with anyone.\n\n"
          . "If you did not request this, you can ignore this email.\n\n"
          . "With sincerity,\n"
          . $siteName . " team\n";

    return send_transactional_mail($pending['email'], $subject, $body, $replyTo);
}

// ------------------- MEMBER DASHBOARD -------------------
$r->get('/dashboard', function () {
    Auth::require();
    $uid = Auth::id();
    $intRow = DB::one(
        'SELECT COALESCE(SUM(receiver_id = ? AND status = "sent"), 0) AS recv_cnt,
                COALESCE(SUM((sender_id = ? OR receiver_id = ?) AND status = "accepted"), 0) AS acc_cnt
           FROM interests
          WHERE receiver_id = ? OR sender_id = ?',
        [$uid, $uid, $uid, $uid, $uid]
    ) ?: ['recv_cnt' => 0, 'acc_cnt' => 0];
    $shRow = DB::one(
        'SELECT COALESCE(SUM(user_id = ?), 0) AS out_cnt,
                COALESCE(SUM(target_user_id = ?), 0) AS in_cnt
           FROM shortlists
          WHERE user_id = ? OR target_user_id = ?',
        [$uid, $uid, $uid, $uid]
    ) ?: ['out_cnt' => 0, 'in_cnt' => 0];
    $stats = [
        'interests_received' => (int)$intRow['recv_cnt'],
        'interests_accepted' => (int)$intRow['acc_cnt'],
        'shortlisted'        => (int)$shRow['out_cnt'],
        'profile_views'      => (int)(DB::val('SELECT views FROM profiles WHERE user_id = ?', [$uid]) ?: 0),
        'shortlisted_me'     => (int)$shRow['in_cnt'],
    ];
    $membership = membership_summary($uid);
    $blocked = blocked_user_ids($uid);
    $blockFilter = $blocked ? ' AND u.id NOT IN (' . implode(',', array_map('intval', $blocked)) . ')' : '';
    // Dashboard links directly to the dedicated Matches tab, so avoid querying unused match cards here.
    $matches = [];
    $recent_interests = DB::all("SELECT i.*, u.name, u.id AS uid, p.city, p.profession, p.dob, p.hide_last_name
                                   FROM interests i
                                   JOIN users u ON u.id = i.sender_id
                              LEFT JOIN profiles p ON p.user_id = u.id
                                  WHERE i.receiver_id = ?
                                    AND u.role = 'member' AND u.status = 'active'{$blockFilter}
                               ORDER BY i.created_at DESC LIMIT 5", [$uid]);
    preload_member_card_data($recent_interests, $uid, 'uid');
    $pendingPayment = DB::one("SELECT p.*, pk.name AS package_name, pk.price AS package_price 
                               FROM payments p 
                               LEFT JOIN packages pk ON pk.id = p.package_id 
                               WHERE p.user_id = ? AND p.status = 'created' AND p.gateway_payment_id IS NOT NULL AND p.gateway_payment_id != '' 
                               ORDER BY p.id DESC LIMIT 1", [$uid]);

    $approvedPhotoCount = (int) DB::val("SELECT COUNT(*) FROM photos WHERE user_id = ? AND status = 'approved'", [$uid]);
    $rejectedPhoto = null;
    if ($approvedPhotoCount === 0) {
        $rejectedPhoto = DB::one(
            "SELECT id, rejection_reason FROM photos WHERE user_id = ? AND status = 'rejected' ORDER BY id DESC LIMIT 1",
            [$uid]
        ) ?: null;
    } else {
        $latestPhoto = DB::one('SELECT id, status, rejection_reason FROM photos WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$uid]);
        if ($latestPhoto && ($latestPhoto['status'] ?? '') === 'rejected') {
            $rejectedPhoto = $latestPhoto;
        }
    }

    view('member/dashboard', compact('stats','matches','recent_interests','membership','pendingPayment','rejectedPhoto'));
});

// ------------------- BILLING (member payment history) -------------------
$r->get('/billing', function () {
    Auth::require();
    $uid = Auth::id();
    $membership = membership_summary($uid);
    $payments = DB::all("SELECT p.*,
                                COALESCE(
                                    pk.name,
                                    ad.name,
                                    CASE
                                        WHEN vr.tier = 'selfie'   THEN 'Selfie + Identity Verification'
                                        WHEN vr.tier = 'identity' THEN 'Identity Verification'
                                        ELSE 'Purchase'
                                    END
                                ) AS item_name
                           FROM payments p
                      LEFT JOIN packages pk ON pk.id = p.package_id
                      LEFT JOIN addons   ad ON ad.id = p.item_id AND p.purchase_type = 'addon'
                      LEFT JOIN verification_requests vr ON vr.id = p.item_id AND p.purchase_type = 'verification'
                          WHERE p.user_id = ?
                       ORDER BY p.created_at DESC
                          LIMIT 200", [$uid]);
    $subs = DB::all("SELECT s.*, pk.name AS package_name, pk.slug AS package_slug
                       FROM subscriptions s
                       JOIN packages pk ON pk.id = s.package_id
                      WHERE s.user_id = ?
                   ORDER BY s.starts_at DESC LIMIT 50", [$uid]);
    view('member/billing', compact('payments','subs','membership'));
});

$r->get('/visitors', function () {
    Auth::require();
    $uid = Auth::id();
    $plan = current_plan($uid);
    if (!plan_can($plan, 'see_who_viewed')) {
        flash('error', 'Profile visitors are available from Starter Premium and higher.');
        redirect('/packages');
    }
    $blocked = blocked_user_ids($uid);
    $blockFilter = $blocked ? ' AND u.id NOT IN (' . implode(',', array_map('intval', $blocked)) . ')' : '';
    $rows = DB::all("SELECT u.id, u.name, p.dob, p.city, p.profession, p.verified_tier,
                            p.visibility, p.photo_privacy, p.hide_last_name,
                            MAX(v.created_at) AS last_viewed_at,
                            COUNT(*) AS view_count
                       FROM profile_views_log v
                       JOIN users u ON u.id = v.viewer_user_id
                       JOIN profiles p ON p.user_id = u.id
                      WHERE v.viewed_user_id = ?
                        AND v.viewer_user_id != ?
                        AND u.role = 'member' AND u.status = 'active'{$blockFilter}
                   GROUP BY u.id, u.name, p.dob, p.city, p.profession, p.verified_tier, p.visibility, p.photo_privacy, p.hide_last_name
                   ORDER BY last_viewed_at DESC
                      LIMIT 100", [$uid, $uid]);
    preload_member_card_data($rows, $uid);
    view('member/visitors', ['rows' => $rows]);
});

$r->get('/shortlisted-by', function () {
    Auth::require();
    $uid = Auth::id();
    $plan = current_plan($uid);
    if (!plan_can($plan, 'see_who_shortlisted')) {
        flash('error', 'Who shortlisted you is available from Divine Plus and higher.');
        redirect('/packages');
    }
    $blocked = blocked_user_ids($uid);
    $blockFilter = $blocked ? ' AND u.id NOT IN (' . implode(',', array_map('intval', $blocked)) . ')' : '';
    $rows = DB::all("SELECT u.id, u.name, p.dob, p.city, p.profession, p.about_me, p.verified_tier,
                            p.visibility, p.photo_privacy, p.hide_last_name,
                            sh.created_at AS shortlisted_at
                       FROM shortlists sh
                       JOIN users u ON u.id = sh.user_id
                       JOIN profiles p ON p.user_id = u.id
                      WHERE sh.target_user_id = ?
                        AND u.role = 'member' AND u.status = 'active'{$blockFilter}
                   ORDER BY sh.created_at DESC
                      LIMIT 100", [$uid]);
    preload_member_card_data($rows, $uid);
    view('member/shortlisted_by', ['rows' => $rows]);
});

// ------------------- PROFILE EDIT -------------------
$r->get('/profile/edit', function () {
    Auth::require();
    $uid = Auth::id();
    $profile = DB::one('SELECT * FROM profiles WHERE user_id = ?', [$uid]);
    $spiritual = DB::one('SELECT * FROM spiritual_details WHERE user_id = ?', [$uid]);
    $horoscope = DB::one('SELECT * FROM horoscopes WHERE user_id = ?', [$uid]);
    // Always compute missing fields, not just when bounced from Express Interest.
    // Users who save a partial profile and browse away otherwise have no signal
    // that Express Interest is still gated on them.
    $missing = profile_missing_fields($uid);
    $photoCount = (int) DB::val("SELECT COUNT(*) FROM photos WHERE user_id = ? AND status != 'rejected'", [$uid]);
    view('profile/edit', compact('profile','spiritual','horoscope','missing','photoCount'));
});

$r->post('/profile/edit', function () {
    Auth::require();
    $uid = Auth::id();
    $allowed = ['gender','dob','height_cm','marital_status','mother_tongue','religion','community','caste','gotra','manglik',
                'country','state','city','education','profession','annual_income','family_type','family_status','diet','about_me','partner_pref'];
    $data = [];
    foreach ($allowed as $k) {
        if (isset($_POST[$k])) $data[$k] = $_POST[$k] === '' ? null : $_POST[$k];
    }

    // Dynamic Country & State resolution
    $country = trim((string)($_POST['country'] ?? 'India'));
    if ($country === 'Other') {
        $countryOther = trim((string)($_POST['country_other'] ?? ''));
        $country = ($countryOther !== '') ? $countryOther : 'Other';
    }
    $data['country'] = $country;

    if (strcasecmp($country, 'India') === 0) {
        $stateVal = trim((string)($_POST['state_india'] ?? $_POST['state'] ?? ''));
    } else {
        $stateVal = trim((string)($_POST['state_other'] ?? $_POST['state'] ?? ''));
    }
    $data['state'] = ($stateVal !== '') ? $stateVal : null;
    $profileExists = DB::val('SELECT id FROM profiles WHERE user_id = ?', [$uid]);
    if ($profileExists) {
        DB::update('profiles', $data, ['user_id' => $uid]);
    } else {
        $data['user_id'] = $uid;
        DB::insert('profiles', $data);
    }

    // also update user name
    if (!empty($_POST['name'])) {
        DB::update('users', ['name' => trim($_POST['name'])], ['id' => $uid]);
    }

    // Completeness now depends on photos too, so recompute after the write.
    recompute_profile_complete($uid);

    flash('success', profile_save_flash($uid, 'Profile saved'));
    redirect('/profile/edit');
});

// ------------------- SPIRITUAL DETAILS -------------------
$r->post('/profile/spiritual', function () {
    Auth::require();
    $uid = Auth::id();

    if (isset($_POST['spiritual_path']) && $_POST['spiritual_path'] === 'Other') {
        $_POST['spiritual_path'] = trim((string)($_POST['spiritual_path_other'] ?? ''));
    }

    if (isset($_POST['spiritual_organization']) && $_POST['spiritual_organization'] === 'Other') {
        $_POST['spiritual_organization'] = trim((string)($_POST['spiritual_organization_other'] ?? ''));
    }

    $fields = [
        'spiritual_path','guru','ishta_devata','daily_sadhana','favorite_scripture','fasting_practice','pilgrimage_done','mantra',
        'spiritual_organization','temple_visit_frequency','vegetarian','vegan','no_smoking','no_alcohol',
        'scripture_preference','festival_participation','spiritual_lifestyle',
    ];
    $data = ['user_id' => $uid];
    foreach ($fields as $k) {
        $data[$k] = in_array($k, ['vegetarian','vegan','no_smoking','no_alcohol'], true)
            ? (isset($_POST[$k]) ? 1 : 0)
            : ($_POST[$k] ?? null);
    }

    $exists = DB::val('SELECT id FROM spiritual_details WHERE user_id = ?', [$uid]);
    if ($exists) {
        unset($data['user_id']);
        DB::update('spiritual_details', $data, ['user_id' => $uid]);
    } else {
        DB::insert('spiritual_details', $data);
    }
    recompute_profile_complete($uid);
    flash('success', profile_save_flash($uid, 'Spiritual details saved'));
    redirect('/profile/edit#spiritual');
});

// ------------------- PHOTOS -------------------
$r->get('/profile/photos', function () {
    Auth::require();
    $uid = Auth::id();
    $photos = DB::all('SELECT * FROM photos WHERE user_id = ? ORDER BY is_primary DESC, id', [$uid]);
    $profile = DB::one('SELECT * FROM profiles WHERE user_id = ?', [$uid]) ?: [];
    // Also compute what's missing on the bio side, so a user sitting on the
    // gallery page sees the full "what still blocks Express Interest" picture,
    // not just their photo count.
    $missing = profile_missing_fields($uid);
    $photoLimit = profile_photo_limit($uid);
    $plan = current_plan($uid);
    view('profile/photos', compact('photos','profile','missing','photoLimit','plan'));
});

$r->post('/profile/photos/privacy', function () {
    Auth::require();
    $uid = Auth::id();
    $mode = ($_POST['photo_privacy'] ?? 'all_members') === 'accepted_only' ? 'accepted_only' : 'all_members';
    if (DB::val('SELECT id FROM profiles WHERE user_id = ?', [$uid])) {
        DB::update('profiles', ['photo_privacy' => $mode], ['user_id' => $uid]);
    } else {
        DB::insert('profiles', ['user_id' => $uid, 'photo_privacy' => $mode]);
    }
    sync_member_photo_storage($uid);
    flash('success', $mode === 'accepted_only'
        ? 'Photo privacy enabled — your photos are now protected and visible only to accepted matches.'
        : 'Photo privacy updated — your photos are visible to registered members (unless individually locked).');
    redirect('/profile/photos');
});

$r->post('/profile/photos/{id}/toggle-private', function ($a) {
    Auth::require();
    $uid = Auth::id();
    $row = DB::one('SELECT * FROM photos WHERE id = ? AND user_id = ?', [(int)$a['id'], $uid]);
    if ($row) {
        $newVal = empty($row['is_private']) ? 1 : 0;
        DB::update('photos', ['is_private' => $newVal], ['id' => $row['id']]);
        sync_member_photo_storage($uid);
        flash('success', $newVal ? 'Photo locked — visible only to accepted matches.' : 'Photo unlocked — visible according to your profile photo privacy.');
    }
    redirect('/profile/photos');
});

$r->post('/profile/photos', function () {
    Auth::require();
    $cfg = $GLOBALS['CFG']['uploads'];
    $uid = Auth::id();
    $existing = (int) DB::val("SELECT COUNT(*) FROM photos WHERE user_id = ? AND status != 'rejected'", [$uid]);
    $photoLimit = profile_photo_limit($uid);
    if ($photoLimit !== null && $existing >= $photoLimit) {
        flash('error','Your current plan allows at most ' . $photoLimit . ' photos. Upgrade for unlimited profile photos.');
        redirect('/profile/photos');
    }
    if (empty($_FILES['photo']['name'])) { flash('error','Choose a photo.'); redirect('/profile/photos'); }
    $f = $_FILES['photo'];
    if ($f['error'] !== UPLOAD_ERR_OK) { flash('error','Upload failed.'); redirect('/profile/photos'); }
    if ($f['size'] > $cfg['max_bytes']) { flash('error','Photo too large (max 4MB).'); redirect('/profile/photos'); }
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $cfg['allowed'])) { flash('error','JPG / PNG / WEBP only.'); redirect('/profile/photos'); }

    $photoPrivacy = (string)(DB::val('SELECT photo_privacy FROM profiles WHERE user_id = ?', [$uid]) ?: 'all_members');
    $isPrivate = ($photoPrivacy === 'accepted_only') || !empty($_POST['is_private']);
    if ($isPrivate) {
        $targetDir = ensure_private_photo_dir();
        $relPrefix = 'private/';
    } else {
        $targetDir = $cfg['avatar_dir'];
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0777, true);
        }
        @chmod($targetDir, 0777);
        $relPrefix = 'avatars/';
    }
    $baseName = $uid . '_' . bin2hex(random_bytes(6));
    $savedName = process_and_save_profile_photo($f['tmp_name'], $ext, $targetDir, $baseName);
    if (!$savedName) {
        flash('error', 'Upload failed: Server could not write to uploads directory. Please ensure persistent storage permissions.');
        redirect('/profile/photos');
    }
    $hasPrimary = (bool) DB::val("SELECT 1 FROM photos WHERE user_id = ? AND is_primary = 1 AND status = 'approved'", [$uid]);
    $isFirst = $hasPrimary ? 0 : 1;
    DB::insert('photos', [
        'user_id'    => $uid,
        'path'       => $relPrefix . $savedName,
        'is_primary' => $isFirst,
        'status'     => 'approved',
        'is_private' => (!empty($_POST['is_private']) ? 1 : 0),
    ]);
    recompute_profile_complete($uid);
    $nowHave = $existing + 1;
    flash('success', profile_save_flash($uid, 'Photo uploaded (' . $nowHave . ' of ' . PROFILE_PHOTO_MAX . ')'));
    redirect('/profile/photos');
});

$r->post('/profile/photos/{id}/primary', function ($a) {
    Auth::require();
    $uid = Auth::id();
    $target = DB::one("SELECT id FROM photos WHERE id = ? AND user_id = ? AND status = 'approved'", [(int)$a['id'], $uid]);
    if ($target) {
        DB::q('UPDATE photos SET is_primary = 0 WHERE user_id = ?', [$uid]);
        DB::q('UPDATE photos SET is_primary = 1 WHERE id = ? AND user_id = ?', [(int)$target['id'], $uid]);
    } else {
        flash('error', 'Only active photos can be set as primary.');
    }
    redirect('/profile/photos');
});

$r->post('/profile/photos/{id}/delete', function ($a) {
    Auth::require();
    $uid = Auth::id();
    $row = DB::one('SELECT * FROM photos WHERE id = ? AND user_id = ?', [$a['id'], $uid]);
    if ($row) {
        delete_photo_files((string)$row['path']);
        DB::q('DELETE FROM photos WHERE id = ?', [$row['id']]);
        // If we just removed the primary, promote the oldest remaining approved photo.
        if ((int)$row['is_primary'] === 1) {
            $next = DB::val("SELECT id FROM photos WHERE user_id = ? AND status = 'approved' ORDER BY id LIMIT 1", [$uid]);
            if ($next) DB::q('UPDATE photos SET is_primary = 1 WHERE id = ?', [$next]);
        }
        recompute_profile_complete($uid);
    }
    redirect('/profile/photos');
});

// ------------------- BROWSE / SEARCH -------------------
$r->get('/browse', function () {
    Auth::require();
    $viewerPlan = current_plan(Auth::id());
    $advancedAllowed = plan_can($viewerPlan, 'advanced_search');
    $advancedKeys = [
        'education','profession','community','guru','organization','temple_frequency',
        'scripture','lifestyle','min_height','max_height','vegetarian','vegan','no_smoking','no_alcohol',
    ];
    $advancedRequested = false;
    foreach ($advancedKeys as $key) {
        if (isset($_GET[$key]) && trim((string)$_GET[$key]) !== '') {
            $advancedRequested = true;
            break;
        }
    }
    if ($advancedRequested && !$advancedAllowed) {
        flash('error', 'Advanced search filters are available from Divine Plus and higher.');
        redirect('/packages');
    }

    $me  = DB::one('SELECT * FROM profiles WHERE user_id = ?', [Auth::id()]);
    $viewerIncomplete = !Auth::isAdmin() && (!$me || !(int)($me['profile_complete'] ?? 0));
    $page = max(1, (int)($_GET['page'] ?? 1));
    if ($page > 1 && $viewerIncomplete) {
        $missingFields = profile_missing_fields(Auth::id());
        $labels = array_slice(array_values($missingFields), 0, 4);
        $extraCount = max(0, count($missingFields) - count($labels));
        $msg = 'Please complete your profile to see Page ' . $page . ' onwards';
        if ($labels) {
            $msg .= ' (missing: ' . implode(', ', $labels) . ($extraCount > 0 ? ' +' . $extraCount . ' more' : '') . ')';
        }
        $msg .= '.';
        flash('error', $msg);
        redirect(isset($missingFields['photos']) && count($missingFields) === 1 ? '/profile/photos' : '/profile/edit');
    }

    $opp = opposite_gender($me['gender'] ?? null);
    $blocked = blocked_user_ids(Auth::id());
    $blockFilter = $blocked ? 'u.id NOT IN (' . implode(',', array_map('intval', $blocked)) . ')' : null;
    // Show every active member — even those still finishing their bio. Cards flag
    // "in progress" profiles and gated actions ask the viewer to complete their own first.
    $where  = ["u.status = 'active'", "u.role = 'member'", 'u.id != :me', "COALESCE(p.visibility, 'members') != 'hidden'"];
    if ($blockFilter) $where[] = $blockFilter;
    $params = ['me' => Auth::id()];

    if ($opp) {
        $where[] = 'p.gender = :g';
        $params['g'] = $opp;
    }

    if (!empty($_GET['city']))     { $where[] = 'p.city LIKE :city';   $params['city']   = '%' . $_GET['city'] . '%'; }
    if (!empty($_GET['religion'])) { $where[] = 'p.religion = :rel';   $params['rel']    = $_GET['religion']; }
    if (!empty($_GET['diet']))     { $where[] = 'p.diet = :diet';      $params['diet']   = $_GET['diet']; }
    if (!empty($_GET['path']))     { $where[] = 's.spiritual_path LIKE :sp'; $params['sp'] = '%' . $_GET['path'] . '%'; }
    if (!empty($_GET['min_age']))  { $where[] = 'TIMESTAMPDIFF(YEAR, p.dob, CURDATE()) >= :min'; $params['min'] = (int)$_GET['min_age']; }
    if (!empty($_GET['max_age']))  { $where[] = 'TIMESTAMPDIFF(YEAR, p.dob, CURDATE()) <= :max'; $params['max'] = (int)$_GET['max_age']; }

    if ($advancedAllowed) {
        if (!empty($_GET['education']))  { $where[] = 'p.education LIKE :edu';     $params['edu'] = '%' . $_GET['education'] . '%'; }
        if (!empty($_GET['profession'])) { $where[] = 'p.profession LIKE :prof';   $params['prof'] = '%' . $_GET['profession'] . '%'; }
        if (!empty($_GET['community']))  { $where[] = 'p.community LIKE :comm';    $params['comm'] = '%' . $_GET['community'] . '%'; }
        if (!empty($_GET['guru']))       { $where[] = 's.guru LIKE :guru';         $params['guru'] = '%' . $_GET['guru'] . '%'; }
        if (!empty($_GET['organization'])) {
            $where[] = 's.spiritual_organization LIKE :org';
            $params['org'] = '%' . $_GET['organization'] . '%';
        }
        if (!empty($_GET['temple_frequency'])) {
            $where[] = 's.temple_visit_frequency = :temple';
            $params['temple'] = $_GET['temple_frequency'];
        }
        if (!empty($_GET['scripture'])) {
            $where[] = 's.scripture_preference LIKE :scripture';
            $params['scripture'] = '%' . $_GET['scripture'] . '%';
        }
        if (!empty($_GET['lifestyle'])) {
            $where[] = 's.spiritual_lifestyle LIKE :lifestyle';
            $params['lifestyle'] = '%' . $_GET['lifestyle'] . '%';
        }
        if (!empty($_GET['min_height'])) { $where[] = 'p.height_cm >= :min_h'; $params['min_h'] = (int)$_GET['min_height']; }
        if (!empty($_GET['max_height'])) { $where[] = 'p.height_cm <= :max_h'; $params['max_h'] = (int)$_GET['max_height']; }
        foreach (['vegetarian','vegan','no_smoking','no_alcohol'] as $flag) {
            if (!empty($_GET[$flag])) $where[] = "s.`{$flag}` = 1";
        }
    }

    $per  = 9;
    $total = (int) DB::val("SELECT COUNT(*) FROM users u JOIN profiles p ON p.user_id = u.id
                            LEFT JOIN spiritual_details s ON s.user_id = u.id
                            WHERE " . implode(' AND ', $where), $params);
    $pg = paginate($total, $per, $page);

    $priorityJoin = profile_priority_join_sql();
    $prioritySelect = profile_priority_select_sql();
    $rows = DB::all("SELECT u.id, u.name, p.dob, p.gender, p.city, p.state, p.country, p.height_cm,
                            p.profession, p.education, p.about_me, p.religion, p.community, p.profile_complete,
                            p.verified_tier, p.visibility, p.photo_privacy, p.hide_last_name,
                            s.spiritual_path, s.guru,
                            {$prioritySelect}
                       FROM users u
                       JOIN profiles p ON p.user_id = u.id
                  LEFT JOIN spiritual_details s ON s.user_id = u.id
                  {$priorityJoin}
                      WHERE " . implode(' AND ', $where) . "
                   ORDER BY " . profile_priority_order_sql('u.created_at DESC') . "
                      LIMIT {$pg['limit']} OFFSET {$pg['offset']}", $params);
    preload_member_card_data($rows, Auth::id());

    $missingCount = $viewerIncomplete ? count(profile_missing_fields(Auth::id())) : 0;

    view('browse/index', [
        'rows' => $rows,
        'page' => $pg,
        'total' => $total,
        'viewerPlan' => $viewerPlan,
        'advancedAllowed' => $advancedAllowed,
        'viewerIncomplete' => $viewerIncomplete,
        'missingCount' => $missingCount,
    ]);
});

// ------------------- MEMBER PROFILE VIEW -------------------
$r->get('/member/{id}', function ($a) {
    Auth::require();
    $meId = Auth::id();
    $targetId = (int) $a['id'];
    if ($targetId === $meId) {
        redirect('/profile/edit');
    }
    if (!Auth::isAdmin() && is_blocked_between($meId, $targetId)) {
        flash('error', 'This profile is not available.');
        redirect('/browse');
    }
    $viewer = active_member_profile($meId);
    $viewerIncomplete = !Auth::isAdmin() && (!$viewer || !(int)($viewer['profile_complete'] ?? 0));
    // p.* first, then u.* — so duplicate keys (id, created_at, updated_at) resolve to the users row.
    // We intentionally do NOT filter on profile_complete here: when someone receives an
    // interest from a member who is still finishing their bio, the receiver should still
    // be able to land on the page (with a soft "still preparing" notice) instead of a 404.
    $u = DB::one("SELECT p.*, u.id, u.name, u.email, u.phone, u.role, u.status, u.created_at, u.updated_at
                    FROM users u JOIN profiles p ON p.user_id = u.id
                   WHERE u.id = ? AND u.role = 'member' AND u.status = 'active'", [$targetId]);
    if (!$u) { http_response_code(404); view('errors/404'); return; }

    $interest = interest_between($meId, $targetId);
    if (!Auth::isAdmin() && ($u['visibility'] ?? 'members') === 'hidden' && !$interest) {
        flash('error', 'This profile is currently hidden by the member.');
        redirect('/browse');
    }

    $viewerPlan = current_plan($meId);
    $canViewAllPhotos = Auth::isAdmin() || plan_can($viewerPlan, 'view_all_photos');

    $isComplete = (int)($u['profile_complete'] ?? 0) === 1;
    $sp = DB::one('SELECT * FROM spiritual_details WHERE user_id = ?', [$targetId]);
    $allPhotos = DB::all("SELECT * FROM photos WHERE user_id = ? AND status = 'approved' ORDER BY is_primary DESC, id", [$targetId]);
    $eligiblePhotos = [];
    $lockedPhotoCount = 0;
    foreach ($allPhotos as $ph) {
        if (can_view_photo_row($ph, $meId, $u)) {
            $eligiblePhotos[] = $ph;
        } else {
            $lockedPhotoCount++;
        }
    }

    $visiblePhotos = [];
    $lockedPlanCount = 0;
    foreach ($eligiblePhotos as $idx => $ph) {
        if ($idx > 0 && !$canViewAllPhotos) {
            $lockedPlanCount++;
            continue;
        }
        $ph['view_url']  = member_photo_url($ph, $meId, $u, false);
        $ph['thumb_url'] = member_photo_url($ph, $meId, $u, true);
        $visiblePhotos[] = $ph;
    }
    $photos = $visiblePhotos;

    $viewerIncognito = !empty($viewer['incognito_mode']) && plan_can($viewerPlan, 'incognito');
    if (!$viewerIncognito && !Auth::isAdmin()) {
        DB::q('UPDATE profiles SET views = views + 1 WHERE user_id = ?', [$targetId]);
        DB::insert('profile_views_log', [
            'viewer_user_id' => $meId,
            'viewed_user_id' => $targetId,
        ]);
    }

    $shortlisted = (bool) DB::val('SELECT 1 FROM shortlists WHERE user_id = ? AND target_user_id = ?', [$meId, $targetId]);
    $canMessage = $interest && $interest['status'] === 'accepted';
    $contactPermission = can_unlock_member_contact($meId, $u, $interest);
    $contactUnlocked = contact_unlocked($meId, $targetId);
    $contactsLeft = contacts_left($meId, $viewerPlan, current_subscription($meId));
    $targetBadge = membership_badge($targetId);
    $targetFeatured = is_featured($targetId);
    $targetBoosted = is_boosted($targetId);
    $displayName = display_member_name($u, $meId, $targetId);

    // Compute previous and next profile IDs for swipe and quick switching (Jeevansathi style)
    $oppGender = opposite_gender($viewer['gender'] ?? null);
    $blocked = blocked_user_ids($meId);
    $browseWhere = ["u.status = 'active'", "u.role = 'member'", 'u.id != :me', "COALESCE(p.visibility, 'members') != 'hidden'"];
    if ($blocked) {
        $browseWhere[] = 'u.id NOT IN (' . implode(',', array_map('intval', $blocked)) . ')';
    }
    $browseParams = ['me' => $meId];
    if ($oppGender) {
        $browseWhere[] = 'p.gender = :opp';
        $browseParams['opp'] = $oppGender;
    }
    $prevParams = array_merge($browseParams, ['cur' => $targetId]);
    $prevId = (int) DB::val("SELECT u.id FROM users u JOIN profiles p ON p.user_id = u.id
                             WHERE " . implode(' AND ', $browseWhere) . " AND u.id > :cur
                             ORDER BY u.id ASC LIMIT 1", $prevParams);
    $nextParams = array_merge($browseParams, ['cur' => $targetId]);
    $nextId = (int) DB::val("SELECT u.id FROM users u JOIN profiles p ON p.user_id = u.id
                             WHERE " . implode(' AND ', $browseWhere) . " AND u.id < :cur
                             ORDER BY u.id DESC LIMIT 1", $nextParams);

    view('member/show', compact(
        'u','sp','photos','lockedPhotoCount','lockedPlanCount','viewerIncomplete','interest','shortlisted','canMessage','isComplete',
        'viewerPlan','contactUnlocked','contactPermission','contactsLeft','targetBadge','targetFeatured','targetBoosted',
        'prevId','nextId','displayName'
    ));
});

// ------------------- PROFILE REPORT & SAFETY CONCERNS -------------------
$r->post('/member/{id}/report', function ($a) {
    Auth::require();
    $me = Auth::id();
    $targetId = (int)$a['id'];
    if ($me === $targetId) {
        flash('error', 'You cannot report your own profile.');
        redirect('/member/' . $targetId);
    }

    $category = trim($_POST['category'] ?? 'other');
    $allowed = ['child_safety', 'inappropriate_content', 'harassment', 'fake_profile', 'scam', 'other'];
    if (!in_array($category, $allowed, true)) {
        $category = 'other';
    }
    $details = trim($_POST['details'] ?? '');

    try {
        DB::insert('profile_reports', [
            'reporter_user_id' => $me,
            'reported_user_id' => $targetId,
            'category'         => $category,
            'details'          => $details,
            'status'           => 'open',
            'created_at'       => date('Y-m-d H:i:s'),
        ]);

        if ($category === 'child_safety') {
            error_log("[CHILD SAFETY ALERT] Urgent user report from user $me against user $targetId: $details");
        }

        flash('success', 'Thank you. Your report has been submitted to our safety moderation team for priority review.');
    } catch (\Throwable $e) {
        flash('success', 'Thank you for your report. Our safety team will review this concern promptly.');
    }

    redirect('/member/' . $targetId);
});

// ------------------- INTERESTS -------------------
$r->post('/interest/send/{id}', function ($a) {
    Auth::require();
    $uid = Auth::id();
    $targetId = (int) $a['id'];
    if ($targetId === $uid) {
        flash('error', 'You cannot express interest in your own profile.');
        redirect('/browse');
    }
    if (is_blocked_between($uid, $targetId)) {
        flash('error', 'This profile is not available.');
        redirect('/browse');
    }

    $me = active_member_profile($uid);
    // Use the live check (not the stored flag) so legacy accounts that pre-date
    // the 2-photo requirement can't slip past. The edit/photos pages recompute
    // this themselves, so we don't need to stash — just point the user there.
    $missing = $me ? profile_missing_fields($uid) : profile_required_fields();
    if (!$me || $missing) {
        $labels = array_values($missing);
        $msg = 'Please complete your profile before expressing interest';
        if ($labels) $msg .= ' — still needed: ' . implode(', ', $labels) . '.';
        flash('error', $msg);
        redirect(isset($missing['photos']) && count($missing) === 1 ? '/profile/photos' : '/profile/edit');
    }
    $target = active_member_profile($targetId);
    if (!$target || !(int)($target['profile_complete'] ?? 0)) {
        flash('error', 'This profile is not available for interests right now.');
        redirect('/browse');
    }
    if (!empty($me['gender']) && !empty($target['gender']) && $me['gender'] === $target['gender']) {
        flash('error', 'You can express interest only in compatible profiles.');
        redirect('/member/' . $targetId);
    }

    $accepted = accepted_interest_between($uid, $targetId);
    if ($accepted) {
        flash('success', 'You are already connected. You can message each other now.');
        redirect('/messages/' . $targetId);
    }

    $outbound = DB::one('SELECT * FROM interests WHERE sender_id = ? AND receiver_id = ? ORDER BY id DESC LIMIT 1', [$uid, $targetId]);
    $inbound = DB::one('SELECT * FROM interests WHERE sender_id = ? AND receiver_id = ? ORDER BY id DESC LIMIT 1', [$targetId, $uid]);

    if ($inbound && $inbound['status'] === 'sent') {
        DB::update('interests', ['status' => 'accepted'], ['id' => $inbound['id']]);
        flash('success', 'Interest accepted. You can now message each other.');
        redirect('/messages/' . $targetId);
    }
    if ($outbound && $outbound['status'] === 'sent') {
        flash('success', 'Interest already sent.');
        redirect('/member/' . $targetId);
    }

    $plan = current_plan($uid);
    if (!consume_interest_quota($uid, $plan)) {
        flash('error', 'You have used your 10 free interests for this month. Upgrade for unlimited interests.');
        redirect('/packages');
    }

    if ($outbound && in_array($outbound['status'], ['declined', 'cancelled'], true)) {
        DB::update('interests', ['status' => 'sent'], ['id' => $outbound['id']]);
    } elseif ($inbound && in_array($inbound['status'], ['declined', 'cancelled'], true)) {
        DB::q(
            "UPDATE interests
                SET sender_id = ?, receiver_id = ?, status = 'sent'
              WHERE id = ?",
            [$uid, $targetId, $inbound['id']]
        );
    } else {
        DB::insert('interests', ['sender_id' => $uid, 'receiver_id' => $targetId, 'status' => 'sent']);
    }
    flash('success', 'Interest sent.');
    redirect('/member/' . $targetId);
});

$r->post('/interest/{id}/accept', function ($a) {
    Auth::require();
    $interest = DB::one("SELECT * FROM interests WHERE id = ? AND receiver_id = ? AND status = 'sent'", [$a['id'], Auth::id()]);
    if (!$interest) {
        flash('error', 'That interest is no longer pending.');
        redirect('/interests');
    }
    if (is_blocked_between(Auth::id(), (int)$interest['sender_id'])) {
        flash('error', 'This profile is not available.');
        redirect('/interests');
    }
    DB::update('interests', ['status' => 'accepted'], ['id' => $interest['id']]);
    flash('success', 'Interest accepted. You can now message each other.');
    redirect('/messages/' . (int)$interest['sender_id']);
});

$r->post('/interest/{id}/decline', function ($a) {
    Auth::require();
    DB::q("UPDATE interests SET status='declined' WHERE id = ? AND receiver_id = ? AND status = 'sent'", [$a['id'], Auth::id()]);
    redirect('/interests');
});

$r->get('/interests', function () {
    Auth::require();
    $uid = Auth::id();
    $blocked = blocked_user_ids($uid);
    $blockFilter = $blocked ? ' AND u.id NOT IN (' . implode(',', array_map('intval', $blocked)) . ')' : '';
    $received = DB::all("SELECT i.*, u.name, p.dob, p.city, p.profession, p.verified_tier, p.hide_last_name
                         FROM interests i
                         JOIN users u ON u.id = i.sender_id
                         JOIN profiles p ON p.user_id = u.id
                        WHERE i.receiver_id = ?
                          AND u.role = 'member' AND u.status = 'active'{$blockFilter}
                     ORDER BY i.created_at DESC", [$uid]);
    $sent     = DB::all("SELECT i.*, u.name, p.dob, p.city, p.profession, p.verified_tier, p.hide_last_name
                         FROM interests i
                         JOIN users u ON u.id = i.receiver_id
                         JOIN profiles p ON p.user_id = u.id
                        WHERE i.sender_id = ?
                          AND u.role = 'member' AND u.status = 'active'{$blockFilter}
                     ORDER BY i.created_at DESC", [$uid]);
    view('member/interests', compact('received','sent'));
});

// ------------------- SHORTLIST -------------------
$r->post('/shortlist/{id}', function ($a) {
    Auth::require();
    $targetId = (int) $a['id'];
    if ($targetId === Auth::id()) redirect('/browse');
    if (is_blocked_between(Auth::id(), $targetId)) {
        flash('error', 'This profile is not available.');
        redirect('/browse');
    }
    if (!active_member_profile($targetId)) {
        flash('error', 'This profile is not available.');
        redirect('/browse');
    }
    $exists = DB::val('SELECT id FROM shortlists WHERE user_id = ? AND target_user_id = ?', [Auth::id(), $targetId]);
    if ($exists) {
        DB::q('DELETE FROM shortlists WHERE id = ?', [$exists]);
    } else {
        $plan = current_plan(Auth::id());
        $left = shortlists_left(Auth::id(), $plan);
        if ($left !== null && $left <= 0) {
            flash('error', 'Your free plan can shortlist up to 20 profiles. Upgrade for unlimited shortlists.');
            redirect('/packages');
        }
        DB::insert('shortlists', ['user_id' => Auth::id(), 'target_user_id' => $targetId]);
    }
    redirect('/member/' . $targetId);
});

$r->get('/shortlist', function () {
    Auth::require();
    $uid = Auth::id();
    $blocked = blocked_user_ids($uid);
    $blockFilter = $blocked ? ' AND u.id NOT IN (' . implode(',', array_map('intval', $blocked)) . ')' : '';
    $rows = DB::all("SELECT u.id, u.name, p.dob, p.city, p.profession, p.about_me, p.height_cm, p.verified_tier,
                            p.visibility, p.photo_privacy, p.hide_last_name, s.spiritual_path
                     FROM shortlists sh
                     JOIN users u ON u.id = sh.target_user_id
                LEFT JOIN profiles p ON p.user_id = u.id
                LEFT JOIN spiritual_details s ON s.user_id = u.id
                    WHERE sh.user_id = ?{$blockFilter} ORDER BY sh.created_at DESC", [$uid]);
    preload_member_card_data($rows, $uid);
    view('member/shortlist', ['rows' => $rows]);
});

// ------------------- MESSAGES -------------------
$r->get('/messages', function () {
    Auth::require();
    view('messages/index', ['threads' => message_threads(Auth::id())]);
});

$r->get('/messages/{id}', function ($a) {
    Auth::require();
    $otherId = (int) $a['id'];
    if (is_blocked_between(Auth::id(), $otherId)) {
        flash('error', 'This conversation is unavailable.');
        redirect('/messages');
    }
    $other = active_member_profile($otherId);
    if (!$other) {
        // Sender's account may be paused, blocked or missing a profile row — don't dead-end
        // on a 404 here, which is exactly what made "Accept" feel broken: the connection was
        // saved fine, we just had nowhere to land them.
        flash('error', 'That member is no longer available for chat.');
        redirect('/messages');
    }
    $interest = accepted_interest_between(Auth::id(), $otherId);
    if (!$interest) {
        flash('error', 'Messaging opens after one of you accepts an interest.');
        redirect('/member/' . $otherId);
    }
    $msgs = DB::all('SELECT * FROM messages WHERE (sender_id = ? AND receiver_id = ?) OR (sender_id = ? AND receiver_id = ?) ORDER BY created_at ASC',
        [Auth::id(), $otherId, $otherId, Auth::id()]);
    DB::q('UPDATE messages SET read_at = NOW() WHERE receiver_id = ? AND sender_id = ? AND read_at IS NULL', [Auth::id(), $otherId]);
    clear_unread_messages_cache(Auth::id());
    $threads = message_threads(Auth::id());
    view('messages/show', ['other' => $other, 'msgs' => $msgs, 'interest' => $interest, 'threads' => $threads]);
});

$r->post('/messages/{id}', function ($a) {
    Auth::require();
    $otherId = (int) $a['id'];
    if (is_blocked_between(Auth::id(), $otherId)) {
        flash('error', 'This conversation is unavailable.');
        redirect('/messages');
    }
    if (!active_member_profile($otherId)) {
        flash('error', 'That member is no longer available for chat.');
        redirect('/messages');
    }
    if (!can_message_member(Auth::id(), $otherId)) {
        flash('error', 'Messaging opens after one of you accepts an interest.');
        redirect('/member/' . $otherId);
    }
    $body = trim($_POST['body'] ?? '');
    if ($body === '') {
        flash('error', 'Please type something before sending.');
        redirect('/messages/' . $otherId);
    }
    // Match the HTML maxlength but re-enforce here so a scripted client cannot
    // silently drop a novel into the messages table.
    if (mb_strlen($body) > 2000) {
        $body = mb_substr($body, 0, 2000);
    }
    DB::insert('messages', ['sender_id' => Auth::id(), 'receiver_id' => $otherId, 'body' => $body]);
    clear_unread_messages_cache($otherId);
    redirect('/messages/' . $otherId);
});

// ------------------- ACCOUNT SETTINGS & PRIVACY -------------------
$r->get('/settings', function () {
    Auth::require();
    $uid = Auth::id();
    $profile = DB::one('SELECT * FROM profiles WHERE user_id = ?', [$uid]) ?: [];
    $plan = current_plan($uid);
    $blockedUsers = [];
    try {
        $blockedUsers = DB::all(
            "SELECT b.blocked_user_id AS id, b.created_at AS blocked_at, u.name, p.city, p.hide_last_name
               FROM blocked_users b
               JOIN users u ON u.id = b.blocked_user_id
          LEFT JOIN profiles p ON p.user_id = u.id
              WHERE b.user_id = ?
           ORDER BY b.created_at DESC",
            [$uid]
        );
    } catch (Throwable $e) {}
    view('member/settings', compact('profile', 'plan', 'blockedUsers'));
});

$r->post('/settings', function () {
    Auth::require();
    $u = Auth::user();
    $data = ['name' => trim($_POST['name'] ?? $u['name']), 'phone' => trim($_POST['phone'] ?? $u['phone'])];
    DB::update('users', $data, ['id' => Auth::id()]);
    if (!empty($_POST['new_password']) && password_verify($_POST['current_password'] ?? '', $u['password_hash'])) {
        DB::update('users', ['password_hash' => password_hash($_POST['new_password'], PASSWORD_BCRYPT)], ['id' => Auth::id()]);
        Auth::revokeAllRememberTokens(Auth::id());
        flash('success','Password updated.');
    } else {
        flash('success','Account updated.');
    }
    redirect('/settings');
});

$r->post('/settings/privacy', function () {
    Auth::require();
    $uid = Auth::id();
    $plan = current_plan($uid);

    $vis = $_POST['visibility'] ?? 'members';
    if (!in_array($vis, ['public', 'members', 'hidden'], true)) {
        $vis = 'members';
    }
    $photoPrivacy = ($_POST['photo_privacy'] ?? 'all_members') === 'accepted_only' ? 'accepted_only' : 'all_members';
    $contactPrivacy = $_POST['contact_privacy'] ?? 'paid_members';
    if (!in_array($contactPrivacy, ['paid_members', 'accepted_only', 'hidden'], true)) {
        $contactPrivacy = 'paid_members';
    }

    $sharePhone = isset($_POST['share_phone']) ? 1 : 0;
    $shareEmail = isset($_POST['share_email']) ? 1 : 0;
    $hideLastName = isset($_POST['hide_last_name']) ? 1 : 0;

    $wantIncognito = isset($_POST['incognito_mode']) ? 1 : 0;
    $canIncognito = plan_can($plan, 'incognito');
    $incognitoMode = ($wantIncognito && $canIncognito) ? 1 : 0;

    $privacyData = [
        'visibility'      => $vis,
        'photo_privacy'   => $photoPrivacy,
        'contact_privacy' => $contactPrivacy,
        'share_phone'     => $sharePhone,
        'share_email'     => $shareEmail,
        'hide_last_name'  => $hideLastName,
        'incognito_mode'  => $incognitoMode,
    ];

    if (DB::val('SELECT id FROM profiles WHERE user_id = ?', [$uid])) {
        DB::update('profiles', $privacyData, ['user_id' => $uid]);
    } else {
        $privacyData['user_id'] = $uid;
        DB::insert('profiles', $privacyData);
    }

    sync_member_photo_storage($uid);

    if ($wantIncognito && !$canIncognito) {
        flash('success', 'Core privacy settings saved! Note: Incognito Browsing requires Soul Elite or Eternal Premium.');
    } else {
        flash('success', 'Your privacy settings have been updated.');
    }
    redirect('/settings#privacy');
});
