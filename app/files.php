<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : files.php
 *  Description : المرفقات، فحص الأمان والفيروسات، واستخراج المحتوى
 *  Version     : 3.0.8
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
        $cleanName = mb_substr($clean ?: 'file', -150);

        // فحص أمني ومكافحة الفيروسات قبل القبول
        $scan = scan_uploaded_file($f['tmp_name'][$i], $mime, $cleanName);
        if (!$scan['clean']) {
            return [[], $scan['reason']];
        }

        $out[] = [
            'tmp'         => $f['tmp_name'][$i],
            'name'        => $cleanName,
            'mime'        => $mime,
            'size'        => $size,
            'scan_status' => $scan['status'],
            'scan_detail' => $scan['detail'],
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

function save_uploads(array $files, int $ticketId, int $messageId, ?int $tid = null): void
{
    $tenantId = $tid ?? tenant_id();
    foreach ($files as $f) {
        $stored = bin2hex(random_bytes(16));
        $dest   = upload_dir() . "/$stored";
        if (!move_uploaded_file($f['tmp'], $dest)) {
            throw new RuntimeException('cannot store upload');
        }
        chmod($dest, 0640);
        $extracted = extract_attachment_text($dest, $f['mime']);
        q(
            'INSERT INTO attachments (tenant_id, ticket_id, message_id, stored, name, mime, size, scan_status, scan_detail, extracted_text, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [
                $tenantId,
                $ticketId,
                $messageId,
                $stored,
                $f['name'],
                $f['mime'],
                $f['size'],
                (string)($f['scan_status'] ?? 'clean'),
                mb_substr((string)($f['scan_detail'] ?? ''), 0, 250),
                $extracted,
                now(),
            ]
        );
    }
}

function ticket_files(int $ticketId): array
{
    $by = [];
    foreach (rows('SELECT id, message_id, name, mime, size, scan_status, extracted_text FROM attachments WHERE ticket_id = ? ORDER BY id', [$ticketId]) as $a) {
        $by[(int)$a['message_id']][] = $a;
    }
    return $by;
}

function send_attachment(int $id, ?int $customerId, bool $notes, ?int $tid = null): bool
{
    $tenantId = $tid ?? tenant_id();
    $a = row(
        'SELECT a.*, t.user_id, m.kind FROM attachments a JOIN tickets t ON t.id = a.ticket_id JOIN messages m ON m.id = a.message_id WHERE a.id = ? AND a.tenant_id = ?',
        [$id, $tenantId]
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