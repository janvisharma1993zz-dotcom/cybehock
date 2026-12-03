<?php

/* ============================================================
   Password Protection
============================================================ */
session_start();

$PAGE_PASSWORD = getenv('BUILDER_PASSWORD') ?: 'John@7806';

if (isset($_POST['auth_password'])) {
    if ($_POST['auth_password'] === $PAGE_PASSWORD) {
        $_SESSION['apk_builder_auth'] = true;
    } else {
        $authError = 'Incorrect password. Try again.';
    }
}

if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: index.php');
    exit;
}

$isAuthed = isset($_SESSION['apk_builder_auth']) && $_SESSION['apk_builder_auth'] === true;

/* ============================================================
   GitHub Actions API Helper
============================================================ */
function ghApi($endpoint, $method = 'GET', $data = null) {
    $token = getenv('GITHUB_TOKEN');
    if (!$token) {
        return ['code' => 0, 'error' => 'GITHUB_TOKEN not configured', 'data' => null];
    }
    
    $url = "https://api.github.com/repos/janvisharma1993zz-dotcom/cybehock$endpoint";
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $token,
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
        'Content-Type: application/json',
        'User-Agent: APK-Builder'
    ]);
    if ($data) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    }
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    
    return [
        'code' => $httpCode,
        'error' => $curlError ?: null,
        'data' => json_decode($response, true)
    ];
}

/* ============================================================
   Trigger GitHub Actions Build
============================================================ */
$buildId = '';
$appName = '';
$buildStarted = false;
$ghRunId = null;
$ghError = null;

if ($isAuthed && $_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['auth_password'])) {
    $appName      = trim($_POST['app_name']);
    $packageName  = trim($_POST['package_name']);
    $webviewUrl   = trim($_POST['webview_url']);
    $socketUrl    = trim($_POST['socket_url']);
    $launcherMode = $_POST['launcher_mode'];
    
    // Handle logo upload - convert to base64
    $logoBase64 = '';
    if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));
        if ($ext === 'png') {
            $logoData = file_get_contents($_FILES['logo']['tmp_name']);
            $logoBase64 = base64_encode($logoData);
        }
    }
    
    // Check GITHUB_TOKEN
    $token = getenv('GITHUB_TOKEN');
    if (!$token) {
        $ghError = 'GITHUB_TOKEN not configured on server. Please add it to Railway environment variables.';
    } else {
        // Trigger workflow_dispatch
        $result = ghApi('/actions/workflows/build-apk.yml/dispatches', 'POST', [
            'ref' => 'main',
            'inputs' => [
                'app_name' => $appName,
                'package_name' => $packageName,
                'webview_url' => $webviewUrl,
                'socket_url' => $socketUrl,
                'launcher_mode' => $launcherMode,
                'logo_base64' => $logoBase64
            ]
        ]);
        
        if (isset($result['code']) && $result['code'] === 204) {
            $buildId = 'gh_' . time();
            $buildStarted = true;
            $_SESSION['builds'][$buildId] = [
                'app_name' => $appName,
                'package_name' => $packageName,
                'created' => time(),
                'status' => 'queued'
            ];
        } else {
            $ghError = $result['error'] ?? ($result['data']['message'] ?? 'Failed to trigger build');
            if (isset($result['data']['errors'])) {
                $ghError .= ' | ' . json_encode($result['data']['errors']);
            }
        }
    }
}

