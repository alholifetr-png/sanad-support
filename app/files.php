<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : files.php
 *  Description : المرفقات
 *  Version     : 3.0.4
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

const FILE_TYPES = [
    'image/png'       => 'png',
    'image/jpeg'      => 'jpg',
    'image/gif'       => 'gif',
    'image/webp'      => 'webp',
    'application/pdf' => 'pdf',
    'text/plain'      => 'txt',
];

function upload_dir(): string
{
    $d = config('uploads')['dir'] ?: __DIR__ . '/../storage/uploads';
    if (!is_dir($d)) mkdir($d, 0750, true);
    return $d;
}

function read_uploads(int $userId): array
{
    $f = $_FILES['files'] ?? null;
    if (!$f || !is_array($f['name'] ?? null)) return [[], null];
    $cfg = config('uploads');
    $out = [];
    foreach ($f['name'] as $i => $name) {
        if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
        if ($f['error'][$i] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'][$i])) {
            return [[], 'تعذر رفع الملف (ربما يتجاوز حد الخادم).'];
        }
        $size = (int)filesize($f['tmp_name'][$i]);
        if ($size < 1 || $size > $cfg['max_bytes']) {
            return [[], 'حجم الملف يتجاوز الحد المسموح.'];
        }
        $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name'][$i]);
        if (!isset(FILE_TYPES[$mime])) {
            return [[], 'الأنواع المسموحة: صور وPDF ونص فقط.'];
        }
        $clean = preg_replace('/[\x00-\x1f\x7f"\\\\\/\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', '', (string)$name) ?? '';
        $out[] = [
            'tmp'  => $f['tmp_name'][$i],
            'name' => mb_substr($clean ?: 'file', -150),
            'mime' => $mime,
            'size' => $size,
        ];
    }
    if (count($out) > $cfg['max_files']) return [[], 'عدد المرفقات أكبر من المسموح.'];
    $new  = array_sum(array_column($out, 'size'));
    $mine = (int)row('SELECT COALESCE(SUM(a.size), 0) n FROM attachments a JOIN tickets t ON t.id = a.ticket_id WHERE t.user_id = ?', [$userId])['n'];
    $all  = (int)row('SELECT COALESCE(SUM(size), 0) n FROM attachments')['n'];
    if ($out && ($mine + $new > $cfg['user_quota'] || $all + $new > $cfg['total_quota'])) {
        return [[], 'اكتملت مساحة المرفقات.'];
    }
    return [$out, null];
}

function save_uploads(array $files, int $ticketId, int $messageId): void
{
    foreach ($files as $f) {
        $stored = bin2hex(random_bytes(16));
        if (!move_uploaded_file($f['tmp'], upload_dir() . "/$stored")) {
            throw new RuntimeException('cannot store upload');
        }
        chmod(upload_dir() . "/$stored", 0640);
        q(
            'INSERT INTO attachments (ticket_id, message_id, stored, name, mime, size, created_at) VALUES (?,?,?,?,?,?,?)',
            [$ticketId, $messageId, $stored, $f['name'], $f['mime'], $f['size'], now()]
        );
    }
}

function ticket_files(int $ticketId): array
{
    $by = [];
    foreach (rows('SELECT id, message_id, name, size FROM attachments WHERE ticket_id = ? ORDER BY id', [$ticketId]) as $a) {
        $by[(int)$a['message_id']][] = $a;
    }
    return $by;
}

function send_attachment(int $id, ?int $customerId, bool $notes): bool
{
    $a = row(
        'SELECT a.*, t.user_id, m.kind FROM attachments a JOIN tickets t ON t.id = a.ticket_id JOIN messages m ON m.id = a.message_id WHERE a.id = ?',
        [$id]
    );
    if (!$a || ($customerId !== null && (int)$a['user_id'] !== $customerId) || (!$notes && $a['kind'] === 'note')) {
        return false;
    }
    $path = upload_dir() . '/' . $a['stored'];
    if (!is_file($path)) return false;
    header('Content-Type: ' . $a['mime']);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="file.' . FILE_TYPES[$a['mime']] . "\"; filename*=UTF-8''" . rawurlencode($a['name']));
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    return true;
}