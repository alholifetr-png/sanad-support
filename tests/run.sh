#!/usr/bin/env bash
# Sanad | سَنَد
# --------------------------------------------------------------
# File        : run.sh
# Description : أداة مساعدة: run
# Version     : 2.0.0
# Author      : خضر الحليفي — https://alrase.site
# Copyright   : © alrase.site — جميع الحقوق محفوظة
# ==============================================================
# اختبار شامل عبر HTTP:  bash tests/run.sh     (ولـ MariaDB: TEST_DSN='mysql:...' bash tests/run.sh)
set -u
. "$(dirname "$0")/lib.sh"
ADMIN_PW=$(php install.php admin@test.local | grep -o '[0-9a-f]\{18\}')
serve ai -S 127.0.0.1:8991 tests/mock_ai.php
serve lic -S 127.0.0.1:8992 tests/mock_license.php
serve app -d upload_max_filesize=8M -d post_max_size=20M -S 127.0.0.1:8990 -t public
sleep 1
login(){ post "$1" p=login "$(token "$1" login)" --form-string "email=$2" --form-string "password=$3"; }
register(){ post "$1" p=register "$(token "$1" register)" --form-string "name=$1" --form-string "email=$2" --form-string "password=$3"; }
verify(){ L=$(link verify); post "$1" "$L" "$(get "$1" "$L" | grep -o 'value="[0-9a-f]\{64\}"' | head -1 | cut -d'"' -f2)" --form-string "password=$2"; }

echo "== الترخيص"
login adm admin@test.local "$ADMIN_PW" >/dev/null
ok "بلا ترخيص يُوجَّه المدير لصفحته" "غير مفعّل" "$(get adm p=tickets)"
ok "API متوقف بلا ترخيص" "service unavailable" "$(curl -s $A?r=tickets)"
act(){ post adm p=license "$(token adm)" --form-string "key=$1"; }
ok "مفتاح خاطئ يُرفض" "غير مفعّل" "$(act BAD-KEY)"
ok "ترخيص نطاق آخر يُرفض" "غير مفعّل" "$(act OTHER-DOMAIN)"
ok "ترخيص منتهٍ يُرفض" "غير مفعّل" "$(act EXPIRED)"
ok "مفتاح صحيح يفعّل" "فُعّل الترخيص" "$(act GOOD-KEY)"

echo "== البريد والحسابات"
post adm p=kb "$(token adm)" --form-string 'title=استعادة كلمة المرور' --form-string 'body=اضغط نسيت كلمة المرور من صفحة الدخول' --form-string published=1 >/dev/null
register a a@test.local longpassword1 >/dev/null
ok "لا دخول قبل تأكيد البريد" "أكّد بريدك" "$(login a a@test.local longpassword1)"
ok "التأكيد يتطلب كلمة المرور" "غير صحيحة" "$(verify a wrongpassword1)"
L=$(link verify)
ok "التأكيد ينجح" "تم تأكيد البريد" "$(verify a longpassword1)"
ok "رابط التأكيد يستخدم مرة" "غير صالح" "$(get a "$L")"
ok "الدخول بعد التأكيد" "اشرح المشكلة" "$(login a a@test.local longpassword1)"
register b b@test.local longpassword1 >/dev/null; verify b longpassword1 >/dev/null; login b b@test.local longpassword1 >/dev/null
N=$(grep -c '^TO:' "$MAIL")
ok "استعادة لبريد غير مسجل: نفس الرد" "إن كان البريد مسجلاً" "$(post z p=forgot "$(token z forgot)" --form-string email=nobody@test.local)"
eq "ولا تُرسل رسالة" "$N" "$(grep -c "^TO:" "$MAIL")"
post z p=forgot "$(token z forgot)" --form-string email=b@test.local >/dev/null
L=$(link reset)
C=$(get z "$L" | grep -o 'value="[0-9a-f]\{64\}"' | head -1 | cut -d'"' -f2)
ok "تعيين كلمة مرور جديدة" "تم تعيين" "$(post z "$L" "$C" --form-string password=brandnewpass2)"
ok "الجلسات القديمة تبطل" "تسجيل الدخول" "$(get b p=tickets)"
ok "رابط الاستعادة يستخدم مرة" "غير صالح" "$(get z "$L")"
ok "الدخول بالجديدة" "اشرح المشكلة" "$(login b b@test.local brandnewpass2)"
no "الروابط لا تُخزن نصاً في الطابور" "p=reset" "$(sql 'SELECT payload FROM jobs')"

echo "== التذاكر والمساعد"
new(){ j=$1; s=$2; b=$3; shift 3; post "$j" p=tickets "$(token "$j")" --form-string "subject=$s" --form-string "body=$b" "$@"; }
R=$(new a دخول 'نسيت كلمة المرور')
ok "المساعد يحل من قاعدة المعرفة" "اضغط نسيت كلمة المرور" "$R"
ok "التذكرة تبقى مفتوحة" "<b>مفتوحة</b>" "$R"
R=$(new a مبلغ 'أريد استرجاع المبلغ')
ok "التحويل عند العجز" "<b>لدى المختصين</b>" "$R"
no "الملاحظة الداخلية مخفية عن العميل" "يحتاج صلاحية مالية" "$R"
ok "الموظف يرى سبب التحويل" "يحتاج صلاحية مالية" "$(get adm 'p=ticket&id=2')"
ok "إشعار الموظفين بالتحويل" "تذكرة حُوّلت للفريق: تذكرة #2" "$(cat "$MAIL")"
ok "تعطل الذكاء يحول التذكرة" "<b>لدى المختصين</b>" "$(new a x 'عطل-الخادم')"
ok "عزل العملاء" "التذكرة غير موجودة" "$(get b 'p=ticket&id=1')"
ok "منع العميل من صفحات الإدارة" "غير مسموح" "$(get a p=users)"
ok "رفض CSRF" "انتهت صلاحية النموذج" "$(post a p=tickets wrong --form-string subject=x --form-string body=y)"
no "منع XSS" "<script>alert" "$(post a 'p=ticket&id=1' "$(token a)" --form-string do=reply --form-string 'body=<script>alert(1)</script>')"
post adm 'p=ticket&id=2' "$(token adm)" --form-string do=reply --form-string 'body=تم الفحص' >/dev/null
ok "إشعار العميل برد الموظف" "رد جديد على تذكرتك #2" "$(cat "$MAIL")"
no "الإشعار لا يحمل محتوى التذكرة" "تم الفحص" "$(cat "$MAIL")"

echo "== المرفقات"
printf 'hello log' > "$T/log.txt"
printf '<html><script>alert(1)</script></html>' > "$T/evil.png"
head -c 6000000 /dev/zero | tr '\0' 'a' > "$T/big.txt"
R=$(new a مرفق 'هذا الملف' -F "files[]=@$T/log.txt")
ok "رفع مرفق مسموح" "log.txt" "$R"
ok "رفض نوع بمحتوى مخالف لامتداده" "الأنواع المسموحة" "$(new a e e -F "files[]=@$T/evil.png")"
ok "رفض الحجم الكبير" "حجم الملف" "$(new a e e -F "files[]=@$T/big.txt")"
ok "صاحب التذكرة ينزّل" "hello log" "$(get a 'p=file&id=1')"
ok "التنزيل كمرفق لا كصفحة" "Content-Disposition: attachment" "$(curl -s -D - -o /dev/null -b "$T/a" "$B?p=file&id=1")"
ok "عميل آخر لا ينزّل" "الملف غير موجود" "$(get b 'p=file&id=1')"
TID=$(sql 'SELECT ticket_id FROM attachments WHERE id = 1')
printf 'internal' > "$T/secret.txt"
post adm "p=ticket&id=$TID" "$(token adm)" --form-string do=reply --form-string body=n --form-string note=1 -F "files[]=@$T/secret.txt" >/dev/null
ok "مرفق الملاحظة الداخلية محجوب عن العميل" "الملف غير موجود" "$(get a 'p=file&id=2')"
no "واسمه لا يظهر له" "secret.txt" "$(get a "p=ticket&id=$TID")"

echo "== REST API"
KEY=$(post adm p=api "$(token adm)" --form-string do=key --form-string name=t | grep -o 'sk_[0-9a-f]\{48\}')
api(){ k=$1; shift; curl -s -H "Authorization: Bearer $k" "$@"; }
ok "رفض بلا مفتاح" "unauthorized" "$(curl -s "$A?r=tickets")"
ok "رفض مفتاح خاطئ" "unauthorized" "$(api sk_nope "$A?r=tickets")"
ok "Cookies الموقع لا تصادق API" "unauthorized" "$(curl -s -b "$T/adm" "$A?r=tickets")"
R=$(api "$KEY" -H 'Content-Type: application/json' -d '{"customer":{"email":"c@shop.test","name":"C"},"subject":"s","body":"نسيت كلمة المرور"}' "$A?r=tickets")
ok "إنشاء تذكرة بالمفتاح ورد المساعد" "اضغط نسيت" "$R"
APIID=$(json 'd["id"]' <<<"$R")
ok "المفتاح لا ينتحل موظفاً" "invalid customer" "$(api "$KEY" -H 'Content-Type: application/json' -d '{"customer":{"email":"admin@test.local"},"subject":"s","body":"b"}' "$A?r=tickets")"
no "الملاحظات لا تظهر في API" "يحتاج صلاحية مالية" "$(api "$KEY" "$A?r=ticket&id=2")"
ok "مرفق عبر API" "log.txt" "$(api "$KEY" -F body=x -F "files[]=@$T/log.txt" "$A?r=reply&id=$APIID")"

echo "== الودجت"
WS=$(post adm p=api "$(token adm)" --form-string do=secret | grep -o '<code dir="ltr">[0-9a-f]\{64\}' | grep -o '[0-9a-f]\{64\}')
ident(){ php -r 'require "examples/identity.php"; echo support_identity($argv[1], "W", $argv[2]);' "$1" "$2"; }
session(){ curl -s -H 'Content-Type: application/json' -d "{\"identity\":\"$1\"}" "$A?r=session"; }
ok "هوية بتوقيع خاطئ تُرفض" "invalid identity" "$(session "$(ident c@shop.test wrongsecret)")"
ok "هوية موظف تُرفض" "account not allowed" "$(session "$(ident admin@test.local "$WS")")"
WT=$(session "$(ident w@shop.test "$WS")" | json 'd["token"]')
R=$(api "$WT" -F subject=s -F body=مرحبا "$A?r=tickets"); ok "تذكرة من الودجت" '"id"' "$R"
ok "الودجت لا يرى تذاكر غيره" "not found" "$(api "$WT" "$A?r=ticket&id=$APIID")"
no "ولا بتمرير بريد غيره" '"subject":"s","status":"open","updated_at"' "$(api "$WT" "$A?r=tickets&email=c@shop.test" | grep -F "\"id\":$APIID,")"
ok "توكن معبوث به يُرفض" "unauthorized" "$(api "${WT}0" "$A?r=tickets")"
ok "الزوار مقفلون افتراضياً" "identity required" "$(session '')"
H=$(curl -s -D - -o /dev/null http://127.0.0.1:8990/widget.php)
ok "التضمين للمواقع المسموحة فقط" "frame-ancestors https://shop.example" "$H"
# هوية موثوقة لبريد سجّله غير صاحبه دون تأكيد: تُبطل كلمة مروره
register m victim@shop.test attackerpass1 >/dev/null
session "$(ident victim@shop.test "$WS")" >/dev/null
ok "منع الاستيلاء المسبق على الحساب" "غير صحيحة" "$(login m victim@shop.test attackerpass1)"

echo "== الطابور الخلفي"
sed -i "s/'queue'      => 'inline'/'queue'      => 'worker'/" "$SUPPORT_CONFIG"; sleep 3  # مهلة opcache
R=$(new a خلفي 'نسيت كلمة المرور')
ok "الطلب يعود فوراً دون رد" "المساعد يكتب" "$R"
BG=$(sql "SELECT MAX(id) FROM tickets")
php worker.php --once
ok "العامل يولّد الرد" "اضغط نسيت كلمة المرور" "$(get a "p=ticket&id=$BG")"
eq "الطابور فرغ" 0 "$(sql 'SELECT COUNT(*) FROM jobs')"
for i in 1 2 3 4 5 6; do api "$KEY" -H 'Content-Type: application/json' -d "{\"customer\":{\"email\":\"l$i@shop.test\"},\"subject\":\"s\",\"body\":\"نسيت كلمة المرور\"}" "$A?r=tickets" >/dev/null; done
for i in 1 2 3; do php worker.php --once & done; wait $(jobs -p | tail -3)
eq "ثلاثة عمال: رد واحد لكل تذكرة" 0 "$(sql "SELECT COUNT(*) FROM (SELECT t.id FROM tickets t JOIN messages m ON m.ticket_id = t.id AND m.kind = 'ai' WHERE t.id > $BG GROUP BY t.id HAVING COUNT(*) <> 1) x")"
eq "ولكل تذكرة رد" 6 "$(sql "SELECT COUNT(*) FROM messages WHERE kind = 'ai' AND ticket_id > $BG")"
new a منقطع 'نسيت كلمة المرور' >/dev/null
sql "UPDATE jobs SET status = 'running', attempts = 1, locked_until = 0 WHERE type = 'ai'"
php worker.php --once
ok "مهمة انقطعت تُحوّل لموظف ولا تُعاد" "انقطعت المعالجة" "$(sql "SELECT body FROM messages WHERE kind = 'note' ORDER BY id DESC LIMIT 1")"
sed -i "s/'queue'      => 'worker'/'queue'      => 'inline'/" "$SUPPORT_CONFIG"; sleep 3  # مهلة opcache

echo "== الحماية"
ok "منع SSRF" "رابط https عام" "$(post adm p=actions "$(token adm)" --form-string name=bad --form-string description=x --form-string url=https://127.0.0.1/x --form-string secret=123456789012345678901234)"
for i in 1 2 3 4 5 6; do R=$(login y b@test.local wrong); done
ok "قفل تخمين كلمة المرور" "محاولات كثيرة" "$R"
ok "TOTP يطابق RFC 6238" "287082" "$(php -r 'require "app/core.php"; echo totp_code("GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ", 1);')"

echo "== ما وجدته المراجعة الأمنية"
R=$(php tests/regress.php); echo "$R"; grep -q FAIL <<<"$R" && FAIL=1
eq "تأكدنا من تشغيل الفحوص" 4 "$(grep -c '^PASS' <<<"$R")"
NOTE=$(sql "SELECT a.id FROM attachments a JOIN messages m ON m.id = a.message_id WHERE m.kind = 'note' LIMIT 1")
ok "مفتاح API لا ينزّل مرفقات الملاحظات" "not found" "$(api "$KEY" "$A?r=attachment&id=$NOTE")"
WT=$(session "$(ident w@shop.test "$WS")" | json 'd["token"]')
sql "UPDATE users SET password_hash = 'changed' WHERE email = 'w@shop.test'"
ok "تغيير كلمة المرور يبطل توكن الودجت" "unauthorized" "$(api "$WT" "$A?r=tickets")"
ok "نطاق طلب غير المرخص يُرفض" "service unavailable" "$(api "$KEY" -H 'Host: other.example' "$A?r=tickets")"

echo "== استمرارية الترخيص"
old(){ sql "UPDATE settings SET value = '0' WHERE name = 'license_checked'"; }
touch "$LIC_DOWN"; old
ok "تعطل خادم الترخيص: مهلة سماح" "اشرح المشكلة" "$(get a p=tickets)"
sql "UPDATE settings SET value = '1' WHERE name = 'license_ok_at'"
ok "انتهاء المهلة يوقف الخدمة" "الخدمة غير متاحة" "$(get a p=tickets)"
rm "$LIC_DOWN"; old; get a p=tickets >/dev/null
ok "عودة الخادم تعيد الخدمة" "اشرح المشكلة" "$(get a p=tickets)"
touch "$LIC_REVOKE"; old
ok "الإلغاء من الخادم يوقف فوراً" "الخدمة غير متاحة" "$(get a p=tickets)"
sql "UPDATE settings SET value = 'eyJ4IjoxfQ.AAAA' WHERE name = 'license_token'"
ok "توكن مزور يُرفض" "الخدمة غير متاحة" "$(get a p=tickets)"

no "لا أخطاء PHP" "PHP Warning" "$(cat "$T"/app.log)"
no "لا أخطاء قاتلة" "Fatal" "$(cat "$T"/app.log)"
grep -E "Warning|Fatal|Deprecated|Exception" "$T/app.log" | head -5
exit $FAIL
