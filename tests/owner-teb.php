<?php
declare(strict_types=1);
// Hasta sahibi kart tahsilatı: bayinin kendi TEB Sanal POS'u ve/veya PayTR'si (ikisi de çalışır, birincil + yedek),
// sırların gizliliği, SaaS (VetZimo) TEB ayarının bayiye sızmaması, imzalı yönlendirme, eşzamanlı dönüşlerde tek tahsilat,
// tutar oynaması, borç kapanınca iptal/iade, mutabakat görevi, PayTR çift bildirim, havale çift onay, bayi izolasyonu, koşul onay kaydı.
use VetNet\Cpanel\{Database,Installer,DealerLogin,IdentityApi,OwnerPayment,TebPos,WorkspaceRepository,SessionRepository};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) { echo "  ✗ $m\n"; exit(1); } echo "  ✓ $m\n"; }
$KEY=base64_encode(str_repeat('o',32));
$STORE='Gizli|Store\\Key9';
$cfg=fn(string $paytr)=>['tebAllowLocal'=>true,'paytrEndpoint'=>$paytr];

if (in_array($argv[1]??'',['ret','rec','cb','dec'],true)) { // paralel alt süreçler
  $db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
  $op=new OwnerPayment($db,$KEY,$cfg((string)($argv[3]??'')));
  try {
    if ($argv[1]==='ret') echo json_encode($op->tebReturn(base64_decode($argv[2]),time()));
    if ($argv[1]==='rec') echo json_encode($op->tebReconcile(time()));
    if ($argv[1]==='cb') echo $op->callback(json_decode(base64_decode($argv[2]),true),time());
    if ($argv[1]==='dec') { [$a,$id]=json_decode(base64_decode($argv[2]),true); $op->decide($a,(object)['id'=>$id,'action'=>'approve','verified'=>true],time()); echo 'onay'; }
  } catch (RuntimeException $e) { echo 'hata:'.$e->getCode(); }
  exit(0);
}

