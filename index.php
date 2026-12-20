<?php
// ==============================================================
// SINGLE-FILE WEBAPP DIRECTORY with DeepSeek AI descriptions
// Place this as /home/.../public_html/index.php
// ==============================================================

// ======================== CONFIGURATION =======================
$portalConfigFile = dirname(__DIR__) . '/private/portal-config.php';
$portalConfig = is_file($portalConfigFile) ? require $portalConfigFile : [];
if (!is_array($portalConfig)) {
    $portalConfig = [];
}
define('DEEPSEEK_API_KEY', (string) ($portalConfig['deepseek_api_key'] ?? ''));
define('ADMIN_PASSWORD_HASH', (string) ($portalConfig['admin_password_hash'] ?? ''));
define('CACHE_FILE', __DIR__ . '/apps_cache.json');
define('HIDDEN_FILE', __DIR__ . '/hidden_folders.json');
define('EXTERNAL_FILE', __DIR__ . '/external_apps.json');
define('OVERRIDE_FILE', __DIR__ . '/folder_overrides.json');
define('AI_RATE_FILE', __DIR__ . '/ai_rate.json');
define('ROOT_PATH', __DIR__);
define('CACHE_TTL', 86400); // 24 hours
define('AI_RATE_MAX', 12);
define('AI_RATE_WINDOW', 600);
// ==============================================================

// --- Bootstrap ---
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$action = $_GET['action'] ?? '';
$admin = isset($_GET['admin']);
$is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

// Load hidden list
$hidden = file_exists(HIDDEN_FILE) ? json_decode(file_get_contents(HIDDEN_FILE), true) : [];
if (!is_array($hidden)) {
    $hidden = [];
}

