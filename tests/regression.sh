#!/bin/bash
# Regresyon kalkanı: tüm PHP/JS testlerini paralel koşar, sonucu tests/regression-baseline.txt ile karşılaştırır.
# Tabanda GEÇTİ olan bir test KALDI'ya düşerse çıkış kodu 1 olur ve teslim yapılmaz.
#   bash tests/regression.sh            → karşılaştır
#   bash tests/regression.sh --kaydet   → geçen testleri yeni taban olarak yaz (yalnız bilinçli olarak)
# Gereken: yerel MariaDB'de şifresiz root@127.0.0.1 (yalnızca test makinesinde).
set -uo pipefail
cd "$(dirname "$0")/.."
ROOT=$PWD
OUT=$(mktemp -d)
P=${PARALEL:-6}
sql=(mariadb -h127.0.0.1 -uroot)
SCHEMA_TESTS=" core scale concurrency cold reminder-scan "
MOCK_TESTS=" addon-load sms-spam-guard sms-turkish sms-provider sms-report sms-switch-queue sms-pump sms-priority server-tick sms-bulk-pace sms-compliance "

one() { # $1 = test dosyası, $2 = lane
  local f=$1 n; n=$(basename "$f"); n=${n%.*}
  local db="rg_${n//-/_}" st; st=$(mktemp -d)
  "${sql[@]}" -e "DROP DATABASE IF EXISTS $db; CREATE DATABASE $db CHARACTER SET utf8mb4;"
  if [[ $SCHEMA_TESTS == *" $n "* ]]; then
    "${sql[@]}" "$db" < database/schema.sql
    for m in database/migrations/*.sql; do "${sql[@]}" "$db" < "$m"; done
  fi
  local t0=$SECONDS rc arg=""
  if [ "$n" = finance ]; then arg=$(mktemp); node tests/finance-fixtures.mjs "$arg" >/dev/null 2>&1; fi
  VETNET_TEST_DSN="mysql:host=127.0.0.1;dbname=$db;charset=utf8mb4" VETNET_STORAGE="$st" \
    timeout 900 php -d memory_limit=1G "$f" $arg > "$OUT/$n.log" 2>&1; rc=$?; [ -n "$arg" ] && rm -f "$arg"
  "${sql[@]}" -e "DROP DATABASE IF EXISTS $db;"; rm -rf "${st:?}"
  if [ $rc -eq 0 ]; then echo "GEÇTİ $n $((SECONDS-t0))s"; else echo "KALDI $n $((SECONDS-t0))s"; fi > "$OUT/$n.res"
}
export -f one; export OUT SCHEMA_TESTS; export -n sql

# 1) Sözdizimi
syn=0
for f in src/*.php src/*/*.php public/*.php bin/*.php tests/*.php; do [ -f "$f" ] || continue; php -l "$f" >/dev/null 2>&1 || { echo "SÖZDİZİMİ $f"; syn=1; }; done
js=$(mktemp -d)
for f in public/*.js; do cp "$f" "$js/$(basename "$f" .js).mjs"; node --check "$js/$(basename "$f" .js).mjs" 2>/dev/null || { echo "SÖZDİZİMİ $f"; syn=1; }; done
rm -rf "${js:?}"
for f in public/ui-copy/*.json src/data/*.json; do php -r 'json_decode(file_get_contents($argv[1]),false,512,JSON_THROW_ON_ERROR);' "$f" 2>/dev/null || { echo "JSON $f"; syn=1; }; done

# 2) Paralel PHP testleri (sahte SMS sağlayıcısı gerekenler ayrı şeritte, sırayla)
ls tests/*.php | grep -v -e bootstrap -e netgsm-mock | while read -r f; do n=$(basename "$f" .php); [[ $MOCK_TESTS == *" $n "* ]] || echo "$f"; done \
  | xargs -P "$P" -I{} bash -c 'sql=(mariadb -h127.0.0.1 -uroot); one "$@"' _ {} &
for n in $MOCK_TESTS; do [ -f "tests/$n.php" ] || continue
  ms=$(mktemp); MOCK_STATE=$ms php -S 127.0.0.1:18980 tests/netgsm-mock.php >/dev/null 2>&1 & mp=$!; sleep 0.7
  one "tests/$n.php"; kill $mp 2>/dev/null; wait $mp 2>/dev/null; rm -f "$ms"; done
# 3) Node testleri
for f in tests/*.mjs; do n=$(basename "$f" .mjs); [ "$n" = finance-fixtures ] && continue
  t0=$SECONDS; if timeout 300 node "$f" > "$OUT/$n.log" 2>&1; then echo "GEÇTİ $n $((SECONDS-t0))s"; else echo "KALDI $n $((SECONDS-t0))s"; fi > "$OUT/$n.res"; done
wait

cat "$OUT"/*.res | sort -k2 > "$OUT/all"
gec=$(grep -c '^GEÇTİ' "$OUT/all"); kal=$(grep -c '^KALDI' "$OUT/all")
echo "Toplam: $gec geçti, $kal kaldı (günlükler: $OUT)"
B=tests/regression-baseline.txt
if [ "${1:-}" = --kaydet ]; then grep '^GEÇTİ' "$OUT/all" | awk '{print $2}' > "$B"; echo "Taban yazıldı: $(wc -l < "$B") test"; exit $syn; fi
bozuk=0
while read -r n; do grep -q "^GEÇTİ $n " "$OUT/all" || { echo "REGRESYON: $n (tabanda geçiyordu)"; tail -8 "$OUT/$n.log" 2>/dev/null | sed 's/^/    /'; bozuk=1; }; done < "$B"
grep '^KALDI' "$OUT/all" | while read -r _ n _; do grep -qx "$n" "$B" || echo "bilinen/yeni kalan: $n"; done
[ $syn -eq 0 ] && [ $bozuk -eq 0 ] && echo "KALKAN: TAMAM" || { echo "KALKAN: DURDUR"; exit 1; }