$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
(new Installer($db,dirname(__DIR__)))->install('Sahip Teb Test','05551000298','ownteb@example.test','OwnTeb-test-secret-42');
$login=(new DealerLogin($db,str_repeat('o',32)))->signIn('05551000298','OwnTeb-test-secret-42','192.0.2.98',time());
$actor=(new IdentityApi($db))->actor([SessionRepository::SESSION_COOKIE=>$login['token'],SessionRepository::DEVICE_COOKIE=>$login['device']],time());
$p=$actor['partner_id'];
// Sahte banka (TEB API) ve sahte PayTR (token servisi)
$state=tempnam(sys_get_temp_dir(),'ownteb');
$put=function(array $s) use ($state){file_put_contents($state,json_encode($s),LOCK_EX);};
$get=fn()=>json_decode((string)file_get_contents($state),true);
$order=function(string $oid,array $o) use ($put,$get){$s=$get();$s['orders'][$oid]=$o;$put($s);};
$put(['orders'=>[]]);
$free=function(){$s=stream_socket_server('tcp://127.0.0.1:0');$n=(int)substr(strrchr(stream_socket_get_name($s,false),':'),1);fclose($s);return $n;};
$port=$free();
$srv=proc_open(['php','-S','127.0.0.1:'.$port,__DIR__.'/fixtures/teb-mock.php'],[1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pp0,null,['TEB_MOCK_STATE'=>$state,'PATH'=>getenv('PATH')]);
$paytrMock=tempnam(sys_get_temp_dir(),'paytrmock').'.php';
file_put_contents($paytrMock,'<?php header("Content-Type: application/json"); echo json_encode(["status"=>"success","token"=>"Tok".bin2hex(random_bytes(8))]);');
$pport=$free();
$srv2=proc_open(['php','-S','127.0.0.1:'.$pport,$paytrMock],[1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pp1,null,['PATH'=>getenv('PATH')]);
register_shutdown_function(function() use ($srv,$srv2,$state,$paytrMock){ @proc_terminate($srv); @proc_terminate($srv2); @unlink($state); @unlink($paytrMock); }); // ✗ (exit) durumunda da kapanır
usleep(600000);
$bank='http://127.0.0.1:'.$port;
$PAYTR_DOWN=$bank.'/odeme';            // TEB sahtesinde bu yol 503 döner → PayTR açılamadı
$PAYTR_OK='http://127.0.0.1:'.$pport.'/odeme';
$ver3=function(array $q,string $key): string { $k=array_keys($q); natcasesort($k); $h='';
  foreach ($k as $n) { if (in_array(strtolower($n),['hash','encoding'],true)) continue; $h.=str_replace('|','\\|',str_replace('\\','\\\\',(string)$q[$n])).'|'; }
  return base64_encode(pack('H*',hash('sha512',$h.str_replace('|','\\|',str_replace('\\','\\\\',$key))))); };
$retBody=function(string $oid,string $amount,array $over=[],?string $key=null) use ($ver3,$STORE): string {
  $q=['clientid'=>'700100000','oid'=>$oid,'amount'=>$amount,'currency'=>'949','mdStatus'=>'1','Response'=>'Approved','ProcReturnCode'=>'00','AuthCode'=>'P12345',
    'TransId'=>'T1','rnd'=>bin2hex(random_bytes(6)),'hashAlgorithm'=>'ver3','EXTRA.CARDBRAND'=>'VISA','ErrMsg'=>'','storetype'=>'3D_PAY_HOSTING'];
  $q=array_merge($q,$over); $q['HASH']=$ver3($q,$key??$STORE);
  $raw=[]; foreach ($q as $k=>$v) $raw[]=rawurlencode($k).'='.rawurlencode((string)$v); return implode('&',$raw); };
$parallel=function(string $mode,array $args,string $extra='') { $h=[];
  foreach ($args as $a) { $pp=[]; $h[]=[proc_open(['php',__FILE__,$mode,base64_encode($a),$extra],[1=>['pipe','w'],2=>['pipe','w']],$pp),$pp]; }
  $out=[]; foreach ($h as [$proc,$pp]) { $out[]=trim(stream_get_contents($pp[1]).stream_get_contents($pp[2])); proc_close($proc); } return $out; };
$row=function(string $id) use ($db){$q=$db->prepare('SELECT * FROM owner_payment WHERE id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC);};
$repo=new WorkspaceRepository($db);
$sale=function(string $id,string $amount) use ($repo,$p){ $d=$repo->load('partner:'.$p);$s=$d['state'];
  $s->sales[]=(object)['id'=>$id,'branch'=>$s->branches[0]->id,'date'=>'2026-11-'.substr($id,-2),'client'=>'c900','amount'=>$amount,'paid'=>'0','items'=>'[]','detail'=>'Muayene'];
  if ($repo->save('partner:'.$p,$d['revision'],$s)===null) throw new RuntimeException('Satış kaydedilemedi'); };
$cols=function(string $id) use ($repo,$p){ $code=strtoupper(substr($id,0,8));
  return array_values(array_filter($repo->load('partner:'.$p)['state']->collections ?? [],fn($c)=>str_contains((string)($c->notes ?? ''),$code))); };
$sig=fn(string $url)=>substr($url,strrpos($url,'/')+1);

try {
  $d=$repo->load('partner:'.$p);$branch=$d['state']->branches[0]->id;
  $d['state']->clients[]=(object)['id'=>'c900','branch'=>$branch,'name'=>'Deniz Sahibi','phone'=>'05551000901'];
  ok($repo->save('partner:'.$p,$d['revision'],$d['state'])!==null,'hasta sahibi kaydı');
  $sale('s901','250.00'); $sale('s902','400.00');
  $db->prepare("INSERT INTO identity_account(id,kind,identifier) VALUES ('acc-ot9','phone','+905551000901')")->execute();
  $db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,customer_id,modules,status) VALUES ('m-ot9','acc-ot9',?,'customer',?,'c900','{}','active')")->execute([$p,$branch]);
  $cust=['partner_id'=>$p,'customer_id'=>'c900','role'=>'customer','membership_id'=>'m-ot9','branch_id'=>$branch,'name'=>'Deniz'];
  $op=new OwnerPayment($db,$KEY,$cfg($PAYTR_DOWN));

  echo "1) VetZimo'nun (abonelik) TEB ayarı bayiye sızmaz; bayinin TEB'i ayrı ve şifreli\n";
  (new TebPos($db,$KEY,['tebAllowLocal'=>true]))->saveSettings((object)['enabled'=>true,'test'=>true,'clientId'=>'700100000','storeKey'=>$STORE,'apiUser'=>'apiuser','apiPass'=>'Api|Pass\\1','gate'=>$bank.'/fim/est3Dgate','api'=>$bank.'/fim/api']);
  $s0=$op->settings($p);
  ok($s0['teb']['enabled']===false && $s0['teb']['clientId']==='' && $op->providers($p)===[] && $op->owner($cust)['card']===false,'abonelik TEB ayarı hasta sahibi ödemesine kullanılmıyor');
  $bad=0;
  foreach ([['enabled'=>true,'clientId'=>'700100000'],['clientId'=>'12ab'],['gate'=>'https://evil.example/fim/est3Dgate'],['storeKey'=>'kısa'],['api'=>'http://127.0.0.2:'.$port.'/fim/api']] as $t) {
    try { $op->saveSettings($actor,(object)['teb'=>(object)$t]); } catch (RuntimeException $e) { if ($e->getCode()===422) $bad++; } }
  ok($bad===5,'geçersiz 5 TEB ayarı reddedildi');
  try { $op->saveSettings($actor,(object)['cardProvider'=>'banka']); ok(false,'geçersiz birincil altyapı'); } catch (RuntimeException $e) { ok($e->getCode()===422,'birincil altyapı yalnız teb/paytr'); }
  $tebIn=(object)['enabled'=>true,'test'=>true,'clientId'=>'700100000','apiUser'=>'apiuser','storeKey'=>$STORE,'apiPass'=>'Api|Pass\\1','gate'=>$bank.'/fim/est3Dgate','api'=>$bank.'/fim/api'];
  $base=['bank'=>true,'iban'=>'TR33 0006 1005 1978 6457 8413 26','beneficiary'=>'Sahip Teb Kliniği','card'=>true,'merchantId'=>'123456','key'=>'PaytrKey12345','salt'=>'PaytrSalt12345','test'=>true];
  $res=$op->saveSettings($actor,(object)($base+['cardProvider'=>'teb','teb'=>$tebIn,'terms'=>true]));
  $raw=(string)$db->query("SELECT payload FROM center_management WHERE kind='owner_pay'")->fetchColumn();
  ok($res['settings']['teb']['enabled'] && $res['settings']['teb']['hasStoreKey'] && $res['settings']['teb']['hasApiPass'] && !str_contains(json_encode($res),'Gizli') && !str_contains(json_encode($res),'Api|Pass')
    && !str_contains($raw,'Gizli') && !str_contains($raw,'Api|Pass') && !str_contains($raw,'PaytrKey'),'TEB ve PayTR sırları şifreli saklanır, yanıtta yok');
  ok(($res['settings']['terms']['current'] ?? false)===true && $res['settings']['terms']['at']>0 && $res['settings']['terms']['version']===OwnerPayment::TERMS_VERSION,'bayi yöneticisinin ödeme koşulları onayı kaydedildi (tarih, sürüm)');
  $op->saveSettings($actor,(object)($base+['cardProvider'=>'teb','teb'=>(object)['enabled'=>true,'test'=>true,'clientId'=>'700100000','apiUser'=>'apiuser','gate'=>$bank.'/fim/est3Dgate','api'=>$bank.'/fim/api']]));
  $s1=$op->settings($p);
  ok($s1['teb']['hasStoreKey'] && $s1['teb']['hasApiPass'] && ($s1['terms']['current'] ?? false),'boş bırakılan sırlar ve önceki onay korunur');
  $op->saveSettings($actor,(object)$base); // eski ekran (teb alanı yok) TEB ayarını silemez
  ok($op->settings($p)['teb']['enabled']===true,'TEB alanı göndermeyen eski ekran TEB ayarını silmez');
  ok($op->providers($p)===['teb','paytr'],'iki altyapı açık, birincil TEB');
  try { $op->saveSettings(['role'=>'branch']+$actor,(object)$base); ok(false,'şube yöneticisi ayar değiştirdi'); } catch (RuntimeException $e) { ok($e->getCode()===403,'ayarları yalnız bayi yöneticisi değiştirir'); }

  echo "2) Birincil PayTR açılamazsa TEB'e geçilir; koşul onayı satıra yazılır\n";
  $op->saveSettings($actor,(object)($base+['cardProvider'=>'paytr']));
  $info=$op->owner($cust);
  ok($info['debt']===65000 && $info['card'] && $info['cardProvider']==='paytr' && str_contains($info['terms']['clinic'],'odeme-kosullari') && $info['terms']['platform']==='/platform/yasal/odeme-kosullari','hasta sahibine borç, birincil altyapı ve koşul bağlantıları');
  $A=$op->start($cust,(object)['method'=>'card','amount'=>10000,'terms'=>true],'192.0.2.50','https://vetzimo.test',time());
  ok($A['gateway']==='teb' && str_starts_with($A['url'],'https://vetzimo.test/api/owner-pay/teb/go/'.$A['id'].'-'),'PayTR yanıt vermedi → TEB ödeme sayfası');
  $failedPaytr=(int)$db->query("SELECT COUNT(*) FROM owner_payment WHERE gateway='paytr' AND status='failed'")->fetchColumn();
  $rA=$row($A['id']);
  ok($failedPaytr===1 && $rA['status']==='pending' && (int)$rA['terms_at']>0 && (int)$rA['terms_version']===OwnerPayment::TERMS_VERSION && $rA['terms_ip']==='192.0.2.50','başarısız PayTR denemesi kapandı; onay tarihi/sürüm/IP kaydı');

  echo "3) İmzalı yönlendirme\n";
  $f=$op->tebLaunch($sig($A['url']),'https://vetzimo.test',time());
  ok($f['url']===$bank.'/fim/est3Dgate' && $f['fields']['oid']==='VZT'.$A['id'] && $f['fields']['amount']==='100.00' && $f['fields']['okUrl']==='https://vetzimo.test/api/owner-pay/teb/return'
    && $f['fields']['hash']===$ver3($f['fields'],$STORE),'form kliniğin TEB bilgileriyle ve doğru imzayla');
  $codes=[];
  foreach ([$A['id'].'-'.str_repeat('0',32),str_repeat('a',32).'-'.substr($sig($A['url']),33),'yanlis'] as $ref) { try { $op->tebLaunch($ref,'https://vetzimo.test',time()); } catch (RuntimeException $e) { $codes[]=$e->getCode(); } }
  ok($codes===[404,404,404],'sahte/başka imza ile ödeme sayfası açılmaz');
  try { $op->tebLaunch($sig($A['url']),'https://vetzimo.test',time()+3700); ok(false,'süresi dolmuş bağlantı açıldı'); } catch (RuntimeException $e) { ok($e->getCode()===410,'1 saati geçen bağlantı açılmaz (410)'); }

  echo "4) Eşzamanlı 6 banka dönüşü → tek tahsilat; sahte dönüş tahsilat yapmaz\n";
  $forged=$op->tebReturn($retBody('VZT'.$A['id'],'100.00',[],'baska-anahtar'),time());
  ok($forged['result']==='checking' && $row($A['id'])['status']==='pending' && $cols($A['id'])===[],'sahte imzalı dönüş, bankada kayıt yokken ödendi sayılmaz');
  $order('VZT'.$A['id'],['stat'=>'C','amount'=>'10000','auth'=>'P77777']);
  $out=$parallel('ret',array_fill(0,6,$retBody('VZT'.$A['id'],'100.00')),$PAYTR_DOWN);
  $rA=$row($A['id']); $cA=$cols($A['id']);
  ok($rA['status']==='paid' && count($cA)===1 && $cA[0]->amount==='100.00' && $cA[0]->method==='Kredi kartı (online)' && str_contains($rA['bank_ref'],'P77777'),'tek tahsilat (6 eşzamanlı dönüş): '.implode(' ',$out));
  ok(count(array_filter($out,fn($o)=>str_contains($o,'"paid"')))>=1 && !array_filter($out,fn($o)=>str_contains($o,'hata')),'dönüşlerin hiçbiri hata vermedi');
  ok($op->owner($cust)['debt']===55000,'borç 550,00 TL');
  try { $op->tebLaunch($sig($A['url']),'https://vetzimo.test',time()); ok(false,'ödenmiş bağlantı açıldı'); } catch (RuntimeException $e) { ok($e->getCode()===409,'ödenmiş bağlantı yeniden açılmaz (409)'); }

  echo "5) Tutar oynaması → beklemeye; borç kapanınca iptal (Void) / iade (Credit)\n";
  $op->saveSettings($actor,(object)($base+['cardProvider'=>'teb']));
  $B=$op->start($cust,(object)['method'=>'card','amount'=>5000,'terms'=>true],'192.0.2.51','https://vetzimo.test',time());
  $order('VZT'.$B['id'],['stat'=>'C','amount'=>'4000']);
  $op->tebReturn($retBody('VZT'.$B['id'],'50.00'),time());
  ok($row($B['id'])['status']==='hold' && $cols($B['id'])===[] && $op->owner($cust)['debt']===55000,'banka tutarı farklı → tahsilat yok, bekletildi');
  $X=$op->start($cust,(object)['method'=>'card','amount'=>20000,'terms'=>true],'192.0.2.52','https://vetzimo.test',time());
  $H=$op->start($cust,(object)['method'=>'bank','amount'=>55000,'terms'=>true],'192.0.2.52','https://vetzimo.test',time());
  $op->notifyBank($cust,(object)['id'=>$H['id'],'reference'=>'EFT-1']);
  $dec=$parallel('dec',array_fill(0,4,json_encode([$actor,$H['id']])),$PAYTR_DOWN);
  ok(count(array_filter($dec,fn($o)=>$o==='onay'))===1 && count(array_filter($dec,fn($o)=>$o==='hata:409'))===3 && array_sum(array_map(fn($c)=>(float)$c->amount,$cols($H['id'])))===550.0,'havale 4 eşzamanlı onay → tek tahsilat: '.implode(' ',$dec));
  ok($op->owner($cust)['debt']===0,'havale ile borç kapandı');
  $order('VZT'.$X['id'],['stat'=>'C','amount'=>'20000']);
  $rX=$op->tebReturn($retBody('VZT'.$X['id'],'200.00'),time());
  ok($rX['result']==='returned' && $row($X['id'])['status']==='voided' && $cols($X['id'])===[] && in_array('VZT'.$X['id'],$get()['voids'] ?? [],true),'borç kapalıyken gelen kart ödemesi bankada iptal edildi (çift tahsilat yok)');
  $sale('s903','300.00');
  $Y=$op->start($cust,(object)['method'=>'card','amount'=>30000,'terms'=>true],'192.0.2.53','https://vetzimo.test',time());
  $Z=$op->start($cust,(object)['method'=>'card','amount'=>30000,'terms'=>true],'192.0.2.53','https://vetzimo.test',time());
  $order('VZT'.$Y['id'],['stat'=>'C','amount'=>'30000']); $order('VZT'.$Z['id'],['stat'=>'C','amount'=>'30000']);
  $s=$get(); $s['voidFails']=true; $put($s);
  $out=$parallel('ret',[$retBody('VZT'.$Y['id'],'300.00'),$retBody('VZT'.$Z['id'],'300.00'),$retBody('VZT'.$Y['id'],'300.00'),$retBody('VZT'.$Z['id'],'300.00')],$PAYTR_DOWN);
  $st=[$row($Y['id'])['status'],$row($Z['id'])['status']]; sort($st);
  ok($st===['paid','refund'] && count($cols($Y['id']))+count($cols($Z['id']))===1 && $op->owner($cust)['debt']===0,'aynı borca eşzamanlı iki kart ödemesi: biri tahsil, diğeri iade bekliyor');
  $Rf=$row($Y['id'])['status']==='refund' ? $Y : $Z;
  $codes=[];
  foreach ([[['partner_id'=>'baska-bayi']+$actor,true],[$actor,false],[['role'=>'branch']+$actor,true]] as [$a,$c]) { try { $op->tebRefund($a,(object)['id'=>$Rf['id'],'confirm'=>$c]); } catch (RuntimeException $e) { $codes[]=$e->getCode(); } }
  ok($codes===[404,422,403],'iade: başka bayi 404, onaysız 422, şube yöneticisi 403');
  $op->tebRefund($actor,(object)['id'=>$Rf['id'],'confirm'=>true]);
  ok($row($Rf['id'])['status']==='refunded' && in_array('VZT'.$Rf['id'].':300.00',$get()['credits'] ?? [],true),'kartına tam tutar iade edildi (TEB Credit)');
  try { $op->tebRefund($actor,(object)['id'=>$Rf['id'],'confirm'=>true]); ok(false,'ikinci iade yapıldı'); } catch (RuntimeException $e) { ok($e->getCode()===409 && count($get()['credits'])===1,'ikinci iade yapılmaz'); }
  $s=$get(); $s['voidFails']=false; $put($s);

  echo "6) Mutabakat görevi (tarayıcısı dönmeyen ödemeler, 3 eşzamanlı görev)\n";
  $sale('s904','100.00');
  $now=time();
  $R1=$op->start($cust,(object)['method'=>'card','amount'=>10000,'terms'=>true],'192.0.2.54','https://vetzimo.test',$now-200);
  $R2=$op->start($cust,(object)['method'=>'card','amount'=>10000,'terms'=>true],'192.0.2.54','https://vetzimo.test',$now-4*86400);
  $R3=$op->start($cust,(object)['method'=>'card','amount'=>10000,'terms'=>true],'192.0.2.54','https://vetzimo.test',$now-7200);
  $R4=$op->start($cust,(object)['method'=>'card','amount'=>10000,'terms'=>true],'192.0.2.54','https://vetzimo.test',$now-30);
  $db->prepare("UPDATE owner_payment SET status='settling' WHERE id=?")->execute([$R3['id']]); // yarıda kalmış işlem
  $order('VZT'.$R1['id'],['stat'=>'C','amount'=>'10000']);
  $out=$parallel('rec',['a','b','c'],$PAYTR_DOWN);
  ok($row($R1['id'])['status']==='paid' && count($cols($R1['id']))===1,'banka onaylı, tarayıcısı dönmeyen ödeme bir kez tahsil edildi: '.implode(' ',$out));
  ok($row($R2['id'])['status']==='failed' && $row($R2['id'])['reference']==='Süre doldu','3 günü geçen deneme kapandı');
  ok($row($R3['id'])['status']==='failed' && $row($R4['id'])['status']==='pending','yarıda kalan işlem bankaya soruldu (kayıt yok → kapandı); 90 sn\'den yeni olana dokunulmadı');

  echo "7) PayTR (birincil) ile ödeme ve eşzamanlı çift bildirim\n";
  $op2=new OwnerPayment($db,$KEY,$cfg($PAYTR_OK));
  $op2->saveSettings($actor,(object)($base+['cardProvider'=>'paytr']));
  $db->prepare("UPDATE owner_payment SET status='failed' WHERE id=?")->execute([$R4['id']]);
  $sale('s905','50.00');
  $P=$op2->start($cust,(object)['method'=>'card','amount'=>5000,'terms'=>true],'192.0.2.55','https://vetzimo.test',time());
  ok($P['gateway']==='paytr' && str_starts_with($P['url'],'https://www.paytr.com/odeme/guvenli/Tok') && $row($P['id'])['gateway']==='paytr','birincil PayTR ödeme sayfası');
  $oid='VZO'.$P['id'];
  $cb=['merchant_oid'=>$oid,'status'=>'success','total_amount'=>'5000','hash'=>base64_encode(hash_hmac('sha256',$oid.'PaytrSalt12345'.'success'.'5000','PaytrKey12345',true))];
  try { $op2->callback(['hash'=>'sahte']+$cb,time()); ok(false,'sahte PayTR bildirimi kabul edildi'); } catch (RuntimeException $e) { ok($e->getCode()===400,'sahte imzalı PayTR bildirimi reddedildi'); }
  $out=$parallel('cb',array_fill(0,5,json_encode($cb)),$PAYTR_OK);
  ok(count(array_filter($out,fn($o)=>$o==='OK'))===5 && $row($P['id'])['status']==='paid' && count($cols($P['id']))===1,'5 eşzamanlı PayTR bildirimi → tek tahsilat');

  echo "8) Bayi izolasyonu ve liste\n";
  $list=$op->dealer($actor)['payments'];
  $gw=array_count_values(array_column($list,'gateway'));
  ok(($gw['teb'] ?? 0)>=8 && ($gw['paytr'] ?? 0)>=2 && count(array_filter($list,fn($r)=>$r['terms_at']!==null))>=10,'listede altyapı ve onay kaydı görünür');
  ok($op->dealer(['role'=>'dealer','partner_id'=>'baska-bayi'])['payments']===[],'başka bayi bu ödemeleri görmez');
  echo "PASS hasta sahibi TEB + PayTR tahsilatı\n";
} finally {
  proc_terminate($srv); proc_terminate($srv2); @unlink($state); @unlink($paytrMock);
}
