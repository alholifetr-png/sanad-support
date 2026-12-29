<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : branding.php
 *  Description : إدارة الهوية البصرية والتخصيص (White-Label) لكل شركة
 *  Version     : 3.0.8
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

const BRAND_LOGO_TYPES = [
    'image/png'  => 'png',
    'image/jpeg' => 'jpg',
    'image/webp' => 'webp',
];

function brand_themes(): array
{
    return [
        'teal'    => 'الأخضر الزمردي (المؤسسي الافتراضي)',
        'royal'   => 'الأزرق الملكي (الشركات)',
        'indigo'  => 'النيلي التقني (SaaS)',
        'slate'   => 'الرمادي التنفيذي (Executive)',
        'amber'   => 'الذهبي الداكن (VIP)',
        'crimson' => 'العنابي الرسمي',
    ];
}

function brand_dir(?int $tid = null): string
{
    $id = $tid ?? tenant_id();
    $d  = dirname(__DIR__) . '/storage/brand' . ($id > 1 ? "/t$id" : '');
    if (!is_dir($d)) mkdir($d, 0750, true);
    return $d;
}

/** قراءة إعدادات الهوية بأمان مع عزل كل شركة */
function brand(string $key, string $fallback = '', ?int $tid = null): string
{
    static $cache = [];
    $id = $tid ?? tenant_id();
    $ck = "$id:$key";
    if (array_key_exists($ck, $cache)) return $cache[$ck];

    $dbKey = match ($key) {
        'name'           => 'brand_name',
        'site_name'      => 'brand_site_name',
        'site_url'       => 'brand_site_url',
        'tagline'        => 'brand_tagline',
        'theme'          => 'brand_theme',
        'hours'          => 'brand_hours',
        'footer'         => 'brand_footer',
        'logo'           => 'brand_logo',
        'allow_register' => 'brand_allow_reg',
        'help_public'    => 'brand_help_public',
        default          => '',
    };

    $val = '';
    if ($dbKey !== '') {
        try {
            $val = tsetting($dbKey, $id);
        } catch (Throwable) {
            $val = '';
        }
    }

    if ($val === '') {
        $tName = $id > 1 ? (string)(current_tenant($id)['name'] ?? '') : '';
        $val = match ($key) {
            'name'           => $tName !== '' ? $tName : (string)(config('app_name') ?: 'مركز الدعم | سَنَد'),
            'site_name'      => $tName !== '' ? $tName : (string)(config('site_name') ?: ''),
            'site_url'       => $id === 1 ? (string)(config('site_url') ?: '') : '',
            'tagline'        => 'منصة الدعم الفني الذكي وخدمة العملاء على مدار الساعة',
            'theme'          => 'teal',
            'hours'          => 'الدعم الآلي 24/7 · الفريق المختص: الأحد – الخميس، 9 ص – 6 م',
            'footer'         => '',
            'allow_register' => '1',
            'help_public'    => '1',
            default          => $fallback,
        };
    }

    if ($key === 'theme' && !isset(brand_themes()[$val])) {
        $val = 'teal';
    }
    return $cache[$ck] = $val;
}

function brand_name(?int $tid = null): string
{
    return brand('name', '', $tid);
}

function brand_site_url(?int $tid = null): string
{
    $u = trim(brand('site_url', '', $tid));
    if ($u === '' || !filter_var($u, FILTER_VALIDATE_URL)) return '';
    $scheme = strtolower((string)parse_url($u, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], true) ? $u : '';
}

function brand_logo_url(?int $tid = null): string
{
    $id   = $tid ?? tenant_id();
    $logo = brand('logo', '', $id);
    if ($logo === '' || !preg_match('/^logo-[a-f0-9]+\.(png|jpg|webp)$/', $logo)) return '';
    if (!is_file(brand_dir($id) . '/' . $logo)) return '';
    return '?p=logo&tid=' . $id . '&v=' . rawurlencode($logo);
}

/** عرض عنصر الشعار: صورة مخصصة أو شارة أحرف أنيقة */
function brand_mark_html(string $extraClass = ''): string
{
    $url = brand_logo_url();
    if ($url !== '') {
        return '<img class="brand-logo ' . e($extraClass) . '" src="' . e($url) . '" alt="' . e(brand_name()) . '">';
    }
    $first = mb_substr(trim(brand_name()), 0, 1) ?: 'س';
    return '<span class="brand-badge ' . e($extraClass) . '" aria-hidden="true">' . e($first) . '</span>';
}

