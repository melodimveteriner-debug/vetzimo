<?php
declare(strict_types=1);
// SMS detaylı inceleme + kredi doğruluğu: sentetik bayiler, sahte Netgsm, eşzamanlı kuyruk/gönderim/rapor süreçleri.
use VetNet\Cpanel\{Database,Installer,PhoneGateway,SmsProvider,AddonPackages};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) { echo "  ✗ $m\n"; exit(1); } echo "  ✓ $m\n"; }
$key=base64_encode(str_repeat('k',32)); $base='http://127.0.0.1:'.(getenv('MOCK_PORT') ?: '18980');
SmsProvider::configure(['encryptionKey'=>$key,'netgsmBase'=>$base,'whatsappGraphBase'=>$base]);
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
$cmd=$argv[1]??'';
if ($cmd==='enqueue') { $gw=new PhoneGateway($db); $ok=0;$no=0; $w=(int)$argv[3];
  for($i=0;$i<20;$i++){ $tail=$i%7===6?'99':sprintf('%02d',$i); try{ $gw->enqueue($argv[2],'sms','0555'.sprintf('%02d',$w%100).sprintf('%03d',$i).$tail,'Onam bağlantısı '.$w.'-'.$i,'manual','consent:'.$argv[2].$w.'-'.$i.':sms:1',0,time()); $ok++; } catch(RuntimeException){ $no++; } }
  echo json_encode([$ok,$no]); exit(0); }
if ($cmd==='dispatch') { echo (new SmsProvider($db))->dispatch(time(),500); exit(0); }
if ($cmd==='reports') { echo (new SmsProvider($db))->reports(time()+300); exit(0); }
if ($cmd==='report') { $t=microtime(true); $r=(new SmsProvider($db))->report(['partner'=>$argv[2]??''],time()); echo json_encode([$r['totals']['messages'],round(microtime(true)-$t,3)]); exit(0); }
$par=function(array $args,int $n){ $ps=[]; foreach(range(1,$n) as $i){ $a=array_map(fn($x)=>str_replace('{i}',(string)$i,$x),$args); $ps[]=popen('php '.escapeshellarg(__FILE__).' '.implode(' ',array_map('escapeshellarg',$a)).' 2>&1','r'); } $o=[]; foreach($ps as $p){ $o[]=stream_get_contents($p); pclose($p);} return $o; };

(new Installer($db,dirname(__DIR__)))->install('Rapor Test','05551000238','rpt@example.test','Rpt-test-secret-42');
$sp=new SmsProvider($db); $addon=new AddonPackages($db); $now=time();
$sp->save((object)['enabled'=>true,'apiKey'=>'test-api-key-0000000000000001','sender'=>'VETZIMO','iys'=>'NONE']);
$r=new ReflectionProperty(SmsProvider::class,'cache'); $r->setValue(null,null);
foreach (['pA'=>'Anadolu Veteriner','pB'=>'Boğaziçi Pati','pC'=>'Çınar Klinik'] as $id=>$name) {
  try { $db->prepare("INSERT INTO partner_account (id,code,name,email,active,created_at,updated_at) VALUES (?,?,?,?,1,NOW(),NOW())")->execute([$id,"C".$id,$name,$id."@x.test"]); } catch (PDOException $e) { echo "  (bayi adı eklenemedi: ".$e->getCode().")\n"; }
}
$addon->add('pA','vsms',60,'Ek paket satın alındı','order:A1',$now); $addon->add('pB','vsms',25,'Ek paket satın alındı','order:B1',$now);

echo "1) Eşzamanlı kuyruk: pA 5×20 (60 kredi), pB 3×20 (25 kredi), pC kredisiz 1×20\n";
$o=array_map('json_decode',[...$par(['enqueue','pA','{i}'],5),...$par(['enqueue','pB','1{i}'],3)]);
$oc=json_decode($par(['enqueue','pC','30'],1)[0]);
$acc=fn($sl)=>array_sum(array_map(fn($x)=>$x[0],$sl));
ok($acc(array_slice($o,0,5))===60 && $addon->balance('pA','vsms')===0,'pA: tam 60 mesaj kabul, defter bakiyesi 0 (ayrıldı)');
ok($acc(array_slice($o,5))===25 && $addon->balance('pB','vsms')===0,'pB: tam 25 mesaj kabul');
ok($oc[0]===0,'pC kredisiz ve telefonsuz: hiçbir mesaj kuyruğa alınmadı, düşüm yok');
$rep=$sp->report([],$now);
$row=fn($rep,$id)=>array_values(array_filter($rep['partners'],fn($p)=>$p['id']===$id))[0]??null;
$a=$row($rep,'pA');
ok($a['loaded']===60 && $a['spent']===0 && $a['pending']===60 && $a['left']===60 && $a['available']===0,'Gönderilmeden önce: gönderilen 0, bekleyen 60, kalan 60 (henüz düşmedi)');
ok($rep['totals']['count']['pending']===85 && $rep['totals']['creditSpent']===0,'Toplam: 85 bekleyen, harcanan kredi 0');

