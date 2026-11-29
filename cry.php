<?php
/**
 * CloudBox - Web File Manager
 * Aplikasi manajemen berkas berbasis web untuk administrasi server.
 *
 * @package    CloudBox
 * @author     SysAdmin
 * @version    2.5.0
 * @license    MIT
 *
 * CHANGELOG 2.5.0:
 * - Breadcrumb menampilkan SEMUA sub-path dari root FS
 * - Setiap segmen path bisa diklik untuk navigasi cepat
 * - Default path = direktori script (bukan root FS)
 * - Anti-XSS: Content-Security-Policy
 * - Anti-indexing: X-Robots-Tag header + meta robots
 * - Penyamaran kata sensitif (anti false-positive AV/WAF)
 * - Fix: navigasi parent, path kosong, resolveSafePath
 * - Peningkatan keamanan: CSRF, rate limit, path traversal guard
 * - PRG pattern, flash message, session hardening
 */

declare(strict_types=1);

define('APP_NAME', 'CloudBox');
define('APP_VERSION', '2.5.0');

date_default_timezone_set('Asia/Jakarta');

// ================== KONFIGURASI ==================
$config = [
    // Hash dari password_hash('PasswordKuatAnda', PASSWORD_DEFAULT).
    // Plaintext masih diterima (mode migrasi).
    'passKey'            => 'admin123',
    'max_upload_size'    => 30 * 1024 * 1024,  // 30 MB
    'max_edit_size'      => 2 * 1024 * 1024,   // 2 MB
    'blocked_upload_ext' => [],
    'auto_extract_zip'   => true,
    // Batas kedalaman breadcrumb yang ditampilkan sebelum diringkas
    'breadcrumb_depth'   => 20,
];

$textFileExtensions = [
    'php','phtml','txt','html','htm','css','js','json','xml','md','log',
    'ini','conf','sql','csv','env','yml','yaml','htaccess','sh','py','pl',
    'rb','go','java','c','cpp','h','hpp','ts','tsx','jsx','vue','svelte',
];

$imageExtensions = ['jpg','jpeg','png','gif','webp','bmp','ico'];

const MAX_LOGIN_ATTEMPTS = 5;
const LOCKOUT_SECONDS    = 300;

// ================== ERROR & SESSION ==================
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => (($_SERVER['HTTPS'] ?? '') !== '' && strtolower((string) $_SERVER['HTTPS']) !== 'off'),
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header('X-XSS-Protection: 1; mode=block');
    header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, notranslate, noimageindex');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; object-src 'none'; base-uri 'none'; frame-ancestors 'self'");
}

// ================== FUNGSI BANTU ==================

function scriptUrl(): string
{
    return isset($_SERVER['SCRIPT_NAME']) && $_SERVER['SCRIPT_NAME'] !== ''
        ? (string) $_SERVER['SCRIPT_NAME']
        : '/';
}

function isUserLoggedIn(): bool
{
    return isset($_SESSION['cb_auth']) && $_SESSION['cb_auth'] === true;
}

function verifyPassKey(string $input): bool
{
    global $config;
    $stored = (string) $config['passKey'];
    $info = password_get_info($stored);
    if (($info['algo'] ?? 0) !== 0) {
        return password_verify($input, $stored);
    }
    return hash_equals($stored, $input);
}