function serve_brand_logo(): never
{
    $tid  = max(1, (int)($_GET['tid'] ?? tenant_id()));
    $logo = brand('logo', '', $tid);
    if ($logo === '' || !preg_match('/^logo-[a-f0-9]+\.(png|jpg|webp)$/', $logo)) {
        http_response_code(404);
        exit;
    }
    $path = brand_dir($tid) . '/' . $logo;
    if (!is_file($path)) {
        http_response_code(404);
        exit;
    }
    $ext  = pathinfo($logo, PATHINFO_EXTENSION);
    $mime = array_search($ext, BRAND_LOGO_TYPES, true) ?: 'image/png';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: public, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

function handle_logo_upload(): ?string
{
    $f = $_FILES['logo'] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        throw new RuntimeException('تعذر رفع ملف الشعار.');
    }
    $size = (int)filesize($f['tmp_name']);
    if ($size < 100 || $size > 1024 * 1024) {
        throw new RuntimeException('حجم الشعار يجب أن يكون أقل من 1 ميجابايت.');
    }
    $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!isset(BRAND_LOGO_TYPES[$mime])) {
        throw new RuntimeException('صيغ الشعار المسموحة: PNG أو JPG أو WEBP فقط.');
    }
    $scan = scan_uploaded_file($f['tmp_name'], $mime, (string)($f['name'] ?? 'logo'));
    if (!$scan['clean']) {
        throw new RuntimeException($scan['reason']);
    }

    $tid  = tenant_id();
    $name = 'logo-' . bin2hex(random_bytes(8)) . '.' . BRAND_LOGO_TYPES[$mime];
    $dest = brand_dir($tid) . '/' . $name;
    if (!move_uploaded_file($f['tmp_name'], $dest)) {
        throw new RuntimeException('تعذر حفظ ملف الشعار.');
    }
    @chmod($dest, 0640);

    $old = tsetting('brand_logo', $tid);
    if ($old !== '' && preg_match('/^logo-[a-f0-9]+\.(png|jpg|webp)$/', $old)) {
        @unlink(brand_dir($tid) . '/' . $old);
    }
    return $name;
}

/** تذييل حقوق التصميم والملكية الفكرية المؤسسي */
function ip_copyright_notice(bool $compact = false): string
{
    $owner = brand('footer');
    if ($owner === '') {
        $holder = brand('site_name') ?: brand_name();
        $owner  = '© ' . gmdate('Y') . ' ' . $holder . ' — جميع الحقوق محفوظة.';
    }
    if ($compact) {
        return '<footer class="w-ip"><span>' . e($owner) . '</span> · <a href="index.php?p=privacy" target="_blank" rel="noopener">الخصوصية</a> · <span>مدعوم بـ ' . e(APP_PRODUCT) . '</span></footer>';
    }
    return '<footer class="app-footer">'
        . '<div class="footer-owner">' . e($owner) . ' · <a href="?p=privacy">سياسة الخصوصية ومعالجة البيانات</a></div>'
        . '<div class="footer-ip">'
        . '<span>نظام <strong>' . e(APP_PRODUCT) . '</strong> v' . e(APP_VERSION) . '</span>'
        . ' · <span>تصميم وتطوير: <strong>' . e(APP_AUTHOR) . '</strong> (<a href="https://' . e(APP_VENDOR) . '" target="_blank" rel="noopener noreferrer">' . e(APP_VENDOR) . '</a>)</span>'
        . ' · <span class="ip-seal">جميع حقوق التصميم والملكية الفكرية محفوظة © ' . e(APP_VENDOR) . '</span>'
        . '</div></footer>';
}

