<?php
/*
 *  Sanad | سَنَد — mobile.php
 *  تطبيق الموظفين (إضافة اختيارية): التفعيل، ربط الأجهزة، الإشعارات الفورية.
 *  © 2026 alrase.site — رخصة تجارية خاصة.
 */
declare(strict_types=1);

const MOBILE_API     = 1;            // يُرفع عند أي تغيير يكسر توافق التطبيق
const MOBILE_FEATURE = 'mobile_app'; // اسم الميزة داخل توكن الترخيص الموقّع
const MOBILE_PAIR_TTL = 300;

/** هل اشترى صاحب الترخيص إضافة التطبيق؟ */
function mobile_licensed(): bool
{
    if (!license_valid()) return false;
    $p = license_payload(setting('license_token'));
    return $p !== null && in_array(MOBILE_FEATURE, (array)($p['features'] ?? []), true);
}

/** مشتراة + فعّلها مدير الشركة */
function mobile_enabled(?int $tid = null): bool
{
    return mobile_licensed() && tsetting('mobile_enabled', $tid ?? tenant_id()) === '1';
}

function mobile_fingerprint(array $u): string
{
    return substr(hash('sha256', (string)$u['password_hash']), 0, 32);
}

/** ينشئ رمز جهاز؛ يُحفظ هاشه فقط */
function mobile_create_device(array $u, string $name, string $platform): string
{
    $token = 'sd_' . bin2hex(random_bytes(32));
    q('INSERT INTO devices (tenant_id, user_id, token_hash, name, platform, pw_fp, push_token, created_at, last_seen) VALUES (?,?,?,?,?,?,\'\',?,?)', [
        max(1, (int)$u['tenant_id']), (int)$u['id'], hash('sha256', $token),
        mb_substr(trim($name) ?: 'هاتف', 0, 100), $platform === 'ios' ? 'ios' : 'android',
        mobile_fingerprint($u), now(), now(),
    ]);
    audit('mobile.pair', $name, (int)$u['id'], max(1, (int)$u['tenant_id']));
    return $token;
}

function mobile_staff(int $userId): ?array
{
    return row("SELECT * FROM users WHERE id = ? AND active = 1 AND verified = 1 AND role IN ('agent','admin') AND tenant_id NOT IN (SELECT id FROM tenants WHERE active = 0)", [$userId]);
}

/** يعيد [المستخدم, الجهاز] أو null. تغيير كلمة المرور أو تعطيل الحساب يلغي الربط. */
function mobile_auth(string $token): ?array
{
    if (!str_starts_with($token, 'sd_')) return null;
    $d = row('SELECT * FROM devices WHERE token_hash = ?', [hash('sha256', $token)]);
    if (!$d) return null;
    $u = mobile_staff((int)$d['user_id']);
    if (!$u || (int)$u['tenant_id'] !== (int)$d['tenant_id'] || !hash_equals((string)$d['pw_fp'], mobile_fingerprint($u))) return null;
    return [$u, $d];
}

function mobile_revoke(int $deviceId): void
{
    q('DELETE FROM devices WHERE id = ?', [$deviceId]);
    q('DELETE FROM settings WHERE name LIKE ?', ["mob_ok_{$deviceId}_%"]);
}

/* ---------- الإشعارات ---------- */

/** يضع إشعاراً في الطابور. النص عام ولا يحوي كلام العميل لأنه يمر بخدمة وسيطة. */
function mobile_push_ticket(int $ticketId, string $what, ?int $onlyUser = null, int $except = 0): void
{
    $t = row('SELECT tenant_id, assigned_to FROM tickets WHERE id = ?', [$ticketId]);
    if (!$t) return;
    $tid = max(1, (int)$t['tenant_id']);
    if (!mobile_enabled($tid)) return;
    $uid = $onlyUser ?? ((int)$t['assigned_to'] ?: null);
    $sql = "SELECT d.id, d.user_id, d.push_token, d.pw_fp, u.password_hash FROM devices d JOIN users u ON u.id = d.user_id
            WHERE d.tenant_id = ? AND d.push_token <> '' AND u.active = 1 AND u.role IN ('agent','admin')";
    $args = [$tid];
    if ($uid) { $sql .= ' AND d.user_id = ?'; $args[] = $uid; }
    $tokens = [];
    foreach (rows($sql, $args) as $d) {
        if ((int)$d['user_id'] !== $except && hash_equals((string)$d['pw_fp'], mobile_fingerprint($d))) $tokens[] = $d['push_token'];
    }
    if ($tokens) dispatch('push', ['tokens' => array_values(array_unique($tokens)), 'body' => "$what — تذكرة #$ticketId", 'ticket' => $ticketId], $tid);
}

function mobile_push_send(array $p, int $tid): void
{
    if (!mobile_enabled($tid)) return;
    $url = (string)(config('mobile')['relay_url'] ?? 'https://api.alrase.site/push/send');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode([
            'license' => setting('license_token'),
            'tokens'  => array_slice($p['tokens'] ?? [], 0, 100),
            'title'   => brand_name($tid),
            'body'    => (string)($p['body'] ?? ''),
            'ticket'  => (int)($p['ticket'] ?? 0),
        ], JSON_UNESCAPED_UNICODE),
    ]);
    $res  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($res === false || $code !== 200) throw new RuntimeException("push relay HTTP $code");
    foreach ((array)(json_decode((string)$res, true)['dead'] ?? []) as $dead) {
        if (is_string($dead)) q("UPDATE devices SET push_token = '' WHERE push_token = ?", [$dead]);
    }
}