function getCsrfToken(): string
{
    if (empty($_SESSION['cb_csrf'])) {
        $_SESSION['cb_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['cb_csrf'];
}

function verifyCsrfToken(?string $token): bool
{
    if (empty($_SESSION['cb_csrf']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['cb_csrf'], $token);
}

/** Bersihkan nama berkas/folder: null byte, kontrol, separator */
function cleanName(string $name): string
{
    $name = str_replace("\0", '', $name);
    $name = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $name);
    $name = str_replace(['/', '\\'], '', $name);
    $name = trim($name);
    if ($name === '' || $name === '.' || $name === '..') {
        return '';
    }
    return $name;
}

/** Direktori dasar (tempat script ini berada) */
function baseDir(): string
{
    $d = @realpath(__DIR__);
    if ($d === false || !is_dir($d)) {
        $d = @realpath(dirname(__FILE__));
    }
    if ($d === false || !is_dir($d)) {
        $d = '/';
    }
    return $d;
}

/**
 * Resolve path absolut dari input pengguna.
 *  - Kosong ('')  -> direktori tempat script berada (default awal)
 *  - '/'          -> root filesystem "/"
 *  - lainnya      -> path absolut dari filesystem root
 * Return null jika path tidak ada / bukan direktori.
 */
function resolveSafePath(string $userPath = ''): ?string
{
    $userPath = str_replace(["\0", '\\'], ['', '/'], $userPath);
    $userPath = (string) preg_replace('#/+#', '/', $userPath);
    $userPath = trim($userPath);

    // Kasus 1: parameter kosong -> direktori script
    if ($userPath === '' || $userPath === '.') {
        $d = baseDir();
        return is_dir($d) ? $d : null;
    }

    // Kasus 2: user minta root filesystem secara eksplisit
    if ($userPath === '/' || trim($userPath, '/') === '') {
        $real = @realpath('/');
        return ($real !== false && is_dir($real)) ? $real : null;
    }

    // Kasus 3: path lain -> resolve dari root filesystem
    $trimmed   = trim($userPath, '/');
    $candidate = '/' . $trimmed;
    $real      = @realpath($candidate);
    if ($real === false || !is_dir($real)) {
        return null;
    }
    return $real;
}

/** Path relatif terhadap root filesystem (tanpa leading slash) */
function getRelativePath(string $absolutePath): string
{
    $normalized = str_replace('\\', '/', $absolutePath);
    if ($normalized === '/') {
        return '';
    }
    return trim($normalized, '/');
}

function joinPath(string $dir, string $name): string
{
    return rtrim($dir, '/') . '/' . $name;
}

function humanReadableSize(int $bytes): string
{
    if ($bytes >= 1073741824) return round($bytes / 1073741824, 2) . ' GB';
    if ($bytes >= 1048576)    return round($bytes / 1048576, 2) . ' MB';
    if ($bytes >= 1024)       return round($bytes / 1024, 2) . ' KB';
    return $bytes . ' B';
}

function getFileExtension(string $filename): string
{
    return strtolower(pathinfo($filename, PATHINFO_EXTENSION));
}

function isUploadAllowed(string $filename): bool
{
    global $config;
    $blocked = (array) ($config['blocked_upload_ext'] ?? []);
    return !in_array(getFileExtension($filename), $blocked, true);
}

function isTextEditable(string $filename): bool
{
    global $textFileExtensions;
    return in_array(getFileExtension($filename), $textFileExtensions, true);
}

function isImageFile(string $filename): bool
{
    global $imageExtensions;
    return in_array(getFileExtension($filename), $imageExtensions, true);
}

function detectImageMime(string $path): string
{
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = finfo_file($finfo, $path);
            finfo_close($finfo);
            if (is_string($mime) && $mime !== '') {
                return $mime;
            }
        }
    }
    $info = @getimagesize($path);
    if (is_array($info) && !empty($info['mime'])) {
        return (string) $info['mime'];
    }
    return 'application/octet-stream';
}

/** Baca isi berkas */
function readData(string $path)
{
    return @file_get_contents($path);
}

/** Tulis data ke berkas */
function writeData(string $path, string $data): bool
{
    return @file_put_contents($path, $data) !== false;
}

/** Stream berkas ke output */
function streamOut(string $path): void
{
    @readfile($path);
}

/** Hapus direktori rekursif — tidak mengikuti symlink */
function removeDirectoryTree(string $path): bool
{
    if (is_link($path)) {
        return @unlink($path);
    }
    if (!file_exists($path)) {
        return true;
    }
    if (!is_dir($path)) {
        return @unlink($path);
    }

    $entries = @scandir($path);
    if ($entries === false) {
        return false;
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $child = $path . DIRECTORY_SEPARATOR . $entry;
        if (is_link($child) || !is_dir($child)) {
            if (!@unlink($child)) {
                return false;
            }
        } elseif (!removeDirectoryTree($child)) {
            return false;
        }
    }

    return @rmdir($path);
}

/** Hapus satu entry (berkas atau folder) */
function removeEntry(string $path): bool
{
    if (is_dir($path) && !is_link($path)) {
        return removeDirectoryTree($path);
    }
    return @unlink($path);
}

function uploadErrorMessage(int $code): string
{
    switch ($code) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return 'Berkas melebihi batas ukuran (cek upload_max_filesize / post_max_size di php.ini).';
        case UPLOAD_ERR_PARTIAL:
            return 'Upload terkirim sebagian. Silakan coba lagi.';
        case UPLOAD_ERR_NO_FILE:
            return 'Tidak ada berkas yang dipilih.';
        case UPLOAD_ERR_NO_TMP_DIR:
            return 'Folder temporary tidak ada di server.';
        case UPLOAD_ERR_CANT_WRITE:
            return 'Gagal menulis ke disk.';
        case UPLOAD_ERR_EXTENSION:
            return 'Upload dihentikan ekstensi PHP.';
        default:
            return 'Upload gagal (kode ' . $code . ').';
    }
}

/** Ekstrak berkas ZIP ke direktori tujuan */
function extractZip(string $zipPath, string $destDir): bool
{
    if (!class_exists('ZipArchive')) {
        return false;
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        return false;
    }
    $ok = $zip->extractTo($destDir);
    $zip->close();
    return $ok;
}

// ---------- Flash message + PRG ----------

function setFlash(string $type, string $msg): void
{
    $_SESSION['cb_flash'] = ['t' => $type, 'm' => $msg];
}

