# سكربت الدعم الفني الذكي

## المتطلبات
PHP 8.1+ مع pdo_mysql (أو pdo_sqlite) وcurl وmbstring وopenssl وsodium وfileinfo، وHTTPS، ومفتاح Claude API، ومفتاح ترخيص.

## للموزّع: تجهيز نسخة العملاء
    php tools/build_release.php <PUBLIC_KEY_BASE64> [product]
المفتاح العام هو Ed25519 من خادم التراخيص، ورمز المنتج الافتراضي `ai-support-desk` (سجّله في خادمك).
بدون المفتاح العام لا يمكن تفعيل أي نسخة، حتى نسختك التجريبية.

## التثبيت
1. اجعل Document Root هو `public/` فقط.
2. `php install.php admin@your-domain.com` بمستخدم خادم الويب.
3. في `config/config.php`: اضبط `app_url` (نطاق الترخيص وروابط البريد)، ومفتاح Claude، وإعدادات `mail`.
4. ادخل ثم «الترخيص» وأدخل المفتاح. فعّل المصادقة الثنائية، واملأ «قاعدة المعرفة».
5. للمرفقات: `upload_max_filesize=6M` و`post_max_size=20M` في إعدادات PHP.

تجربة محلية: `force_https => false` و`app_url => 'http://127.0.0.1:8000'` ثم `php -S 127.0.0.1:8000 -t public`.

## الترقية من النسخة السابقة
1. خذ نسخة من قاعدة البيانات و`config.php`.
2. انسخ الملفات الجديدة (أبقِ `config/config.php` و`storage/`).
3. أضف `app_url` و`mail` إلى `config.php` (انظر `config.sample.php`)، ثم `php install.php <بريد المدير>`.
4. **العملاء الحاليون سيُطلب منهم تأكيد بريدهم عند أول دخول**، فاضبط البريد قبل الترقية.

## المعالجة في الخلفية
الافتراضي `queue => 'inline'` (الرد أثناء الطلب). للأحمال العالية اجعلها `'worker'` وشغّل العامل بنفس مستخدم الويب.

خدمة systemd (`/etc/systemd/system/support-worker@.service`)، مع تعديل المسار والمستخدم:

    [Unit]
    After=network.target mariadb.service
    [Service]
    User=nobody
    ExecStart=/usr/local/lsws/lsphp84/bin/php /var/www/support/worker.php
    Restart=always
    [Install]
    WantedBy=multi-user.target

ثم `systemctl enable --now support-worker@1 support-worker@2`. أو من cron كل دقيقة: `php /var/www/support/worker.php --once`.
المهمة الفاشلة نهائياً تبقى في جدول `jobs` بحالة `failed` مع سبب الفشل.

## REST API
أنشئ مفتاحاً من «API والودجت». الترويسة `Authorization: Bearer sk_...` (أو `X-Api-Key` إن حذف خادمك الأولى). المفتاح يصل لكل تذاكر العملاء، فاستخدمه من خادمك فقط.

| الطلب | الوظيفة |
|---|---|
| `POST api.php?r=tickets` `{customer:{email,name},subject,body}` | تذكرة جديدة |
| `GET api.php?r=tickets&email=` | تذاكر عميل |
| `GET api.php?r=ticket&id=` | المحادثة (بلا ملاحظات داخلية)، و`pending` تعني أن الرد قيد التوليد |
| `POST api.php?r=reply&id=` `{body}` | رد العميل |
| `POST api.php?r=close&id=` | إغلاق |
| `GET api.php?r=attachment&id=` | تنزيل مرفق |

المرفقات: `multipart/form-data` بحقل `files[]`.

## الودجت
1. أضف موقعك إلى `widget.origins` (مثل `https://www.example.com`).
2. ولّد «مفتاح توقيع الودجت»، ووقّع هوية المستخدم في خادمك (`examples/identity.php`).
3. `<script src="https://support.example.com/assets/widget.js" data-identity="..." defer></script>`

وقّع فقط بريداً تأكدت من ملكية المستخدم له. `allow_guests` يسمح بزوار مجهولين: معرفة وتحويل فقط، بلا إجراءات، ولا يصلهم بريد.

## الإجراءات على أنظمتك
كل طلب POST بصيغة JSON: action, request_id, params, ticket_id, customer{id,email}, timestamp.
على نظامك (مثال كامل في `examples/action-receiver.php`):
- تحقق من `X-Signature` (HMAC-SHA256 للجسم) ومن أن `timestamp` خلال 5 دقائق.
- نفّذ كل `request_id` مرة واحدة.
- تأكد أن العنصر يخص `customer.email`؛ المعاملات يملؤها النموذج من كلام العميل.
- أبقِ «يتطلب تأكيد العميل» مفعلاً لكل ما يغيّر بيانات.

افحص نقطة الاستقبال (بإجراء قراءة وبيانات تجريبية):

    ACTION_SECRET=... php tools/probe_action.php https://your-system/endpoint order_status owner@test.com '{"order_id":"1"}'

## الترخيص
تحقق محلي من التوقيع في كل طلب، وتجديد يومي من الخادم، ومهلة 7 أيام إن تعذر الوصول. الإلغاء الصريح (ومنه ردود 401/403/404/422) يوقف الخدمة فوراً، فانتبه لجدار حماية خادم التراخيص.
هذا يردع ولا يمنع: كود PHP مكشوف ويمكن لمن يملكه حذف الفحص. للحماية الأقوى استخدم ionCube أو ما يشبهه.

## حدود معروفة
- المساعد يرى أسماء المرفقات لا محتواها. لا فحص فيروسات للمرفقات.
- موظف الدعم يعدّل قاعدة المعرفة التي يقرؤها المساعد؛ امنح الدور لمن تثق به.
- لا تعدد شركات. البحث في المعرفة بالكلمات.
- في وضع `inline` يشغل توليد الردود عمليات الويب؛ استخدم `worker` عند الضغط.
- نص التذاكر يُرسل إلى مزود الذكاء الاصطناعي: راجع سياسة الخصوصية.
- لم يجرِ اختبار اختراق من جهة مستقلة. انسخ احتياطياً قاعدة البيانات و`config.php` و`storage/uploads`.

## الاختبار
`bash tests/run.sh` (ولـ MariaDB: `TEST_DSN='mysql:host=127.0.0.1;dbname=support_test;charset=utf8mb4'` بمستخدم `support`/`testpass` على قاعدة فارغة).
`sudo bash tests/e2e_actions.sh` لمسار الإجراءات عبر HTTPS، على جهاز اختبار فقط.
