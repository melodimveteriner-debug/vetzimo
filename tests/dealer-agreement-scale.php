<?php
declare(strict_types=1);
// Sözleşme yenilemesi 10.000 bayi ölçeğinde: yenileme toplu bir iş değildir, her bayi yöneticisinin
// bir sonraki girişinde tek tek denetlenir. Bu test 10.000 bayiyi (karışık eski/güncel/imzasız) kurar,
// her bayinin giriş denetimini ölçer ve 6 eşzamanlı süreçte 10.000 girişi taklit eder:
// süre bayi sayısıyla büyümemeli, hiçbir bayi başka bayinin durumunu etkilememeli, imza tekrar etmemeli.
use VetNet\Cpanel\{Database,Installer,DealerAgreement};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
const N = 10000;
$dsn=getenv('VETNET_TEST_DSN');
$db=Database::connect($dsn,'root','');
$pid=static fn(int $i): string => sprintf('olc-%05d',$i);
// Bayi grubu: 0 = 1. sürüm imzalı, 1 = 3. sürüm imzalı, 2 = 4. sürüm imzalı, 3 = hiç imzasız
$group=static fn(int $i): int => $i % 4;
if (($argv[1] ?? '')==='child') {
    // Alt süreç: verilen dilimdeki bayilerin yöneticileri "giriş yapar"; yenileme gerekiyorsa imzalar.
    [$from,$to,$go]=[(int)$argv[2],(int)$argv[3],(float)$argv[4]];
    while (microtime(true)<$go) usleep(2000);
    $ag=new DealerAgreement($db); $png='data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\n".str_repeat("\0",300));
    $signed=0; $t0=microtime(true); $slow=0.0;
    for ($i=$from;$i<$to;$i++) {
        $p=$pid($i); $s=microtime(true);
        if (!$ag->signedCurrent($p)) { $ag->sign($p,'acc-'.$p,(object)['accepted'=>true,'name'=>'Ölçek Yönetici','title'=>'Sahibi','signature'=>$png],'127.0.0.1','test',time()); $signed++; }
        $slow=max($slow,microtime(true)-$s);
    }
    echo json_encode(['signed'=>$signed,'sec'=>microtime(true)-$t0,'slow'=>$slow]); exit(0);
}
(new Installer($db,dirname(__DIR__)))->install('Ölçek Test','05551000159','olcek@example.test','Olcek-test-secret-42');
$ag=new DealerAgreement($db);
ok($ag->current()['version']===DealerAgreement::RESIGN_FROM,'Güncel sözleşme sürümü 4 değil');
// 10.000 bayi + imza kayıtları (toplu ekleme)
$t=microtime(true);
$db->beginTransaction();
for ($b=0;$b<N;$b+=500) {
    $pa=[];$sg=[];$ia=[];
    for ($i=$b;$i<min(N,$b+500);$i++) {
        $p=$pid($i);
        $pa[]=sprintf("(%s,%s,%s,%s,1,'2026-12-01','2026-12-01')",$db->quote($p),$db->quote('OLC'.$i),$db->quote('Ölçek Klinik '.$i),$db->quote($p.'@example.test'));
        $ia[]=sprintf("(%s,'phone','+9055%08d')",$db->quote('acc-'.$p),$i);
        $g=$group($i);
        if ($g<3) $sg[]=sprintf("(%s,%s,%d,'%s','Eski İmzacı','','data:image/png;base64,AA','127.0.0.1','test',%d)",$db->quote($p),$db->quote('acc-'.$p),[1,3,4][$g],str_repeat('a',64),time()-86400*30);
    }
    $db->exec('INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES '.implode(',',$pa));
    $db->exec("INSERT INTO identity_account(id,kind,identifier) VALUES ".implode(',',$ia));
    if ($sg) $db->exec('INSERT INTO dealer_agreement(partner_id,account_id,version,text_hash,signer_name,signer_title,signature,ip,user_agent,signed_at) VALUES '.implode(',',$sg));
}
$db->commit();
$setup=microtime(true)-$t;
// 1) Tek tek denetim: her bayinin giriş denetimi doğru ve sabit sürede
$t=microtime(true); $max=0.0;
for ($i=0;$i<N;$i++) {
    $p=$pid($i); $g=$group($i); $s=microtime(true);
    $cur=$ag->signedCurrent($p); $any=$ag->signed($p); $due=$ag->renewalDue($p);
    $max=max($max,microtime(true)-$s);
    ok($cur===($g===2),"$p: yeniden imza durumu yanlış");
    ok($any===($g!==3),"$p: personel kapısı yanlış");
    ok($due===($g<2),"$p: yenileme notu yanlış");
}
$check=microtime(true)-$t;
$per=$check/N*1000;
ok($per<15,sprintf('Bayi başına denetim çok yavaş: %.2f ms',$per));
// Dizin kullanılıyor mu: sorgu tüm tabloyu taramamalı
$ex=$db->query("EXPLAIN SELECT 1 FROM dealer_agreement WHERE partner_id='olc-05000' AND version>=4 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok(($ex['key'] ?? '')!=='' && (int)$ex['rows']<10,'Sözleşme denetimi dizin kullanmıyor: '.json_encode($ex));
// 2) 6 eşzamanlı süreç: 10.000 bayinin yöneticisi aynı anda giriş yapar ve gerekiyorsa imzalar
$go=microtime(true)+1.0; $procs=[]; $slice=(int)ceil(N/6);
for ($k=0;$k<6;$k++) {
    $h=proc_open([PHP_BINARY,__FILE__,'child',(string)($k*$slice),(string)min(N,($k+1)*$slice),sprintf('%.4f',$go)],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,['VETNET_TEST_DSN'=>$dsn]+getenv());
    ok(is_resource($h),"Süreç $k açılamadı"); $procs[]=[$h,$pipes];
}
$signedTotal=0; $wall=0.0; $slowest=0.0;
foreach ($procs as $k=>[$h,$pp]) { $o=stream_get_contents($pp[1]); $e=stream_get_contents($pp[2]); proc_close($h); $j=json_decode((string)$o,true);
    ok(is_array($j) && trim((string)$e)==='',"Süreç $k: ".substr($e.$o,0,300)); $signedTotal+=$j['signed']; $wall=max($wall,$j['sec']); $slowest=max($slowest,$j['slow']); }
$due=intdiv(N,4)*3; // 1. sürüm + 3. sürüm + imzasız
ok($signedTotal===$due,"İmzalanan bayi sayısı yanlış: $signedTotal / $due");
// Her bayinin tam bir güncel imzası olmalı (karışma ya da tekrar yok)
$bad=(int)$db->query("SELECT COUNT(*) FROM (SELECT partner_id,SUM(version>=4) v4 FROM dealer_agreement WHERE partner_id LIKE 'olc-%' GROUP BY partner_id HAVING v4<>1) x")->fetchColumn();
ok($bad===0,"$bad bayide güncel imza sayısı 1 değil (karışma ya da tekrar)");
ok((int)$db->query("SELECT COUNT(DISTINCT partner_id) FROM dealer_agreement WHERE partner_id LIKE 'olc-%'")->fetchColumn()===N,'İmzası olmayan bayi kaldı');
ok((int)$db->query("SELECT COUNT(*) FROM dealer_agreement WHERE partner_id LIKE 'olc-%' AND account_id<>CONCAT('acc-',partner_id)")->fetchColumn()===0,'Bir bayinin imzası başka bayiye yazıldı');
// İkinci giriş dalgası: artık hiçbir bayiden yeniden imza istenmez
for ($i=0;$i<N;$i+=97) ok($ag->signedCurrent($pid($i)) && !$ag->renewalDue($pid($i)),'İmzalayan bayiden tekrar imza istendi: '.$pid($i));
printf("PASS sözleşme yenilemesi 10.000 bayi: kurulum %.1f sn, bayi başına denetim %.2f ms (en yavaş %.1f ms), 6 eşzamanlı süreçte 10.000 giriş %.1f sn (en yavaş giriş %.1f ms), %d imza, karışma/tekrar yok\n",
    $setup,$per,$max*1000,$wall,$slowest*1000,$signedTotal);