echo "2) Eşzamanlı gönderim (3 süreç, tek kilit)\n";
$par(['dispatch'],3); $par(['dispatch'],2);
// Yoğun makinede gönderim süre sınırına takılan kuyruk kalırsa tamamen boşalana kadar sür (sayılar beklemeden ölçülmesin).
for($k=0;$k<10 && (int)$db->query("SELECT COUNT(*) FROM phone_outbox WHERE via='netgsm' AND status IN ('queued','claimed')")->fetchColumn()>0;$k++){ usleep(300000); $par(['dispatch'],1); }
$st=json_decode(file_get_contents($base.'/__state'),true);
$jobs=[]; foreach($st['sent'] as $s) $jobs[(int)substr($s['ref'],2)]=$s['job'];
$ids=$db->query("SELECT id,partner_id,status,phone FROM phone_outbox WHERE via='netgsm'")->fetchAll(PDO::FETCH_ASSOC);
ok(count($jobs)===count(array_unique(array_values($jobs))),'Her mesaj Netgsm\'e bir kez gitti (çift gönderim yok): '.count($jobs));
$expect=[]; foreach($ids as $x){ $p=$x['partner_id']; $expect[$p]??=['sent'=>0,'failed'=>0,'nd'=>0];
  if(isset($jobs[(int)$x['id']])) { if(str_ends_with($jobs[(int)$x['id']],'3')) $expect[$p]['nd']++; else $expect[$p]['sent']++; } else $expect[$p]['failed']++; }
$rep=$sp->report([],$now); $a=$row($rep,'pA'); $b=$row($rep,'pB');
$fA=$expect['pA']['failed']; $fB=$expect['pB']['failed'];
ok($a['pending']===0 && $a['spent']===60-$fA && $a['refunded']===$fA,"pA: hatalı $fA mesajın kredisi iade, gönderilen ".(60-$fA));
ok($a['left']===$fA && $a['available']===$fA,'pA: kalan = satın alınan − gönderilen = '.$fA);
ok($b['spent']===25-$fB && $b['left']===$fB,"pB: gönderilen ".(25-$fB).", kalan $fB");

echo "3) İletim raporu: operatörün teslim edemediği SMS'in kredisi iade edilir (eşzamanlı 3 rapor süreci)\n";
$par(['reports'],3); $sp->reports(time()+300);
$rep=$sp->report([],$now); $a=$row($rep,'pA'); $b=$row($rep,'pB');
$nA=$expect['pA']['nd']; $nB=$expect['pB']['nd'];
ok($nA+$nB>0,"Teslim edilemeyen var: pA $nA, pB $nB");
ok($a['spent']===$expect['pA']['sent'] && $a['refunded']===$fA+$nA && $a['left']===60-$expect['pA']['sent'],'pA: gönderilen = iletilen '.$expect['pA']['sent'].', iade '.($fA+$nA).' (tek sefer), kalan '.(60-$expect['pA']['sent']));
ok($b['spent']===$expect['pB']['sent'] && $b['left']===25-$expect['pB']['sent'],'pB: gönderilen '.$expect['pB']['sent'].', kalan '.(25-$expect['pB']['sent']));
$refRows=(int)$db->query("SELECT COUNT(*) FROM clinic_addon_ledger WHERE ref LIKE 'refund:%'")->fetchColumn();
$refUniq=(int)$db->query("SELECT COUNT(DISTINCT partner_id,ref) FROM clinic_addon_ledger WHERE ref LIKE 'refund:%'")->fetchColumn();
ok($refRows===$refUniq,"Defterde her iade tek satır ($refRows)");
ok($rep['mismatch']===[],'Mutabakat: defter = kuyruk kayıtları (fark yok)');
$t=$rep['totals'];
ok($t['count']['delivered']===$expect['pA']['sent']+$expect['pB']['sent'] && $t['count']['not_delivered']===$nA+$nB && $t['count']['failed']===$fA+$fB,'Toplamlar: iletildi '.$t['count']['delivered'].', iletilmedi '.$t['count']['not_delivered'].', hatalı '.$t['count']['failed']);
ok($t['creditSpent']===$a['spent']+$b['spent'] && $t['creditRefunded']===$a['refunded']+$b['refunded'],'Toplam harcanan/iade bayi toplamlarıyla aynı');
$dsum=array_sum(array_map(fn($d)=>array_sum($d['count']),$rep['daily'])); $msum=array_sum($rep['monthly'][0]['count']);
ok($dsum===$t['messages'] && $msum===$t['messages'] && $rep['daily'][0]['credit']===$t['creditSpent'],"Günlük ve aylık seri toplamı = $dsum mesaj, günlük kredi {$t['creditSpent']}");
ok($rep['periods']['today']['sent']===$t['count']['delivered'] && $rep['periods']['month']['sent']===$t['count']['delivered'],'Bugün / bu ay gönderilen doğru');

