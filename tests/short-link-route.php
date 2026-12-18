<?php
declare(strict_types=1);
// /k/… kısa bağlantıları (DL1): SMS'teki kısaltılmış bağlantılar (demo aktivasyonu, şifre vb.) ile onam formu bağlantıları aynı
// /k/ yolunu paylaşır. Gerçek HTTP isteğiyle: kayıtlı SMS kodu → 302 asıl adrese (onam sayfası yakalamaz), bilinmeyen kod →
// 404 "Bağlantı geçersiz", başka alan adına yönlenmez, eşzamanlı 8 açılış → hepsi 302, onam bağlantısının POST yolu bozulmaz.
// Yönetici "aktivasyonu tekrar gönder": eski bağlantılar iptal, tek geçerli yeni bağlantı (eşzamanlı 4 istekte de), etkin hesapta 409,
// 10 dakikada 3'ten fazla 429, pasif bayi 409, departman izni.
use VetNet\Cpanel\{Database,Installer,Center,SmsCompliance};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) { echo "  ✗ $m\n"; exit(1); } echo "  ✓ $m\n"; }
$dsn=(string)getenv('VETNET_TEST_DSN');
$KEY=base64_encode(str_repeat('k',32));
$conf=['dsn'=>$dsn,'username'=>'root','password'=>'','rateSecret'=>str_repeat('s',64),'encryptionKey'=>$KEY,'origin'=>'https://vetzimo.test'];

if (($argv[1]??'')==='reissue') { // eşzamanlı alt süreç
  $db=Database::connect($dsn,'root',''); $go=(float)$argv[4]; while (microtime(true)<$go) usleep(100);
  try { $r=(new Center($db,$conf))->reissueActivation(['account_id'=>$argv[2]],$argv[3],time()); echo 'ok'; }
  catch (RuntimeException $e) { echo 'E'.$e->getCode(); }
  catch (PDOException $e) { echo 'P'; }
  exit(0);
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Kisa Bag Test','05551000299','kisa@example.test','Kisa-test-secret-42');
$now=time();

// ---- 1) Gerçek HTTP: kısa SMS bağlantısı onam sayfasına düşmemeli
$long='https://vetzimo.test/app#aktivasyon/'.bin2hex(random_bytes(32));
$sms=SmsCompliance::shortLinks($db,'VetZimo: hesabınızı açmak için: '.$long.' (3 gün geçerli).',$now);
ok((bool)preg_match('~vetzimo\.test/k/([A-Za-z0-9]{10})~',$sms,$m),'uzun bağlantı /k/ koduna kısaltıldı');
$code=$m[1];
$evil=SmsCompliance::shortLinks($db,'bak https://kotu-site.example/app#aktivasyon/'.bin2hex(random_bytes(32)),$now);
preg_match('~/k/([A-Za-z0-9]{10})~',$evil,$em);

$tmp=sys_get_temp_dir().'/vzk'.bin2hex(random_bytes(4)); mkdir($tmp);
file_put_contents("$tmp/config.php",'<?php return '.var_export($conf,true).';');
file_put_contents("$tmp/router.php",'<?php $_SERVER["HTTPS"]="on"; require '.var_export(dirname(__DIR__).'/public/index.php',true).';');
$s=stream_socket_server('tcp://127.0.0.1:0'); $port=(int)substr(strrchr(stream_socket_get_name($s,false),':'),1); fclose($s);
$srv=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,"$tmp/router.php"],[1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pp,null,
  ['VETNET_CPANEL_CONFIG'=>"$tmp/config.php",'PATH'=>(string)getenv('PATH'),'PHP_CLI_SERVER_WORKERS'=>'4']);
register_shutdown_function(function() use ($srv,$tmp){ @proc_terminate($srv); @unlink("$tmp/config.php"); @unlink("$tmp/router.php"); @rmdir($tmp); });
$get=function(string $path,string $method='GET',string $body='') use ($port): array {
  for ($t=0;$t<40;$t++) {
    $c=@fsockopen('127.0.0.1',$port,$en,$es,2);
    if ($c) break; usleep(100000);
  }
  if (!$c) return [0,[],''];
  fwrite($c,"$method $path HTTP/1.0\r\nHost: vetzimo.test\r\nOrigin: https://vetzimo.test\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\n\r\n$body");
  $raw=stream_get_contents($c); fclose($c);
  [$head,$b]=array_pad(explode("\r\n\r\n",(string)$raw,2),2,'');
  preg_match('~HTTP/\S+ (\d+)~',$head,$sm); preg_match('~\r\nLocation: (\S+)~i',$head,$lm);
  return [(int)($sm[1]??0),$lm[1]??'',$b];
};
[$st,$loc]=$get('/k/'.$code);
ok($st===302 && $loc===$long,'kayıtlı SMS kodu asıl aktivasyon adresine yönlenir (eskiden "Bağlantı geçersiz veya kullanılmış" çıkıyordu) ['.$st.']');
[$st,,$body]=$get('/k/Zz9Zz9Zz9Z');
ok($st===404 && str_contains($body,'Bağlantı geçersiz'),'bilinmeyen kod 404 "Bağlantı geçersiz"');
if (!empty($em[1])) { [$st,$loc]=$get('/k/'.$em[1]); ok($st===404 && $loc==='','başka alan adına giden kayıt yönlendirilmez (açık yönlendirme yok)'); }
[$st,,$body]=$get('/k/Zz9Zz9Zz9Y','POST','{}');
ok($st===404 && str_contains($body,'geçersiz'),'onam bağlantısının POST yolu yerinde (JSON 404) ['.$st.' '.substr($body,0,160).']');
// eşzamanlı açılış: hepsi 302
$h=[]; for ($i=0;$i<8;$i++) { $c=stream_socket_client('tcp://127.0.0.1:'.$port,$en,$es,5); fwrite($c,"GET /k/$code HTTP/1.0\r\nHost: vetzimo.test\r\n\r\n"); $h[]=$c; }
$codes=[]; foreach ($h as $c) { $raw=stream_get_contents($c); fclose($c); preg_match('~HTTP/\S+ (\d+)~',(string)$raw,$sm); $codes[]=(int)($sm[1]??0); }
ok(count(array_filter($codes,fn($x)=>$x===302))===8,'eşzamanlı 8 açılışın hepsi yönlendi ['.implode(',',$codes).']');
$hits=$db->prepare('SELECT hits FROM sms_link WHERE code=?'); $hits->execute([$code]);
ok((int)$hits->fetchColumn()===9,'tıklama sayacı doğru (9)');

