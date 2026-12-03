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
   Helper: Delete a folder recursively
============================================================ */
function deleteDir($dir)
{
    if (!is_dir($dir)) return;
    $items = scandir($dir);
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            deleteDir($path);
        } else {
            unlink($path);
        }
    }
    rmdir($dir);
}

/* ============================================================
   Download & Delete APK
============================================================ */
if ($isAuthed && isset($_GET['download']) && isset($_GET['build'])) {

    $buildId  = basename($_GET['build']);
    $buildDir = __DIR__ . '/builds/' . $buildId;
    $apkPath  = $buildDir . '/app/build/outputs/apk/debug/app-debug.apk';

    if (file_exists($apkPath)) {
        $appName = isset($_GET['name'])
            ? preg_replace('/[^a-zA-Z0-9_\-]/', '_', $_GET['name'])
            : 'app';

        header('Content-Type: application/vnd.android.package-archive');
        header('Content-Disposition: attachment; filename="' . $appName . '.apk"');
        header('Content-Length: ' . filesize($apkPath));
        header('Cache-Control: no-cache');
        readfile($apkPath);
        deleteDir($buildDir);
        exit;
    } else {
        die('APK not found.');
    }
}

/* ============================================================
   Build Status (AJAX polling)
============================================================ */
if ($isAuthed && isset($_GET['build_status'])) {
    $buildId  = basename($_GET['build_status']);
    $buildDir = __DIR__ . '/builds/' . $buildId;
    $logFile  = $buildDir . '/build.log';
    $apkPath  = $buildDir . '/app/build/outputs/apk/debug/app-debug.apk';

    header('Content-Type: application/json');

    if (file_exists($apkPath)) {
        echo json_encode(['status' => 'done', 'progress' => 100]);
        exit;
    }

    if (!file_exists($logFile)) {
        echo json_encode(['status' => 'building', 'progress' => 0, 'log' => '']);
        exit;
    }

    $log = file_get_contents($logFile);

    // Estimate progress from log content
    $progress = 5;
    if (strpos($log, 'Configure project') !== false)           $progress = 15;
    if (strpos($log, 'Task :app:preBuild') !== false)          $progress = 25;
    if (strpos($log, 'processDebugManifest') !== false)        $progress = 35;
    if (strpos($log, 'processDebugResources') !== false)       $progress = 50;
    if (strpos($log, 'compileDebugJavaWithJavac') !== false)   $progress = 65;
    if (strpos($log, 'dexBuilderDebug') !== false)             $progress = 75;
    if (strpos($log, 'mergeDebugDex') !== false)               $progress = 85;
    if (strpos($log, 'packageDebug') !== false)                $progress = 93;
    if (strpos($log, 'assembleDebug') !== false)               $progress = 97;
    if (strpos($log, 'BUILD SUCCESSFUL') !== false)            $progress = 100;

    $failed = strpos($log, 'BUILD FAILED') !== false;

    echo json_encode([
        'status'   => $failed ? 'failed' : 'building',
        'progress' => $progress,
        'log'      => htmlspecialchars(substr($log, -3000))
    ]);
    exit;
}

/* ============================================================
   Helpers
============================================================ */
function replaceLauncherIcons($buildDir, $uploadedLogo)
{
    if (!file_exists($uploadedLogo)) return;
    $folders = ['mipmap-mdpi','mipmap-hdpi','mipmap-xhdpi','mipmap-xxhdpi','mipmap-xxxhdpi'];
    foreach ($folders as $folder) {
        $base         = $buildDir . '/app/src/main/res/' . $folder;
        $launcher     = $base . '/ic_launcher.png';
        $adaptiveFore = $base . '/ic_launcher_adaptive_fore.png';
        if (file_exists($launcher))     copy($uploadedLogo, $launcher);
        if (file_exists($adaptiveFore)) copy($uploadedLogo, $adaptiveFore);
    }
}

function replaceInFile($file, $search, $replace)
{
    if (!file_exists($file)) return false;
    $content = file_get_contents($file);
    $content = str_replace($search, $replace, $content);
    file_put_contents($file, $content);
    return true;
}

function replacePackageName($buildDir, $oldPackage, $newPackage)
{
    $filesToReplace = [
        $buildDir . '/app/build.gradle',
        $buildDir . '/build.gradle',
        $buildDir . '/app/src/main/AndroidManifest.xml',
        $buildDir . '/app/proguard-rules.pro',
        $buildDir . '/app/libs/README.txt',
    ];

    $javaDir = $buildDir . '/app/src/main/java/com/leo/bill1';
    if (is_dir($javaDir)) {
        foreach (glob($javaDir . '/*.java') as $jf) {
            $filesToReplace[] = $jf;
        }
    }

    foreach ($filesToReplace as $file) {
        replaceInFile($file, $oldPackage, $newPackage);
    }

    $oldParts  = explode('.', $oldPackage);
    $newParts  = explode('.', $newPackage);
    $javaBase  = $buildDir . '/app/src/main/java';
    $oldFolder = $javaBase . '/' . implode('/', $oldParts);
    $newFolder = $javaBase . '/' . implode('/', $newParts);

    if (is_dir($oldFolder) && $oldFolder !== $newFolder) {
        mkdir($newFolder, 0755, true);
        foreach (scandir($oldFolder) as $file) {
            if ($file === '.' || $file === '..') continue;
            rename($oldFolder . '/' . $file, $newFolder . '/' . $file);
        }
        $c = count($oldParts);
        for ($i = $c; $i >= 1; $i--) {
            $f = $javaBase . '/' . implode('/', array_slice($oldParts, 0, $i));
            if (is_dir($f) && empty(array_diff(scandir($f), ['.', '..']))) rmdir($f);
        }
    }
}

