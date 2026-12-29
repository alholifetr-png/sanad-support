<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : updater.php
 *  Description : التحديث عبر GitHub والنسخ الاحتياطي والاسترجاع
 *  Version     : 3.0.8
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

function app_root(): string
{
    return dirname(__DIR__);
}

function update_config(): array
{
    $cfg   = require __DIR__ . '/update_config.php';
    $repo  = setting('github_repo') ?: (string)($cfg['github_repo'] ?? '');
    $token = setting('github_token') !== '' ? decrypt(setting('github_token')) : '';
    return [
        'repo'       => trim($repo),
        'public_key' => trim((string)($cfg['public_key'] ?? '')),
        'token'      => trim($token),
    ];
}

function backup_dir(): string
{
    $d = config('backup_dir') ?: app_root() . '/storage/backups';
    if (!is_dir($d)) mkdir($d, 0750, true);
    $ht = rtrim($d, '/\\') . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Require all denied\nDeny from all\n");
    }
    return $d;
}

function backup_dir_exposed(): bool
{
    $b = realpath(backup_dir());
    $p = realpath(app_root() . '/public');
    return $b !== false && $p !== false && str_starts_with($b, $p);
}

/** التحقق من التوقيع الرقمي Ed25519 لملف التحديث */
function verify_update_signature(string $zipPath, ?string $sigBytes): void
{
    $pubB64 = update_config()['public_key'];
    if ($pubB64 === '') return; // التوقيع غير مفروض إذا لم يُضبط مفتاح عام

    if (!function_exists('sodium_crypto_sign_verify_detached')) {
        throw new RuntimeException('مكتبة Sodium غير متوفرة للتحقق من التوقيع الرقمي.');
    }
    $pub = base64_decode($pubB64, true);
    if ($pub === false || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
        throw new RuntimeException('المفتاح العام Ed25519 في update_config.php غير صالح.');
    }
    if ($sigBytes === null || $sigBytes === '') {
        throw new RuntimeException('ملف التوقيع الرقمي (.sig) مطلوب للتحقق من سلامة التحديث.');
    }

    $sig = strlen($sigBytes) === SODIUM_CRYPTO_SIGN_BYTES
        ? $sigBytes
        : base64_decode(trim($sigBytes), true);
    if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
        throw new RuntimeException('صيغة ملف التوقيع (.sig) غير صالحة.');
    }

    $data = file_get_contents($zipPath);
    if ($data === false || !sodium_crypto_sign_verify_detached($sig, $data, $pub)) {
        throw new RuntimeException('فشل التحقق من التوقيع الرقمي! الملف غير موثوق أو تعرّض للتعديل.');
    }
}

/** جلب أحدث إصدار من GitHub Releases API */
function github_check_update(bool $force = false): array
{
    $cfg = update_config();
    if (!preg_match('#^[a-zA-Z0-9._-]+/[a-zA-Z0-9._-]+$#', $cfg['repo'])) {
        return ['ok' => false, 'error' => 'اسم مستودع GitHub غير صالح.'];
    }

    $cachedAt = (int)setting('update_checked_at');
    $cached   = json_decode(setting('update_cache') ?: 'null', true);
    if (!$force && is_array($cached) && ($cached['repo'] ?? '') === $cfg['repo'] && $cachedAt > time() - 900) {
        return $cached;
    }

    $url = 'https://api.github.com/repos/' . $cfg['repo'] . '/releases/latest';
    $h   = ['Accept: application/vnd.github+json', 'User-Agent: Sanad-Updater/' . APP_VERSION];
    if ($cfg['token'] !== '') $h[] = 'Authorization: Bearer ' . $cfg['token'];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => $h,
    ]);
    $res  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);

    if ($code === 404) {
        $out = ['ok' => false, 'repo' => $cfg['repo'], 'error' => 'لا توجد إصدارات (Releases) منشورة في المستودع أو المستودع خاص بدون Token.'];
    } elseif ($code !== 200 || !is_string($res) || !is_array($j = json_decode($res, true))) {
        $apiMsg = is_array($j ?? null) ? ($j['message'] ?? '') : '';
        $out = ['ok' => false, 'repo' => $cfg['repo'], 'error' => 'GitHub: ' . ($apiMsg ?: ($err ?: "HTTP $code"))];
    } else {
        $ver = ltrim((string)($j['tag_name'] ?? ''), 'vV');
        $zipAsset = null;
        $sigAsset = null;
        foreach ($j['assets'] ?? [] as $a) {
            $name = strtolower((string)($a['name'] ?? ''));
            if (str_ends_with($name, '.zip') && !$zipAsset) $zipAsset = $a;
            if (str_ends_with($name, '.sig') && !$sigAsset) $sigAsset = $a;
        }
        $zipUrl = $zipAsset
            ? ($cfg['token'] !== '' ? ($zipAsset['url'] ?? '') : ($zipAsset['browser_download_url'] ?? ''))
            : ($cfg['public_key'] === '' ? ($j['zipball_url'] ?? '') : '');
        $sigUrl = $sigAsset
            ? ($cfg['token'] !== '' ? ($sigAsset['url'] ?? '') : ($sigAsset['browser_download_url'] ?? ''))
            : '';

        $out = [
            'ok'           => true,
            'repo'         => $cfg['repo'],
            'current'      => APP_VERSION,
            'latest'       => $ver,
            'has_update'   => $ver !== '' && version_compare($ver, APP_VERSION, '>'),
            'notes'        => mb_substr((string)($j['body'] ?? ''), 0, 2000),
            'published_at' => (string)($j['published_at'] ?? ''),
            'html_url'     => (string)($j['html_url'] ?? ''),
            'zip_url'      => (string)$zipUrl,
            'sig_url'      => (string)$sigUrl,
        ];
    }

    set_setting('update_checked_at', (string)time());
    set_setting('update_cache', json_encode($out, JSON_UNESCAPED_UNICODE));
    return $out;
}