// ---------- ADMIN HANDLER ----------
if ($admin || $action === 'login') {
    // Login form / check
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
        if (!csrf_ok()) {
            $login_error = 'Invalid session. Refresh and try again.';
            if ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => $login_error]);
                exit;
            }
        } elseif (is_string($_POST['password']) && ADMIN_PASSWORD_HASH !== '' && password_verify($_POST['password'], ADMIN_PASSWORD_HASH)) {
            session_regenerate_id(true);
            $_SESSION['admin_logged'] = true;
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            if ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => true, 'redirect' => '?admin=1']);
                exit;
            }
            header('Location: ?admin=1');
            exit;
        } else {
            if ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'Invalid password.']);
                exit;
            }
            $login_error = 'Invalid password.';
        }
    }

    // Logout
    if ($action === 'logout') {
        session_destroy();
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'redirect' => '?']);
            exit;
        }
        header('Location: ?');
        exit;
    }

    // Admin panel – require login
    if (!isset($_SESSION['admin_logged']) || $_SESSION['admin_logged'] !== true) {
        // Show login form
        ?><!DOCTYPE html>
        <html>
        <head><meta charset="utf-8"><title>Admin Login</title>
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <link href="https://fonts.googleapis.com/icon?family=Material+Icons" rel="stylesheet">
        <style>
            body{font-family:sans-serif;background:#1e293b;display:flex;justify-content:center;align-items:center;height:100vh;margin:0;padding:20px;box-sizing:border-box}
            .login-box{background:#2d3748;padding:40px 30px;border-radius:12px;box-shadow:0 4px 20px rgba(0,0,0,0.3);width:100%;max-width:360px}
            .login-box h2{text-align:center;margin-top:0;display:flex;align-items:center;justify-content:center;gap:8px;color:#e2e8f0}
            input{width:100%;padding:12px;margin:8px 0;border:1px solid #4a5568;border-radius:6px;box-sizing:border-box;font-size:16px;background:#1e293b;color:#e2e8f0}
            button{width:100%;padding:12px;background:#3b82f6;color:#fff;border:none;border-radius:6px;font-size:16px;cursor:pointer}
            .error{color:#f87171;text-align:center}
            #toast{position:fixed;bottom:20px;left:50%;transform:translateX(-50%);background:#2d3748;color:#e2e8f0;padding:12px 24px;border-radius:8px;display:none;z-index:999;font-size:14px;text-align:center;max-width:90%}
        </style>
        </head>
        <body>
        <div class="login-box">
            <h2><span class="material-icons">lock</span> Admin</h2>
            <?php if (isset($login_error)) echo '<p class="error">'.$login_error.'</p>'; ?>
            <form id="loginForm" method="POST">
                <input type="hidden" name="csrf" id="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                <input type="password" id="password" name="password" placeholder="Enter password" required autofocus>
                <button type="submit">Login</button>
            </form>
        </div>
        <div id="toast"></div>
        <script>
        document.getElementById('loginForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            const pwd = document.getElementById('password').value;
            const toast = document.getElementById('toast');
            try {
                const res = await fetch('?admin=1', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: 'password=' + encodeURIComponent(pwd) + '&csrf=' + encodeURIComponent(document.getElementById('csrf').value)
                });
                const data = await res.json();
                if (data.success) {
                    window.location.href = data.redirect;
                } else {
                    toast.textContent = data.error || 'Login failed';
                    toast.style.display = 'block';
                    setTimeout(() => toast.style.display = 'none', 3000);
                }
            } catch(err) {
                toast.textContent = 'Network error';
                toast.style.display = 'block';
                setTimeout(() => toast.style.display = 'none', 3000);
            }
        });
        </script>
        </body></html><?php
        exit;
    }

    // --- AJAX actions (hide/unhide, rebuild) ---
    if ($is_ajax) {
        header('Content-Type: application/json');
        $response = ['success' => false, 'message' => 'Invalid action'];

        if ($action === 'hide' && isset($_GET['folder'])) {
            $folder = basename($_GET['folder']);
            if (!in_array($folder, $hidden)) {
                $hidden[] = $folder;
                file_put_contents(HIDDEN_FILE, json_encode($hidden));
                $response = ['success' => true, 'hidden' => true, 'folder' => $folder, 'message' => "{$folder} hidden"];
            } else {
                $response = ['success' => true, 'hidden' => true, 'folder' => $folder, 'message' => "{$folder} already hidden"];
            }
            echo json_encode($response);
            exit;
        }

        if ($action === 'unhide' && isset($_GET['folder'])) {
            $folder = basename($_GET['folder']);
            if (in_array($folder, $hidden)) {
                $hidden = array_values(array_diff($hidden, [$folder]));
                file_put_contents(HIDDEN_FILE, json_encode($hidden));
                $response = ['success' => true, 'hidden' => false, 'folder' => $folder, 'message' => "{$folder} shown"];
            } else {
                $response = ['success' => true, 'hidden' => false, 'folder' => $folder, 'message' => "{$folder} already visible"];
            }
            echo json_encode($response);
            exit;
        }

        if ($action === 'add_external' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!csrf_ok()) {
                echo json_encode(['success' => false, 'message' => 'Invalid session. Refresh and try again.']);
                exit;
            }
            if (ai_rate_limited()) {
                echo json_encode(['success' => false, 'message' => 'Too many AI lookups. Try again later.']);
                exit;
            }
            ai_rate_hit();
            set_time_limit(45);
            $result = add_external_app($_POST);
            echo json_encode($result);
            exit;
        }

        if ($action === 'refresh_external' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!csrf_ok()) {
                echo json_encode(['success' => false, 'message' => 'Invalid session. Refresh and try again.']);
                exit;
            }
            if (ai_rate_limited()) {
                echo json_encode(['success' => false, 'message' => 'Too many AI lookups. Try again later.']);
                exit;
            }
            ai_rate_hit();
            set_time_limit(45);
            $result = refresh_external_app((string) ($_POST['id'] ?? ''));
            echo json_encode($result);
            exit;
        }

        if ($action === 'delete_external' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!csrf_ok()) {
                echo json_encode(['success' => false, 'message' => 'Invalid session. Refresh and try again.']);
                exit;
            }
            $id = (string) ($_POST['id'] ?? '');
            echo json_encode(delete_external_app($id));
            exit;
        }

        if ($action === 'save_external' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!csrf_ok()) {
                echo json_encode(['success' => false, 'message' => 'Invalid session. Refresh and try again.']);
                exit;
            }
            echo json_encode(save_external_app($_POST));
            exit;
        }

        if ($action === 'save_folder' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!csrf_ok()) {
                echo json_encode(['success' => false, 'message' => 'Invalid session. Refresh and try again.']);
                exit;
            }
            echo json_encode(save_folder_override($_POST));
            exit;
        }

        if ($action === 'reset_folder' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!csrf_ok()) {
                echo json_encode(['success' => false, 'message' => 'Invalid session. Refresh and try again.']);
                exit;
            }
            echo json_encode(reset_folder_override((string) ($_POST['folder'] ?? '')));
            exit;
        }

        if ($action === 'rebuild') {
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_ok()) {
                echo json_encode(['success' => false, 'message' => 'Invalid session. Refresh and try again.']);
                exit;
            }
            $folders = null;
            if (isset($_POST['folders']) && is_array($_POST['folders'])) {
                $folders = $_POST['folders'];
            } elseif (isset($_GET['folders']) && is_array($_GET['folders'])) {
                $folders = $_GET['folders'];
            }
            if ($folders !== null && count($folders) === 0) {
                $response = ['success' => false, 'message' => 'No folders selected'];
            } else {
                $result = build_cache($folders);
                $n = $result['rebuilt'];
                $response = [
                    'success' => true,
                    'rebuilt' => $n,
                    'message' => $folders === null
                        ? 'Cache rebuilt successfully (' . $n . ' apps)'
                        : 'Rebuilt ' . $n . ' app' . ($n === 1 ? '' : 's')
                ];
            }
            echo json_encode($response);
            exit;
        }

        echo json_encode($response);
        exit;
    }

    // --- Non-AJAX admin actions (fallback) ---
    if ($action === 'add_external' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_ok()) {
            header('Location: ?admin=1&msg=' . urlencode('Invalid session. Refresh and try again.'));
            exit;
        }
        if (ai_rate_limited()) {
            header('Location: ?admin=1&msg=' . urlencode('Too many AI lookups. Try again later.'));
            exit;
        }
        ai_rate_hit();
        $result = add_external_app($_POST);
        header('Location: ?admin=1&msg=' . urlencode($result['message']));
        exit;
    }

    if ($action === 'refresh_external' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_ok()) {
            header('Location: ?admin=1&msg=' . urlencode('Invalid session. Refresh and try again.'));
            exit;
        }
        if (ai_rate_limited()) {
            header('Location: ?admin=1&msg=' . urlencode('Too many AI lookups. Try again later.'));
            exit;
        }
        ai_rate_hit();
        $result = refresh_external_app((string) ($_POST['id'] ?? ''));
        header('Location: ?admin=1&msg=' . urlencode($result['message']));
        exit;
    }

    if ($action === 'delete_external' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_ok()) {
            header('Location: ?admin=1&msg=' . urlencode('Invalid session. Refresh and try again.'));
            exit;
        }
        $result = delete_external_app((string) ($_POST['id'] ?? ''));
        header('Location: ?admin=1&msg=' . urlencode($result['message']));
        exit;
    }

    if ($action === 'save_external' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_ok()) {
            header('Location: ?admin=1&msg=' . urlencode('Invalid session. Refresh and try again.'));
            exit;
        }
        $result = save_external_app($_POST);
        header('Location: ?admin=1&msg=' . urlencode($result['message']));
        exit;
    }

    if ($action === 'save_folder' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_ok()) {
            header('Location: ?admin=1&msg=' . urlencode('Invalid session. Refresh and try again.'));
            exit;
        }
        $result = save_folder_override($_POST);
        header('Location: ?admin=1&msg=' . urlencode($result['message']));
        exit;
    }

    if ($action === 'reset_folder' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!csrf_ok()) {
            header('Location: ?admin=1&msg=' . urlencode('Invalid session. Refresh and try again.'));
            exit;
        }
        $result = reset_folder_override((string) ($_POST['folder'] ?? ''));
        header('Location: ?admin=1&msg=' . urlencode($result['message']));
        exit;
    }

    if ($action === 'rebuild') {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_ok()) {
            header('Location: ?admin=1&msg=' . urlencode('Invalid session. Refresh and try again.'));
            exit;
        }
        $folders = isset($_POST['folders']) && is_array($_POST['folders']) ? $_POST['folders'] : null;
        $result = build_cache($folders);
        $msg = $folders === null
            ? 'Cache rebuilt (' . $result['rebuilt'] . ' apps)'
            : 'Rebuilt ' . $result['rebuilt'] . ' app(s)';
        header('Location: ?admin=1&msg=' . urlencode($msg));
        exit;
    }

    if ($action === 'hide' && isset($_GET['folder'])) {
        $folder = basename($_GET['folder']);
        if (!in_array($folder, $hidden)) {
            $hidden[] = $folder;
            file_put_contents(HIDDEN_FILE, json_encode($hidden));
        }
        header('Location: ?admin=1');
        exit;
    }

    if ($action === 'unhide' && isset($_GET['folder'])) {
        $folder = basename($_GET['folder']);
        $hidden = array_values(array_diff($hidden, [$folder]));
        file_put_contents(HIDDEN_FILE, json_encode($hidden));
        header('Location: ?admin=1');
        exit;
    }

    // --- Admin dashboard (HTML) ---
    $msg = $_GET['msg'] ?? '';
    $cache = load_cache();
    if (!is_array($cache)) {
        $cache = [];
    }
    $all_folders = get_all_folders();
    $external_apps = load_external_apps();
    $overrides = load_folder_overrides();
    $admin_categories = [];
    foreach ($all_folders as $folder) {
        $admin_categories[] = folder_app_fields($folder, is_array($cache) ? $cache : [], $overrides)['category'];
    }
    foreach ($external_apps as $ext) {
        $admin_categories[] = (string) (($ext['category'] ?? '') !== '' ? $ext['category'] : 'other');
    }
    $admin_categories = array_values(array_unique($admin_categories));
    sort($admin_categories);
    ?>
    <!DOCTYPE html>
    <html>
    <head><title>Admin – App Directory</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons" rel="stylesheet">
    <style>
        * { box-sizing: border-box; margin:0; padding:0; }
        body{font-family:sans-serif;background:#1e293b;padding:16px;color:#e2e8f0}
        .container{max-width:1200px;margin:0 auto}
        .card{background:#2d3748;border-radius:12px;padding:20px;box-shadow:0 2px 10px rgba(0,0,0,0.2);margin-bottom:20px}
        h1{display:flex;align-items:center;flex-wrap:wrap;gap:10px;font-size:1.6rem}
        h2{display:flex;align-items:center;flex-wrap:wrap;gap:10px;font-size:1.2rem;margin-bottom:14px}
        .badge{background:#3b82f6;color:#fff;padding:4px 12px;border-radius:20px;font-size:14px;white-space:nowrap}
        .badge-gray{background:#64748b}
        .badge-amber{background:#d97706}
        .btn{display:inline-block;padding:8px 18px;background:#3b82f6;color:#fff;text-decoration:none;border-radius:6px;margin:4px;border:none;font-size:14px;cursor:pointer}
        .btn:disabled{opacity:0.5;cursor:not-allowed}
        .btn-danger{background:#ef4444}
        .btn-outline{background:transparent;color:#3b82f6;border:1px solid #3b82f6}
        .btn-amber{background:#d97706}
        .btn-amber:hover{background:#b45309}
        .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:12px}
        .folder-item{display:flex;justify-content:space-between;align-items:center;background:#1e293b;padding:10px 14px;border-radius:6px;flex-wrap:wrap;gap:8px}
        .folder-item.marked{outline:1px solid #d97706}
        .folder-name{font-weight:500;word-break:break-word}
        .actions{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
        .toggle-group{display:flex;align-items:center;gap:6px}
        .msg{background:#064e3b;color:#6ee7b7;padding:12px;border-radius:6px;margin-bottom:12px}
        .switch { position: relative; display: inline-block; width: 44px; height: 24px; flex-shrink:0; }
        .switch input { opacity:0; width:0; height:0; }
        .slider { position: absolute; cursor: pointer; top:0; left:0; right:0; bottom:0; background:#64748b; transition:.3s; border-radius:24px; }
        .slider:before { content:""; position:absolute; height:18px; width:18px; left:3px; bottom:3px; background:#fff; transition:.3s; border-radius:50%; }
        input:checked + .slider { background:#3b82f6; }
        input:checked + .slider:before { transform:translateX(20px); }
        .switch-rebuild input:checked + .slider { background:#d97706; }
        .status-label { font-size:13px; color:#94a3b8; min-width:52px; }
        .toolbar-hint{font-size:13px;color:#94a3b8;margin:4px 0 0}
        .ext-form{display:grid;grid-template-columns:1fr 1fr;gap:10px}
        .ext-form label{display:flex;flex-direction:column;gap:4px;font-size:13px;color:#94a3b8}
        .ext-form input,.ext-form textarea{width:100%;padding:10px 12px;border:1px solid #4a5568;border-radius:6px;background:#1e293b;color:#e2e8f0;font-size:16px}
        .ext-form textarea{min-height:72px;resize:vertical}
        .ext-form .full{grid-column:1/-1}
        .ext-url{font-size:12px;color:#94a3b8;word-break:break-all}
        .folder-edit{display:none;width:100%;margin-top:8px}
        .folder-item.editing .folder-edit{display:grid}
        .folder-item.editing{align-items:stretch}
        .admin-toolbar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 14px}
        .admin-toolbar input,.admin-toolbar select{padding:10px 12px;border:1px solid #4a5568;border-radius:6px;background:#1e293b;color:#e2e8f0;font-size:16px;min-height:44px}
        .admin-toolbar input{flex:1;min-width:180px}
        .admin-count{font-size:13px;color:#94a3b8}
        @media (max-width:700px) { .ext-form{grid-template-columns:1fr} .admin-toolbar input,.admin-toolbar select{width:100%} }
        #toast-container { position:fixed; bottom:20px; left:50%; transform:translateX(-50%); z-index:999; display:flex; flex-direction:column; align-items:center; gap:8px; width:90%; max-width:400px; pointer-events:none; }
        .toast { background:#2d3748; color:#e2e8f0; padding:12px 20px; border-radius:8px; font-size:14px; box-shadow:0 4px 12px rgba(0,0,0,0.2); opacity:0; transform:translateY(20px); animation: slideUp 0.3s forwards; pointer-events:auto; width:100%; text-align:center; }
        @keyframes slideUp { to { opacity:1; transform:translateY(0); } }
        .toast-success { background:#065f46; color:#a7f3d0; }
        .toast-error { background:#7f1d1d; color:#fca5a5; }
        @media (max-width:500px) { .grid{grid-template-columns:1fr} .folder-item{flex-direction:column;align-items:stretch} .actions{justify-content:space-between} }
    </style>
    </head>
    <body>
    <div class="container">
        <div class="card">
            <h1><span class="material-icons">admin_panel_settings</span> Admin Dashboard
                <span class="badge"><?= count($all_folders) ?> total</span>
                <span class="badge badge-gray"><?= count($hidden) ?> hidden</span>
                <span class="badge"><?= count($external_apps) ?> external</span>
            </h1>
            <div style="margin:12px 0;display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                <button id="rebuildSelectedBtn" class="btn btn-amber" onclick="rebuildCache(false)" disabled>
                    <span class="material-icons" style="vertical-align:middle">refresh</span>
                    Rebuild selected <span id="selectedCount" class="badge badge-amber" style="margin-left:4px;padding:2px 8px;font-size:12px">0</span>
                </button>
                <button id="rebuildAllBtn" class="btn" onclick="rebuildCache(true)">
                    <span class="material-icons" style="vertical-align:middle">autorenew</span> Rebuild all
                </button>
                <button type="button" class="btn btn-outline" onclick="setAllRebuild(true)">Select all</button>
                <button type="button" class="btn btn-outline" onclick="setAllRebuild(false)">Clear</button>
                <a href="?admin=1&action=logout" class="btn btn-danger">Logout</a>
                <a href="?" class="btn btn-outline">← View Site</a>
            </div>
            <p class="toolbar-hint">Flip the amber <strong>Rebuild</strong> toggle on apps to refresh, or use Rebuild all.</p>
            <div class="admin-toolbar">
                <input type="search" id="adminSearch" placeholder="Search name, folder, URL, category" autocomplete="off">
                <select id="adminStatus">
                    <option value="all">All statuses</option>
                    <option value="visible">Visible</option>
                    <option value="hidden">Hidden</option>
                    <option value="edited">Edited</option>
                    <option value="uncached">No AI cache</option>
                    <option value="external">External only</option>
                    <option value="folder">Folders only</option>
                </select>
                <select id="adminCategory">
                    <option value="all">All categories</option>
                    <?php foreach ($admin_categories as $cat): ?>
                        <option value="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars($cat) ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="adminSort">
                    <option value="name-asc">Name A–Z</option>
                    <option value="name-desc">Name Z–A</option>
                    <option value="category">Category</option>
                    <option value="hidden">Hidden first</option>
                    <option value="visible">Visible first</option>
                </select>
                <span class="admin-count" id="adminFilterCount"></span>
            </div>
            <?php if ($msg) echo '<div class="msg">'.htmlspecialchars($msg).'</div>'; ?>
        </div>

        <div class="card">
            <h2><span class="material-icons">link</span> External URLs</h2>
            <p class="toolbar-hint" style="margin-bottom:12px">Enter a URL. AI reads the site and fills in the title, description, icon, and category. Optional fields override the AI result.</p>
            <form id="externalForm" class="ext-form" method="POST" action="?admin=1&action=add_external">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                <label class="full">URL
                    <input type="text" name="url" inputmode="url" required placeholder="https://example.com">
                </label>
                <label>Title (optional)
                    <input type="text" name="title" maxlength="80" placeholder="Leave blank for AI">
                </label>
                <label>Category (optional)
                    <input type="text" name="category" maxlength="32" placeholder="Leave blank for AI">
                </label>
                <label class="full">Description (optional)
                    <textarea name="description" maxlength="200" placeholder="Leave blank for AI"></textarea>
                </label>
                <label>Material icon (optional)
                    <input type="text" name="icon" maxlength="40" placeholder="Leave blank for AI">
                </label>
                <div class="full">
                    <button type="submit" class="btn">Add external URL</button>
                </div>
            </form>
            <div class="grid" id="externalGrid" style="margin-top:16px">
                <?php if (empty($external_apps)): ?>
                    <p class="toolbar-hint">No external URLs yet.</p>
                <?php else: ?>
                    <?php foreach ($external_apps as $ext): ?>
                    <div class="folder-item admin-app" data-id="<?= htmlspecialchars($ext['id']) ?>" data-kind="external" data-title="<?= htmlspecialchars($ext['title']) ?>" data-folder="<?= htmlspecialchars($ext['url']) ?>" data-category="<?= htmlspecialchars($ext['category'] ?? 'other') ?>" data-hidden="0" data-edited="0" data-cached="1" data-search="<?= htmlspecialchars(strtolower($ext['title'] . ' ' . $ext['url'] . ' ' . ($ext['description'] ?? '') . ' ' . ($ext['category'] ?? ''))) ?>">
                        <span class="folder-name">
                            <?= htmlspecialchars($ext['title']) ?>
                            <span class="badge badge-gray" style="font-size:11px;padding:2px 8px"><?= htmlspecialchars($ext['category'] ?? 'other') ?></span>
                            <div class="ext-url"><?= htmlspecialchars($ext['url']) ?></div>
                            <?php if (!empty($ext['description'])): ?>
                                <div class="ext-url"><?= htmlspecialchars($ext['description']) ?></div>
                            <?php endif; ?>
                        </span>
                        <div class="actions">
                            <button type="button" class="btn btn-outline edit-external">Edit</button>
                            <button type="button" class="btn refresh-external" data-id="<?= htmlspecialchars($ext['id']) ?>">Refresh AI</button>
                            <button type="button" class="btn btn-danger delete-external" data-id="<?= htmlspecialchars($ext['id']) ?>">Delete</button>
                        </div>
                        <form class="folder-edit external-edit ext-form" method="POST" action="?admin=1&action=save_external">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                            <input type="hidden" name="id" value="<?= htmlspecialchars($ext['id']) ?>">
                            <label>Title
                                <input type="text" name="title" maxlength="80" value="<?= htmlspecialchars($ext['title']) ?>" required>
                            </label>
                            <label>Category
                                <input type="text" name="category" maxlength="32" value="<?= htmlspecialchars($ext['category'] ?? 'other') ?>">
                            </label>
                            <label class="full">Description
                                <textarea name="description" maxlength="200"><?= htmlspecialchars($ext['description'] ?? '') ?></textarea>
                            </label>
                            <label>Material icon
                                <input type="text" name="icon" maxlength="40" value="<?= htmlspecialchars($ext['icon'] ?? 'link') ?>">
                            </label>
                            <label>URL
                                <input type="text" name="url" inputmode="url" value="<?= htmlspecialchars($ext['url']) ?>" required>
                            </label>
                            <div class="full">
                                <button type="submit" class="btn">Save fields</button>
                            </div>
                        </form>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <h2><span class="material-icons">folder</span> All Folders</h2>
            <div class="grid" id="folderGrid">
                <?php foreach ($all_folders as $folder): 
                    $is_hidden = in_array($folder, $hidden);
                    $cached = isset($cache[$folder]);
                    $fields = folder_app_fields($folder, $cache, $overrides);
                    $edited = isset($overrides[$folder]);
                ?>
                <div class="folder-item admin-app" data-folder="<?= htmlspecialchars($folder) ?>" data-kind="folder" data-title="<?= htmlspecialchars($fields['title']) ?>" data-category="<?= htmlspecialchars($fields['category']) ?>" data-hidden="<?= $is_hidden ? '1' : '0' ?>" data-edited="<?= $edited ? '1' : '0' ?>" data-cached="<?= $cached ? '1' : '0' ?>" data-search="<?= htmlspecialchars(strtolower($fields['title'] . ' ' . $folder . ' ' . $fields['description'] . ' ' . $fields['category'] . ' ' . $fields['url'])) ?>">
                    <span class="folder-name">
                        <?= htmlspecialchars($fields['title']) ?>
                        <span class="ext-url"><?= htmlspecialchars($folder) ?></span>
                        <span class="badge badge-gray" style="font-size:11px;padding:2px 8px"><?= htmlspecialchars($fields['category']) ?></span>
                        <?php if ($is_hidden): ?><span class="badge badge-gray hide-badge" style="font-size:11px;padding:2px 8px">hidden</span><?php endif; ?>
                        <?php if ($edited): ?><span class="badge" style="font-size:11px;padding:2px 8px">edited</span><?php endif; ?>
                        <?php if ($cached): ?><span class="material-icons" style="font-size:16px;color:#34d399;vertical-align:middle">check_circle</span><?php endif; ?>
                    </span>
                    <div class="actions">
                        <button type="button" class="btn btn-outline edit-folder">Edit</button>
                        <div class="toggle-group">
                            <label class="switch switch-rebuild" title="Mark for rebuild">
                                <input type="checkbox" class="rebuild-toggle" data-folder="<?= htmlspecialchars($folder) ?>">
                                <span class="slider"></span>
                            </label>
                            <span class="status-label">Rebuild</span>
                        </div>
                        <div class="toggle-group">
                            <label class="switch">
                                <input type="checkbox" class="hide-toggle" data-folder="<?= htmlspecialchars($folder) ?>" <?= $is_hidden ? 'checked' : '' ?>>
                                <span class="slider"></span>
                            </label>
                            <span class="status-label hide-label"><?= $is_hidden ? 'Hidden' : 'Visible' ?></span>
                        </div>
                    </div>
                    <form class="folder-edit ext-form" method="POST" action="?admin=1&action=save_folder">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['csrf']) ?>">
                        <input type="hidden" name="folder" value="<?= htmlspecialchars($folder) ?>">
                        <label>Title
                            <input type="text" name="title" maxlength="80" value="<?= htmlspecialchars($fields['title']) ?>" required>
                        </label>
                        <label>Category
                            <input type="text" name="category" maxlength="32" value="<?= htmlspecialchars($fields['category']) ?>">
                        </label>
                        <label class="full">Description
                            <textarea name="description" maxlength="200"><?= htmlspecialchars($fields['description']) ?></textarea>
                        </label>
                        <label>Material icon
                            <input type="text" name="icon" maxlength="40" value="<?= htmlspecialchars($fields['icon']) ?>">
                        </label>
                        <label>URL
                            <input type="text" name="url" value="<?= htmlspecialchars($fields['url']) ?>">
                        </label>
                        <div class="full">
                            <button type="submit" class="btn">Save fields</button>
                            <button type="button" class="btn btn-outline reset-folder">Use AI values</button>
                        </div>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <div id="toast-container"></div>
    <script>
    const CSRF = <?= json_encode($_SESSION['csrf']) ?>;
    function showToast(message, type = 'success') {
        const container = document.getElementById('toast-container');
        const toast = document.createElement('div');
        toast.className = 'toast toast-' + type;
        toast.textContent = message;
        container.appendChild(toast);
        setTimeout(() => {
            toast.style.opacity = '0';
            toast.style.transform = 'translateY(20px)';
            setTimeout(() => toast.remove(), 300);
        }, 3000);
    }

    function updateRebuildSelectionUI() {
        const checked = document.querySelectorAll('.rebuild-toggle:checked');
        const count = checked.length;
        document.getElementById('selectedCount').textContent = count;
        document.getElementById('rebuildSelectedBtn').disabled = count === 0;
        document.querySelectorAll('.folder-item').forEach(item => {
            const on = item.querySelector('.rebuild-toggle')?.checked;
            item.classList.toggle('marked', !!on);
        });
    }

    function setAllRebuild(on) {
        document.querySelectorAll('#folderGrid .admin-app').forEach(item => {
            if (item.style.display === 'none') return;
            const toggle = item.querySelector('.rebuild-toggle');
            if (toggle) toggle.checked = on;
        });
        updateRebuildSelectionUI();
    }

    function adminSortValue(item, sort) {
        const title = (item.dataset.title || item.dataset.folder || '').toLowerCase();
        const category = (item.dataset.category || '').toLowerCase();
        const hidden = item.dataset.hidden === '1' ? '0' : '1';
        if (sort === 'category') return category + ' ' + title;
        if (sort === 'hidden') return hidden + ' ' + title;
        if (sort === 'visible') return (item.dataset.hidden === '1' ? '1' : '0') + ' ' + title;
        return title;
    }

    function applyAdminFilters() {
        const query = (document.getElementById('adminSearch').value || '').trim().toLowerCase();
        const status = document.getElementById('adminStatus').value;
        const category = document.getElementById('adminCategory').value;
        const sort = document.getElementById('adminSort').value;
        const items = Array.from(document.querySelectorAll('.admin-app'));
        let shown = 0;

        items.forEach(item => {
            const hay = item.dataset.search || '';
            const kind = item.dataset.kind;
            let ok = query === '' || hay.indexOf(query) !== -1;
            if (ok && category !== 'all' && item.dataset.category !== category) ok = false;
            if (ok && status === 'visible' && item.dataset.hidden === '1') ok = false;
            if (ok && status === 'hidden' && item.dataset.hidden !== '1') ok = false;
            if (ok && status === 'edited' && item.dataset.edited !== '1') ok = false;
            if (ok && status === 'uncached' && item.dataset.cached === '1') ok = false;
            if (ok && status === 'external' && kind !== 'external') ok = false;
            if (ok && status === 'folder' && kind !== 'folder') ok = false;
            item.style.display = ok ? '' : 'none';
            if (ok) shown++;
        });

        const folderGrid = document.getElementById('folderGrid');
        const folderItems = Array.from(folderGrid.querySelectorAll('.admin-app'));
        folderItems.sort((a, b) => {
            const av = adminSortValue(a, sort);
            const bv = adminSortValue(b, sort);
            const cmp = av.localeCompare(bv);
            return sort === 'name-desc' ? -cmp : cmp;
        });
        folderItems.forEach(item => folderGrid.appendChild(item));

        const externalGrid = document.getElementById('externalGrid');
        if (externalGrid) {
            const externalItems = Array.from(externalGrid.querySelectorAll('.admin-app'));
            externalItems.sort((a, b) => {
                const av = adminSortValue(a, sort);
                const bv = adminSortValue(b, sort);
                const cmp = av.localeCompare(bv);
                return sort === 'name-desc' ? -cmp : cmp;
            });
            externalItems.forEach(item => externalGrid.appendChild(item));
        }

        document.getElementById('adminFilterCount').textContent = shown + ' shown';
    }

    ['adminSearch', 'adminStatus', 'adminCategory', 'adminSort'].forEach(id => {
        const el = document.getElementById(id);
        el.addEventListener('input', applyAdminFilters);
        el.addEventListener('change', applyAdminFilters);
    });
    applyAdminFilters();

    document.querySelectorAll('.rebuild-toggle').forEach(toggle => {
        toggle.addEventListener('change', updateRebuildSelectionUI);
    });

    document.querySelectorAll('.hide-toggle').forEach(toggle => {
        toggle.addEventListener('change', async function() {
            const folder = this.dataset.folder;
            const isHidden = this.checked;
            const action = isHidden ? 'hide' : 'unhide';
            this.disabled = true;
            try {
                const res = await fetch(`?admin=1&action=${action}&folder=${encodeURIComponent(folder)}`, {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });
                const data = await res.json();
                if (data.success) {
                    const item = this.closest('.folder-item');
                    const label = item.querySelector('.hide-label');
                    label.textContent = isHidden ? 'Hidden' : 'Visible';
                    const nameSpan = item.querySelector('.folder-name');
                    let badge = nameSpan.querySelector('.hide-badge');
                    if (isHidden) {
                        if (!badge) {
                            badge = document.createElement('span');
                            badge.className = 'badge badge-gray hide-badge';
                            badge.style.cssText = 'font-size:11px;padding:2px 8px';
                            nameSpan.appendChild(badge);
                        }
                        badge.textContent = 'hidden';
                    } else if (badge) {
                        badge.remove();
                    }
                    const hiddenBadge = document.querySelector('h1 .badge-gray');
                    const hiddenCount = document.querySelectorAll('.hide-toggle:checked').length;
                    if (hiddenBadge) hiddenBadge.textContent = hiddenCount + ' hidden';
                    item.dataset.hidden = isHidden ? '1' : '0';
                    applyAdminFilters();
                    showToast(data.message || (isHidden ? 'Hidden' : 'Shown') + ' ' + folder);
                } else {
                    showToast(data.message || 'Error', 'error');
                    this.checked = !isHidden;
                }
            } catch(err) {
                showToast('Network error', 'error');
                this.checked = !isHidden;
            } finally {
                this.disabled = false;
            }
        });
    });

    async function rebuildCache(rebuildAll) {
        const selectedBtn = document.getElementById('rebuildSelectedBtn');
        const allBtn = document.getElementById('rebuildAllBtn');
        const folders = rebuildAll
            ? null
            : Array.from(document.querySelectorAll('.rebuild-toggle:checked')).map(t => t.dataset.folder);

        if (!rebuildAll && (!folders || folders.length === 0)) {
            showToast('Select at least one app to rebuild', 'error');
            return;
        }

        const confirmMsg = rebuildAll
            ? 'Rebuild cache for ALL apps? This may take a while.'
            : `Rebuild cache for ${folders.length} selected app${folders.length === 1 ? '' : 's'}?`;
        if (!confirm(confirmMsg)) return;

        selectedBtn.disabled = true;
        allBtn.disabled = true;
        const activeBtn = rebuildAll ? allBtn : selectedBtn;
        const originalHtml = activeBtn.innerHTML;
        activeBtn.textContent = 'Rebuilding...';

        try {
            const body = new URLSearchParams();
            body.append('csrf', CSRF);
            if (!rebuildAll) {
                folders.forEach(f => body.append('folders[]', f));
            }
            const res = await fetch('?admin=1&action=rebuild', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: body.toString()
            });
            const data = await res.json();
            if (data.success) {
                showToast(data.message || 'Cache rebuilt');
                setTimeout(() => window.location.reload(), 1000);
            } else {
                showToast(data.message || 'Rebuild failed', 'error');
                activeBtn.innerHTML = originalHtml;
                allBtn.disabled = false;
                updateRebuildSelectionUI();
            }
        } catch(err) {
            showToast('Network error', 'error');
            activeBtn.innerHTML = originalHtml;
            allBtn.disabled = false;
            updateRebuildSelectionUI();
        }
    }

    updateRebuildSelectionUI();

    document.getElementById('externalForm').addEventListener('submit', async function(e) {
        e.preventDefault();
        const form = this;
        const btn = form.querySelector('button[type="submit"]');
        const original = btn.textContent;
        btn.disabled = true;
        btn.textContent = 'Reading site…';
        try {
            const body = new URLSearchParams(new FormData(form));
            const res = await fetch('?admin=1&action=add_external', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: body.toString()
            });
            const data = await res.json();
            if (data.success) {
                showToast(data.message || 'External URL added');
                setTimeout(() => window.location.reload(), 700);
            } else {
                showToast(data.message || 'Could not add URL', 'error');
            }
        } catch (err) {
            showToast('Network error', 'error');
        } finally {
            btn.disabled = false;
            btn.textContent = original;
        }
    });

    document.querySelectorAll('.refresh-external').forEach(btn => {
        btn.addEventListener('click', async function() {
            const id = this.dataset.id;
            this.disabled = true;
            const original = this.textContent;
            this.textContent = 'Reading…';
            try {
                const body = new URLSearchParams({ csrf: CSRF, id: id });
                const res = await fetch('?admin=1&action=refresh_external', {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Content-Type': 'application/x-www-form-urlencoded'
                    },
                    body: body.toString()
                });
                const data = await res.json();
                if (data.success) {
                    showToast(data.message || 'External URL refreshed');
                    setTimeout(() => window.location.reload(), 700);
                } else {
                    showToast(data.message || 'Refresh failed', 'error');
                    this.disabled = false;
                    this.textContent = original;
                }
            } catch (err) {
                showToast('Network error', 'error');
                this.disabled = false;
                this.textContent = original;
            }
        });
    });

    document.querySelectorAll('.edit-folder, .edit-external').forEach(btn => {
        btn.addEventListener('click', function() {
            const item = this.closest('.folder-item');
            const open = item.classList.contains('editing');
            document.querySelectorAll('.folder-item.editing').forEach(el => el.classList.remove('editing'));
            if (!open) item.classList.add('editing');
            this.textContent = item.classList.contains('editing') ? 'Close' : 'Edit';
            document.querySelectorAll('.edit-folder, .edit-external').forEach(other => {
                if (other !== this) other.textContent = 'Edit';
            });
        });
    });

    document.querySelectorAll('.external-edit').forEach(form => {
        form.addEventListener('submit', async function(e) {
            e.preventDefault();
            const btn = this.querySelector('button[type="submit"]');
            btn.disabled = true;
            try {
                const res = await fetch('?admin=1&action=save_external', {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Content-Type': 'application/x-www-form-urlencoded'
                    },
                    body: new URLSearchParams(new FormData(this)).toString()
                });
                const data = await res.json();
                if (data.success) {
                    showToast(data.message || 'External fields saved');
                    const item = this.closest('.folder-item');
                    if (data.fields) {
                        item.dataset.title = data.fields.title;
                        item.dataset.folder = data.fields.url;
                        item.dataset.category = data.fields.category;
                        item.dataset.search = [data.fields.title, data.fields.url, data.fields.description, data.fields.category].join(' ').toLowerCase();
                        const name = item.querySelector('.folder-name');
                        if (name) {
                            name.childNodes[0].textContent = data.fields.title + ' ';
                            const cat = name.querySelector('.badge-gray');
                            if (cat) cat.textContent = data.fields.category;
                            const urls = name.querySelectorAll('.ext-url');
                            if (urls[0]) urls[0].textContent = data.fields.url;
                            if (data.fields.description) {
                                if (urls[1]) {
                                    urls[1].textContent = data.fields.description;
                                } else {
                                    const desc = document.createElement('div');
                                    desc.className = 'ext-url';
                                    desc.textContent = data.fields.description;
                                    name.appendChild(desc);
                                }
                            } else if (urls[1]) {
                                urls[1].remove();
                            }
                        }
                        applyAdminFilters();
                    }
                } else {
                    showToast(data.message || 'Could not save external fields', 'error');
                }
            } catch (err) {
                showToast('Network error', 'error');
            } finally {
                btn.disabled = false;
            }
        });
    });

    document.querySelectorAll('.folder-edit:not(.external-edit)').forEach(form => {
        form.addEventListener('submit', async function(e) {
            e.preventDefault();
            const btn = this.querySelector('button[type="submit"]');
            btn.disabled = true;
            try {
                const res = await fetch('?admin=1&action=save_folder', {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Content-Type': 'application/x-www-form-urlencoded'
                    },
                    body: new URLSearchParams(new FormData(this)).toString()
                });
                const data = await res.json();
                if (data.success) {
                    showToast(data.message || 'Folder fields saved');
                    const item = this.closest('.folder-item');
                    const name = item.querySelector('.folder-name');
                    if (data.fields) {
                        item.dataset.title = data.fields.title;
                        item.dataset.category = data.fields.category;
                        item.dataset.edited = '1';
                        item.dataset.search = [data.fields.title, item.dataset.folder, data.fields.description, data.fields.category, data.fields.url].join(' ').toLowerCase();
                        applyAdminFilters();
                    }
                    if (name && data.fields) {
                        name.childNodes[0].textContent = data.fields.title + ' ';
                        if (!name.querySelector('.badge:not(.badge-gray)')) {
                            const badge = document.createElement('span');
                            badge.className = 'badge';
                            badge.style.cssText = 'font-size:11px;padding:2px 8px';
                            badge.textContent = 'edited';
                            name.appendChild(badge);
                        }
                    }
                } else {
                    showToast(data.message || 'Could not save fields', 'error');
                }
            } catch (err) {
                showToast('Network error', 'error');
            } finally {
                btn.disabled = false;
            }
        });
    });

    document.querySelectorAll('.reset-folder').forEach(btn => {
        btn.addEventListener('click', async function() {
            const form = this.closest('.folder-edit:not(.external-edit)');
            const folder = form.querySelector('input[name="folder"]').value;
            this.disabled = true;
            try {
                const res = await fetch('?admin=1&action=reset_folder', {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Content-Type': 'application/x-www-form-urlencoded'
                    },
                    body: new URLSearchParams({ csrf: CSRF, folder: folder }).toString()
                });
                const data = await res.json();
                if (data.success) {
                    showToast(data.message || 'Restored AI values');
                    setTimeout(() => window.location.reload(), 600);
                } else {
                    showToast(data.message || 'Could not reset fields', 'error');
                    this.disabled = false;
                }
            } catch (err) {
                showToast('Network error', 'error');
                this.disabled = false;
            }
        });
    });

    document.querySelectorAll('.delete-external').forEach(btn => {
        btn.addEventListener('click', async function() {
            const id = this.dataset.id;
            if (!confirm('Delete this external URL?')) return;
            this.disabled = true;
            try {
                const body = new URLSearchParams({ csrf: CSRF, id: id });
                const res = await fetch('?admin=1&action=delete_external', {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Content-Type': 'application/x-www-form-urlencoded'
                    },
                    body: body.toString()
                });
                const data = await res.json();
                if (data.success) {
                    const item = this.closest('.folder-item');
                    if (item) item.remove();
                    showToast(data.message || 'Deleted');
                } else {
                    showToast(data.message || 'Delete failed', 'error');
                    this.disabled = false;
                }
            } catch (err) {
                showToast('Network error', 'error');
                this.disabled = false;
            }
        });
    });
    </script>
    </body></html>
    <?php
    exit;
}

// ---------- PUBLIC VIEW ----------
$cache = load_cache();
if ($cache === null || (CACHE_TTL > 0 && (time() - filemtime(CACHE_FILE) > CACHE_TTL))) {
    build_cache();
    $cache = load_cache();
}

$all = get_all_folders();
$visible = array_diff($all, $hidden);
sort($visible);

$overrides = load_folder_overrides();
$cards = [];
foreach ($visible as $folder) {
    $fields = folder_app_fields($folder, $cache ?? [], $overrides);
    $cards[] = [
        'title' => $fields['title'],
        'url' => $fields['url'],
        'description' => $fields['description'],
        'icon' => $fields['icon'],
        'category' => $fields['category'],
        'external' => $fields['external'],
    ];
}
foreach (load_external_apps() as $ext) {
    $cards[] = [
        'title' => (string) ($ext['title'] ?? 'External app'),
        'url' => (string) ($ext['url'] ?? ''),
        'description' => (string) (($ext['description'] ?? '') !== '' ? $ext['description'] : ($ext['url'] ?? '')),
        'icon' => (string) (($ext['icon'] ?? '') !== '' ? $ext['icon'] : 'link'),
        'category' => (string) (($ext['category'] ?? '') !== '' ? $ext['category'] : 'other'),
        'external' => true,
    ];
}
usort($cards, static function ($a, $b) {
    return strcasecmp($a['title'], $b['title']);
});

// Extract all categories from visible apps
$all_categories = [];
foreach ($cards as $card) {
    if ($card['category'] !== '') {
        $all_categories[] = $card['category'];
    }
}
$all_categories = array_unique($all_categories);
sort($all_categories);

// ---- Render HTML ----
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>WebApps – sandgroper.net</title>
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons" rel="stylesheet">
    <style>
        * { box-sizing: border-box; margin:0; padding:0; }
        body {
            font-family: 'Segoe UI', Roboto, sans-serif;
            background: #0f172a;
            color: #e2e8f0;
            padding: 20px 16px;
        }
        .container { max-width: 1300px; margin: 0 auto; }
        header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            margin-bottom: 20px;
        }
        header h1 {
            display: flex;
            align-items: center;
            gap: 8px;
            font-weight: 600;
            font-size: 1.8rem;
        }
        header h1 .material-icons { font-size: 2.4rem; color: #3b82f6; }
        .admin-link {
            color: #94a3b8;
            text-decoration: none;
            font-size: 0.9rem;
            padding: 6px 14px;
            border-radius: 30px;
            background: #1e293b;
            transition: 0.2s;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .admin-link:hover { background: #334155; }
        .stats { color: #94a3b8; font-size: 0.95rem; margin-bottom: 16px; }
        .stats span { font-weight: 600; color: #e2e8f0; }

        /* Filter bar */
        .filter-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 24px;
            padding: 12px 0;
            border-bottom: 1px solid #1e293b;
        }
        .filter-pill {
            padding: 6px 16px;
            border-radius: 30px;
            background: #1e293b;
            color: #94a3b8;
            cursor: pointer;
            font-size: 0.85rem;
            border: 1px solid transparent;
            transition: 0.2s;
            user-select: none;
        }
        .filter-pill:hover { background: #334155; color: #e2e8f0; }
        .filter-pill.active {
            background: #3b82f6;
            color: #fff;
            border-color: #3b82f6;
        }
        .filter-pill.active:hover { background: #2563eb; }
        .filter-pill.clear-all {
            background: transparent;
            border-color: #475569;
            color: #94a3b8;
        }
        .filter-pill.clear-all:hover { background: #1e293b; }

        /* Grid */
        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
            gap: 20px;
        }
        .app-card {
            background: #1e293b;
            border-radius: 16px;
            padding: 18px 16px 16px;
            border: 1px solid #2d3748;
            transition: transform 0.15s, box-shadow 0.2s, border-color 0.2s;
            display: flex;
            flex-direction: column;
            color: inherit;
            text-decoration: none;
            cursor: pointer;
            min-height: 44px;
        }
        .app-card:hover,
        .app-card:focus-visible {
            transform: translateY(-4px);
            box-shadow: 0 12px 28px rgba(0,0,0,0.3);
            border-color: #3b82f6;
            outline: none;
        }
        .app-card:hover .app-name,
        .app-card:focus-visible .app-name { color: #3b82f6; }
        .app-header {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 6px;
        }
        .app-icon {
            font-size: 2rem;
            color: #3b82f6;
            flex-shrink: 0;
        }
        .app-name {
            font-weight: 600;
            font-size: 1.1rem;
            word-break: break-word;
            color: #e2e8f0;
        }
        .app-desc {
            font-size: 0.9rem;
            color: #94a3b8;
            line-height: 1.5;
            flex: 1;
            margin: 4px 0 8px;
        }
        .app-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 8px;
            border-top: 1px solid #2d3748;
            padding-top: 10px;
        }
        .app-category {
            background: #2d3748;
            color: #94a3b8;
            font-size: 0.7rem;
            padding: 4px 12px;
            border-radius: 30px;
            text-transform: capitalize;
            letter-spacing: 0.3px;
        }
        .app-link {
            color: #64748b;
            font-size: 0.75rem;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .app-link:hover { color: #3b82f6; }
        .empty {
            text-align: center;
            padding: 60px 20px;
            color: #64748b;
        }
        .empty .material-icons { font-size: 4rem; display: block; margin-bottom: 10px; }

        @media (max-width: 500px) {
            header h1 { font-size: 1.4rem; }
            .grid { grid-template-columns: 1fr; }
            .filter-bar { gap: 6px; }
            .filter-pill { font-size: 0.75rem; padding: 4px 12px; }
        }
    </style>
</head>
<body>
<div class="container">
    <header>
        <h1><span class="material-icons">apps</span> WebApps Directory</h1>
        <a href="?admin=1" class="admin-link"><span class="material-icons" style="font-size:1rem;vertical-align:middle">settings</span> Admin</a>
    </header>
    <div class="stats"><span id="visibleCount"><?= count($cards) ?></span> apps found</div>

    <!-- Filter bar -->
    <div class="filter-bar" id="filterBar">
        <span class="filter-pill clear-all active" data-category="all" onclick="toggleFilter('all')">All</span>
        <?php foreach ($all_categories as $cat): ?>
            <span class="filter-pill" data-category="<?= htmlspecialchars($cat) ?>" onclick="toggleFilter('<?= htmlspecialchars($cat) ?>')"><?= htmlspecialchars($cat) ?></span>
        <?php endforeach; ?>
    </div>

    <div class="grid" id="appGrid">
        <?php if (empty($cards)): ?>
            <div class="empty"><span class="material-icons">folder_open</span>No visible apps found.</div>
        <?php else: ?>
            <?php foreach ($cards as $card):
                $category = $card['category'];
                $rel = $card['external'] ? 'noopener noreferrer' : 'noopener';
            ?>
            <a class="app-card" href="<?= htmlspecialchars($card['url']) ?>" target="_blank" rel="<?= $rel ?>" data-category="<?= htmlspecialchars($category) ?>">
                <div class="app-header">
                    <span class="app-icon material-icons"><?= htmlspecialchars($card['icon']) ?></span>
                    <span class="app-name"><?= htmlspecialchars($card['title']) ?></span>
                </div>
                <div class="app-desc"><?= htmlspecialchars($card['description']) ?></div>
                <div class="app-footer">
                    <span class="app-category"><?= htmlspecialchars($category) ?></span>
                    <span class="app-link"><span class="material-icons" style="font-size:1rem">open_in_new</span></span>
                </div>
            </a>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<script>
// Category filter logic
let activeCategories = new Set(['all']);

function toggleFilter(category) {
    const pills = document.querySelectorAll('.filter-pill');
    const allPill = document.querySelector('.filter-pill[data-category="all"]');

    if (category === 'all') {
        // Activate 'All' and deactivate others
        activeCategories = new Set(['all']);
        pills.forEach(p => p.classList.remove('active'));
        allPill.classList.add('active');
    } else {
        // Remove 'All' from active set if present
        activeCategories.delete('all');
        allPill.classList.remove('active');

        // Toggle this category
        if (activeCategories.has(category)) {
            activeCategories.delete(category);
        } else {
            activeCategories.add(category);
        }

        // If no categories selected, fallback to 'All'
        if (activeCategories.size === 0) {
            activeCategories = new Set(['all']);
            allPill.classList.add('active');
        }

        // Update pill styles
        pills.forEach(p => {
            const cat = p.dataset.category;
            if (cat === 'all') return;
            if (activeCategories.has(cat)) {
                p.classList.add('active');
            } else {
                p.classList.remove('active');
            }
        });
    }

    // Filter the grid
    const cards = document.querySelectorAll('.app-card');
    let visibleCount = 0;
    cards.forEach(card => {
        const cardCat = card.dataset.category;
        if (activeCategories.has('all') || activeCategories.has(cardCat)) {
            card.style.display = '';
            visibleCount++;
        } else {
            card.style.display = 'none';
        }
    });
    document.getElementById('visibleCount').textContent = visibleCount;
}

// Initialize: ensure 'All' is active
document.addEventListener('DOMContentLoaded', function() {
    // Already set by default classes
});
</script>
</body>
</html>
<?php

// ==============================================================
//                        FUNCTIONS
// ==============================================================

function csrf_ok(): bool {
    $token = $_POST['csrf'] ?? '';
    return is_string($token) && isset($_SESSION['csrf']) && hash_equals((string) $_SESSION['csrf'], $token);
}

function load_external_apps(): array {
    if (!file_exists(EXTERNAL_FILE)) {
        return [];
    }
    $data = json_decode((string) file_get_contents(EXTERNAL_FILE), true);
    if (!is_array($data)) {
        return [];
    }
    $apps = [];
    foreach ($data as $row) {
        if (!is_array($row) || empty($row['id']) || empty($row['url']) || empty($row['title'])) {
            continue;
        }
        $url = normalize_external_url((string) $row['url']);
        if ($url === null) {
            continue;
        }
        $apps[] = [
            'id' => preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $row['id']),
            'title' => substr(trim((string) $row['title']), 0, 80),
            'url' => $url,
            'description' => substr(trim((string) ($row['description'] ?? '')), 0, 200),
            'icon' => sanitize_icon((string) ($row['icon'] ?? 'link')),
            'category' => sanitize_category((string) ($row['category'] ?? 'other')),
        ];
    }
    return $apps;
}

function save_external_apps(array $apps): bool {
    $json = json_encode(array_values($apps), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    return file_put_contents(EXTERNAL_FILE, $json, LOCK_EX) !== false;
}

function normalize_external_url(string $url): ?string {
    $url = trim($url);
    if ($url === '') {
        return null;
    }
    if (!preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
    }
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return null;
    }
    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
        return null;
    }
    if ($host !== 'localhost' && !filter_var($host, FILTER_VALIDATE_IP) && strpos($host, '.') === false) {
        return null;
    }
    return $url;
}

function sanitize_icon(string $icon): string {
    $icon = preg_replace('/[^a-zA-Z0-9_]/', '', $icon);
    return $icon !== '' ? substr($icon, 0, 40) : 'link';
}

function sanitize_category(string $category): string {
    $category = strtolower(trim($category));
    $category = preg_replace('/[^a-zA-Z0-9_-]/', '', $category);
    return $category !== '' ? substr($category, 0, 32) : 'other';
}

function load_folder_overrides(): array {
    if (!file_exists(OVERRIDE_FILE)) {
        return [];
    }
    $data = json_decode((string) file_get_contents(OVERRIDE_FILE), true);
    return is_array($data) ? $data : [];
}

function save_folder_overrides(array $overrides): bool {
    $json = json_encode($overrides, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    return file_put_contents(OVERRIDE_FILE, $json, LOCK_EX) !== false;
}

function default_folder_url(string $folder): string {
    return '/' . rawurlencode($folder);
}

function normalize_folder_url(string $folder, string $url): ?string {
    $url = trim($url);
    if ($url === '') {
        return default_folder_url($folder);
    }
    if (isset($url[0]) && $url[0] === '/') {
        if (preg_match('#^/[A-Za-z0-9._~!$&\'()*+,;=:@%/-]*$#', $url)) {
            return $url;
        }
        return null;
    }
    return normalize_external_url($url);
}

function folder_app_fields(string $folder, array $cache, array $overrides): array {
    $info = $cache[$folder] ?? [];
    $over = $overrides[$folder] ?? [];
    $title = trim((string) ($over['title'] ?? $folder));
    $description = trim((string) ($over['description'] ?? ($info['description'] ?? 'No description available.')));
    $icon = sanitize_icon((string) ($over['icon'] ?? ($info['icon'] ?? 'folder')));
    $category = sanitize_category((string) ($over['category'] ?? ($info['category'] ?? 'other')));
    $url = normalize_folder_url($folder, (string) ($over['url'] ?? default_folder_url($folder))) ?? default_folder_url($folder);
    return [
        'title' => $title !== '' ? substr($title, 0, 80) : $folder,
        'description' => $description !== '' ? substr($description, 0, 200) : 'No description available.',
        'icon' => $icon !== '' ? $icon : 'folder',
        'category' => $category,
        'url' => $url,
        'external' => (bool) preg_match('#^https?://#i', $url),
    ];
}

function save_folder_override(array $input): array {
    $folder = basename((string) ($input['folder'] ?? ''));
    if ($folder === '' || !in_array($folder, get_all_folders(), true)) {
        return ['success' => false, 'message' => 'Unknown folder'];
    }
    $title = substr(trim((string) ($input['title'] ?? '')), 0, 80);
    $description = substr(trim((string) ($input['description'] ?? '')), 0, 200);
    $icon = sanitize_icon((string) ($input['icon'] ?? 'folder'));
    $category = sanitize_category((string) ($input['category'] ?? 'other'));
    $url = normalize_folder_url($folder, (string) ($input['url'] ?? ''));
    if ($title === '') {
        return ['success' => false, 'message' => 'Title is required'];
    }
    if ($url === null) {
        return ['success' => false, 'message' => 'Enter a site path like /bee or a valid http(s) URL'];
    }

    $overrides = load_folder_overrides();
    $overrides[$folder] = [
        'title' => $title,
        'description' => $description,
        'icon' => $icon,
        'category' => $category,
        'url' => $url,
    ];
    if (!save_folder_overrides($overrides)) {
        return ['success' => false, 'message' => 'Could not save folder fields'];
    }
    return [
        'success' => true,
        'message' => $title . ' saved',
        'fields' => $overrides[$folder],
    ];
}

function reset_folder_override(string $folder): array {
    $folder = basename($folder);
    if ($folder === '' || !in_array($folder, get_all_folders(), true)) {
        return ['success' => false, 'message' => 'Unknown folder'];
    }
    $overrides = load_folder_overrides();
    unset($overrides[$folder]);
    if (!save_folder_overrides($overrides)) {
        return ['success' => false, 'message' => 'Could not reset folder fields'];
    }
    return ['success' => true, 'message' => $folder . ' restored to AI values'];
}

function add_external_app(array $input): array {
    $url = normalize_external_url((string) ($input['url'] ?? ''));
    if ($url === null) {
        return ['success' => false, 'message' => 'Enter a valid http or https URL'];
    }

    $apps = load_external_apps();
    foreach ($apps as $app) {
        if (strcasecmp($app['url'], $url) === 0) {
            return ['success' => false, 'message' => 'That URL is already listed'];
        }
    }

    $info = gather_external_site_info($url);
    $title = substr(trim((string) ($input['title'] ?? '')), 0, 80);
    $description = substr(trim((string) ($input['description'] ?? '')), 0, 200);
    $iconRaw = trim((string) ($input['icon'] ?? ''));
    $categoryRaw = trim((string) ($input['category'] ?? ''));

    if ($title === '') {
        $title = $info['title'];
    }
    if ($description === '') {
        $description = $info['description'];
    }
    $icon = $iconRaw !== '' ? sanitize_icon($iconRaw) : $info['icon'];
    $category = $categoryRaw !== '' ? sanitize_category($categoryRaw) : $info['category'];

    if ($title === '') {
        $title = (string) (parse_url($url, PHP_URL_HOST) ?: 'External app');
    }

    $apps[] = [
        'id' => 'ext_' . bin2hex(random_bytes(8)),
        'title' => $title,
        'url' => $url,
        'description' => $description,
        'icon' => $icon,
        'category' => $category,
    ];

    if (!save_external_apps($apps)) {
        return ['success' => false, 'message' => 'Could not save external URL'];
    }
    return ['success' => true, 'message' => $title . ' added'];
}

function refresh_external_app(string $id): array {
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
    if ($id === '') {
        return ['success' => false, 'message' => 'Missing external app'];
    }
    $apps = load_external_apps();
    $found = false;
    foreach ($apps as $i => $app) {
        if ($app['id'] !== $id) {
            continue;
        }
        $info = gather_external_site_info($app['url']);
        $apps[$i]['title'] = $info['title'];
        $apps[$i]['description'] = $info['description'];
        $apps[$i]['icon'] = $info['icon'];
        $apps[$i]['category'] = $info['category'];
        $found = true;
        break;
    }
    if (!$found) {
        return ['success' => false, 'message' => 'External app not found'];
    }
    if (!save_external_apps($apps)) {
        return ['success' => false, 'message' => 'Could not refresh external URL'];
    }
    return ['success' => true, 'message' => 'External URL refreshed from the site'];
}

function gather_external_site_info(string $url): array {
    $host = (string) (parse_url($url, PHP_URL_HOST) ?: 'External app');
    $fallback = [
        'title' => $host,
        'description' => 'External website: ' . $host,
        'icon' => 'link',
        'category' => 'other',
    ];

    $page = fetch_external_page($url);
    if (!$page['ok']) {
        return $fallback;
    }

    $extracted = extract_page_summary($page['html'], $page['final_url']);
    if ($extracted['title'] !== '') {
        $fallback['title'] = substr($extracted['title'], 0, 80);
    }
    if ($extracted['description'] !== '') {
        $fallback['description'] = substr($extracted['description'], 0, 200);
    }

    $ai = analyze_external_with_ai($page['final_url'], $extracted);
    if ($ai['title'] !== '') {
        $fallback['title'] = substr($ai['title'], 0, 80);
    }
    if ($ai['description'] !== '') {
        $fallback['description'] = substr($ai['description'], 0, 200);
    }
    if ($ai['icon'] !== '') {
        $fallback['icon'] = sanitize_icon($ai['icon']);
    }
    if ($ai['category'] !== '') {
        $fallback['category'] = sanitize_category($ai['category']);
    }
    return $fallback;
}

function fetch_external_page(string $url): array {
    $current = $url;
    for ($hop = 0; $hop < 4; $hop++) {
        $safe = assert_public_http_url($current);
        if ($safe === null) {
            return ['ok' => false, 'final_url' => $current, 'html' => '', 'error' => 'URL is not a public http(s) address'];
        }

        $ch = curl_init($safe['url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_USERAGENT => 'sandgroper-directory/1.0',
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.8'],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$safe['resolve']],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        curl_setopt($ch, CURLOPT_HEADER, true);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $redirect = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);

        if ($raw === false) {
            return ['ok' => false, 'final_url' => $safe['url'], 'html' => '', 'error' => 'Could not fetch URL'];
        }
        $headerBlob = substr((string) $raw, 0, $headerSize);
        $body = substr((string) $raw, $headerSize);
        if ($redirect === '' && preg_match('/^Location:\s*(.+)$/im', $headerBlob, $m)) {
            $redirect = trim($m[1]);
        }
        if (strlen($body) > 250000) {
            $body = substr($body, 0, 250000);
        }

        if ($status >= 300 && $status < 400 && $redirect !== '') {
            $next = absolutize_url($safe['url'], $redirect);
            if ($next === null) {
                return ['ok' => false, 'final_url' => $safe['url'], 'html' => '', 'error' => 'Invalid redirect'];
            }
            $current = $next;
            continue;
        }

        if ($status < 200 || $status >= 400) {
            return ['ok' => false, 'final_url' => $safe['url'], 'html' => '', 'error' => 'Site returned HTTP ' . $status];
        }

        return ['ok' => true, 'final_url' => $safe['url'], 'html' => (string) $body, 'error' => ''];
    }

    return ['ok' => false, 'final_url' => $current, 'html' => '', 'error' => 'Too many redirects'];
}

function assert_public_http_url(string $url): ?array {
    $normalized = normalize_external_url($url);
    if ($normalized === null) {
        return null;
    }
    $parts = parse_url($normalized);
    $host = strtolower((string) ($parts['host'] ?? ''));
    $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
    $port = (int) ($parts['port'] ?? ($scheme === 'http' ? 80 : 443));
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
        return null;
    }

    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips[] = $host;
    } else {
        $records = @dns_get_record($host, DNS_A + DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (!empty($record['ip'])) {
                    $ips[] = $record['ip'];
                }
                if (!empty($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }
        if ($ips === []) {
            $fallback = gethostbynamel($host);
            if (is_array($fallback)) {
                $ips = $fallback;
            }
        }
    }

    $public = [];
    foreach (array_unique($ips) as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            $public[] = $ip;
        }
    }
    if ($public === []) {
        return null;
    }

    return [
        'url' => $normalized,
        'resolve' => $host . ':' . $port . ':' . $public[0],
    ];
}

function absolutize_url(string $base, string $location): ?string {
    $location = trim($location);
    if ($location === '') {
        return null;
    }
    if (preg_match('#^https?://#i', $location)) {
        return normalize_external_url($location);
    }
    $parts = parse_url($base);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return null;
    }
    $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if (str_starts_with($location, '/')) {
        return normalize_external_url($origin . $location);
    }
    $path = (string) ($parts['path'] ?? '/');
    $dir = preg_replace('#/[^/]*$#', '/', $path) ?: '/';
    return normalize_external_url($origin . $dir . $location);
}

function extract_page_summary(string $html, string $url): array {
    $title = '';
    $description = '';
    if (preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m)) {
        $title = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    if (preg_match('#<meta[^>]+property=["\']og:title["\'][^>]+content=["\']([^"\']+)["\']#i', $html, $m)
        || preg_match('#<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']og:title["\']#i', $html, $m)) {
        $ogTitle = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($ogTitle !== '') {
            $title = $ogTitle;
        }
    }
    if (preg_match('#<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']+)["\']#i', $html, $m)
        || preg_match('#<meta[^>]+content=["\']([^"\']+)["\'][^>]+name=["\']description["\']#i', $html, $m)
        || preg_match('#<meta[^>]+property=["\']og:description["\'][^>]+content=["\']([^"\']+)["\']#i', $html, $m)
        || preg_match('#<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']og:description["\']#i', $html, $m)) {
        $description = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    $text = preg_replace('#<(script|style|noscript)[^>]*>.*?</\1>#is', ' ', $html);
    $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

    return [
        'url' => $url,
        'title' => $title,
        'description' => $description,
        'text' => substr($text, 0, 2500),
    ];
}

function analyze_external_with_ai(string $url, array $extracted): array {
    $default = [
        'title' => (string) ($extracted['title'] ?? ''),
        'description' => (string) ($extracted['description'] ?? ''),
        'icon' => 'link',
        'category' => 'other',
    ];
    if (DEEPSEEK_API_KEY === '') {
        return $default;
    }

    $prompt = "You are cataloguing a public website for an app directory. Using only the URL and page content below, return JSON with:\n"
        . "- title: short site or app name, max 8 words\n"
        . "- description: max 30 words on what the site does\n"
        . "- icon: one Google Material Icon name, e.g. language, sports_esports, school, store, article\n"
        . "- category: one word such as game, utility, education, finance, reference, social, media, other\n"
        . "Respond only with valid JSON keys title, description, icon, category.\n\n"
        . "URL: {$url}\n"
        . "Page title: " . ($extracted['title'] ?? '') . "\n"
        . "Meta description: " . ($extracted['description'] ?? '') . "\n"
        . "Page text: " . ($extracted['text'] ?? '');

    try {
        $ch = curl_init('https://api.deepseek.com/chat/completions');
        $payload = [
            'model' => 'deepseek-flash',
            'messages' => [
                ['role' => 'system', 'content' => 'You describe websites and respond in JSON.'],
                ['role' => 'user', 'content' => $prompt],
            ],
            'stream' => false,
            'thinking' => ['type' => 'disabled'],
            'max_tokens' => 220,
            'response_format' => ['type' => 'json_object'],
        ];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . DEEPSEEK_API_KEY,
            ],
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_TIMEOUT => 20,
        ]);
        $response = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http === 200 && is_string($response)) {
            $data = json_decode($response, true);
            $content = $data['choices'][0]['message']['content'] ?? '';
            $json = json_decode((string) $content, true);
            if (is_array($json)) {
                return [
                    'title' => substr(trim((string) ($json['title'] ?? $default['title'])), 0, 80),
                    'description' => substr(trim((string) ($json['description'] ?? $default['description'])), 0, 200),
                    'icon' => sanitize_icon((string) ($json['icon'] ?? 'link')),
                    'category' => sanitize_category((string) ($json['category'] ?? 'other')),
                ];
            }
        }
    } catch (Exception $e) {
        // fall through
    }

    return $default;
}

function ai_rate_load(): array {
    if (!file_exists(AI_RATE_FILE)) {
        return [];
    }
    $data = json_decode((string) file_get_contents(AI_RATE_FILE), true);
    return is_array($data) ? $data : [];
}

function ai_rate_save(array $data): void {
    file_put_contents(AI_RATE_FILE, json_encode($data), LOCK_EX);
}

function ai_rate_limited(): bool {
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $now = time();
    $data = ai_rate_load();
    $row = $data[$ip] ?? ['count' => 0, 'start' => $now];
    if (($now - (int) $row['start']) > AI_RATE_WINDOW) {
        return false;
    }
    return (int) $row['count'] >= AI_RATE_MAX;
}

function ai_rate_hit(): void {
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $now = time();
    $data = ai_rate_load();
    $row = $data[$ip] ?? ['count' => 0, 'start' => $now];
    if (($now - (int) $row['start']) > AI_RATE_WINDOW) {
        $row = ['count' => 0, 'start' => $now];
    }
    $row['count'] = (int) $row['count'] + 1;
    $data[$ip] = $row;
    ai_rate_save($data);
}

function save_external_app(array $input): array {
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($input['id'] ?? ''));
    if ($id === '') {
        return ['success' => false, 'message' => 'Missing external app'];
    }
    $title = substr(trim((string) ($input['title'] ?? '')), 0, 80);
    $url = normalize_external_url((string) ($input['url'] ?? ''));
    $description = substr(trim((string) ($input['description'] ?? '')), 0, 200);
    $icon = sanitize_icon((string) ($input['icon'] ?? 'link'));
    $category = sanitize_category((string) ($input['category'] ?? 'other'));
    if ($title === '') {
        return ['success' => false, 'message' => 'Title is required'];
    }
    if ($url === null) {
        return ['success' => false, 'message' => 'Enter a valid http or https URL'];
    }

    $apps = load_external_apps();
    $found = false;
    foreach ($apps as $i => $app) {
        if ($app['id'] !== $id && strcasecmp($app['url'], $url) === 0) {
            return ['success' => false, 'message' => 'That URL is already listed'];
        }
        if ($app['id'] === $id) {
            $apps[$i] = [
                'id' => $id,
                'title' => $title,
                'url' => $url,
                'description' => $description,
                'icon' => $icon,
                'category' => $category,
            ];
            $found = true;
        }
    }
    if (!$found) {
        return ['success' => false, 'message' => 'External app not found'];
    }
    if (!save_external_apps($apps)) {
        return ['success' => false, 'message' => 'Could not save external fields'];
    }
    return [
        'success' => true,
        'message' => $title . ' saved',
        'fields' => [
            'id' => $id,
            'title' => $title,
            'url' => $url,
            'description' => $description,
            'icon' => $icon,
            'category' => $category,
        ],
    ];
}

function delete_external_app(string $id): array {
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
    if ($id === '') {
        return ['success' => false, 'message' => 'Missing external app'];
    }
    $apps = load_external_apps();
    $kept = [];
    $found = false;
    foreach ($apps as $app) {
        if ($app['id'] === $id) {
            $found = true;
            continue;
        }
        $kept[] = $app;
    }
    if (!$found) {
        return ['success' => false, 'message' => 'External app not found'];
    }
    if (!save_external_apps($kept)) {
        return ['success' => false, 'message' => 'Could not delete external URL'];
    }
    return ['success' => true, 'message' => 'External URL deleted'];
}

function get_all_folders(): array {
    $items = scandir(ROOT_PATH);
    $folders = [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..' || $item[0] === '.') continue;
        $path = ROOT_PATH . '/' . $item;
        if (is_dir($path) && !is_link($path)) {
            $folders[] = $item;
        }
    }
    sort($folders);
    return $folders;
}

function load_cache(): ?array {
    if (!file_exists(CACHE_FILE)) return null;
    $data = file_get_contents(CACHE_FILE);
    return json_decode($data, true);
}

/**
 * Rebuild AI cache for all folders, or only the given subset (merged into existing cache).
 * @param array|null $only_folders Folder names to rebuild, or null for full rebuild
 * @return array{rebuilt:int}
 */
function build_cache(?array $only_folders = null): array {
    $all = get_all_folders();
    $cache = load_cache() ?? [];

    if ($only_folders === null) {
        $folders = $all;
        $cache = [];
    } else {
        $folders = array_values(array_intersect(
            array_map('basename', $only_folders),
            $all
        ));
    }

    foreach ($folders as $folder) {
        $path = ROOT_PATH . '/' . $folder;
        $cache[$folder] = analyze_folder_with_ai($folder, $path);
    }

    // Drop entries for folders that no longer exist
    foreach (array_keys($cache) as $key) {
        if (!in_array($key, $all, true)) {
            unset($cache[$key]);
        }
    }

    file_put_contents(CACHE_FILE, json_encode($cache, JSON_PRETTY_PRINT));
    return ['rebuilt' => count($folders)];
}

function analyze_folder_with_ai(string $folder, string $path): array {
    $text_sources = [];

    $priority_files = [
        'README.md', 'readme.md', 'README.txt', 'readme.txt',
        'index.php', 'index.html', 'index.htm',
        'package.json', 'composer.json',
        'description.txt', 'about.txt'
    ];

    foreach ($priority_files as $file) {
        $filepath = $path . '/' . $file;
        if (file_exists($filepath) && is_readable($filepath)) {
            $content = file_get_contents($filepath);
            $content = substr($content, 0, 2000);
            if (!empty(trim($content))) {
                $text_sources[] = "--- {$file} ---\n" . $content;
                break;
            }
        }
    }

    if (empty($text_sources)) {
        $text_sources[] = "Folder name: {$folder}. No readable source files found.";
    }

    $combined_text = implode("\n\n", $text_sources);
    $combined_text = preg_replace('/\s+/', ' ', $combined_text);
    $combined_text = trim(substr($combined_text, 0, 2500));

    // Updated prompt to include category
    $prompt = "You are an expert at describing web applications. Based on the following content from a folder, provide:
    - A short, clear description (max 30 words) of what this web application does.
    - A suitable Google Material Icon name that represents this app (e.g., 'shopping_cart', 'dashboard', 'chat', 'calendar', 'receipt', 'folder', 'code', 'article', 'photo', 'music_note', 'school', 'store', 'people', 'settings').
    - A single category/tag for this app (one word, e.g., 'ecommerce', 'blog', 'tool', 'game', 'social', 'media', 'utility', 'finance', 'education').
    Respond **only** in valid JSON format with keys 'description', 'icon', and 'category'. Do not add any other text.

    Content:
    {$combined_text}";

    $default = [
        'description' => 'Web application – explore this folder.',
        'icon' => 'folder',
        'category' => 'other'
    ];

    try {
        $ch = curl_init('https://api.deepseek.com/v1/chat/completions');
        $payload = [
            'model' => 'deepseek-chat',
            'messages' => [
                ['role' => 'system', 'content' => 'You are a helpful assistant that responds in JSON.'],
                ['role' => 'user', 'content' => $prompt]
            ],
            'temperature' => 0.3,
            'max_tokens' => 180,
            'response_format' => ['type' => 'json_object']
        ];
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . DEEPSEEK_API_KEY
        ]);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);

        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($http_code === 200 && $response) {
            $data = json_decode($response, true);
            if (isset($data['choices'][0]['message']['content'])) {
                $content = $data['choices'][0]['message']['content'];
                $json = json_decode($content, true);
                if (is_array($json) && isset($json['description'])) {
                    return [
                        'description' => substr($json['description'], 0, 200),
                        'icon' => isset($json['icon']) ? preg_replace('/[^a-zA-Z0-9_]/', '', $json['icon']) : 'folder',
                        'category' => isset($json['category']) ? preg_replace('/[^a-zA-Z0-9_-]/', '', $json['category']) : 'other'
                    ];
                }
            }
        }
    } catch (Exception $e) {
        // fall through
    }

    return $default;
}