// ---- 2) Yönetici: aktivasyon bağlantısını tekrar gönder
$center=new Center($db,$conf);
$admin=(string)$db->query("SELECT id FROM identity_account LIMIT 1")->fetchColumn();
$created=$center->create(['account_id'=>$admin],(object)['name'=>'Yeniden Aktif Klinik','phone'=>'05551000399','email'=>'yeniden@example.test'],$now,false);
$member=$db->prepare("SELECT id FROM identity_membership WHERE partner_id=? AND role='dealer'"); $member->execute([$created['id']]); $mid=(string)$member->fetchColumn();
$valid=function() use ($db,$mid): int { $q=$db->prepare('SELECT COUNT(*) FROM identity_activation WHERE membership_id=? AND used=0 AND expires>?'); $q->execute([$mid,time()]); return (int)$q->fetchColumn(); };
ok($valid()===1,'ilk bağlantı geçerli');
$r=$center->reissueActivation(['account_id'=>$admin],$created['id'],$now);
ok(str_starts_with($r['link'],'/app#aktivasyon/') && $r['link']!==$created['link'] && $r['phone']===$created['phone'] && $r['email']==='yeniden@example.test','yeni bağlantı üretildi');
ok($valid()===1,'eski bağlantı iptal, tek geçerli bağlantı');
$t=$db->prepare('SELECT used FROM identity_activation WHERE token_hash=?'); $t->execute([hash('sha256',substr($created['link'],16))]);
ok((int)$t->fetchColumn()===1,'ilk (SMS ile giden) bağlantı kullanılmış sayıldı');
$e=fn(callable $f)=>(function() use ($f){ try { $f(); return 0; } catch (RuntimeException $x) { return $x->getCode(); } })();
ok($e(fn()=>$center->reissueActivation(['account_id'=>$admin],'xyz',$now))===422,'geçersiz bayi 422');
ok($e(fn()=>$center->reissueActivation(['account_id'=>$admin],str_repeat('a',32),$now))===404,'olmayan bayi 404');
// eşzamanlı 4 istek: sınır (10 dk'da 3) aşılmaz, sonunda tek geçerli bağlantı kalır
$db->prepare("DELETE FROM center_audit WHERE action='partner.activation.resent' AND target_id=?")->execute([$created['id']]);
$go=sprintf('%.4f',microtime(true)+0.8); $ps=[]; $pp=[];
for ($i=0;$i<4;$i++) $ps[$i]=proc_open([PHP_BINARY,__FILE__,'reissue',$admin,$created['id'],$go],[1=>['pipe','w'],2=>['pipe','w']],$pp[$i],null,getenv());
$out=[]; foreach ($ps as $i=>$p) { $out[]=trim(stream_get_contents($pp[$i][1]).stream_get_contents($pp[$i][2])); proc_close($p); }
ok(count(array_filter($out,fn($x)=>$x==='ok'))===3 && count(array_filter($out,fn($x)=>$x==='E429'))===1,'eşzamanlı 4 istek: 3 gönderim + 1 sınır (429) ['.implode(',',$out).']');
ok($valid()===1,'eşzamanlı isteklerden sonra yine tek geçerli bağlantı');
// etkinleştirilmiş hesap: bağlantı üretilmez
$db->prepare("UPDATE identity_membership SET status='active' WHERE id=?")->execute([$mid]);
$db->prepare("DELETE FROM center_audit WHERE action='partner.activation.resent' AND target_id=?")->execute([$created['id']]);
ok($e(fn()=>$center->reissueActivation(['account_id'=>$admin],$created['id'],$now))===409,'etkinleştirilmiş hesapta 409 (Şifremi unuttum önerilir)');
$db->prepare("UPDATE identity_membership SET status='pending' WHERE id=?")->execute([$mid]);
$db->prepare('UPDATE partner_account SET active=0 WHERE id=?')->execute([$created['id']]);
ok($e(fn()=>$center->reissueActivation(['account_id'=>$admin],$created['id'],$now))===409,'pasif bayide 409');

// ---- 3) Rota ve arayüz bağlantısı
$idx=(string)file_get_contents(dirname(__DIR__).'/public/index.php'); $js=(string)file_get_contents(dirname(__DIR__).'/public/center-ops.js');
ok(strpos($idx,'$path,$shortMatch')<strpos($idx,'$path,$consentMatch'),'kısa bağlantı rotası onam rotasından önce');
ok(substr_count($idx,'$path,$shortMatch')===1,'kısa bağlantı rotası tek (mükerrer yok)');
ok(str_contains($idx,"'partner-note','reauth','partner-reactivate']") && str_contains($idx,"\$action==='partner-reactivate'"),'rota + bayi departmanı izni');
ok(str_contains($js,"call('partner-reactivate',{partnerId:id})") && str_contains($js,'Aktivasyon bağlantısını tekrar gönder'),'bayi sayfasında buton');
echo "short-link-route: tamam\n";