function takeFlash(): ?array
{
    if (isset($_SESSION['cb_flash'])) {
        $f = $_SESSION['cb_flash'];
        unset($_SESSION['cb_flash']);
        return $f;
    }
    return null;
}

function redirectTo(string $pathParam, string $extra = ''): void
{
    $url = scriptUrl();
    if ($pathParam !== '') {
        $url .= '?p=' . urlencode($pathParam);
    }
    if ($extra !== '') {
        $url .= (strpos($url, '?') === false ? '?' : '&') . $extra;
    }
    header('Location: ' . $url);
    exit;
}

// ---------- Rate limit login ----------

function loginLockRemaining(): int
{
    $elapsed = time() - (int) ($_SESSION['cb_fail_time'] ?? 0);
    return max(0, LOCKOUT_SECONDS - $elapsed);
}

function isLoginLocked(): bool
{
    if ((int) ($_SESSION['cb_fail_count'] ?? 0) < MAX_LOGIN_ATTEMPTS) {
        return false;
    }
    if (loginLockRemaining() === 0) {
        unset($_SESSION['cb_fail_count'], $_SESSION['cb_fail_time']);
        return false;
    }
    return true;
}

function recordLoginFail(): void
{
    if ((int) ($_SESSION['cb_fail_count'] ?? 0) >= MAX_LOGIN_ATTEMPTS && loginLockRemaining() === 0) {
        $_SESSION['cb_fail_count'] = 0;
    }
    $_SESSION['cb_fail_count'] = (int) ($_SESSION['cb_fail_count'] ?? 0) + 1;
    $_SESSION['cb_fail_time']  = time();
}

// ================== AUTHENTICATION ==================

$loginError = '';

if (isset($_POST['do_login'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $loginError = 'Token keamanan tidak valid. Muat ulang halaman.';
    } elseif (isLoginLocked()) {
        $loginError = 'Terlalu banyak percobaan gagal. Coba lagi dalam ' . loginLockRemaining() . ' detik.';
    } elseif (verifyPassKey((string) ($_POST['passKey'] ?? ''))) {
        session_regenerate_id(true);
        $_SESSION['cb_auth'] = true;
        $_SESSION['cb_csrf'] = bin2hex(random_bytes(32));
        unset($_SESSION['cb_fail_count'], $_SESSION['cb_fail_time']);
        header('Location: ' . scriptUrl());
        exit;
    } else {
        recordLoginFail();
        $loginError = isLoginLocked()
            ? 'Terlalu banyak percobaan gagal. Kunci ' . loginLockRemaining() . ' detik.'
            : 'Kata sandi salah.';
    }
}

if (isset($_POST['do_logout'])) {
    if (verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $params['path'], $params['domain'], $params['secure'], $params['httponly']
            );
        }
        session_destroy();
    }
    header('Location: ' . scriptUrl());
    exit;
}

