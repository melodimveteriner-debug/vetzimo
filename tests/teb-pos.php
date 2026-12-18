<?php
declare(strict_types=1);
// TEB Sanal POS (NestPay 3D Pay Hosting): ayar güvenliği, ver3 imza, tek kullanımlık yönlendirme, imza sahteciliği,
// tutar oynama, banka teyidi olmadan paket açılmaması, eşzamanlı dönüşlerde tek tahsis, çift ödemenin iptali/iadesi,
// mutabakat görevi, ek paket ve üst paket, havale ve eski PayTR yolunun bozulmaması. Sahte banka: tests/fixtures/teb-mock.php
use VetNet\Cpanel\{Database,Installer,DealerLogin,IdentityApi,Commerce,SaasPayment,ClinicAccess,TebPos,AddonPackages};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) { echo "  ✗ $m\n"; exit(1); } echo "  ✓ $m\n"; }
$KEY=base64_encode(str_repeat('t',32));
$STORE='Gizli|Store\\Key9';

if (($argv[1]??'')==='ret') { // paralel alt süreç: aynı banka dönüşünü işler
  $db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
  echo (new SaasPayment($db,$KEY,['tebAllowLocal'=>true]))->tebReturn(base64_decode($argv[2]),time()); exit(0);
}
if (($argv[1]??'')==='rec') { // paralel alt süreç: mutabakat görevi
  $db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
  echo json_encode((new SaasPayment($db,$KEY,['tebAllowLocal'=>true]))->tebReconcile(time())); exit(0);
}

