<?php
declare(strict_types=1);
// Demo başvuruları toplu işlem: silme geçmişi de siler, açılmış bayi hesabına dokunmaz, son 24 saatteki doğrulama kaydı
// (günlük 3 demo sınırı) kalır; aynı başvurular paralel silinse de hata yok ve tek kez sayılır; onaylı başvuru olumsuz yapılamaz.
use VetNet\Cpanel\{Database,Installer,Commerce,Center};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); echo "✓ $m\n"; }
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
$secret=str_repeat('b',32);
$lead=static fn(int $i)=>sprintf('%08x-3333-4333-8444-%012x',0xbeef0000+$i,$i);
if (($argv[1] ?? '')==='child') {
    try { echo json_encode(['n'=>(new Commerce($db))->deleteLeads(json_decode($argv[2],true),time())]); }
    catch (\Throwable $e) { echo json_encode(['error'=>get_class($e).' '.$e->getMessage()]); }
    exit(0);
}
(new Installer($db,dirname(__DIR__)))->install('Toplu Bayi','05551000800','toplu@example.test','Toplu-test-secret-42');
$c=new Commerce($db);
for ($i=1;$i<=40;$i++) $c->submit((object)['requestId'=>$lead($i),'read'=>'on','notice'=>'basvuru-v1','kind'=>$i===40?'contact':'demo','billing'=>'monthly','plan'=>'',
    'name'=>'Kişi '.$i,'clinic'=>'Klinik '.$i,'email'=>"k$i@example.test",'phone'=>sprintf('0555 200 %04d',$i)],$secret,null,true);
ok(count($c->leads())===40,'40 başvuru eklendi');

// Kimlik denetimi
foreach ([[],'x',[1],['kisa'],array_map($lead,range(1,26))] as $bad) {
    try { $c->leadIds($bad,25); ok(false,'geçersiz kimlik kabul edildi'); } catch (RuntimeException $e) { }
}
ok(count($c->leadIds([$lead(1),$lead(1),$lead(2)],25))===2,'Tekrarlı kimlikler tekilleşti; geçersiz/fazla seçim reddedildi');

// Onay: 1 numaralı başvuruya demo hesabı açılır
$actor=['account_id'=>(string)$db->query('SELECT id FROM identity_account LIMIT 1')->fetchColumn(),'identifier'=>'test@merkez'];
$plan=(string)array_key_first($c->catalog());
$r=$c->review((object)['id'=>$lead(1),'version'=>'0','action'=>'demo','stage'=>'won','verified'=>true,'plan'=>$plan,'days'=>14],$actor,new Center($db,[]),time());
$partner=(string)$db->query("SELECT trial_partner FROM clinic_lead_review WHERE trial_partner IS NOT NULL")->fetchColumn();
ok($r['activation']!==null && $partner!=='','Başvuru onaylandı, demo hesabı açıldı');
try { $c->assertOpen($lead(1)); ok(false,'onaylı başvuru olumsuz yapılabildi'); } catch (RuntimeException $e) { ok($e->getCode()===409,'Demo açılmış başvuru olumsuz yapılamıyor'); }
$c->assertOpen($lead(2));

// Doğrulama kayıtları: biri yeni (sınır için kalmalı), biri eski
$now=time();
$ins=$db->prepare('INSERT INTO demo_verification(lead_id,phone,code_hash,expires,sent_at) VALUES (?,?,?,?,?)');
$ins->execute([$lead(3),'5552000003',str_repeat('a',64),$now+600,$now-60]);
$ins->execute([$lead(4),'5552000004',str_repeat('a',64),$now+600,$now-90000]);

// 1–30 arası başvuruları 6 süreç aynı anda, çakışan gruplarla siler
$groups=[range(1,10),range(5,15),range(10,20),range(15,25),range(20,30),range(1,30)];
$ps=[];foreach ($groups as $g) $ps[]=popen('php '.escapeshellarg(__FILE__).' child '.escapeshellarg(json_encode(array_map($lead,$g))).' 2>&1','r');
$out=[];foreach ($ps as $p) { $out[]=json_decode((string)stream_get_contents($p),true) ?: ['error'=>'boş']; pclose($p); }
ok(!array_filter($out,fn($o)=>isset($o['error'])),'6 paralel silmede hata yok ('.json_encode($out).')');
ok(array_sum(array_column($out,'n'))===30,'Her başvuru tek kez silindi (toplam 30)');
ok(count($c->leads())===10,'Kalan 10 başvuru (31–40) duruyor');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_lead_review")->fetchColumn()===0,'Silinen başvuruların geçmişi de silindi');
ok((int)$db->query("SELECT COUNT(*) FROM partner_account WHERE id=".$db->quote($partner))->fetchColumn()===1,'Açılmış demo bayi hesabı silinmedi');
$left=$db->query('SELECT lead_id FROM demo_verification')->fetchAll(PDO::FETCH_COLUMN);
ok($left===[$lead(3)],'Son 24 saatteki doğrulama kaydı kaldı (günlük sınır korunur), eskisi temizlendi');
ok($c->deleteLeads([$lead(1)],$now)===0,'Olmayan başvuruyu silmek 0 döner');
echo "tamam\n";