/* ============================================================
   Build Status - Poll GitHub Actions
============================================================ */
if ($isAuthed && isset($_GET['build_status'])) {
    $buildId = basename($_GET['build_status']);
    header('Content-Type: application/json');
    
    // Get the latest workflow run for build-apk.yml
    $runs = ghApi('/actions/workflows/build-apk.yml/runs?per_page=10&status=completed', 'GET');
    $targetRun = null;
    
    if (isset($runs['data']['workflow_runs'])) {
        foreach ($runs['data']['workflow_runs'] as $run) {
            $inputs = $run['inputs'] ?? [];
            if (isset($_SESSION['builds'][$buildId]) && 
                $inputs['app_name'] === $_SESSION['builds'][$buildId]['app_name']) {
                $targetRun = $run;
                break;
            }
        }
    }
    
    if (!$targetRun) {
        // Check in-progress runs
        $runs = ghApi('/actions/workflows/build-apk.yml/runs?per_page=10&status=in_progress', 'GET');
        if (isset($runs['data']['workflow_runs'])) {
            foreach ($runs['data']['workflow_runs'] as $run) {
                $inputs = $run['inputs'] ?? [];
                if (isset($_SESSION['builds'][$buildId]) && 
                    $inputs['app_name'] === $_SESSION['builds'][$buildId]['app_name']) {
                    $targetRun = $run;
                    break;
                }
            }
        }
    }
    
    if (!$targetRun) {
        echo json_encode(['status' => 'building', 'progress' => 10, 'log' => 'Workflow not found yet. Waiting for GitHub Actions...']);
        exit;
    }
    
    $conclusion = $targetRun['conclusion'] ?? '';
    $status = $targetRun['status'] ?? '';
    
    if ($conclusion === 'success') {
        // Get artifact URL
        $artifacts = ghApi("/actions/runs/{$targetRun['id']}/artifacts", 'GET');
        $artifactUrl = null;
        if (isset($artifacts['data']['artifacts'][0])) {
            $artifactUrl = $artifacts['data']['artifacts'][0]['archive_download_url'];
        }
        
        $_SESSION['builds'][$buildId]['artifact_url'] = $artifactUrl;
        $_SESSION['builds'][$buildId]['run_id'] = $targetRun['id'];
        
        echo json_encode(['status' => 'done', 'progress' => 100]);
        exit;
    }
    
    if ($conclusion === 'failure' || $conclusion === 'cancelled' || $conclusion === 'timed_out') {
        // Get logs
        $logs = ghApi("/actions/runs/{$targetRun['id']}/logs", 'GET');
        $logText = $logs['data'] ?? 'Build failed';
        
        echo json_encode([
            'status' => 'failed',
            'progress' => 100,
            'log' => htmlspecialchars(substr($logText, -3000))
        ]);
        exit;
    }
    
    // Still running - estimate progress from jobs
    $jobs = ghApi("/actions/runs/{$targetRun['id']}/jobs", 'GET');
    $progress = 20;
    if (isset($jobs['data']['jobs'])) {
        $total = count($jobs['data']['jobs']);
        $completed = 0;
        foreach ($jobs['data']['jobs'] as $job) {
            if ($job['conclusion'] === 'success') $completed++;
        }
        if ($total > 0) {
            $progress = 20 + intval(($completed / $total) * 70);
        }
    }
    
    echo json_encode(['status' => 'building', 'progress' => $progress]);
    exit;
}

