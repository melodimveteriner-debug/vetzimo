<?php
declare(strict_types=1);
// Yatış "Exitus (Ex)" durumu:
// - kaydedilmiş bekleyen bakım talimatları exitus kaydında sunucuda iptale çevrilir (kapatan kişi + saat mühürlenir), uygulanmış
//   ve iptal edilmiş talimatlar olduğu gibi kalır; exitus kaydına yeni bekleyen talimat eklenemez;
// - Taburcu / İptal kuralı değişmedi (bekleyen talimat varken kapatılamaz);
// - aynı işlem 8 süreçte aynı anda çalıştırıldığında sonuç her süreçte birebir aynıdır (paylaşılan durum yok);
// - exitus hastayı otomatik vefat (pasif) yapar → sunucu tüm otomatik bildirimleri durdurur; randevu/takip iptali yalnız o alana
//   yazma izni varsa yapılır (yatış kaydı asla reddedilmez); taziye mesajı otomatik GİTMEZ, kart kapandıktan sonra yalnız önerilir;
// - ön yüz: durum listesi, çıkış (ölüm) saati zorunluluğu, aktif yatış listelerinden düşme, kapanmış sayılma, 6 sn ortada (X ile kapatılabilir)
//   destek mesajı (yalnız durum ilk kez exitus olduğunda), sürüm etiketleri ve 13 dil.
use VetNet\Cpanel\StayCarePlan;
use VetNet\Cpanel\PatientIdentity;
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$actor=['name'=>'Test Hekim','partner_id'=>'p','role'=>'dealer'];
$now=1797238800;
$orders=fn(array $list)=>json_encode($list,JSON_UNESCAPED_UNICODE);
$prev=(object)['id'=>'s1','patient'=>'pt1','status'=>'Yatışta','start'=>'2026-12-10T09:00','end'=>'','careOrders'=>$orders([
  ['id'=>'o1','due'=>'2026-12-11T08:00','text'=>'Sıvı tedavisi','status'=>'pending','createdBy'=>'A','createdAt'=>'2026-12-10T09:00:00+00:00'],
  ['id'=>'o2','due'=>'2026-12-11T10:00','text'=>'Antibiyotik','status'=>'done','createdBy'=>'A','createdAt'=>'2026-12-10T09:00:00+00:00','closedBy'=>'B','closedAt'=>'2026-12-11T10:05:00+00:00'],
  ['id'=>'o3','due'=>'2026-12-11T12:00','text'=>'Ağrı kesici','status'=>'pending','createdBy'=>'A','createdAt'=>'2026-12-10T09:00:00+00:00'],
])];
$run=function(string $status,?array $extra=null) use ($prev,$actor,$now): object {
  $s=clone $prev; $s->status=$status; $s->end='2026-12-12T20:00';
  if ($extra) { $l=json_decode($prev->careOrders,true); $l[]=$extra; $s->careOrders=json_encode($l,JSON_UNESCAPED_UNICODE); }
  StayCarePlan::seal($s,$prev,$actor,$now); return $s;
};
if (($argv[1]??'')==='child') { echo $run('Exitus (Ex)')->careOrders; exit(0); }

// 1) Exitus: bekleyen talimatlar iptal, uygulanan korunur
$s=$run('Exitus (Ex)');
$by=array_column(json_decode($s->careOrders,true),null,'id');
ok($by['o1']['status']==='cancelled' && $by['o3']['status']==='cancelled','exitusta bekleyen talimat iptal edilmedi');
ok($by['o1']['closedBy']==='Test Hekim' && $by['o1']['closedAt']===gmdate('c',$now),'iptal eden kişi/saat mühürlenmedi');
ok($by['o2']['status']==='done' && $by['o2']['closedBy']==='B','uygulanmış talimat değişti');
// Yeni bekleyen talimat exitus kaydına eklenemez
$f=false; try { $run('Exitus (Ex)',['id'=>'o9','due'=>'2026-12-12T09:00','text'=>'Yeni','status'=>'pending']); } catch (RuntimeException) { $f=true; }
ok($f,'exitus kaydına yeni bekleyen talimat eklendi');
// 2) Taburcu / İptal davranışı değişmedi
foreach (['Taburcu','İptal'] as $st) { $f=false; try { $run($st); } catch (RuntimeException $e) { $f=str_contains($e->getMessage(),'bekleyen talimatları'); } ok($f,$st.' kuralı değişti'); }
// Yatışta: hiçbir şey değişmez
$y=$run('Yatışta'); ok(count(array_filter(json_decode($y->careOrders,true),fn($o)=>$o['status']==='pending'))===2,'yatışta talimatlar değişti');

// 3) Paralel: 8 süreç aynı anda, sonuç birebir aynı
$procs=[]; $pipes=[];
for ($i=0;$i<8;$i++) $procs[$i]=proc_open([PHP_BINARY,__FILE__,'child'],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i]);
$outs=[]; foreach ($procs as $i=>$p) { $outs[]=stream_get_contents($pipes[$i][1]); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($p); ok($err==='','alt süreç hatası: '.$err); }
ok(count(array_unique($outs))===1 && $outs[0]===$s->careOrders,'paralel sonuçlar farklı');