/** تنبيه التذاكر المتأخرة عن SLA، مرة يومياً لكل تذكرة، والفحص كل 5 دقائق */
function mobile_sla_scan(): void
{
    if (!mobile_licensed()) return;
    if ((int)setting('mobile_sla_at') > time() - 300) return;
    set_setting('mobile_sla_at', (string)time());
    foreach (rows("SELECT id, status, priority, updated_at FROM tickets WHERE status = 'escalated'") as $t) {
        if (is_late($t) && rate_limit('sla-push:' . $t['id'], 1, 86400)) mobile_push_ticket((int)$t['id'], 'تجاوزت المهلة');
    }
}

/* ---------- صفحة اللوحة ?p=mobile ---------- */

function mobile_page(bool $post): void
{
    $u     = require_role('admin', 'agent');
    $tid   = tenant_id();
    $admin = $u['role'] === 'admin';
    $lic   = mobile_licensed();
    $own   = (int)$u['tenant_id'] === $tid; // المدير الأعلى وهو يتصفح شركة أخرى لا يربط فيها

    if ($post) {
        $do = input('do', 12);
        if ($do === 'toggle' && $admin && $lic) {
            set_tsetting('mobile_enabled', empty($_POST['enabled']) ? '0' : '1', $tid);
            audit('mobile.toggle', empty($_POST['enabled']) ? 'off' : 'on');
            flash('تم حفظ الإعداد.');
        } elseif ($do === 'pair' && $own && mobile_enabled($tid)) {
            if (!rate_limit('account:' . $u['id'], 10, 900) || !password_verify((string)($_POST['current'] ?? ''), $u['password_hash'])) {
                flash('كلمة المرور الحالية غير صحيحة.', 'error');
            } else {
                $_SESSION['pair_qr'] = json_encode(['sanad' => MOBILE_API, 'url' => rtrim((string)config('app_url'), '/'), 'code' => issue_token((int)$u['id'], 'pair', MOBILE_PAIR_TTL)], JSON_UNESCAPED_SLASHES);
            }
        } elseif ($do === 'revoke') {
            $d = row('SELECT * FROM devices WHERE id = ? AND tenant_id = ?', [(int)input('device', 12), $tid]);
            if ($d && ($admin || (int)$d['user_id'] === (int)$u['id'])) {
                mobile_revoke((int)$d['id']);
                audit('mobile.revoke', (string)$d['name']);
                flash('أُلغي ربط الجهاز.');
            }
        }
        redirect('?p=mobile');
    }

    if (!$lic) {
        render('تطبيق الموظفين', '<div class="card"><h3>إضافة غير مفعّلة</h3><p>تطبيق أندرويد وآيفون للموظفين إضافة اختيارية برسوم مستقلة. بقية السكربت تعمل كالمعتاد بدونها.</p>'
            . '<p class="muted">لتفعيلها تواصل مع <a href="https://alrase.site" target="_blank" rel="noopener noreferrer">alrase.site</a>، ثم حدّث الترخيص من صفحة «الترخيص».</p></div>');
        return;
    }

    $html = '';
    if ($admin) {
        $html .= form('?p=mobile', '<input type="hidden" name="do" value="toggle"><label class="inline"><input type="checkbox" name="enabled" value="1"' . (tsetting('mobile_enabled', $tid) === '1' ? ' checked' : '') . '> تفعيل تطبيق الموظفين</label>');
    }
    if ($own && mobile_enabled($tid)) {
        $qr = (string)($_SESSION['pair_qr'] ?? '');
        unset($_SESSION['pair_qr']);
        $html .= $qr !== ''
            ? '<div class="card"><h3>امسح الرمز من تطبيق «سَنَد»</h3><p class="muted">صالح لمرة واحدة ولمدة 5 دقائق. لا تصوّره ولا ترسله لأحد.</p><div class="qr-wrap"><div id="pairQr" class="qr-box" data-uri="' . e($qr) . '"></div></div></div>'
            : form('?p=mobile', '<input type="hidden" name="do" value="pair">' . field('كلمة المرور الحالية', 'current', 'password'), 'إظهار رمز الربط');
    }
    $list = rows('SELECT d.*, u.name AS user_name FROM devices d JOIN users u ON u.id = d.user_id WHERE d.tenant_id = ?' . ($admin ? '' : ' AND d.user_id = ' . (int)$u['id']) . ' ORDER BY d.last_seen DESC', [$tid]);
    $html .= '<h2>الأجهزة المربوطة</h2>' . table(['الموظف', 'الجهاز', 'آخر نشاط (UTC)', ''], array_map(fn($d) => [
        e($d['user_name']), e($d['name']) . ' <span class="badge">' . e($d['platform']) . '</span>', e($d['last_seen']),
        '<form method="post" action="?p=mobile">' . csrf_field() . '<input type="hidden" name="do" value="revoke"><input type="hidden" name="device" value="' . (int)$d['id'] . '"><button class="btn-danger btn-sm">إلغاء الربط</button></form>',
    ], $list), 'لا توجد أجهزة مربوطة.');
    render('تطبيق الموظفين', $html);
}