function github_download(string $url, bool $isAssetApi): string
{
    $cfg = update_config();
    $h   = ['User-Agent: Sanad-Updater/' . APP_VERSION];
    if ($cfg['token'] !== '') $h[] = 'Authorization: Bearer ' . $cfg['token'];
    $h[] = 'Accept: ' . ($isAssetApi ? 'application/octet-stream' : 'application/vnd.github+json');

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_TIMEOUT        => 120,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => $h,
    ]);
    $data = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);
    if (!is_string($data) || $code < 200 || $code >= 300) {
        throw new RuntimeException('فشل التنزيل من GitHub: ' . ($err ?: "HTTP $code"));
    }
    return $data;
}

/** تصدير قاعدة البيانات لملف داخل النسخة الاحتياطية */
function export_database_to_zip(ZipArchive $zip): void
{
    $dsn = (string)config('db_dsn');
    if (str_starts_with($dsn, 'sqlite:')) {
        $dbPath = substr($dsn, 7);
        if (is_file($dbPath)) {
            db()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            $tmpDb = backup_dir() . '/tmp_db_' . bin2hex(random_bytes(6)) . '.sqlite';
            try {
                db()->exec("VACUUM INTO " . db()->quote($tmpDb));
                $zip->addFile($tmpDb, '_db/database.sqlite');
                $zip->close();
                // نعيد فتحه لإكمال إضافة الملفات ثم نحذف المؤقت
                $zip->open($zip->filename);
            } catch (Throwable) {
                $zip->addFile($dbPath, '_db/database.sqlite');
            } finally {
                if (is_file($tmpDb)) @unlink($tmpDb);
            }
        }
        return;
    }

    if (str_starts_with($dsn, 'mysql:')) {
        $sql = "-- Sanad MySQL Backup " . now() . "\nSET FOREIGN_KEY_CHECKS=0;\n\n";
        foreach (rows('SHOW TABLES') as $row) {
            $table = (string)array_values($row)[0];
            $qt    = '`' . str_replace('`', '``', $table) . '`';
            $cr    = row("SHOW CREATE TABLE $qt");
            $sql  .= "DROP TABLE IF EXISTS $qt;\n" . ($cr['Create Table'] ?? '') . ";\n\n";
            $data  = rows("SELECT * FROM $qt");
            if ($data) {
                $cols = implode(',', array_map(fn($c) => '`' . str_replace('`', '``', $c) . '`', array_keys($data[0])));
                foreach (array_chunk($data, 100) as $chunk) {
                    $vals = [];
                    foreach ($chunk as $r) {
                        $vals[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : db()->quote((string)$v), $r)) . ')';
                    }
                    $sql .= "INSERT INTO $qt ($cols) VALUES\n" . implode(",\n", $vals) . ";\n";
                }
                $sql .= "\n";
            }
        }
        $sql .= "SET FOREIGN_KEY_CHECKS=1;\n";
        $zip->addFromString('_db/database.sql', $sql);
    }
}