// 4) Ön yüz kaynak denetimi
$root=dirname(__DIR__);
$app=file_get_contents($root.'/public/app.js'); $model=file_get_contents($root.'/public/model.js');
ok(str_contains($app,'values:["Planlandı","Yatışta","Taburcu","Exitus (Ex)","İptal"]') && str_contains($model,'values:["Planlandı","Yatışta","Taburcu","Exitus (Ex)","İptal"]'),'durum listesinde Exitus yok');
ok(str_contains($app,'a.status==="Exitus (Ex)"&&!a.end') && str_contains($model,'row.status === "Exitus (Ex)" && !row.end'),'exitus için ölüm saati zorunlu değil');
ok(substr_count($app,'t==="stays"&&s.status==="Exitus (Ex)"&&a?.status!=="Exitus (Ex)"&&vzExitusNote(s)')===1 && substr_count($app,'function vzExitusNote(')===1,'kaydetmede destek mesajı yok veya mükerrer');
ok(str_contains($app,'n.classList.add("out");setTimeout(()=>{n.remove();vzExitusAfter(st)},460)},tm=setTimeout(close,6000)') && str_contains($app,'place-items:center'),'mesaj ortada 6 sn değil');
ok(str_contains($app,'<button type="button" class="vz-exitus-x">×</button>') && str_contains($app,'c.querySelector(".vz-exitus-x").addEventListener("click",close)') && str_contains($app,'e.key==="Escape"&&close()') && str_contains($app,'if(done)return;done=1;clearTimeout(tm)') && str_contains($app,'.vz-exitus-card{position:relative;pointer-events:auto}'),'X kapatma düğmesi yok, tıklanamıyor veya kapanış iki kez çalışabilir');
ok(str_contains($app,'s.status!=="Exitus (Ex)"&&s.status!=="İptal"') && str_contains($app,'st.status==="Exitus (Ex)"||!st.start'),'exitus aktif yatış listelerinden düşmüyor');
ok(str_contains(file_get_contents($root.'/public/stay-care.js'),'["Taburcu", "Exitus (Ex)", "İptal"]') && str_contains(file_get_contents($root.'/public/patient-records.js'),'"Exitus (Ex)"'),'exitus kapanmış sayılmıyor');
ok(str_contains($app,'e==="Exitus (Ex)"?"exitus"') && str_contains(file_get_contents($root.'/public/style.css'),'.badge.exitus{') && str_contains(file_get_contents($root.'/public/style.css'),'html[data-theme=dark] .badge.exitus{'),'exitus durum etiketi yok');
ok(str_contains($app,'W("patients",st.patient)?.name)||st.strayName') && !preg_match('~vzExitus[^\n]{0,400}\bpn\(~',$app),'kartta hasta adı yolu yanlış');
ok(str_contains($app,'stay-care.js?v=r70') && str_contains($app,'patient-records.js?v=5'),'modül sürüm etiketi güncellenmedi');
ok(PatientIdentity::inactive((object)['deceased'=>'Evet','status'=>'Pasif']) && !PatientIdentity::inactive((object)['status'=>'Aktif']),'vefat hasta bildirim dışı değil');
ok(substr_count($app,'function vzExitusState(')===1 && substr_count($app,'t==="stays"?vzExitusState(vzStrayState(s,a),s,a):')===1,'exitus hastayı vefat yapmıyor');
ok(str_contains($app,'deceased:"Evet",status:"Pasif",deathDate:d') && str_contains($app,'d>n&&(d=n)') && str_contains($app,'pt.deceased==="Evet"||pt.mergedInto')&&str_contains($app,'catch(e){console.warn("exitus",e);globalThis.vzExitusPt=null;return state}'),'vefat işaretleme kuralı eksik');
ok(str_contains($app,'H("appointments")&&ne(S,Fe("appointments"),!0)') && str_contains($app,'if(vzCa)for(let r of s.appointments)') && str_contains($app,'if(vzCf)for(let r of s.followups)'),'randevu/takip iptali izin denetimsiz');
ok(str_contains($app,'globalThis.vzExitusHold?globalThis.vzExitusPt=a.id:setTimeout(()=>vzCondolence(a.id),1200)') && str_contains($app,'id&&id===st?.patient&&typeof vzCondolence=="function"&&vzCondolence(id)'),'taziye önerisi kart sonrasına ertelenmiyor');
preg_match('~function vzCondolence\(id\)\{.*?\n~s',$app,$cm); ok(!empty($cm[0]) && !preg_match('~vzCondolence\(id\)\{[^\n]{0,200}Ye\(~',$cm[0]),'taziye otomatik gönderiliyor');
preg_match('~var vzExitusMsgs=(\[.*?\]);~u',$app,$m); $msgs=json_decode($m[1]??'[]',true);
ok(count($msgs)>=5,'destek mesajları eksik');
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $lang) {
  $d=json_decode((string)file_get_contents($root.'/public/ui-copy/'.$lang.'.json'),true);
  foreach (array_merge($msgs,['Exitus (Ex)','Exitus letalis: hastanın yaşamını yitirmesi','Exitus kaydı için ölüm tarihi ve saatini çıkış alanına girin.','Yatış sırasında exitus (Ex)']) as $k) ok(isset($d[$k]) && $d[$k]!=='','çeviri eksik '.$lang.': '.$k);
}
echo "Exitus: tamam\n";
