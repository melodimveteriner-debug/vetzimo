<?php
declare(strict_types=1);
// Raporlarda şube kapsamı ve doğrudan açılış güvenliği (veritabanı gerekmez).
// 1) Uygulama verisi gelince ilk ekran, app.js'in geri kalanı yüklenmeden çizilir: ilk çizimde kullanılan sabitler
//    (gün adları, şablon anahtar kelimeleri) açılış noktasından ÖNCE tanımlı olmalı; yoksa #reports/sales ve #templates
//    doğrudan açılınca "Klinik paneli başlatılamadı" hatası çıkar.
// 2) Şube seçici veri gruplarını değil gerçek şubeleri listeler ("ortak kayıt" kullanan şubeler de ayrı seçilir);
//    seçim "Tüm şubeler" ya da tek şubedir ve Rapor Merkezi, İşletme Analizi, Satış/Kasa/diğer raporlar aynı seçimi paylaşır.
function ok(bool $v, string $m): void { if (!$v) { fwrite(STDERR, "HATA: $m\n"); exit(1); } }
$root = dirname(__DIR__).'/public/';
$app = (string)file_get_contents($root.'app.js');
$boot = strpos($app, 'finally{$a=!1,pe()}');
ok($boot !== false, 'Açılış noktası bulunamadı');
foreach (['vzDayL=', 'vzDayS=', 'vzTplWords='] as $name) {
    $at = strpos($app, $name);
    ok($at !== false && $at < $boot, "$name açılıştan önce tanımlı olmalı (doğrudan açılan rapor sayfası çöker)");
    ok(substr_count($app, $name) === 1, "$name tek bir yerde tanımlı olmalı");
}
ok(!preg_match('/^const vzTplWords=/m', $app), 'vzTplWords const olmamalı (ilk çizimde erişim hatası)');
// Şube seçici: gerçek şubeler + "Tüm şubeler"
ok(str_contains($app, 'function vzRepGroups(){let g=new Map;for(let b of (U.branches||[]).filter(x=>x&&x.status!=="Pasif"))g.set(b.id,[b.name||b.id]);return g}'), 'Şube seçici gerçek şubeleri listelemeli');
ok(str_contains($app, 'function vzRepData(id)'), 'Seçilen şubenin veri grubu bulunmalı');
ok(str_contains($app, 't.branch===(sc?vzRepData(sc):Ge)'), 'Seçili şubenin kayıtları veri grubundan okunmalı');
ok(str_contains($app, 'let v=Y(e),sc=globalThis.vzRBr||"";if(sc==="*")return v;let at=sc||Se;'), 'Ortak kayıtlı şubede satışlar işlem yapılan şubeye göre ayrılmalı');
ok(str_contains($app, 'function vzGroupMulti(g=Ge)'), 'Ortak kayıt grubu seçili şubeye göre bulunmalı');
ok(str_contains($app, '<option value="*" ${v==="*"?"selected":""}>${p(ae("Tüm şubeler"))}</option>'), '"Tüm şubeler" seçeneği olmalı');
ok(str_contains($app, '<div class="report-filters">${vzRepBranchSel()}'), 'Rapor filtrelerinde şube seçici olmalı');
ok(substr_count($app, 'branch:()=>vzRepRcBranch(),setBranch:v=>vzSetRepBranch(v||"*")') === 2, 'Rapor Merkezi ve İşletme Analizi ortak şube seçimini kullanmalı');
ok(str_contains($app, 'report-center.js?v=6') && str_contains($app, 'business-reports.js?v=8'), 'Rapor modül sürümleri yenilenmeli');
$rc = (string)file_get_contents($root.'report-center.js');
$br = (string)file_get_contents($root.'business-reports.js');
ok(str_contains($rc, 'st.branch = e.target.value; api.setBranch?.(st.branch);'), 'Rapor Merkezi şube seçimini kaydetmeli');
ok(str_contains($br, 'st.branch = e.target.value; api.setBranch?.(st.branch);'), 'İşletme Analizi şube seçimini kaydetmeli');
foreach (['Tüm şubeler', 'Şube', 'Rapor şubesi'] as $k) {
    foreach (glob($root.'ui-copy/*.json') as $f) {
        $j = json_decode((string)file_get_contents($f), true);
        ok(is_array($j) && isset($j[$k]) && $j[$k] !== '', basename($f).": '$k' çevirisi eksik");
    }
}
echo "report-branch-scope: tamam\n";
