# Sanad | سَنَد
# --------------------------------------------------------------
# File        : lib.sh
# Description : أداة مساعدة: lib
# Version     : 2.0.0
# Author      : خضر الحليفي — https://alrase.site
# Copyright   : © alrase.site — جميع الحقوق محفوظة
# ==============================================================
# إعداد مشترك: نسخة مؤقتة من السكربت بمفتاح ترخيص اختباري
SRC=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
T=$(mktemp -d); export T_DIR="$T"; APP="$T/app_copy"; mkdir "$APP"
cp -r "$SRC"/{app,public,config,tests,tools,examples,install.php,worker.php} "$APP"/
cd "$APP"
unset http_proxy https_proxy HTTP_PROXY HTTPS_PROXY all_proxy ALL_PROXY
read -r LIC_PK LIC_SK < <(php -r '$k=sodium_crypto_sign_keypair(); echo base64_encode(sodium_crypto_sign_publickey($k))," ",base64_encode(sodium_crypto_sign_secretkey($k)),"\n";')
export LIC_SK LIC_REVOKE="$T/revoke" LIC_DOWN="$T/down"
cat > app/license_config.php <<EOC
<?php return ['product' => 'ai-support-desk', 'public_key' => '$LIC_PK', 'api_url' => 'http://127.0.0.1:8992/'];
EOC
export SUPPORT_CONFIG="$T/config.php"
php -r '
$s = file_get_contents("config/config.sample.php"); $t = getenv("T_DIR");
$s = str_replace("CHANGE_ME", bin2hex(random_bytes(32)), $s);
$s = str_replace("https://support.example.com", "http://127.0.0.1:8990", $s);
$s = str_replace("\x27sqlite:\x27 . __DIR__ . \x27/../storage/support.sqlite\x27", var_export(getenv("TEST_DSN") ?: "sqlite:$t/db.sqlite", true), $s);
if (getenv("TEST_DSN")) $s = str_replace(["\x27db_user\x27    => null", "\x27db_pass\x27    => null"], ["\x27db_user\x27 => \x27support\x27", "\x27db_pass\x27 => \x27testpass\x27"], $s);
$s = str_replace("\x27force_https\x27=> true", "\x27force_https\x27=> false", $s);
$s = str_replace("getenv(\x27ANTHROPIC_API_KEY\x27) ?: \x27\x27", "\x27test\x27", $s);
$s = str_replace("https://api.anthropic.com/v1/messages", "http://127.0.0.1:8991/", $s);
$s = str_replace("\x27origins\x27      => []", "\x27origins\x27      => [\x27https://shop.example\x27]", $s);
$s = str_replace("\x27max_bytes\x27", "\x27dir\x27 => \x27$t/uploads\x27, \x27max_bytes\x27", $s);
$s = str_replace("\x27driver\x27     => \x27log\x27,", "\x27driver\x27 => \x27log\x27, \x27log_file\x27 => \x27$t/mail.log\x27,", $s);
file_put_contents(getenv("SUPPORT_CONFIG"), $s);'
MAIL="$T/mail.log"; touch "$MAIL"
B=http://127.0.0.1:8990/index.php; A=http://127.0.0.1:8990/api.php
FAIL=0; PIDS=""
ok(){ if grep -qF -- "$2" <<<"$3"; then echo "PASS $1"; else echo "FAIL $1"; FAIL=1; fi; }
eq(){ if [ "$2" = "$3" ]; then echo "PASS $1"; else echo "FAIL $1 (المتوقع $2 والناتج $3)"; FAIL=1; fi; }
no(){ if grep -qF -- "$2" <<<"$3"; then echo "FAIL $1"; FAIL=1; else echo "PASS $1"; fi; }
get(){ curl -s -L -c "$T/$1" -b "$T/$1" "$B?$2"; }
token(){ get "$1" "p=${2:-account}" | grep -o 'name="csrf" value="[0-9a-f]*"' | head -1 | grep -o '[0-9a-f]\{64\}'; }
post(){ j=$1; u=$2; c=$3; shift 3; curl -s -L -c "$T/$j" -b "$T/$j" --form-string "csrf=$c" "$@" "$B?$u"; }
link(){ grep -o "p=$1&t=[0-9a-f]*" "$MAIL" | tail -1; }
sql(){ php -r 'require "app/bootstrap.php"; $r = q($argv[1]); if ($r->columnCount()) foreach ($r as $x) echo implode("|", $x), "\n";' "$1"; }
json(){ python3 -I -c 'import sys,json; d=json.load(sys.stdin); print(eval(sys.argv[1],{"d":d}))' "$1"; }
cleanup(){ kill $PIDS 2>/dev/null; rm -rf "$T"; }
trap cleanup EXIT
serve(){ php "${@:2}" >>"$T/$1.log" 2>&1 & PIDS="$PIDS $!"; }