$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
(new Installer($db,dirname(__DIR__)))->install('Teb Test','05551000297','teb@example.test','Teb-test-secret-42');
$now=time();
$login=(new DealerLogin($db,str_repeat('t',32)))->signIn('05551000297','Teb-test-secret-42','192.0.2.97',$now);
$actor=(new IdentityApi($db))->actor([VetNet\Cpanel\SessionRepository::SESSION_COOKIE=>$login['token'],VetNet\Cpanel\SessionRepository::DEVICE_COOKIE=>$login['device']],$now);
$partner=$actor['partner_id'];
$state=tempnam(sys_get_temp_dir(),'tebmock');
$put=function(array $s) use ($state){file_put_contents($state,json_encode($s),LOCK_EX);};
$get=fn()=>json_decode((string)file_get_contents($state),true);
$put(['orders'=>[]]);
$sock=stream_socket_server('tcp://127.0.0.1:0');$port=(int)substr(strrchr(stream_socket_get_name($sock,false),':'),1);fclose($sock);
$srv=proc_open(['php','-S','127.0.0.1:'.$port,__DIR__.'/fixtures/teb-mock.php'],[1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes,null,['TEB_MOCK_STATE'=>$state,'PATH'=>getenv('PATH')]);
register_shutdown_function(function() use ($srv,$state){ @proc_terminate($srv); @unlink($state); }); // ✗ (exit) durumunda da kapanır
usleep(500000);
$bank='http://127.0.0.1:'.$port;
$q1=fn(string $sql,array $a=[])=>(function() use ($db,$sql,$a){$s=$db->prepare($sql);$s->execute($a);return $s;})();
$subs=fn()=>$q1("SELECT plan_id,kind,starts_on,ends_on FROM clinic_subscription WHERE partner_id=? AND kind='paid' ORDER BY id",[$partner])->fetchAll(PDO::FETCH_ASSOC);
// Bağımsız ver3 imza (NestPay örnek kodu: natcasesort, \ ve | kaçışı, SHA-512, base64)
$ver3=function(array $p,string $key): string { $k=array_keys($p); natcasesort($k); $h='';
  foreach ($k as $n) { if (in_array(strtolower($n),['hash','encoding'],true)) continue; $h.=str_replace('|','\\|',str_replace('\\','\\\\',(string)$p[$n])).'|'; }
  return base64_encode(pack('H*',hash('sha512',$h.str_replace('|','\\|',str_replace('\\','\\\\',$key))))); };
$retBody=function(string $oid,string $amount,array $over=[],?string $key=null) use ($ver3,$STORE): string {
  $p=['clientid'=>'700100000','oid'=>$oid,'amount'=>$amount,'currency'=>'949','mdStatus'=>'1','Response'=>'Approved','ProcReturnCode'=>'00','AuthCode'=>'P12345',
    'TransId'=>'T1','rnd'=>bin2hex(random_bytes(6)),'hashAlgorithm'=>'ver3','EXTRA.CARDBRAND'=>'VISA','ErrMsg'=>'','storetype'=>'3D_PAY_HOSTING']+[];
  $p=array_merge($p,$over); $p['HASH']=$ver3($p,$key??$STORE);
  $raw=[]; foreach ($p as $k=>$v) $raw[]=rawurlencode($k).'='.rawurlencode((string)$v); return implode('&',$raw); };
$parallel=function(string $mode,array $bodies): array { $h=[];
  foreach ($bodies as $b) { $pp=[]; $h[]=[proc_open(['php',__FILE__,$mode,base64_encode($b)],[1=>['pipe','w'],2=>['pipe','w']],$pp),$pp]; }
  $out=[]; foreach ($h as [$proc,$pp]) { $out[]=trim(stream_get_contents($pp[1]).stream_get_contents($pp[2])); proc_close($proc); } return $out; };

try {
  $pay=new SaasPayment($db,$KEY,['tebAllowLocal'=>true]);
  $teb=new TebPos($db,$KEY,['tebAllowLocal'=>true]);
  $commerce=new Commerce($db);
  $mods=(object)array_fill_keys(array_keys(ClinicAccess::MODULES),'write');
  $commerce->savePackage((object)['id'=>'protest','create'=>true,'name'=>'Pro','description'=>'Pro','published'=>true,'features'=>'','monthly'=>100000,'yearly'=>1000000,'vat'=>'excluded','terms'=>(object)[],'modules'=>$mods,'rank'=>2]);
  $commerce->savePackage((object)['id'=>'plustest','create'=>true,'name'=>'Plus','description'=>'Plus','published'=>true,'features'=>'','monthly'=>200000,'yearly'=>2000000,'vat'=>'excluded','terms'=>(object)[],'modules'=>$mods,'rank'=>3]);
  $tz=new DateTimeZone('Europe/Istanbul'); $today=(new DateTimeImmutable('@'.$now))->setTimezone($tz)->format('Y-m-d');
  $db->beginTransaction();$commerce->assign((object)['partnerId'=>$partner,'plan'=>'protest','kind'=>'trial','starts_on'=>(new DateTimeImmutable($today,$tz))->modify('-5 day')->format('Y-m-d'),'ends_on'=>(new DateTimeImmutable($today,$tz))->modify('+9 day')->format('Y-m-d')]);$db->commit();

  echo "1) Ayarlar: zorunlu alanlar, adres beyaz listesi, şifreli sırlar\n";
  $bad=0;
  foreach ([['enabled'=>true,'clientId'=>'700100000'],['clientId'=>'12ab'],['gate'=>'https://evil.example/fim/est3Dgate'],['gate'=>'https://sanalpos.teb.com.tr.evil.example/fim/est3Dgate'],
    ['api'=>'http://sanalpos.teb.com.tr/fim/api'],['api'=>'https://sanalpos.teb.com.tr/fim/api?x=1'],['api'=>'https://user@sanalpos.teb.com.tr/fim/api'],['gate'=>'https://sanalpos.teb.com.tr/baska/yol'],
    ['api'=>'http://127.0.0.2:'.$port.'/fim/api'],['storeKey'=>'kısa ']] as $b) { try { $teb->saveSettings((object)$b); } catch (RuntimeException $e) { if ($e->getCode()===422) $bad++; } }
  ok($bad===10,'geçersiz/kötü niyetli 10 ayar reddedildi');
  try { (new TebPos($db,$KEY,[]))->saveSettings((object)['gate'=>$bank.'/fim/est3Dgate']); ok(false,'yerel adres config izni olmadan kabul edildi'); } catch (RuntimeException) { ok(true,'yerel (127.0.0.1) adres yalnız test izniyle'); }
  $ok=$teb->saveSettings((object)['enabled'=>true,'test'=>true,'clientId'=>'700100000','storeKey'=>$STORE,'apiUser'=>'apiuser','apiPass'=>'Api|Pass\\1','gate'=>$bank.'/fim/est3Dgate','api'=>$bank.'/fim/api']);
  $raw=(string)$db->query("SELECT payload FROM center_management WHERE kind='tebpos'")->fetchColumn();
  ok($ok['enabled'] && $ok['hasStoreKey'] && $ok['hasApiPass'] && !isset($ok['storeKey']) && !isset($ok['apiPass']) && !str_contains(json_encode($ok),'Gizli') && !str_contains($raw,'Gizli') && !str_contains($raw,'Api|Pass'),'sırlar şifreli, yanıtta yok');
  ok($q1("SELECT id FROM center_management WHERE kind='tebpos'")->fetchColumn()===VetNet\Cpanel\CenterSlots::TEBPOS && VetNet\Cpanel\CenterSlots::TEBPOS!==VetNet\Cpanel\CenterSlots::PAYTR,'TEB ayarı kendi kimliğinde (PayTR ile çakışmaz)');
  $teb->saveSettings((object)['enabled'=>true,'test'=>true,'clientId'=>'700100000','apiUser'=>'apiuser','gate'=>$bank.'/fim/est3Dgate','api'=>$bank.'/fim/api']);
  ok($teb->settings(true)['storeKey']===$STORE && $teb->settings(true)['apiPass']==='Api|Pass\\1','boş bırakılan sırlar korunur');
  ok($pay->gateway()==='teb' && $pay->methods()['card']===true,'kart yolu TEB');

  echo "2) İmza (ver3) ve ham gövde çözümü\n";
  $f=['clientid'=>'700100000','amount'=>'10.00','oid'=>'a|b\\c','okUrl'=>'x','Instalment'=>'','TranType'=>'Auth','storetype'=>'3D_PAY_HOSTING','currency'=>'949','rnd'=>'r','failUrl'=>'y','lang'=>'tr','hashAlgorithm'=>'ver3'];
  ok(TebPos::hash($f,$STORE)===$ver3($f,$STORE),'imza bağımsız uygulamayla aynı (| ve \\ kaçışı dahil)');
  $pb=TebPos::parseBody('EXTRA.CARDBRAND=VISA&a+b=1%2B1&oid=x&oid=y');
  ok(($pb['EXTRA.CARDBRAND']??'')==='VISA' && ($pb['a b']??'')==='1+1' && $pb['oid']==='x','alan adları değişmeden çözülür, tekrar eden alan yok sayılır');
  ok(TebPos::kurus('12000.00')===1200000 && TebPos::kurus('12000,5')===1200050 && TebPos::kurus('1200000',true)===1200000 && TebPos::kurus('1e5')===null,'tutar çevirisi');

  echo "3) Sipariş → tek kullanımlık yönlendirme → banka formu\n";
  $req=fn($i)=>sprintf('%08x-0000-4000-8000-%012x',$i,$i);
  $r=$pay->order($actor,(object)['requestId'=>$req(1),'planId'=>'protest','period'=>'yearly','method'=>'card'],'192.0.2.1','https://vetzimo.test',$now);
  ok($r['method']==='card' && $r['gateway']==='teb' && preg_match('~\A/api/saas/teb/go/[a-f0-9]{32}\z~',$r['go'])===1 && !isset($r['iframe']),'kart siparişi TEB yönlendirmesi döner');
  $token=substr($r['go'],-32); $orderId=$r['id'];
  try { $pay->tebLaunch($token,['partner_id'=>str_repeat('f',32)]+$actor,'https://vetzimo.test',$now); ok(false,'başka bayi açtı'); } catch (RuntimeException $e) { ok($e->getCode()===404,'başka bayi yönlendirmeyi açamaz'); }
  $form=$pay->tebLaunch($token,$actor,'https://vetzimo.test',$now);
  $fl=$form['fields'];
  ok($form['url']===$bank.'/fim/est3Dgate' && $fl['amount']==='12000.00' && $fl['currency']==='949' && $fl['storetype']==='3D_PAY_HOSTING' && $fl['okUrl']==='https://vetzimo.test/api/saas/teb/return'
    && $fl['hash']===$ver3($fl,$STORE) && !preg_grep('/pan|cv2|card|expiry/i',array_keys($fl)),'form: tutar, para birimi, dönüş adresi, imza doğru; kart alanı yok');
  $oid=$fl['oid'];
  $page=TebPos::launchPage($form,'NONCE');
  ok(str_contains($page,'nonce="NONCE"') && !str_contains($page,'<script>') && str_contains($page,htmlspecialchars($fl['hash'],ENT_QUOTES)),'yönlendirme sayfası: nonce\'lu betik, değerler kaçışlı');
  $pay->tebLaunch($token,$actor,'https://vetzimo.test',$now); $pay->tebLaunch($token,$actor,'https://vetzimo.test',$now);
  try { $pay->tebLaunch($token,$actor,'https://vetzimo.test',$now); ok(false,'4. açılış'); } catch (RuntimeException $e) { ok(in_array($e->getCode(),[410],true),'en fazla 3 açılış'); }
  ok($subs()===[],'henüz paket yok');

  echo "4) Sahte ve çelişkili dönüşler paket açmaz\n";
  ok($pay->tebReturn($retBody($oid,'12000.00',[],'yanlis-anahtar'),$now)==='checking' && $subs()===[],'yanlış anahtarla imzalı "onaylandı" → paket yok');
  $forged=str_replace('amount=12000.00','amount=1.00',$retBody($oid,'12000.00'));
  ok($pay->tebReturn($forged,$now)==='checking' && $subs()===[],'tutarı değiştirilmiş dönüş → imza bozulur, paket yok');
  ok($pay->tebReturn($retBody($oid,'12000.00'),$now)==='checking' && $subs()===[] && $q1('SELECT status FROM saas_card_attempt WHERE oid=?',[$oid])->fetchColumn()==='hold','geçerli imza ama bankada kayıt yok → bekletilir, paket yok');
  $put(['orders'=>[$oid=>['stat'=>'C','amount'=>1000]]]);
  ok($pay->tebReturn($retBody($oid,'12000.00'),$now)==='checking' && $subs()===[],'bankada tutar farklı (10 TL) → paket yok');
  $put(['orders'=>[$oid=>['stat'=>'weird','amount'=>1200000]]]);
  ok($pay->tebReturn($retBody($oid,'12000.00'),$now)==='checking' && $subs()===[],'banka durumu belirsiz → paket yok');
  $st=$get(); $st['down']=true; $put($st);
  ok($pay->tebReturn($retBody($oid,'12000.00'),$now)==='checking' && $subs()===[],'banka API yanıt vermiyor → paket yok');
  ok($pay->tebReturn('',$now)==='failed' && $pay->tebReturn('oid=../../etc&HASH=x',$now)==='failed' && $pay->tebReturn(str_repeat('a',20000),$now)==='failed','boş, bozuk ve dev gövde reddedilir');

  echo "5) Banka onayı: 10 eşzamanlı dönüş → tek tahsis\n";
  $put(['orders'=>[$oid=>['stat'=>'C','amount'=>1200000,'auth'=>'A77777']]]);
  $out=$parallel('ret',array_fill(0,10,$retBody($oid,'12000.00')));
  $terms=$subs();
  ok(count(array_filter($out,fn($o)=>$o==='paid'))===10,'10 dönüşün hepsi "ödendi" görür ('.implode(',',array_count_values($out)?array_keys(array_count_values($out)):[]).')');
  ok(count($terms)===1 && $terms[0]['plan_id']==='protest' && $terms[0]['starts_on']===$today,'yalnız 1 ücretli dönem açıldı, bugün başladı');
  $o=$q1('SELECT status,reference FROM saas_order WHERE id=?',[$orderId])->fetch(PDO::FETCH_ASSOC);
  ok($o['status']==='paid' && str_contains($o['reference'],'A77777'),'sipariş ödendi, banka onay kodu kayıtlı');
  ok((int)$q1("SELECT COUNT(*) FROM clinic_subscription WHERE partner_id=? AND kind='trial' AND ends_on>=?",[$partner,$today])->fetchColumn()===0,'deneme bugün kapandı');
  ok($pay->order($actor,(object)['requestId'=>$req(1),'planId'=>'protest','period'=>'yearly','method'=>'card'],'192.0.2.1','https://vetzimo.test',$now)['status']==='paid','aynı istek tekrar gönderilince yeniden ödeme açılmaz');
  try { $pay->tebLaunch($token,$actor,'https://vetzimo.test',$now); ok(false,'ödenmiş siparişin yönlendirmesi açıldı'); } catch (RuntimeException $e) { ok(in_array($e->getCode(),[409,410],true),'ödenmiş siparişin yönlendirmesi kapalı'); }

  echo "6) Çift ödeme: aynı siparişin iki denemesi de bankada onaylı → biri tahsis, diğeri otomatik iptal\n";
  $r2=$pay->order($actor,(object)['requestId'=>$req(2),'planId'=>'protest','period'=>'monthly','method'=>'card'],'192.0.2.1','https://vetzimo.test',$now);
  $fa=$pay->tebLaunch(substr($r2['go'],-32),$actor,'https://vetzimo.test',$now)['fields'];
  $r2b=$pay->order($actor,(object)['requestId'=>$req(2),'planId'=>'protest','period'=>'monthly','method'=>'card'],'192.0.2.1','https://vetzimo.test',$now);
  ok($r2b['id']===$r2['id'] && $r2b['go']!==$r2['go'],'ikinci sekme: aynı sipariş, yeni deneme');
  $fb=$pay->tebLaunch(substr($r2b['go'],-32),$actor,'https://vetzimo.test',$now)['fields'];
  $put(['orders'=>[$fa['oid']=>['stat'=>'C','amount'=>120000],$fb['oid']=>['stat'=>'C','amount'=>120000,'flat'=>true]]]);
  $out=$parallel('ret',[$retBody($fa['oid'],'1200.00'),$retBody($fb['oid'],'1200.00'),$retBody($fa['oid'],'1200.00'),$retBody($fb['oid'],'1200.00')]);
  $st=$q1('SELECT status FROM saas_card_attempt WHERE oid IN (?,?) ORDER BY status',[$fa['oid'],$fb['oid']])->fetchAll(PDO::FETCH_COLUMN);
  ok($st===['paid','voided'],'biri tahsil edildi, diğeri bankada iptal: '.json_encode($st));
  ok(count($subs())===2 && count($get()['voids']??[])===1,'yalnız 1 ek dönem açıldı, 1 iptal (Void) gönderildi '.json_encode($get()['voids']??null));
  $late=[$pay->tebReturn($retBody($fa['oid'],'1200.00'),$now),$pay->tebReturn($retBody($fb['oid'],'1200.00'),$now)]; sort($late);
  ok($late===['failed','paid'] && count($subs())===2 && count($get()['voids']??[])===1,'geç gelen tekrar dönüşler yeni işlem yapmaz');

  echo "7) Reddedilen ödeme: paket yok, sipariş açık kalır, yeniden denenebilir\n";
  $r3=$pay->order($actor,(object)['requestId'=>$req(3),'planId'=>'plustest','period'=>'yearly','method'=>'card'],'192.0.2.1','https://vetzimo.test',$now);
  $f3=$pay->tebLaunch(substr($r3['go'],-32),$actor,'https://vetzimo.test',$now)['fields'];
  $put(['orders'=>[]]);
  ok($pay->tebReturn($retBody($f3['oid'],'24000.00',['mdStatus'=>'0','Response'=>'Declined','ProcReturnCode'=>'51','ErrMsg'=>'Yetersiz bakiye']),$now)==='failed','imzalı ret → başarısız');
  ok(count($subs())===2 && $q1('SELECT status FROM saas_order WHERE id=?',[$r3['id']])->fetchColumn()==='pending' && $q1('SELECT note FROM saas_card_attempt WHERE oid=?',[$f3['oid']])->fetchColumn()==='Yetersiz bakiye','paket yok, sipariş bekliyor, banka mesajı kayıtlı');

  echo "8) Tarayıcı dönmedi: mutabakat görevi bankadan sorup üst paketi açar (4 paralel görev → tek tahsis)\n";
  $r3b=$pay->order($actor,(object)['requestId'=>$req(3),'planId'=>'plustest','period'=>'yearly','method'=>'card'],'192.0.2.1','https://vetzimo.test',$now);
  $f3b=$pay->tebLaunch(substr($r3b['go'],-32),$actor,'https://vetzimo.test',$now-600)['fields'];
  $db->prepare('UPDATE saas_card_attempt SET launched_at=?,checked_at=0 WHERE oid=?')->execute([$now-600,$f3b['oid']]);
  $put(['orders'=>[$f3b['oid']=>['stat'=>'C','amount'=>2400000]]]);
  $out=$parallel('rec',array_fill(0,4,''));
  $terms=$subs(); $plus=array_values(array_filter($terms,fn($t)=>$t['plan_id']==='plustest'));
  ok(count($plus)===1 && $plus[0]['starts_on']===$today,'üst paket (Plus) bugün başladı, tek kez: '.json_encode($out));
  ok((int)(new DateTimeImmutable($plus[0]['ends_on']))->diff(new DateTimeImmutable($today))->days>365,'eski paketin kalan günleri yeni pakete eklendi');
  ok($q1("SELECT COUNT(*) FROM clinic_subscription WHERE partner_id=? AND kind='paid' AND plan_id='protest' AND ends_on>=?",[$partner,$today])->fetchColumn()==0,'eski (alt) paket dönemi kapandı');

  echo "9) Ek paket kartla (TEB) → kredi bir kez\n";
  $addons=new AddonPackages($db);
  $addons->saveCatalog((object)['hidden'=>false,'packages'=>[(object)['id'=>'vsms-500','kind'=>'vsms','name'=>'VetZimo SMS 500','quantity'=>500,'price'=>10000,'vat'=>'included','active'=>true,'description'=>'']]]);
  $ra=$pay->addonOrder($actor,(object)['requestId'=>$req(9),'packageId'=>'vsms-500','method'=>'card'],'192.0.2.1','https://vetzimo.test',$now);
  $fa9=$pay->tebLaunch(substr($ra['go'],-32),$actor,'https://vetzimo.test',$now)['fields'];
  ok($fa9['amount']==='100.00','ek paket tutarı');
  $put(['orders'=>[$fa9['oid']=>['stat'=>'C','amount'=>10000]]]);
  $parallel('ret',array_fill(0,6,$retBody($fa9['oid'],'100.00')));
  ok($addons->balances($partner)['vsms']===500,'500 kredi tek kez tanımlandı');

  echo "10) Çift ödeme gün sonundan sonra: iptal olmazsa iade görevi + yönetici iadesi\n";
  $r10=$pay->order($actor,(object)['requestId'=>$req(10),'planId'=>'plustest','period'=>'monthly','method'=>'card'],'192.0.2.1','https://vetzimo.test',$now);
  $x=$pay->tebLaunch(substr($r10['go'],-32),$actor,'https://vetzimo.test',$now)['fields'];
  $r10b=$pay->order($actor,(object)['requestId'=>$req(10),'planId'=>'plustest','period'=>'monthly','method'=>'card'],'192.0.2.1','https://vetzimo.test',$now);
  $y=$pay->tebLaunch(substr($r10b['go'],-32),$actor,'https://vetzimo.test',$now)['fields'];
  $put(['orders'=>[$x['oid']=>['stat'=>'C','amount'=>240000],$y['oid']=>['stat'=>'C','amount'=>240000]],'voidFails'=>true]);
  $pay->tebReturn($retBody($x['oid'],'2400.00'),$now); $pay->tebReturn($retBody($y['oid'],'2400.00'),$now);
  ok($q1('SELECT status FROM saas_card_attempt WHERE oid=?',[$y['oid']])->fetchColumn()==='refund','iptal edilemeyen çift ödeme "iade gerekli"');
  try { $pay->adminTebRefund((object)['oid'=>$y['oid']],$now); ok(false,'onaysız iade'); } catch (RuntimeException $e) { ok($e->getCode()===422,'iade açık onay ister'); }
  ok($pay->adminTebRefund((object)['oid'=>$y['oid'],'confirm'=>true],$now)['ok'] && in_array($y['oid'].':2400.00',$get()['credits']??[],true),'yönetici iadesi bankaya tam tutarla gitti');
  try { $pay->adminTebRefund((object)['oid'=>$y['oid'],'confirm'=>true],$now); ok(false,'ikinci iade'); } catch (RuntimeException $e) { ok($e->getCode()===409,'aynı iade ikinci kez yapılamaz'); }

  echo "11) Bekletilen ödeme: yönetici TEB panelinde görüp onaylar (doğrulama işareti zorunlu)\n";
  $r11=$pay->order($actor,(object)['requestId'=>$req(11),'planId'=>'protest','period'=>'monthly','method'=>'card'],'192.0.2.1','https://vetzimo.test',$now);
  $z=$pay->tebLaunch(substr($r11['go'],-32),$actor,'https://vetzimo.test',$now)['fields'];
  $put(['orders'=>[],'down'=>true]);
  $pay->tebReturn($retBody($z['oid'],'1200.00'),$now);
  try { $pay->adminTebApprove((object)['oid'=>$z['oid']],$now); ok(false,'işaretsiz onay'); } catch (RuntimeException $e) { ok($e->getCode()===422,'doğrulama işareti olmadan onay yok'); }
  $before=count($subs()); $pay->adminTebApprove((object)['oid'=>$z['oid'],'verified'=>true],$now);
  ok(count($subs())===$before+1 && $q1('SELECT status FROM saas_order WHERE id=?',[$r11['id']])->fetchColumn()==='paid','elle onay paketi açtı');
  try { $pay->adminTebApprove((object)['oid'=>$z['oid'],'verified'=>true],$now); ok(false,'ikinci onay'); } catch (RuntimeException $e) { ok($e->getCode()===409,'ikinci onay yapılamaz'); }
  $rows=$pay->adminOrders(); $withA=array_values(array_filter($rows,fn($r)=>$r['attempts']));
  ok($withA && !str_contains(json_encode($rows),'Gizli') && !str_contains(json_encode($rows),'Api|Pass') && isset($withA[0]['attempts'][0]['oid']),'yönetici listesi denemeleri gösterir, sır içermez');

  echo "12) Havale ve eski PayTR yolu bozulmadı\n";
  $db->exec("INSERT INTO center_management(id,kind,payload) VALUES ('".str_repeat('b',32)."','shop_bank','".json_encode(['enabled'=>'yes','beneficiary'=>'Soft Zimo','iban'=>'TR000000000000000000000001'])."')");
  $b=$pay->order($actor,(object)['requestId'=>$req(12),'planId'=>'protest','period'=>'monthly','method'=>'bank'],'192.0.2.1','https://vetzimo.test',$now);
  ok($b['method']==='bank' && str_contains($b['instruction'],'TR000000000000000000000001') && !isset($b['go']),'havale talimatı');
  $pay->reference($actor,(object)['id'=>$b['id'],'reference'=>'DEKONT-297']);
  $before=count($subs()); $pay->review((object)['id'=>$b['id'],'action'=>'approved','verified'=>true],$now);
  ok(count($subs())===$before+1,'havale onayı paketi açtı');
  $teb->saveSettings((object)['enabled'=>false,'test'=>true,'clientId'=>'700100000','apiUser'=>'apiuser','gate'=>$bank.'/fim/est3Dgate','api'=>$bank.'/fim/api']);
  ok($pay->gateway()==='' && $pay->methods()['card']===false,'TEB kapalı + PayTR kapalı → kart kapalı');
  try { $pay->order($actor,(object)['requestId'=>$req(13),'planId'=>'protest','period'=>'monthly','method'=>'card'],'192.0.2.1','https://vetzimo.test',$now); ok(false,'kapalı kart'); } catch (RuntimeException $e) { ok($e->getCode()===422,'kapalı kartla sipariş açılmaz'); }
  $pay->saveSettings((object)['enabled'=>true,'merchantId'=>'123456','key'=>'TestKey12345','salt'=>'TestSalt12345','test'=>true]);
  ok($pay->gateway()==='paytr','TEB kapalıyken eski PayTR kullanılır');
  $teb->saveSettings((object)['enabled'=>true,'test'=>true,'clientId'=>'700100000','apiUser'=>'apiuser','gate'=>$bank.'/fim/est3Dgate','api'=>$bank.'/fim/api']);
  ok($pay->gateway()==='teb','TEB açılınca yeni kart ödemeleri TEB’e gider (PayTR açık olsa da)');
  // TEB'e geçmeden önce açılmış bekleyen PayTR siparişinin bildirimi hâlâ işlenir.
  $legacyId=str_repeat('e',32);
  $db->prepare("INSERT INTO saas_order(id,partner_id,plan_id,plan_name,period,amount,method,status,instruction,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)")->execute([$legacyId,$partner,'protest','Pro','monthly',120000,'card','pending','','Test',$now]);
  $sign=fn($oid,$s,$t)=>base64_encode(hash_hmac('sha256',$oid.'TestSalt12345'.$s.$t,'TestKey12345',true));
  $before=count($subs());
  ok($pay->callback(['merchant_oid'=>$legacyId,'status'=>'success','total_amount'=>'120000','hash'=>$sign($legacyId,'success','120000')],$now)==='OK' && count($subs())===$before+1,'eski PayTR bildirimi bozulmadı');

  echo "13) Kaynak denetimleri: CSRF muafiyeti yalnız dönüş ucunda, CSP, rota ve görev\n";
  $idx=file_get_contents(dirname(__DIR__).'/public/index.php');
  ok(str_contains($idx,"\$path==='/api/saas/teb/return' && \$method==='POST'") && strpos($idx,"/api/saas/teb/return' && \$method==='POST'")<strpos($idx,'$bridgeAgent=!$externalWeb'),'dönüş ucu Origin denetiminden önce, kendi imza/teyit akışıyla');
  ok(str_contains($idx,"script-src 'nonce-\".\$tebNonce.\"'") && str_contains($idx,"frame-ancestors 'none'"),'yönlendirme sayfası nonce CSP ile');
  ok(str_contains(file_get_contents(dirname(__DIR__).'/src/CronGuard.php'),"'teb-reconcile' => 180") && is_file(dirname(__DIR__).'/bin/teb-reconcile.php'),'mutabakat görevi kayıtlı');
  $shop=file_get_contents(dirname(__DIR__).'/public/center-shop.js');
  ok(str_contains($shop,'/^\\/api\\/saas\\/teb\\/go\\/[a-f0-9]{32}$/.test(r.go)') && str_contains($shop,'odeme-kontrol'),'mağaza yalnız kendi yönlendirme adresine gider');
  $foot=VetNet\Cpanel\MarketFooter::render(['marka'=>'VetZimo'],$now);
  ok(str_contains($foot,'/img/pay/troy.svg') && str_contains($foot,'/img/pay/visa.svg') && str_contains($foot,'/img/pay/mastercard.svg') && str_contains($page,'/img/pay/troy.svg')
    && str_contains($idx,"default-src 'none'; img-src 'self';") && !preg_match('/<script|onload|href=/i',(string)file_get_contents(dirname(__DIR__).'/public/img/pay/troy.svg')),'TROY logosu diğer kart logolarıyla eşit boyutta alt bilgide ve ödeme sayfasında');
  echo "PASS TEB sanal POS: imza, beyaz liste, banka teyidi, eşzamanlı tek tahsis, çift ödeme iptal/iade, mutabakat, ek/üst paket, havale ve PayTR\n";
} finally { proc_terminate($srv); @unlink($state); }