echo "4) Bekleyen mesaj kalan krediden düşmez; iptal edilince iade\n";
$gw=new PhoneGateway($db); $left0=$a['left'];
$id=$gw->enqueue('pA','sms','05553334455',str_repeat('Uzun mesaj ',20),'manual','consent:long:sms:1',0,time());
$u=(int)$db->query("SELECT units FROM phone_outbox WHERE id=$id")->fetchColumn();
$a=$row($sp->report([],$now),'pA');
ok($u>1 && $a['left']===$left0 && $a['pending']===$u && $a['available']===$left0-$u,"$u parçalı mesaj kuyrukta: kalan $left0 aynı, kullanılabilir ".($left0-$u));
$gw->act(['partner_id'=>'pA','role'=>'dealer','name'=>'T','account_id'=>'x'],(object)['action'=>'cancel','id'=>$id],time());
$a=$row($sp->report([],$now),'pA');
ok($a['left']===$left0 && $a['pending']===0 && $a['available']===$left0,'İptal: kredi iade, kalan değişmedi');

echo "5) Süzgeçler\n";
$one=$db->query("SELECT phone FROM phone_outbox WHERE partner_id='pB' AND via='netgsm' ORDER BY id LIMIT 1")->fetchColumn();
$r=$sp->report(['phone'=>substr(preg_replace('/\D/','',$one),-10)],$now);
ok($r['total']>=1 && count(array_filter($r['list'],fn($x)=>$x['partnerId']!=='pB'))===0,'Numaraya göre: '.$r['total'].' kayıt');
$r=$sp->report(['partner'=>'pB'],$now); ok($r['totals']['messages']===25 && count($r['partners'])===1,'Bayiye göre: pB 25 mesaj');
$r=$sp->report(['state'=>'bad'],$now); ok($r['total']===$fA+$fB+$nA+$nB+1,'Gönderilemeyenler (hatalı+iletilmedi+iptal): '.$r['total']);
$r=$sp->report(['state'=>'failed','page'=>'1'],$now); ok(count(array_filter($r['list'],fn($x)=>$x['state']!=='failed'))===0,'Durum süzgeci yalnız hatalıları listeler');
$r=$sp->report(['page'=>'2'],$now); ok($r['filter']['page']===2 && count($r['list'])===min(50,max(0,$r['total']-50)),'Sayfalama: 2. sayfa '.count($r['list']).' satır');
$db->exec("UPDATE phone_outbox SET created_at=created_at-40*86400 WHERE partner_id='pB'");
$r=$sp->report(['from'=>gmdate('Y-m-d',time()+10800-5*86400),'to'=>gmdate('Y-m-d',time()+10800)],$now);
ok($r['totals']['messages']===61,'Tarih aralığı: 40 gün önceki pB mesajları dışarıda ('.$r['totals']['messages'].')');
$r=$sp->report(['from'=>'2026-02-30','to'=>'x'],$now); ok($r['filter']['from']!=='2026-02-30','Geçersiz tarih varsayılana döner');
$r=$sp->report(['partner'=>"pA' OR 1=1 -- "],$now); ok($r['totals']['messages']===0,'Bayi süzgecinde enjeksiyon etkisiz');

echo "6) Merkez SMS'i bayi kredisinden düşmez\n";
$cid=$gw->enqueue(SmsProvider::CENTER_PARTNER,'sms','05557778899','Merkez duyurusu','center','center:t1',0,time());
$r=$sp->report(['partner'=>'center'],$now);
ok($r['totals']['messages']===1 && $r['totals']['creditPending']===0 && ($r['partners'][0]['loaded']??0)===0,'Merkez mesajı listede, bayi kredisi etkilenmedi');

echo "6b) Mutabakat farkı yakalanır\n";
$addon->add('pA','vsms',-2,'Hatalı düşüm (deneme)','use:nsms:manual:hayalet',time());
$r=$sp->report([],$now); ok(count($r['mismatch'])===1 && $r['mismatch'][0]['id']==='pA' && $r['mismatch'][0]['mismatch']===2,'Kuyrukta karşılığı olmayan 2 kredilik düşüm pA satırında fark olarak görünür');
$db->exec("DELETE FROM clinic_addon_ledger WHERE ref='use:nsms:manual:hayalet'");
echo "7) Eşzamanlı rapor okuma (8 süreç)\n";
$o=$par(['report',''],8); $v=array_map('json_decode',$o);
ok(count(array_unique(array_map(fn($x)=>$x[0],$v)))===1,'8 süreç aynı toplamı gördü; en uzun '.max(array_map(fn($x)=>$x[1],$v)).' sn');
echo "tamam\n";