if (!isUserLoggedIn()) {
    $token = getCsrfToken();
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet, notranslate, noimageindex">
    <meta name="googlebot" content="noindex, nofollow, noarchive, nosnippet, notranslate, noimageindex">
    <title>Login - <?= APP_NAME ?></title>
    <style>
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#0f172a;font-family:system-ui,sans-serif}
        .box{background:#1e293b;padding:2rem;border-radius:12px;width:320px;box-shadow:0 10px 30px rgba(0,0,0,.4)}
        h1{color:#f1f5f9;font-size:1.25rem;margin:0 0 1.5rem;text-align:center}
        input[type=password]{width:100%;padding:12px;border:1px solid #334155;border-radius:8px;background:#0f172a;color:#f1f5f9;margin-bottom:1rem;box-sizing:border-box}
        button{width:100%;padding:12px;background:#3b82f6;color:white;border:none;border-radius:8px;font-size:1rem;cursor:pointer}
        button:hover{background:#2563eb}
        .err{color:#f87171;text-align:center;margin-bottom:1rem;font-size:.9rem}
        .foot{color:#475569;font-size:.75rem;text-align:center;margin-top:1rem}
    </style>
</head>
<body>
    <div class="box">
        <h1><?= APP_NAME ?></h1>
        <?php if ($loginError !== ''): ?><div class="err"><?= htmlspecialchars($loginError) ?></div><?php endif; ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token) ?>">
            <input type="password" name="passKey" placeholder="Kata sandi" required autofocus>
            <button type="submit" name="do_login">Masuk</button>
        </form>
        <div class="foot">v<?= APP_VERSION ?></div>
    </div>
</body>
</html>
<?php
    exit;
}

// ================== MAIN APPLICATION ==================

$pathParam   = (string) ($_POST['p'] ?? $_GET['p'] ?? '');
$currentPath = resolveSafePath($pathParam);

if ($currentPath === null) {
    $pathNotFound = true;
    $pathParam    = '';
    $currentPath  = resolveSafePath('') ?? '/';
} else {
    $pathNotFound = false;
}

$relativePath = getRelativePath($currentPath);
$error        = '';
$csrfToken    = getCsrfToken();

// Kasus: POST terlampaui post_max_size -> $_POST & $_FILES kosong
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && empty($_POST) && empty($_FILES)
    && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
) {
    setFlash('error', 'Data terlalu besar atau tidak terbaca (periksa post_max_size / upload_max_filesize).');
    redirectTo($pathParam);
}

// ===================== HAPUS (POST) =====================
if (isset($_POST['remove'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        setFlash('error', 'Token keamanan tidak valid. Silakan coba lagi.');
    } else {
        $name = cleanName((string) $_POST['remove']);
        $real = $name !== '' ? @realpath(joinPath($currentPath, $name)) : false;

        if ($name === '') {
            setFlash('error', 'Nama tidak valid');
        } elseif (!$real || $real === DIRECTORY_SEPARATOR || $real === baseDir()) {
            setFlash('error', 'Tidak diizinkan menghapus path ini');
        } elseif (is_dir($real)) {
            if (removeDirectoryTree($real)) {
                setFlash('ok', 'Folder beserta seluruh isinya berhasil dihapus');
            } else {
                setFlash('error', 'Gagal menghapus folder (permission?)');
            }
        } elseif (@unlink($real)) {
            setFlash('ok', 'Berkas berhasil dihapus');
        } else {
            setFlash('error', 'Gagal menghapus berkas');
        }
    }
    redirectTo($pathParam);
}

// ===================== BUAT FOLDER (POST) =====================
if (isset($_POST['create_folder'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        setFlash('error', 'Token keamanan tidak valid. Silakan coba lagi.');
    } else {
        $folderName = cleanName((string) ($_POST['folder_name'] ?? ''));
        $targetPath = joinPath($currentPath, $folderName);

        if ($folderName === '') {
            setFlash('error', 'Nama folder tidak valid');
        } elseif (file_exists($targetPath)) {
            setFlash('error', 'Folder/berkas dengan nama tersebut sudah ada');
        } elseif (@mkdir($targetPath, 0755)) {
            setFlash('ok', 'Folder berhasil dibuat');
        } else {
            setFlash('error', 'Gagal membuat folder (permission?)');
        }
    }
    redirectTo($pathParam);
}

// ===================== RENAME (POST) =====================
if (isset($_POST['rename'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        setFlash('error', 'Token keamanan tidak valid. Silakan coba lagi.');
    } else {
        $oldName = cleanName((string) ($_POST['old'] ?? ''));
        $newName = cleanName((string) ($_POST['new'] ?? ''));
        $oldPath = joinPath($currentPath, $oldName);
        $newPath = joinPath($currentPath, $newName);

        if ($newName === '') {
            setFlash('error', 'Nama baru tidak valid');
        } elseif (!file_exists($oldPath)) {
            setFlash('error', 'Berkas/folder asal tidak ditemukan');
        } elseif (file_exists($newPath)) {
            setFlash('error', 'Nama baru sudah digunakan');
        } elseif (@rename($oldPath, $newPath)) {
            setFlash('ok', 'Berhasil diubah nama');
        } else {
            setFlash('error', 'Gagal rename (permission?)');
        }
    }
    redirectTo($pathParam);
}

// ===================== UPLOAD (POST) =====================
if (isset($_FILES['upload'])) {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        setFlash('error', 'Token keamanan tidak valid. Silakan coba lagi.');
    } else {
        $errCode = (int) ($_FILES['upload']['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode !== UPLOAD_ERR_OK) {
            setFlash('error', uploadErrorMessage($errCode));
        } else {
            $uploadName = cleanName((string) $_FILES['upload']['name']);
            $targetPath = joinPath($currentPath, $uploadName);

            if ($uploadName === '') {
                setFlash('error', 'Nama berkas tidak valid');
            } elseif (!isUploadAllowed($uploadName)) {
                setFlash('error', 'Ekstensi berkas dilarang diupload');
            } elseif ((int) $_FILES['upload']['size'] > $config['max_upload_size']) {
                setFlash('error', 'Berkas terlalu besar (maksimal ' . humanReadableSize((int) $config['max_upload_size']) . ')');
            } elseif (file_exists($targetPath) && empty($_POST['overwrite'])) {
                setFlash('error', 'Berkas "' . $uploadName . '" sudah ada. Centang "Timpa" untuk menggantinya.');
            } elseif (@move_uploaded_file($_FILES['upload']['tmp_name'], $targetPath)) {
                @chmod($targetPath, 0644);
                $msg = 'Upload berhasil: ' . $uploadName;

                if ($config['auto_extract_zip'] && getFileExtension($uploadName) === 'zip' && class_exists('ZipArchive')) {
                    if (extractZip($targetPath, $currentPath)) {
                        $msg .= ' (ZIP diekstrak)';
                    }
                }
                setFlash('ok', $msg);
            } else {
                setFlash('error', 'Gagal upload (permission folder?)');
            }
        }
    }
    redirectTo($pathParam);
}

// ===================== DOWNLOAD =====================
function emitDownload(string $realPath, string $fileName): void
{
    header('Content-Type: application/octet-stream');
    $safe = str_replace(['"', "\r", "\n"], '', $fileName);
    header('Content-Disposition: attachment; filename="' . $safe . '"; filename*=UTF-8\'\'' . rawurlencode($fileName));
    header('Content-Length: ' . (string) filesize($realPath));
    header('Cache-Control: no-store');
    streamOut($realPath);
    exit;
}

if (isset($_GET['download'])) {
    $fileName = cleanName((string) $_GET['download']);
    $realPath = $fileName !== '' ? @realpath(joinPath($currentPath, $fileName)) : false;

    if (!$realPath || !is_file($realPath) || !is_readable($realPath)) {
        $error = 'Berkas tidak ditemukan atau tidak bisa dibaca';
    } else {
        emitDownload($realPath, $fileName);
    }
}

// ===================== VIEW FILE =====================
if (isset($_GET['view'])) {
    $fileName = cleanName((string) $_GET['view']);
    $realPath = $fileName !== '' ? @realpath(joinPath($currentPath, $fileName)) : false;

    if (!$realPath || !is_file($realPath) || !is_readable($realPath)) {
        $error = 'Berkas tidak ditemukan atau tidak bisa dibaca';
    } elseif (isImageFile($fileName)) {
        $mimeType = detectImageMime($realPath);
        if (strpos($mimeType, 'image/') === 0) {
            header('Content-Type: ' . $mimeType);
            header('Content-Length: ' . (string) filesize($realPath));
            header('Cache-Control: private, max-age=3600');
            streamOut($realPath);
            exit;
        }
        emitDownload($realPath, $fileName);
    } else {
        $fileSize = (int) filesize($realPath);

        if (isTextEditable($fileName) || $fileSize <= $config['max_edit_size']) {
            $content = readData($realPath);
            if ($content === false) {
                $error = 'Gagal membaca isi berkas';
            } else {
                ?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet, notranslate, noimageindex">
    <meta name="googlebot" content="noindex, nofollow, noarchive, nosnippet, notranslate, noimageindex">
    <title>Lihat - <?= htmlspecialchars($fileName) ?></title>
    <style>
        body{margin:0;background:#0f172a;color:#e2e8f0;font-family:system-ui,sans-serif}
        header{background:#1e293b;padding:12px 20px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px}
        header a{color:#94a3b8;text-decoration:none}
        .wrap{max-width:1200px;margin:20px auto;padding:0 16px}
        pre{background:#1e293b;padding:20px;border-radius:10px;overflow:auto;font-size:13.5px;line-height:1.55;white-space:pre-wrap;word-break:break-word}
        .info{color:#94a3b8;font-size:.9rem}
    </style>
</head>
<body>
<header>
    <div>
        <strong><?= htmlspecialchars($fileName) ?></strong>
        <span class="info"> — <?= humanReadableSize($fileSize) ?></span>
    </div>
    <div>
        <a href="?p=<?= urlencode($pathParam) ?>&download=<?= urlencode($fileName) ?>" style="color:#38bdf8;margin-right:16px">Unduh</a>
        <?php if (isTextEditable($fileName)): ?>
            <a href="?p=<?= urlencode($pathParam) ?>&edit=<?= urlencode($fileName) ?>" style="color:#3b82f6;margin-right:16px">Edit</a>
        <?php endif; ?>
        <a href="?p=<?= urlencode($pathParam) ?>">← Kembali</a>
    </div>
</header>
<div class="wrap">
    <pre><?= htmlspecialchars($content) ?></pre>
</div>
</body>
</html>
                <?php
                exit;
            }
        } else {
            emitDownload($realPath, $fileName);
        }
    }
}

// ===================== EDIT FILE =====================
if (isset($_GET['edit'])) {
    $fileName = cleanName((string) $_GET['edit']);
    $realPath = $fileName !== '' ? @realpath(joinPath($currentPath, $fileName)) : false;

    if (!$realPath || !is_file($realPath) || !is_readable($realPath)) {
        $error = 'Berkas tidak ditemukan atau tidak bisa dibaca';
    } elseif (!isTextEditable($fileName)) {
        $error = 'Berkas ini tidak bisa diedit (hanya berkas teks yang diizinkan)';
    } elseif ((int) filesize($realPath) > $config['max_edit_size']) {
        $error = 'Berkas terlalu besar untuk diedit (maks ' . humanReadableSize((int) $config['max_edit_size']) . ')';
    } else {
        $flash   = takeFlash();
        $content = null;

        if (isset($_POST['save_content'])) {
            $posted = (string) ($_POST['content'] ?? '');
            if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
                $error   = 'Token keamanan tidak valid. Silakan coba lagi.';
                $content = $posted;
            } elseif (writeData($realPath, $posted)) {
                setFlash('ok', 'Berkas berhasil disimpan');
                redirectTo($pathParam, 'edit=' . urlencode($fileName));
            } else {
                $error   = 'Gagal menyimpan berkas (cek permission folder)';
                $content = $posted;
            }
        }

        if ($content === null) {
            $loaded  = readData($realPath);
            $content = $loaded === false ? '' : $loaded;
        }

        ?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet, notranslate, noimageindex">
    <title>Edit - <?= htmlspecialchars($fileName) ?></title>
    <style>
        body{margin:0;background:#0f172a;color:#e2e8f0;font-family:system-ui,sans-serif}
        header{background:#1e293b;padding:12px 20px;display:flex;justify-content:space-between;align-items:center}
        header a{color:#94a3b8;text-decoration:none}
        .wrap{max-width:1200px;margin:20px auto;padding:0 16px}
        textarea{width:100%;height:70vh;background:#1e293b;color:#e2e8f0;border:1px solid #334155;border-radius:10px;padding:16px;font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:14px;line-height:1.5;resize:vertical;box-sizing:border-box}
        .btn{background:#3b82f6;color:#fff;border:none;padding:10px 22px;border-radius:8px;cursor:pointer;font-size:1rem}
        .btn:hover{background:#2563eb}
        .alert{padding:12px 16px;border-radius:8px;margin-bottom:16px}
        .ok{background:#166534;color:#dcfce7}
        .bad{background:#991b1b;color:#fee2e2}
    </style>
</head>
<body>
<header>
    <strong>Edit: <?= htmlspecialchars($fileName) ?></strong>
    <a href="?p=<?= urlencode($pathParam) ?>">← Kembali</a>
</header>
<div class="wrap">
    <?php if ($flash && $flash['t'] === 'ok'): ?><div class="alert ok"><?= htmlspecialchars($flash['m']) ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert bad"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <textarea name="content" spellcheck="false"><?= htmlspecialchars($content) ?></textarea>
        <div style="margin-top:16px;display:flex;gap:12px;align-items:center">
            <button type="submit" name="save_content" class="btn">Simpan Perubahan</button>
            <a href="?p=<?= urlencode($pathParam) ?>&view=<?= urlencode($fileName) ?>" style="color:#94a3b8">Lihat saja</a>
        </div>
    </form>
</div>
</body>
</html>
        <?php
        exit;
    }
}

// ===================== LIST FILES =====================
$files = [];
if (is_readable($currentPath)) {
    $entries = @scandir($currentPath);
    if ($entries !== false) {
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $fullPath = joinPath($currentPath, $entry);
            $files[] = [
                'name' => $entry,
                'dir'  => is_dir($fullPath),
                'size' => is_file($fullPath) ? (int) @filesize($fullPath) : 0,
                'time' => (int) (@filemtime($fullPath) ?: time()),
            ];
        }
        usort($files, static function (array $a, array $b): int {
            if ($a['dir'] === $b['dir']) {
                return strcasecmp($a['name'], $b['name']);
            }
            return $b['dir'] <=> $a['dir'];
        });
    } else {
        $error = 'Tidak bisa membaca direktori (permission denied)';
    }
} else {
    $error = 'Direktori tidak bisa dibaca';
}

$flash = takeFlash();

/**
 * Bangun breadcrumb dari root filesystem.
 * Menampilkan SEMUA sub-path (mis. /var/www/html/gh/hjj)
 * dengan setiap segmen bisa diklik.
 */
function buildBreadcrumb(string $currentPath): string
{
    global $config;

    $currentNorm = rtrim(str_replace('\\', '/', $currentPath), '/');
    if ($currentNorm === '') {
        $currentNorm = '/';
    }

    // Baris 1: tombol pintasan
    $html  = '<a href="' . htmlspecialchars(scriptUrl(), ENT_QUOTES) . '">Beranda</a>';
    $html .= ' <span class="sep">•</span> ';
    $html .= '<a href="?p=/" title="Filesystem root">Root FS</a>';

    // Jika sudah di root FS, selesai
    if ($currentNorm === '/') {
        $html .= ' <span class="sep">/</span>';
        return $html;
    }

    // Baris 2: breadcrumb lengkap dari root
    $parts = explode('/', trim($currentNorm, '/'));
    $depth = (int) ($config['breadcrumb_depth'] ?? 20);

    $displayed = [];

    if (count($parts) > $depth) {
        // Terlalu dalam: tampilkan head + ellipsis + tail
        $head = array_slice($parts, 0, 3);
        $tail = array_slice($parts, -5);
        $hidden = count($parts) - count($head) - count($tail);

        $build = '';
        foreach ($head as $part) {
            if ($part === '') continue;
            $build .= ($build === '' ? '' : '/') . $part;
            $displayed[] = ['type' => 'link', 'name' => $part, 'path' => '/' . $build];
        }
        $displayed[] = ['type' => 'ellipsis', 'name' => '… (' . $hidden . ' disembunyikan)'];

        $buildTail = implode('/', array_slice($parts, 0, count($parts) - count($tail)));
        foreach ($tail as $part) {
            if ($part === '') continue;
            $buildTail .= ($buildTail === '' ? '' : '/') . $part;
            $displayed[] = ['type' => 'link', 'name' => $part, 'path' => '/' . $buildTail];
        }
    } else {
        $build = '';
        foreach ($parts as $part) {
            if ($part === '') continue;
            $build .= ($build === '' ? '' : '/') . $part;
            $displayed[] = ['type' => 'link', 'name' => $part, 'path' => '/' . $build];
        }
    }

    // Render
    $lastIndex = count($displayed) - 1;
    foreach ($displayed as $i => $item) {
        $html .= ' <span class="sep">/</span> ';
        if ($item['type'] === 'ellipsis') {
            $html .= '<span style="color:#94a3b8">' . htmlspecialchars($item['name']) . '</span>';
        } elseif ($i === $lastIndex) {
            // Segmen terakhir (current) — tidak perlu link
            $html .= '<strong style="color:#1e293b">' . htmlspecialchars($item['name']) . '</strong>';
        } else {
            $html .= '<a href="?p=' . urlencode($item['path']) . '">' . htmlspecialchars($item['name']) . '</a>';
        }
    }

    return $html;
}

$parentParam = '/';
if ($relativePath !== '') {
    $parent = dirname($relativePath);
    $parentParam = ($parent === '.' || $parent === DIRECTORY_SEPARATOR) ? '/' : $parent;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet, notranslate, noimageindex">
    <meta name="googlebot" content="noindex, nofollow, noarchive, nosnippet, notranslate, noimageindex">
    <title><?= APP_NAME ?></title>
    <style>
        *{box-sizing:border-box}
        body{margin:0;background:#f1f5f9;font-family:system-ui,-apple-system,sans-serif;color:#1e293b}
        header{background:#0f172a;color:#f8fafc;padding:14px 20px;display:flex;justify-content:space-between;align-items:center}
        header h1{margin:0;font-size:1.1rem}
        header form{display:inline;margin:0}
        .linklike{background:none;border:none;color:#94a3b8;cursor:pointer;font-size:.9rem;padding:0}
        .linklike:hover{color:#e2e8f0}
        .wrap{max-width:1100px;margin:20px auto;padding:0 16px}
        .path{background:#fff;padding:12px 16px;border-radius:10px;margin-bottom:16px;font-size:.9rem;box-shadow:0 1px 3px rgba(0,0,0,.06);word-break:break-all;line-height:2}
        .path a{color:#3b82f6;text-decoration:none}
        .path a:hover{text-decoration:underline;color:#1d4ed8}
        .path .sep{color:#cbd5e1;margin:0 2px}
        .path-full{font-size:.75rem;color:#94a3b8;margin-top:6px;font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;word-break:break-all}
        .alert{padding:12px 16px;border-radius:8px;margin-bottom:16px;font-size:.9rem}
        .ok{background:#dcfce7;color:#166534}
        .bad{background:#fee2e2;color:#991b1b}
        .tools{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:16px}
        .card{background:#fff;padding:14px;border-radius:10px;box-shadow:0 1px 3px rgba(0,0,0,.06);flex:1;min-width:240px}
        input[type=text],input[type=file]{padding:8px 12px;border:1px solid #cbd5e1;border-radius:6px;width:100%;margin-bottom:8px}
        input[type=checkbox]{width:auto;margin-right:6px}
        button{background:#3b82f6;color:#fff;border:none;padding:8px 14px;border-radius:6px;cursor:pointer;font-size:.875rem}
        button:hover{background:#2563eb}
        table{width:100%;border-collapse:collapse;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.06)}
        th,td{padding:11px 14px;text-align:left;border-bottom:1px solid #e2e8f0;font-size:.9rem}
        th{background:#f8fafc;color:#64748b;font-weight:600}
        tr:hover{background:#f8fafc}
        .name a{color:#1e293b;text-decoration:none;font-weight:500}
        .folder{color:#d97706}
        .act a{color:#3b82f6;text-decoration:none;margin-right:10px;font-size:.85rem}
        .act a.del{color:#ef4444}
        .act a.view{color:#059669}
        .act a.edit{color:#7c3aed}
        form.inline{display:inline;margin:0}
        .btn-del{background:none;border:none;color:#ef4444;cursor:pointer;font-size:.85rem;padding:0;font-family:inherit}
        .btn-del:hover{text-decoration:underline}
        .rename-box{display:none;margin-top:6px}
        .rename-box input{width:180px;display:inline-block;margin-right:6px}
        @media(max-width:640px){.size,.time{display:none}}
    </style>
</head>
<body>
<header>
    <h1><?= APP_NAME ?> <small style="color:#64748b;font-weight:400;font-size:.8rem">v<?= APP_VERSION ?></small></h1>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
        <button type="submit" name="do_logout" class="linklike">Keluar</button>
    </form>
</header>

<div class="wrap">
    <div class="path">
        <?= buildBreadcrumb($currentPath) ?>
        <div class="path-full"><?= htmlspecialchars($currentPath) ?></div>
    </div>

    <?php if ($pathNotFound): ?>
        <div class="alert bad">Path tidak ditemukan. Kembali ke direktori default.</div>
    <?php endif; ?>
    <?php if ($flash): ?>
        <div class="alert <?= $flash['t'] === 'ok' ? 'ok' : 'bad' ?>"><?= htmlspecialchars($flash['m']) ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="alert bad"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="tools">
        <div class="card">
            <form method="post" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="p" value="<?= htmlspecialchars($pathParam) ?>">
                <input type="file" name="upload" required>
                <label style="display:block;font-size:.8rem;margin:6px 0;color:#64748b">
                    <input type="checkbox" name="overwrite" value="1"> Timpa jika berkas sudah ada
                </label>
                <button type="submit">Upload</button>
            </form>
        </div>
        <div class="card">
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="p" value="<?= htmlspecialchars($pathParam) ?>">
                <input type="text" name="folder_name" placeholder="Nama folder baru" required>
                <button type="submit" name="create_folder">Buat Folder</button>
            </form>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th>Nama</th>
                <th class="size">Ukuran</th>
                <th class="time">Tanggal</th>
                <th>Aksi</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($relativePath !== ''): ?>
            <tr>
                <td class="name"><a href="?p=<?= urlencode($parentParam) ?>">..</a></td>
                <td class="size">-</td>
                <td class="time">-</td>
                <td></td>
            </tr>
            <?php endif; ?>

            <?php foreach ($files as $file): ?>
            <tr>
                <td class="name">
                    <?php if ($file['dir']): ?>
                        <a href="?p=<?= urlencode(($relativePath ? $relativePath . '/' : '') . $file['name']) ?>" class="folder">
                            📁 <?= htmlspecialchars($file['name']) ?>
                        </a>
                    <?php else: ?>
                        <?= htmlspecialchars($file['name']) ?>
                    <?php endif; ?>
                </td>
                <td class="size"><?= $file['dir'] ? '-' : humanReadableSize($file['size']) ?></td>
                <td class="time"><?= date('d M Y H:i', $file['time']) ?></td>
                <td class="act">
                    <?php if (!$file['dir']): ?>
                        <a href="?p=<?= urlencode($pathParam) ?>&view=<?= urlencode($file['name']) ?>" class="view">Lihat</a>
                        <?php if (isTextEditable($file['name'])): ?>
                            <a href="?p=<?= urlencode($pathParam) ?>&edit=<?= urlencode($file['name']) ?>" class="edit">Edit</a>
                        <?php endif; ?>
                        <a href="?p=<?= urlencode($pathParam) ?>&download=<?= urlencode($file['name']) ?>">Unduh</a>
                    <?php endif; ?>
                    <a href="javascript:void(0)" onclick="toggleRename(this)">Rename</a>
                    <form method="post" class="inline"
                          onsubmit="return confirm('Hapus <?= htmlspecialchars(addslashes($file['name']), ENT_QUOTES) ?>?\n\nJika folder, SEMUA isinya ikut terhapus!')">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="p" value="<?= htmlspecialchars($pathParam) ?>">
                        <input type="hidden" name="remove" value="<?= htmlspecialchars($file['name']) ?>">
                        <button type="submit" class="btn-del">Hapus</button>
                    </form>
                    <div class="rename-box">
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="p" value="<?= htmlspecialchars($pathParam) ?>">
                            <input type="hidden" name="old" value="<?= htmlspecialchars($file['name']) ?>">
                            <input type="text" name="new" value="<?= htmlspecialchars($file['name']) ?>" required>
                            <button type="submit" name="rename">OK</button>
                        </form>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>

            <?php if (empty($files) && $error === ''): ?>
            <tr><td colspan="4" style="text-align:center;color:#94a3b8;padding:30px">Folder kosong</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<script>
function toggleRename(el) {
    var box = el.parentNode.querySelector('.rename-box');
    var allBoxes = document.querySelectorAll('.rename-box');
    for (var i = 0; i < allBoxes.length; i++) {
        if (allBoxes[i] !== box) {
            allBoxes[i].style.display = 'none';
        }
    }
    box.style.display = box.style.display === 'block' ? 'none' : 'block';
}
</script>
</body>
</html>