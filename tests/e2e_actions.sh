#!/usr/bin/env bash
# Sanad | سَنَد
# --------------------------------------------------------------
# File        : e2e_actions.sh
# Description : أداة مساعدة: e2e_actions
# Version     : 2.0.0
# Author      : خضر الحليفي — https://alrase.site
# Copyright   : © alrase.site — جميع الحقوق محفوظة
# ==============================================================
# مسار الإجراءات كاملاً بلا تعديل على الكود: HTTPS وشهادة متحقق منها وتوقيع HMAC ونظام طلبات بقاعدة بيانات.
# يحتاج root (يضيف عنوان IP مؤقتاً وسطراً في /etc/hosts) على جهاز اختبار فقط.
set -u
[ "$(id -u)" = 0 ] || { echo "يحتاج root"; exit 2; }
. "$(dirname "$0")/lib.sh"
IP=203.0.113.10; HOST=orders.test
cp /etc/hosts "$T/hosts.bak"; echo "$IP $HOST" >> /etc/hosts; ip addr add $IP/32 dev lo
trap 'cp "$T/hosts.bak" /etc/hosts; ip addr del $IP/32 dev lo; cleanup' EXIT
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -keyout "$T/key.pem" -out "$T/cert.pem" -subj "/CN=$HOST" -addext "subjectAltName=DNS:$HOST" 2>/dev/null
SECRET=$(php -r 'echo bin2hex(random_bytes(24));')
export ORDERS_DB="$T/orders.sqlite" ACTION_SECRET=$SECRET
php -r '$d=new PDO("sqlite:".getenv("ORDERS_DB")); $d->exec("CREATE TABLE orders(id TEXT PRIMARY KEY, customer_email TEXT, status TEXT)"); $d->exec("INSERT INTO orders VALUES (\x27100\x27,\x27a@test.local\x27,\x27shipped\x27),(\x27200\x27,\x27victim@test.local\x27,\x27paid\x27),(\x27300\x27,\x27a@test.local\x27,\x27paid\x27)");'
order(){ php -r '$d=new PDO("sqlite:".getenv("ORDERS_DB")); echo $d->query("SELECT status FROM orders WHERE id=".(int)$argv[1])->fetchColumn();' "$1"; }

ADMIN_PW=$(php install.php admin@test.local | grep -o '[0-9a-f]\{18\}')
serve ai -S 127.0.0.1:8991 tests/mock_ai.php
serve lic -S 127.0.0.1:8992 tests/mock_license.php
serve orders -S 127.0.0.1:8993 examples/action-receiver.php
python3 -I tests/tls_front.py $IP "$T/cert.pem" "$T/key.pem" >"$T/tls.log" 2>&1 & PIDS="$PIDS $!"
serve app -d curl.cainfo="$T/cert.pem" -S 127.0.0.1:8990 -t public
sleep 1.5
login(){ post "$1" p=login "$(token "$1" login)" --form-string "email=$2" --form-string "password=$3"; }
login adm admin@test.local "$ADMIN_PW" >/dev/null
post adm p=license "$(token adm)" --form-string key=GOOD-KEY >/dev/null
for a in "order_status 0" "refund_order 1"; do
  set -- $a
  post adm p=actions "$(token adm)" --form-string name=$1 --form-string description=$1 --form-string url=https://$HOST:8443/ --form-string params=order_id --form-string secret=$SECRET $([ $2 = 1 ] && echo --form-string needs_confirm=1) >/dev/null
done
sql "UPDATE users SET verified = 1" >/dev/null 2>&1
post a p=register "$(token a register)" --form-string name=a --form-string email=a@test.local --form-string password=longpassword1 >/dev/null
sql "UPDATE users SET verified = 1"
login a a@test.local longpassword1 >/dev/null
new(){ post a p=tickets "$(token a)" --form-string subject=s --form-string "body=$1"; }

ok "إجراء قراءة ينفذ على النظام الحقيقي" "حالة الطلب 100: shipped" "$(new 'حالة-الطلب 100')"
ok "طلب عميل آخر يرفضه النظام" "HTTP 404" "$(new 'حالة-الطلب 200')"
R=$(new 'ارجع-الطلب 300')
ok "الاسترجاع ينتظر التأكيد" "تأكيد مطلوب" "$R"
eq "ولم يتغير شيء قبل التأكيد" paid "$(order 300)"
no "المعاملات غير المعلنة لا تُعرض ولا تُرسل" "injected" "$R"
TID=$(sql 'SELECT MAX(ticket_id) FROM confirmations'); CID=$(sql 'SELECT MAX(id) FROM confirmations')
C=$(token a)
confirm(){ post a "p=ticket&id=$TID" "$C" --form-string do=confirm --form-string cid=$CID --form-string answer=yes; }
ok "بعد التأكيد ينفذ" "تم استرجاع الطلب 300" "$(confirm)"
eq "وتغيرت قاعدة النظام" refunded "$(order 300)"
confirm >/dev/null
eq "إعادة إرسال التأكيد لا تكرر التنفيذ" 1 "$(sql "SELECT COUNT(*) FROM audit_log WHERE action = 'action.run' AND detail LIKE 'refund_order%'")"
echo "-- فحص النظام المستقبل مباشرة (tools/probe_action.php)"
php -d curl.cainfo="$T/cert.pem" tools/probe_action.php https://$HOST:8443/ order_status a@test.local '{"order_id":"100"}' || FAIL=1
sql "UPDATE actions SET secret_enc = secret_enc" >/dev/null
# شهادة غير موثوقة: لا يُرسل شيء
kill $(echo $PIDS | awk '{print $NF}'); sleep 0.5
serve app -S 127.0.0.1:8990 -t public; sleep 1
ok "شهادة غير موثوقة تُرفض" "لم يصل رد من النظام" "$(new 'حالة-الطلب 100')"
no "لا أخطاء PHP" "Fatal" "$(cat "$T/app.log")"
exit $FAIL