/* ============================================================
   POST — Create workspace & trigger background build
============================================================ */
$buildId     = '';
$appName     = '';
$buildStarted = false;

if ($isAuthed && $_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['auth_password'])) {

    $buildId      = 'build_' . time();
    $appName      = trim($_POST['app_name']);
    $packageName  = trim($_POST['package_name']);
    $webviewUrl   = trim($_POST['webview_url']);
    $socketUrl    = trim($_POST['socket_url']);
    $launcherMode = $_POST['launcher_mode'];
    $oldPackage   = 'com.leo.bill1';
    $templateDir  = __DIR__ . '/template';
    $buildDir     = __DIR__ . '/builds/' . $buildId;

    /* --- Logo Upload --- */
    $uploadedLogo = '';
    if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));
        if ($ext === 'png') {
            $uploadedLogo = __DIR__ . '/uploads/logos/logo_' . time() . '.png';
            move_uploaded_file($_FILES['logo']['tmp_name'], $uploadedLogo);
        }
    }

    /* --- Copy Template --- */
    shell_exec('cp -R ' . escapeshellarg($templateDir) . ' ' . escapeshellarg($buildDir));

    if (is_dir($buildDir)) {

        $stringsFile  = $buildDir . '/app/src/main/res/values/strings.xml';
        $manifestFile = $buildDir . '/app/src/main/AndroidManifest.xml';
        $formPageFile = $buildDir . '/app/src/main/java/com/leo/bill1/FormpageActivity.java';

        replaceInFile($stringsFile,  '__APP_NAME__',    $appName);
        replaceInFile($formPageFile, '__WEBVIEW_URL__', $webviewUrl);

        $launcherCategory = ($launcherMode === 'hidden') ? 'INFO' : 'LAUNCHER';
        replaceInFile($manifestFile, '__LAUNCHER_MODE__', $launcherCategory);

        replacePackageName($buildDir, $oldPackage, $packageName);

        /* --- Replace package name in google-services.json --- */
        replaceInFile(
            $buildDir . '/app/google-services.json',
            $oldPackage,
            $packageName
        );

        /* --- Replace Socket URL (after package rename so path is correct) --- */
        $myServiceFile =
            $buildDir . '/app/src/main/java/' .
            str_replace('.', '/', $packageName) .
            '/MyService.java';

        replaceInFile(
            $myServiceFile,
            'ws://76.13.242.168:8081',
            $socketUrl
        );

        if ($uploadedLogo !== '') {
            replaceLauncherIcons($buildDir, $uploadedLogo);
        }

        /* --- Trigger build in background --- */
        $gradlew  = $buildDir . '/gradlew';
        $buildLog = $buildDir . '/build.log';
        shell_exec('chmod +x ' . escapeshellarg($gradlew));

        $buildCmd =
            'cd ' . escapeshellarg($buildDir) .
            ' && ANDROID_HOME=/opt/android-sdk' .
            ' JAVA_HOME=/usr/lib/jvm/java-17-openjdk-amd64' .
            ' GRADLE_USER_HOME=/tmp/gradle-home-' . $buildId .
            ' ./gradlew assembleDebug --no-build-cache --rerun-tasks' .
            ' > ' . escapeshellarg($buildLog) . ' 2>&1 &';

        shell_exec($buildCmd);
        $buildStarted = true;
    }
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
               href="?download=1&build=<?php echo urlencode($buildId); ?>&name=<?php echo urlencode(preg_replace('/\s+/', '_', $appName)); ?>"
               class="inline-flex items-center gap-2 bg-green-600 hover:bg-green-700 transition-all duration-200 rounded-xl px-6 py-3 font-semibold">
                <i class="fa-solid fa-download"></i>
                Download <?php echo htmlspecialchars($appName); ?>.apk
            </a>
            <p class="text-zinc-500 text-sm mt-2">Build folder will be deleted automatically after download.</p>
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
            5:  'Initializing Gradle...',
            15: 'Configuring project...',
            25: 'Preparing build tasks...',
            35: 'Processing manifest...',
            50: 'Processing resources...',
            65: 'Compiling Java sources...',
            75: 'Building DEX files...',
            85: 'Merging DEX...',
            93: 'Packaging APK...',
            97: 'Finalizing...',
            100:'Build complete!'
        };

        function getLabel(pct) {
            let last = 'Initializing...';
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
                    const p     = data.progress || 5;

                    bar.style.width = p + '%';
                    pct.textContent = p + '%';
                    lbl.textContent = getLabel(p);

                    if (data.status === 'done') {
                        bar.classList.remove('bg-blue-600');
                        bar.classList.add('bg-green-500');
                        document.getElementById('buildIcon').innerHTML = '<i class="fa-solid fa-circle-check text-green-400"></i>';
                        document.getElementById('buildIcon').classList.remove('animate-spin');
                        document.getElementById('buildTitle').textContent = 'APK Ready!';
                        document.getElementById('buildSubtitle').textContent = 'Your APK has been built successfully.';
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
                    setTimeout(poll, 2000);
                })
                .catch(() => setTimeout(poll, 3000));
        }

        setTimeout(poll, 2000);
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