/** إنشاء نسخة احتياطية كاملة (الملفات + قاعدة البيانات) */
function create_backup(string $tag = 'manual'): string
{
    if (!class_exists('ZipArchive')) throw new RuntimeException('إضافة ZipArchive غير مفعّلة في PHP.');
    $tag  = preg_replace('/[^a-zA-Z0-9._-]/', '-', $tag) ?: 'manual';
    $name = 'backup-' . gmdate('Ymd-His') . "-$tag-" . bin2hex(random_bytes(3)) . '.zip';
    $dest = backup_dir() . '/' . $name;

    $zip = new ZipArchive();
    if ($zip->open($dest, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('تعذر إنشاء ملف النسخة الاحتياطية.');
    }

    // تصدير قاعدة البيانات أولاً إذا كانت SQLite عبر VACUUM
    $dsn = (string)config('db_dsn');
    $tmpSqlite = null;
    if (str_starts_with($dsn, 'sqlite:')) {
        $dbPath = substr($dsn, 7);
        if (is_file($dbPath)) {
            db()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            $tmpSqlite = backup_dir() . '/tmp_snap_' . bin2hex(random_bytes(6)) . '.sqlite';
            try {
                db()->exec('VACUUM INTO ' . db()->quote($tmpSqlite));
                $zip->addFile($tmpSqlite, '_db/database.sqlite');
            } catch (Throwable) {
                $tmpSqlite = null;
                $zip->addFile($dbPath, '_db/database.sqlite');
            }
        }
    } elseif (str_starts_with($dsn, 'mysql:')) {
        export_database_to_zip($zip);
    }

    $root = app_root();
    $it   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isDir()) continue;
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
        if (preg_match('#^(storage/backups/|storage/uploads/|storage/tmp_|\.git/)#', $rel)) continue;
        if (str_starts_with($dsn, 'sqlite:') && str_starts_with($rel, 'storage/') && str_contains($rel, '.sqlite')) continue;
        $zip->addFile($f->getPathname(), 'files/' . $rel);
    }
    $zip->close();
    if ($tmpSqlite && is_file($tmpSqlite)) @unlink($tmpSqlite);
    @chmod($dest, 0640);

    // الاحتفاظ بآخر 15 نسخة تلقائياً
    $all = list_backups();
    foreach (array_slice($all, 15) as $old) {
        @unlink(backup_dir() . '/' . $old['name']);
    }
    return $name;
}

