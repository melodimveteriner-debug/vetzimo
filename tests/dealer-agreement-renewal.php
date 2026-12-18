<?php
declare(strict_types=1);
// 4. sürüm sözleşme yenilemesi: eski sürümü imzalamış bayi yöneticisi yeniden imzalar, personel kilitlenmez,
// imzası olmayan bayi yine imzalar, yönetimin sonraki metin düzeltmeleri (5. sürüm) yeniden imza istemez.
// Çoklu işlem: 6 süreç aynı anda 60 bayinin durumunu okur ve bir kısmını imzalar; bayiler birbirini etkilemez.
use VetNet\Cpanel\{Database,Installer,DealerAgreement};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN');
$db=Database::connect($dsn,'root','');
if (($argv[1] ?? '')==='child') {
    // Alt süreç: kendi bayilerini imzalar, hepsinin durumunu döner.
    [$from,$to]=[(int)$argv[2],(int)$argv[3]];
    $ag=new DealerAgreement($db); $png='data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\n".str_repeat("\0",300));
    $out=[];
    for ($i=$from;$i<$to;$i++) {
        $p=sprintf('ren-%03d',$i);
        if ($i%3===0 && !$ag->signedCurrent($p)) $ag->sign($p,'acc-'.$p,(object)['accepted'=>true,'name'=>'Test Yönetici','title'=>'Sahibi','signature'=>$png],'127.0.0.1','test',time());
    }
    for ($i=0;$i<60;$i++) { $p=sprintf('ren-%03d',$i); $out[$p]=[$ag->signed($p),$ag->signedCurrent($p)]; }
    echo json_encode($out); exit(0);
}
(new Installer($db,dirname(__DIR__)))->install('Yenileme Test','05551000158','yenileme@example.test','Yenileme-test-secret-42');
$ag=new DealerAgreement($db);
ok($ag->current()['version']===DealerAgreement::RESIGN_FROM,'Güncel sözleşme sürümü 5 değil');
$pa=$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES (?,?,?,?,1,'2026-12-01','2026-12-01')");
$ia=$db->prepare("INSERT INTO identity_account(id,kind,identifier) VALUES (?,'phone',?)");
for ($i=0;$i<60;$i++) { $p=sprintf('ren-%03d',$i); $pa->execute([$p,'REN'.$i,'Yenileme Klinik '.$i,$p.'@example.test']); $ia->execute(['acc-'.$p,sprintf('+90555200%04d',$i)]); }
$ins=$db->prepare('INSERT INTO dealer_agreement(partner_id,account_id,version,text_hash,signer_name,signer_title,signature,ip,user_agent,signed_at) VALUES (?,?,?,?,?,?,?,?,?,?)');
// 60 bayi: 0-19 sürüm 1 imzalı, 20-39 sürüm 4 imzalı (ödeme koşullarından önce), 40-49 sürüm 5 imzalı, 50-59 hiç imzasız
for ($i=0;$i<50;$i++) { $p=sprintf('ren-%03d',$i); $v=$i<20?1:($i<40?4:5); $ins->execute([$p,'acc-'.$p,$v,str_repeat('a',64),'Eski İmzacı','',  'data:image/png;base64,AA','127.0.0.1','test',time()-86400*30]); }
for ($i=0;$i<60;$i++) {
    $p=sprintf('ren-%03d',$i);
    $old=$i<40; $cur=$i>=40&&$i<50; $none=$i>=50;
    ok($ag->signed($p)===!$none,"$p: personel kapısı yanlış");                // personel yalnız hiç imza yoksa bekler
    ok($ag->signedCurrent($p)===$cur,"$p: yönetici yeniden imza durumu yanlış");
    ok($ag->renewalDue($p)===$old,"$p: yenileme notu yanlış");
}
// Çoklu işlem: 6 süreç, her biri 10 bayiden 3'te birini imzalar ve 60 bayinin tamamını okur
$procs=[];
for ($k=0;$k<6;$k++) {
    $cmd=[PHP_BINARY,__FILE__,'child',(string)($k*10),(string)($k*10+10)];
    $h=proc_open($cmd,[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,['VETNET_TEST_DSN'=>$dsn]+getenv());
    $procs[]=$h ? [$pipes,$h] : null;
}
$res=[];
foreach ($procs as $k=>$pp) { ok($pp!==null,"Süreç $k açılamadı"); $o=stream_get_contents($pp[0][1]); $e=stream_get_contents($pp[0][2]); $j=json_decode($o,true); ok(is_array($j),"Süreç $k: ".substr($e.$o,0,300)); $res[]=$j; proc_close($pp[1]); }
for ($i=0;$i<60;$i++) {
    $p=sprintf('ren-%03d',$i);
    $expectCur=($i>=40&&$i<50)||$i%3===0;
    ok($ag->signedCurrent($p)===$expectCur,"$p: eşzamanlı imza sonrası durum yanlış (bayiler karıştı)");
    ok($ag->signed($p)===($i<50||$i%3===0),"$p: personel durumu eşzamanlı işlemde bozuldu");
}
ok((int)$db->query("SELECT COUNT(*) FROM dealer_agreement WHERE version=5 AND partner_id LIKE 'ren-%'")->fetchColumn()===10+17,'Fazladan ya da eksik imza kaydı');
// Yönetim metni 6. sürüme düzeltirse 5. sürüm imzası yeterli kalır; 4. sürüm hâlâ yenilenmeli
$db->prepare("INSERT INTO site_legal_doc(slug,title,summary,body,version,effective_on,updated_at,updated_by) VALUES ('kullanim-sozlesmesi','VetZimo Kullanım Sözleşmesi','Özet','Metin',6,'2027-01-01',NOW(),'Test') ON DUPLICATE KEY UPDATE version=6")->execute();
ok($ag->current()['version']===6,'Sürüm 6 okunmadı');
ok($ag->signedCurrent('ren-040') && $ag->signedCurrent('ren-003') && !$ag->signedCurrent('ren-001') && !$ag->signedCurrent('ren-025') && !$ag->signedCurrent('ren-055'),'Sürüm 6 sonrası yeniden imza kuralı yanlış');
echo "PASS 5. sürüm (ödeme koşulları) yenilemesi: eski imzalı yönetici yeniden imzalar, personel kilitlenmez, imzasız bayi imzalar, 6 eşzamanlı süreçte bayiler karışmaz, sonraki metin düzeltmeleri yeniden imza istemez\n";