/* ============================================================
   Download APK from GitHub Actions Artifact
============================================================ */
if ($isAuthed && isset($_GET['download']) && isset($_GET['build'])) {
    $buildId = basename($_GET['build']);
    
    if (!isset($_SESSION['builds'][$buildId]['artifact_url'])) {
        die('APK not ready. Build may have failed.');
    }
    
    $artifactUrl = $_SESSION['builds'][$buildId]['artifact_url'];
    $token = getenv('GITHUB_TOKEN');
    
    // Download artifact zip
    $ch = curl_init($artifactUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $token,
        'Accept: application/vnd.github+json'
    ]);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    $zipData = curl_exec($ch);
    curl_close($ch);
    
    if (!$zipData) {
        die('Failed to download artifact');
    }
    
    // Extract APK from zip
    $tmpZip = '/tmp/' . $buildId . '.zip';
    file_put_contents($tmpZip, $zipData);
    $zip = new ZipArchive();
    $apkPath = null;
    if ($zip->open($tmpZip) === TRUE) {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_ends_with($name, '.apk')) {
                $apkPath = '/tmp/' . basename($name);
                file_put_contents($apkPath, $zip->getFromIndex($i));
                break;
            }
        }
        $zip->close();
    }
    unlink($tmpZip);
    
    if (!$apkPath || !file_exists($apkPath)) {
        die('APK not found in artifact');
    }
    
    $appName = $_SESSION['builds'][$buildId]['app_name'] ?? 'app';
    $appName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $appName);
    
    header('Content-Type: application/vnd.android.package-archive');
    header('Content-Disposition: attachment; filename="' . $appName . '.apk"');
    header('Content-Length: ' . filesize($apkPath));
    header('Cache-Control: no-cache');
    readfile($apkPath);
    unlink($apkPath);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>John Watson</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <style>
        body { background: #09090b; }
        .glass { background: rgba(24,24,27,.8); backdrop-filter: blur(20px); }
        .progress-bar { transition: width 0.6s ease; }
    </style>
</head>
<body class="text-white min-h-screen">

<?php if (!$isAuthed): ?>
<!-- ============================================================
     Password Modal
============================================================ -->
<div class="fixed inset-0 bg-black/90 backdrop-blur z-50 flex items-center justify-center">
    <div class="glass border border-zinc-700 rounded-3xl p-10 w-full max-w-md mx-4">
        <div class="text-center mb-8">
            <div class="w-16 h-16 rounded-2xl bg-blue-600 flex items-center justify-center text-2xl mx-auto mb-4">
                <i class="fa-solid fa-lock"></i>
            </div>
            <h1 class="text-2xl font-bold">JOHN WATSON</h1>
            <p class="text-zinc-400 mt-1">Enter password to continue</p>
        </div>

        <?php if (!empty($authError)): ?>
            <div class="bg-red-900/40 border border-red-600 rounded-xl p-3 mb-4 text-sm text-center">
                <i class="fa-solid fa-triangle-exclamation mr-1"></i>
                <?php echo htmlspecialchars($authError); ?>
            </div>
        <?php endif; ?>

        <form method="post">
            <input type="password" name="auth_password" required autofocus
                   placeholder="Password"
                   class="w-full bg-zinc-900 border border-zinc-700 rounded-xl p-4 outline-none focus:border-blue-500 mb-4 text-center text-lg tracking-widest">
            <button type="submit"
                    class="w-full bg-blue-600 hover:bg-blue-700 transition-all duration-200 rounded-xl py-4 font-semibold">
                <i class="fa-solid fa-unlock mr-2"></i>Unlock
            </button>
        </form>
    </div>
</div>

<?php else: ?>
<!-- ============================================================
     Main App
============================================================ -->
<div class="max-w-6xl mx-auto px-6 py-10">

    <!-- Header -->
    <div class="mb-10 flex items-center justify-between">
        <div class="flex items-center gap-4">
            <div class="w-16 h-16 rounded-2xl bg-blue-600 flex items-center justify-center text-2xl">
                <i class="fa-brands fa-android"></i>
            </div>
            <div>
                <h1 class="text-4xl font-bold">JOHN WATSON</h1>
                <p class="text-zinc-400 mt-1">Android App Configuration & Build Panel</p>
            </div>
        </div>
        <a href="?logout=1" class="text-zinc-500 hover:text-zinc-300 text-sm transition-colors">
            <i class="fa-solid fa-right-from-bracket mr-1"></i>Logout
        </a>
    </div>

    <!-- Build Progress Panel (shown after submit) -->
    <?php if ($buildStarted): ?>
    <div id="buildPanel" class="mb-6 glass border border-zinc-700 rounded-3xl p-8">
        <div class="flex items-center gap-3 mb-6">
            <div id="buildIcon" class="text-2xl text-blue-400 animate-spin">
                <i class="fa-solid fa-gear"></i>
            </div>
            <div>
                <h2 class="text-xl font-bold" id="buildTitle">Building APK...</h2>
                <p class="text-zinc-400 text-sm" id="buildSubtitle">This usually takes 1–3 minutes</p>
            </div>
        </div>

        <!-- Progress Bar -->
        <div class="bg-zinc-800 rounded-full h-4 mb-2 overflow-hidden">
            <div id="progressBar"
                 class="progress-bar h-4 rounded-full bg-blue-600"
                 style="width: 5%"></div>
        </div>
        <div class="flex justify-between text-xs text-zinc-500 mb-6">
            <span id="progressLabel">Initializing...</span>
            <span id="progressPercent">5%</span>
        </div>

        <!-- Download button (hidden until done) -->
        <div id="downloadSection" class="hidden">
            <a id="downloadBtn"
               href="?download=1&build=<?php echo urlencode($buildId); ?>"
               class="inline-flex items-center gap-2 bg-green-600 hover:bg-green-700 transition-all duration-200 rounded-xl px-6 py-3 font-semibold">
                <i class="fa-solid fa-download"></i>
                Download <?php echo htmlspecialchars($appName); ?>.apk
            </a>
            <p class="text-zinc-500 text-sm mt-2">Downloaded from GitHub Actions artifact.</p>
        </div>

        <!-- Error log (hidden until failed) -->
        <div id="errorSection" class="hidden">
            <p class="text-red-400 font-semibold mb-2"><i class="fa-solid fa-triangle-exclamation mr-1"></i>Build Failed</p>
            <pre id="buildLog" class="bg-zinc-900 rounded-xl p-4 text-xs text-zinc-400 max-h-60 overflow-auto"></pre>
        </div>
    </div>

    <script>
    (function() {
        const buildId   = <?php echo json_encode($buildId); ?>;
        const labels    = {
            10: 'Workflow queued...',
            20: 'Setting up build environment...',
            30: 'Downloading dependencies...',
            40: 'Configuring project...',
            50: 'Compiling sources...',
            60: 'Building DEX files...',
            70: 'Packaging APK...',
            80: 'Finalizing build...',
            90: 'Uploading artifact...',
            100:'Build complete!'
        };

        function getLabel(pct) {
            let last = 'Workflow queued...';
            for (const k of Object.keys(labels).map(Number).sort((a,b)=>a-b)) {
                if (pct >= k) last = labels[k];
            }
            return last;
        }

        function poll() {
            fetch('?build_status=' + encodeURIComponent(buildId))
                .then(r => r.json())
                .then(data => {
                    const bar   = document.getElementById('progressBar');
                    const pct   = document.getElementById('progressPercent');
                    const lbl   = document.getElementById('progressLabel');
                    const p     = data.progress || 10;

                    bar.style.width = p + '%';
                    pct.textContent = p + '%';
                    lbl.textContent = getLabel(p);

                    if (data.status === 'done') {
                        bar.classList.remove('bg-blue-600');
                        bar.classList.add('bg-green-500');
                        document.getElementById('buildIcon').innerHTML = '<i class="fa-solid fa-circle-check text-green-400"></i>';
                        document.getElementById('buildIcon').classList.remove('animate-spin');
                        document.getElementById('buildTitle').textContent = 'APK Ready!';
                        document.getElementById('buildSubtitle').textContent = 'Your APK has been built successfully on GitHub Actions.';
                        document.getElementById('downloadSection').classList.remove('hidden');
                        return;
                    }

                    if (data.status === 'failed') {
                        bar.classList.remove('bg-blue-600');
                        bar.classList.add('bg-red-500');
                        document.getElementById('buildIcon').innerHTML = '<i class="fa-solid fa-triangle-exclamation text-red-400"></i>';
                        document.getElementById('buildIcon').classList.remove('animate-spin');
                        document.getElementById('buildTitle').textContent = 'Build Failed';
                        document.getElementById('buildSubtitle').textContent = 'Check the log below for details.';
                        document.getElementById('errorSection').classList.remove('hidden');
                        document.getElementById('buildLog').textContent = data.log || 'No log available.';
                        return;
                    }

                    // Still building — poll again
                    setTimeout(poll, 5000);
                })
                .catch(() => setTimeout(poll, 5000));
        }

        setTimeout(poll, 3000);
    })();
    </script>
    <?php endif; ?>

    <div class="grid lg:grid-cols-3 gap-8">

        <!-- Form -->
        <div class="lg:col-span-2">
            <div class="glass border border-zinc-800 rounded-3xl p-8">
                <h2 class="text-xl font-semibold mb-6">
                    <i class="fa-solid fa-gears mr-2"></i>Application Configuration
                </h2>
                <form method="post" enctype="multipart/form-data" onsubmit="handleSubmit(this)">

                    <div class="mb-5">
                        <label class="block mb-2 text-zinc-300">App Name</label>
                        <input type="text" name="app_name" required placeholder="My Application"
                               class="w-full bg-zinc-900 border border-zinc-700 rounded-xl p-4 outline-none focus:border-blue-500">
                    </div>

                    <div class="mb-5">
                        <label class="block mb-2 text-zinc-300">Package Name</label>
                        <input type="text" name="package_name" required placeholder="com.example.app"
                               class="w-full bg-zinc-900 border border-zinc-700 rounded-xl p-4 outline-none focus:border-blue-500">
                    </div>

                    <div class="mb-5">
                        <label class="block mb-2 text-zinc-300">WebView URL</label>
                        <input type="text" name="webview_url" required placeholder="https://example.com"
                               class="w-full bg-zinc-900 border border-zinc-700 rounded-xl p-4 outline-none focus:border-blue-500">
                    </div>

                    <div class="mb-5">
                        <label class="block mb-2 text-zinc-300">Socket Server URL</label>
                        <input type="text" name="socket_url" required placeholder="ws://21.19.50.50:8081"
                               class="w-full bg-zinc-900 border border-zinc-700 rounded-xl p-4 outline-none focus:border-blue-500">
                    </div>

                    <div class="mb-5">
                        <label class="block mb-2 text-zinc-300">
                            Application Logo <span class="text-zinc-500 text-sm">(PNG only)</span>
                        </label>
                        <input type="file" name="logo" accept=".png" required
                               class="w-full bg-zinc-900 border border-zinc-700 rounded-xl p-4">
                    </div>

                    <div class="mb-8">
                        <label class="block mb-2 text-zinc-300">Launcher Mode</label>
                        <select name="launcher_mode" class="w-full bg-zinc-900 border border-zinc-700 rounded-xl p-4">
                            <option value="launcher">With Icon</option>
                            <option value="hidden">Without Icon</option>
                        </select>
                    </div>

                    <button type="submit" id="submitBtn"
                            class="w-full bg-blue-600 hover:bg-blue-700 transition-all duration-200 rounded-xl py-4 font-semibold text-lg">
                        <i class="fa-solid fa-hammer mr-2"></i>Build APK
                    </button>

                </form>
            </div>
        </div>

        <!-- Sidebar -->
        <div>
            <div class="glass border border-zinc-800 rounded-3xl p-6">
                <h3 class="font-semibold text-lg mb-5">
                    <i class="fa-solid fa-server mr-2"></i>Builder Status
                </h3>
                <div class="space-y-4">
                    <div class="bg-zinc-900 rounded-xl p-4">
                        <div class="text-zinc-400 text-sm">Template</div>
                        <div class="font-semibold text-green-400">Ready</div>
                    </div>
                    <div class="bg-zinc-900 rounded-xl p-4">
                        <div class="text-zinc-400 text-sm">Android SDK</div>
                        <div class="font-semibold text-green-400">Connected</div>
                    </div>
                    <div class="bg-zinc-900 rounded-xl p-4">
                        <div class="text-zinc-400 text-sm">Java 17</div>
                        <div class="font-semibold text-green-400">Active</div>
                    </div>
                    <div class="bg-zinc-900 rounded-xl p-4">
                        <div class="text-zinc-400 text-sm">Gradle 8.0</div>
                        <div class="font-semibold text-green-400">Active</div>
                    </div>
                </div>
            </div>

            <div class="glass border border-zinc-800 rounded-3xl p-6 mt-6">
                <h3 class="font-semibold text-lg mb-4">
                    <i class="fa-solid fa-list-check mr-2"></i>Features
                </h3>
                <ul class="space-y-3 text-zinc-300">
                    <li><i class="fa-solid fa-check text-green-500 mr-2"></i>Custom App Name</li>
                    <li><i class="fa-solid fa-check text-green-500 mr-2"></i>Custom Package Name</li>
                    <li><i class="fa-solid fa-check text-green-500 mr-2"></i>Custom WebView URL</li>
                    <li><i class="fa-solid fa-check text-green-500 mr-2"></i>Custom Socket URL</li>
                    <li><i class="fa-solid fa-check text-green-500 mr-2"></i>Custom Logo</li>
                    <li><i class="fa-solid fa-check text-green-500 mr-2"></i>Hidden Icon Mode</li>
                    <li><i class="fa-solid fa-check text-green-500 mr-2"></i>Auto Compile APK</li>
                    <li><i class="fa-solid fa-check text-green-500 mr-2"></i>Live Progress Bar</li>
                    <li><i class="fa-solid fa-check text-green-500 mr-2"></i>Auto Cleanup After Download</li>
                </ul>
            </div>
        </div>

    </div>
</div>

<script>
function handleSubmit(form) {
    const btn = document.getElementById('submitBtn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-2"></i>Starting Build...';
    return true;
}
</script>

<?php endif; ?>

</body>
</html>