<?php
// Yıl Özeti: dönem seçimi (Aralık / Ocak), veriden slayt üretimi, boş veride çökmeme, ad kaçışı, yıl filtresi
// ve Genel Bakış bağlantısı. Aynı denetim 4 süreçte eşzamanlı koşar.
$root = dirname(__DIR__);
$mod = 'file://'.$root.'/public/year-review.js';
$js = <<<JS
globalThis.document = {documentElement: {lang: "tr"}};
const m = await import(process.argv[2]);
const ok = (c, msg) => { if (!c) { console.log("HATA: " + msg); process.exit(1); } };
ok(m.season(new Date(2026, 11, 17)).year === 2026 && m.season(new Date(2026, 11, 17)).to === "2026-12-17", "aralik donemi");
const jan = m.season(new Date(2027, 0, 9)); ok(jan.year === 2026 && jan.from === "2026-01-01" && jan.to === "2026-12-31", "ocak donemi");
ok(m.season(new Date(2026, 5, 1)) === null, "haziran gosterilmez");
const esc = s => String(s).replace(/[&<>"']/g, c => ({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));
const api = {tr: esc, money: v => "₺" + v.toFixed(2), clinic: "<img src=x onerror=alert(1)> Klinik"};
const per = {year: 2026, from: "2026-01-01", to: "2026-12-17"};
const full = {kpi: {revenue: 8484000, count: 54, avgTicket: 157111, customers: 25, newCustomers: 20, returningCustomers: 5, exams: 34, appointments: {total: 38, online: 2}},
  previous: {kpi: {revenue: 4000000}},
  timeline: Array.from({length: 12}, (_, i) => ({key: "2026-" + String(i + 1).padStart(2, "0"), revenue: i * 1000, count: i})),
  weekday: [{name: "Pazartesi", count: 3}, {name: "Perşembe", count: 9}],
  patients: {active: 40, new: 12, exams: 34, surgeries: 4, labs: 2, species: [{name: "Kedi", active: 19}, {name: "Köpek", active: 21}], vaccines: {done: 32, byName: [{name: "Kuduz", count: 9}]}, examTypes: [{name: "Kaşıntı", count: 4}], breeds: [{name: "Tekir", count: 5}]},
  services: {byRevenue: [{name: "Genel muayene", count: 28}]}, products: {byQty: [{name: "Mama", qty: 8}]},
  staff: [{name: "Vet. Hek. <b>Ayşe</b> Yılmaz", exams: 15, appointments: 11}]};
const S = m.buildSlides(full, [{title: "Yeni özellik X", body: "Açıklama"}, {title: "Muayene Asistanı", body: "tekrar"}], api, per);
ok(S.length === 10, "tam veri 10 slayt, gelen " + S.length);
const all = S.map(s => s.html).join("");
ok(!all.includes("<img src=x") && !all.includes("<b>Ayşe"), "adlar kaçışlı olmalı");
ok(all.includes("Yeni özellik X") && (all.match(/Muayene Asistanı/g) || []).length === 1, "yönetim notu eklenir, tekrar edilmez");
ok(S.find(s => s.tone === "gold").say.includes("112"), "ciro büyümesi seslendirilir");
ok(S.every(s => typeof s.say === "string"), "her slaytta seslendirme metni");
const empty = m.buildSlides({}, [], api, {year: 2031, from: "2031-01-01", to: "2031-12-31"});
ok(empty.length === 2 && empty[0].html.includes("2") && empty.at(-1).outro, "bos veride giris+kapanis, gelen " + empty.length);
console.log("OK");
JS;
$file = tempnam(sys_get_temp_dir(), 'yr').'.mjs';
file_put_contents($file, $js);
$procs = [];
for ($i = 0; $i < 4; $i++) $procs[] = popen('node '.escapeshellarg($file).' '.escapeshellarg($mod).' 2>&1', 'r');
$fail = 0;
foreach ($procs as $p) { $out = trim(stream_get_contents($p)); pclose($p); if ($out !== 'OK') { echo $out, "\n"; $fail++; } }
@unlink($file);
$index = file_get_contents($root.'/public/index.php');
if (!str_contains($index, "isset(\$_GET['year'])") || !str_contains($index, "strncmp((string)\$row['updated'],\$year,4)===0")) { echo "HATA: releases yıl filtresi\n"; $fail++; }
$app = file_get_contents($root.'/public/app.js');
if (substr_count($app, 'tt==="overview"&&vzYr(e)') !== 1 || substr_count($app, 'import("./year-review.js?v=1")') !== 1) { echo "HATA: Genel Bakış bağlantısı\n"; $fail++; }
if ($fail) exit(1);
echo "year-review: TAMAM\n";