function branding_page(bool $post): void
{
    require_role('admin');
    $tid = tenant_id();
    if ($post) {
        $do = input('do', 20);
        try {
            if ($do === 'remove_logo') {
                $old = tsetting('brand_logo', $tid);
                if ($old !== '' && preg_match('/^logo-[a-f0-9]+\.(png|jpg|webp)$/', $old)) {
                    @unlink(brand_dir($tid) . '/' . $old);
                }
                set_tsetting('brand_logo', '', $tid);
                audit('branding.logo_remove');
                flash('تمت إزالة الشعار والعودة إلى الشارة الافتراضية.');
            } else {
                $name = input('brand_name', 80);
                if ($name === '') throw new RuntimeException('اسم مركز الدعم مطلوب.');

                $siteUrl = input('site_url', 250);
                if ($siteUrl !== '' && (!filter_var($siteUrl, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $siteUrl))) {
                    throw new RuntimeException('رابط الموقع الرئيسي يجب أن يبدأ بـ https:// أو http://.');
                }

                $theme = input('theme', 20);
                if (!isset(brand_themes()[$theme])) $theme = 'teal';

                if ($newLogo = handle_logo_upload()) {
                    set_tsetting('brand_logo', $newLogo, $tid);
                }

                set_tsetting('brand_name', $name, $tid);
                set_tsetting('brand_site_name', input('site_name', 80), $tid);
                set_tsetting('brand_site_url', $siteUrl, $tid);
                set_tsetting('brand_tagline', input('tagline', 200), $tid);
                set_tsetting('brand_theme', $theme, $tid);
                set_tsetting('brand_hours', input('hours', 180), $tid);
                set_tsetting('brand_footer', input('footer', 200), $tid);
                set_tsetting('brand_allow_reg', empty($_POST['allow_register']) ? '0' : '1', $tid);
                set_tsetting('brand_help_public', empty($_POST['help_public']) ? '0' : '1', $tid);

                audit('branding.save', $name);
                flash('تم حفظ إعدادات الهوية والتخصيص بنجاح ✔');
            }
        } catch (Throwable $ex) {
            flash($ex->getMessage(), 'error');
        }
        redirect('?p=branding');
    }

    $preview = '<div class="card brand-preview">'
        . '<div class="brand-preview-head">'
        . brand_mark_html('brand-mark-lg')
        . '<div>'
        . '<h2>' . e(brand_name()) . '</h2>'
        . (brand('site_name') !== '' ? '<div class="muted">' . e(brand('site_name')) . '</div>' : '')
        . '<p class="muted mt-xs">' . e(brand('tagline')) . '</p>'
        . '</div>'
        . '</div>'
        . '<div class="brand-preview-meta">'
        . '<span class="badge">' . e(brand('hours')) . '</span>'
        . (brand_site_url() !== '' ? '<a class="btn-outline" href="' . e(brand_site_url()) . '" target="_blank" rel="noopener noreferrer">زيارة الموقع الرئيسي ↗</a>' : '')
        . '</div>'
        . '</div>';

    $themeOpts = '';
    $curTheme  = brand('theme');
    foreach (brand_themes() as $tk => $tl) {
        $themeOpts .= '<option value="' . e($tk) . '"' . ($curTheme === $tk ? ' selected' : '') . '>' . e($tl) . '</option>';
    }

    $logoRemove = brand_logo_url() !== ''
        ? '<form method="post" action="?p=branding" class="card compact-form">' . csrf_field()
            . '<input type="hidden" name="do" value="remove_logo">'
            . '<p class="muted">يوجد شعار مخصص مرفوع حالياً.</p>'
            . '<button type="submit" class="btn-danger">إزالة الشعار الحالي</button></form>'
        : '';

    $formBody = '<fieldset><legend>الهوية الأساسية للعميل / الشركة</legend>'
        . '<div class="row-3">'
        . field('اسم مركز الدعم (يظهر في كل الصفحات والرسائل)', 'brand_name', 'text', brand('name'), true, 'مثال: دعم الراسي')
        . field('اسم الشركة أو الموقع الرئيسي', 'site_name', 'text', brand('site_name'), false, 'مثال: مؤسسة الراسي للتقنية')
        . '</div>'
        . '<div class="row-3">'
        . field('رابط الموقع الرئيسي (لزر العودة)', 'site_url', 'url', brand('site_url'), false, 'https://alrase.site')
        . "<label><span>لون الهوية البصرية (Theme)</span><select name=\"theme\">$themeOpts</select></label>"
        . '</div>'
        . field('العبارة الترحيبية تحت الشعار', 'tagline', 'text', brand('tagline'), false, 'نحن هنا لمساعدتك على مدار الساعة')
        . field('ساعات العمل ومواعيد الاستجابة', 'hours', 'text', brand('hours'), false)
        . field('نص حقوق الملكية الخاص بك في التذييل (اتركه فارغاً للتوليد التلقائي)', 'footer', 'text', brand('footer'), false, '© 2026 جميع الحقوق محفوظة لشركة ...')
        . '</fieldset>'
        . '<fieldset><legend>الشعار وصلاحيات البوابة</legend>'
        . '<label><span>رفع شعار المركز (PNG / JPG / WEBP — حد أقصى 1MB)</span><input type="file" name="logo" accept=".png,.jpg,.jpeg,.webp"></label>'
        . '<label class="inline"><input type="checkbox" name="allow_register" value="1"' . (brand('allow_register') === '1' ? ' checked' : '') . '> السماح للعملاء بإنشاء حسابات جديدة ذاتياً من صفحة الدخول</label>'
        . '<label class="inline"><input type="checkbox" name="help_public" value="1"' . (brand('help_public') === '1' ? ' checked' : '') . '> إتاحة مركز المساعدة (قاعدة المعرفة) للزوار قبل تسجيل الدخول</label>'
        . '</fieldset>';

    render(
        'الهوية والتخصيص',
        $preview . form('?p=branding', $formBody, 'حفظ إعدادات الهوية') . $logoRemove,
        'خصّص اسم مركز الدعم وشعاره وألوانه ليتطابق مع هوية هذه الشركة.'
    );
}