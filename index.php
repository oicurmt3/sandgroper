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
define('ROOT_PATH', __DIR__);
define('CACHE_TTL', 86400); // 24 hours
// ==============================================================

// --- Bootstrap ---
session_start();
$action = $_GET['action'] ?? '';
$admin = isset($_GET['admin']);
$is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

// Load hidden list
$hidden = file_exists(HIDDEN_FILE) ? json_decode(file_get_contents(HIDDEN_FILE), true) : [];

// ---------- ADMIN HANDLER ----------
if ($admin || $action === 'login') {
    // Login form / check
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
        if (is_string($_POST['password']) && ADMIN_PASSWORD_HASH !== '' && password_verify($_POST['password'], ADMIN_PASSWORD_HASH)) {
            session_regenerate_id(true);
            $_SESSION['admin_logged'] = true;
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
                    body: 'password=' + encodeURIComponent(pwd)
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

        if ($action === 'rebuild') {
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
    if ($action === 'rebuild') {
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
    $all_folders = get_all_folders();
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
            <?php if ($msg) echo '<div class="msg">'.htmlspecialchars($msg).'</div>'; ?>
        </div>

        <div class="card">
            <h2><span class="material-icons">folder</span> All Folders</h2>
            <div class="grid" id="folderGrid">
                <?php foreach ($all_folders as $folder): 
                    $is_hidden = in_array($folder, $hidden);
                    $cached = isset($cache[$folder]);
                ?>
                <div class="folder-item" data-folder="<?= htmlspecialchars($folder) ?>">
                    <span class="folder-name">
                        <?= htmlspecialchars($folder) ?>
                        <?php if ($is_hidden): ?><span class="badge badge-gray" style="font-size:11px;padding:2px 8px">hidden</span><?php endif; ?>
                        <?php if ($cached): ?><span class="material-icons" style="font-size:16px;color:#34d399;vertical-align:middle">check_circle</span><?php endif; ?>
                    </span>
                    <div class="actions">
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
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <div id="toast-container"></div>
    <script>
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
        document.querySelectorAll('.rebuild-toggle').forEach(t => { t.checked = on; });
        updateRebuildSelectionUI();
    }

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
                    let badge = nameSpan.querySelector('.badge');
                    if (isHidden) {
                        if (!badge) {
                            badge = document.createElement('span');
                            badge.className = 'badge badge-gray';
                            badge.style.cssText = 'font-size:11px;padding:2px 8px';
                            nameSpan.appendChild(badge);
                        }
                        badge.textContent = 'hidden';
                    } else {
                        if (badge) badge.remove();
                    }
                    const hiddenBadge = document.querySelector('h1 .badge-gray');
                    const hiddenCount = document.querySelectorAll('.hide-toggle:checked').length;
                    if (hiddenBadge) hiddenBadge.textContent = hiddenCount + ' hidden';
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
            if (!rebuildAll) {
                folders.forEach(f => body.append('folders[]', f));
            }
            const res = await fetch('?admin=1&action=rebuild', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Content-Type': 'application/x-www-form-urlencoded'
                },
                body: rebuildAll ? '' : body.toString()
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

// Extract all categories from visible apps
$all_categories = [];
foreach ($visible as $folder) {
    if (isset($cache[$folder]['category'])) {
        $all_categories[] = $cache[$folder]['category'];
    }
}
$all_categories = array_unique($all_categories);
sort($all_categories);

// ---- Render HTML ----
?><!DOCTYPE html>
<html lang="en">
<head>
    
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
        }
        .app-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 28px rgba(0,0,0,0.3);
            border-color: #3b82f6;
        }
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
        }
        .app-name a {
            color: #e2e8f0;
            text-decoration: none;
        }
        .app-name a:hover { color: #3b82f6; }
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
    <div class="stats"><span id="visibleCount"><?= count($visible) ?></span> apps found</div>

    <!-- Filter bar -->
    <div class="filter-bar" id="filterBar">
        <span class="filter-pill clear-all active" data-category="all" onclick="toggleFilter('all')">All</span>
        <?php foreach ($all_categories as $cat): ?>
            <span class="filter-pill" data-category="<?= htmlspecialchars($cat) ?>" onclick="toggleFilter('<?= htmlspecialchars($cat) ?>')"><?= htmlspecialchars($cat) ?></span>
        <?php endforeach; ?>
    </div>

    <div class="grid" id="appGrid">
        <?php if (empty($visible)): ?>
            <div class="empty"><span class="material-icons">folder_open</span>No visible apps found.</div>
        <?php else: ?>
            <?php foreach ($visible as $folder): 
                $info = $cache[$folder] ?? ['description' => 'No description available.', 'icon' => 'folder', 'category' => 'other'];
                $url = '/' . rawurlencode($folder);
                $category = $info['category'] ?? 'other';
            ?>
            <div class="app-card" data-category="<?= htmlspecialchars($category) ?>">
                <div class="app-header">
                    <span class="app-icon material-icons"><?= htmlspecialchars($info['icon']) ?></span>
                    <span class="app-name"><a href="<?= $url ?>" target="_blank"><?= htmlspecialchars($folder) ?></a></span>
                </div>
                <div class="app-desc"><?= htmlspecialchars($info['description']) ?></div>
                <div class="app-footer">
                    <span class="app-category"><?= htmlspecialchars($category) ?></span>
                    <a href="<?= $url ?>" target="_blank" class="app-link"><span class="material-icons" style="font-size:1rem">open_in_new</span></a>
                </div>
            </div>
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

function get_all_folders(): array {
    $items = scandir(ROOT_PATH);
    $folders = [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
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