function list_backups(): array
{
    $out = [];
    foreach (glob(backup_dir() . '/backup-*.zip') ?: [] as $f) {
        $out[] = [
            'name'  => basename($f),
            'size'  => (int)filesize($f),
            'mtime' => (int)filemtime($f),
        ];
    }
    usort($out, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
    return $out;
}

function safe_backup_path(string $name): string
{
    if (!preg_match('/^backup-[a-zA-Z0-9._-]+\.zip$/', $name)) {
        throw new RuntimeException('اسم النسخة الاحتياطية غير صالح.');
    }
    $path = backup_dir() . '/' . $name;
    if (!is_file($path)) throw new RuntimeException('النسخة الاحتياطية غير موجودة.');
    return $path;
}

function restore_backup(string $name): void
{
    if (!class_exists('ZipArchive')) throw new RuntimeException('ZipArchive غير متوفرة.');
    $path = safe_backup_path($name);
    $zip  = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException('تعذر فتح ملف النسخة الاحتياطية.');

    $root = app_root();
    $tmp  = backup_dir() . '/tmp_restore_' . bin2hex(random_bytes(6));
    mkdir($tmp, 0750, true);
    try {
        $zip->extractTo($tmp);
        $zip->close();

        // استرجاع الملفات
        $filesDir = $tmp . '/files';
        if (is_dir($filesDir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($filesDir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isDir()) continue;
                $rel  = str_replace('\\', '/', substr($f->getPathname(), strlen($filesDir) + 1));
                if (str_contains($rel, '..')) continue;
                $dest = $root . '/' . $rel;
                if (!is_dir(dirname($dest))) mkdir(dirname($dest), 0755, true);
                copy($f->getPathname(), $dest);
            }
        }

        // استرجاع قاعدة البيانات
        $dsn = (string)config('db_dsn');
        if (str_starts_with($dsn, 'sqlite:') && is_file($tmp . '/_db/database.sqlite')) {
            $dbPath = substr($dsn, 7);
            copy($tmp . '/_db/database.sqlite', $dbPath);
            @unlink($dbPath . '-wal');
            @unlink($dbPath . '-shm');
        } elseif (str_starts_with($dsn, 'mysql:') && is_file($tmp . '/_db/database.sql')) {
            $sql = (string)file_get_contents($tmp . '/_db/database.sql');
            foreach (array_filter(array_map('trim', preg_split('/;\R/', $sql) ?: [])) as $stmt) {
                if ($stmt !== '' && !str_starts_with($stmt, '--')) db()->exec($stmt);
            }
        }
        if (function_exists('opcache_reset')) @opcache_reset();
    } finally {
        rrmdir($tmp);
    }
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/** تطبيق التحديث من ملف ZIP مع نسخ احتياطي واسترجاع تلقائي عند أي خطأ */
function apply_update_zip(string $zipPath, ?string $sigBytes = null): void
{
    if (!class_exists('ZipArchive')) throw new RuntimeException('إضافة ZipArchive غير مفعّلة.');
    verify_update_signature($zipPath, $sigBytes);

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) throw new RuntimeException('ملف ZIP غير صالح أو تالف.');
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = str_replace('\\', '/', $zip->getNameIndex($i));
        if (str_contains($n, '..') || str_starts_with($n, '/')) {
            $zip->close();
            throw new RuntimeException('مسار غير آمن داخل ملف ZIP.');
        }
    }

    $stage = app_root() . '/storage/tmp_upd_' . bin2hex(random_bytes(6));
    mkdir($stage, 0750, true);
    $backupName = null;

    try {
        $zip->extractTo($stage);
        $zip->close();

        // فك المجلد العلوي الواحد إن وُجد (مثل support/ أو repo-tag/)
        $src     = $stage;
        $entries = array_values(array_diff(scandir($stage) ?: [], ['.', '..']));
        if (count($entries) === 1 && is_dir($stage . '/' . $entries[0])) {
            $src = $stage . '/' . $entries[0];
        }
        if (!is_file($src . '/app/bootstrap.php') || !is_file($src . '/public/index.php')) {
            throw new RuntimeException('حزمة التحديث لا تطابق بنية سكربت سَنَد.');
        }

        // نسخة احتياطية كاملة قبل تعديل أي ملف
        $backupName = create_backup('pre-update-' . APP_VERSION);
        $root = app_root();

        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isDir()) continue;
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($src) + 1));
            // الحفاظ على الإعدادات والبيانات والمرفقات والنسخ الاحتياطية
            if ($rel === 'config/assistant.txt' && is_file($root . '/' . $rel)) continue; // شخصية المساعد المخصصة
            if ($rel === 'config/config.php' || str_starts_with($rel, 'storage/') || str_starts_with($rel, '.git/')) {
                continue;
            }
            if ($rel === 'app/license_config.php' && is_file($root . '/app/license_config.php')) {
                $curLic = @include $root . '/app/license_config.php';
                $newLic = @include $f->getPathname();
                if (!empty($curLic['public_key']) && empty($newLic['public_key'])) continue;
            }
            $dest = $root . '/' . $rel;
            if (!is_dir(dirname($dest))) mkdir(dirname($dest), 0755, true);
            if (!copy($f->getPathname(), $dest)) {
                throw new RuntimeException("تعذر نسخ الملف: $rel");
            }
        }

        if (function_exists('opcache_reset')) @opcache_reset();
        require_once $root . '/app/schema.php';
        migrate();
        set_setting('update_cache', '');
    } catch (Throwable $ex) {
        if ($backupName !== null) {
            try { restore_backup($backupName); } catch (Throwable $rex) { error_log('Rollback failed: ' . $rex->getMessage()); }
        }
        throw $ex;
    } finally {
        rrmdir($stage);
    }
}

/** تنفيذ التحديث التلقائي مباشرة من GitHub Release */
function install_github_update(): string
{
    $info = github_check_update(true);
    if (empty($info['ok'])) throw new RuntimeException((string)($info['error'] ?? 'تعذر فحص التحديثات.'));
    if (empty($info['has_update'])) throw new RuntimeException('أنت بالفعل على أحدث إصدار متوفر (v' . APP_VERSION . ').');
    if (empty($info['zip_url'])) throw new RuntimeException('لا يوجد ملف .zip مرفق في هذا الإصدار على GitHub.');

    $cfg = update_config();
    if ($cfg['public_key'] !== '' && empty($info['sig_url'])) {
        throw new RuntimeException('ملف التوقيع (.sig) غير مرفق مع الإصدار في GitHub بينما التحقق الرقمي Ed25519 مفعّل.');
    }

    $isApi = $cfg['token'] !== '' && str_contains($info['zip_url'], 'api.github.com/');
    $zipData = github_download($info['zip_url'], $isApi);
    $sigData = $info['sig_url'] !== '' ? github_download($info['sig_url'], $isApi) : null;

    $tmpZip = app_root() . '/storage/tmp_gh_' . bin2hex(random_bytes(6)) . '.zip';
    file_put_contents($tmpZip, $zipData);
    try {
        apply_update_zip($tmpZip, $sigData);
    } finally {
        @unlink($tmpZip);
    }
    return (string)$info['latest'];
}