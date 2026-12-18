<?php
declare(strict_types=1);
// Bayi mağazası "Siparişi iptal et": yalnız kendi bekleyen/başarısız/reddedilen siparişi; havale bildirimi yapılmış ya da ödenmiş
// sipariş kaldırılamaz; iptal edilen bayinin listesinden çıkar, yönetici kaydında kalır. İptalden sonra bankadan başarılı
// ödeme gelirse para boşa gitmez (paket açılır). Eşzamanlı iptal ve iptal ↔ ödeme yarışı. Satış sitesi yıllık açılır,
// Yıl Özeti yalnız bayi yöneticisine açıktır.
use VetNet\Cpanel\{Database,Installer,DealerLogin,IdentityApi,Commerce,SaasPayment,ClinicAccess};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code,string $m): void { try { $f(); } catch (RuntimeException $e) { ok($e->getCode()===$code,$m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return; } throw new LogicException($m.': hata vermedi'); }
$dsn=getenv('VETNET_TEST_DSN');
$key=base64_encode(str_repeat('k',32));

// Alt süreç: aynı siparişi iptal et ya da ödeme bildirimi gönder (eşzamanlılık denemesi)
if (($argv[1] ?? '')==='child') {
  $db=Database::connect($dsn,'root','');
  $pay=new SaasPayment($db,$key,['paytrEndpoint'=>'http://127.0.0.1:1/']);
  $actor=json_decode($argv[3],true);
  for ($k=0;$k<30;$k++) {
    try {
      if ($argv[2]==='cancel') { $r=$pay->cancel($actor,(object)['id'=>$argv[4]],time()); echo $r['already']?'A':'C'; }
      else { $oid=$argv[4];$sig=base64_encode(hash_hmac('sha256',$oid.'TestSalt12345success'.$argv[5],'TestKey12345',true));
        echo $pay->callback(['merchant_oid'=>$oid,'status'=>'success','total_amount'=>$argv[5],'hash'=>$sig],time())==='OK'?'P':'?'; }
      exit(0);
    } catch (PDOException $e) { if (in_array((int)($e->errorInfo[1] ?? 0),[1213,1205],true)) { usleep(20000*($k+1)); continue; } echo 'X'.$e->getMessage(); exit(1); }
      catch (RuntimeException $e) { echo 'E'.$e->getCode(); exit(0); }
  }
  echo 'T'; exit(1);
}
function spawn(array $args): array {
  $ps=[]; foreach ($args as $a) $ps[]=popen(PHP_BINARY.' '.escapeshellarg(__FILE__).' child '.implode(' ',array_map('escapeshellarg',$a)).' 2>&1','r');
  $out=[]; foreach ($ps as $p) { $out[]=trim(stream_get_contents($p)); pclose($p); } return $out;
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Iptal Test','05551000300','iptal@example.test','Iptal-test-secret-42');
$now=strtotime('2026-12-18 10:00:00 +03:00');
$login=(new DealerLogin($db,str_repeat('o',32)))->signIn('05551000300','Iptal-test-secret-42','192.0.2.30',time());
$actor=(new IdentityApi($db))->actor([VetNet\Cpanel\SessionRepository::SESSION_COOKIE=>$login['token'],VetNet\Cpanel\SessionRepository::DEVICE_COOKIE=>$login['device']],time());
$partner=$actor['partner_id'];
ok($actor['role']==='dealer','Kurulum hesabı bayi yöneticisi değil');
$sock=stream_socket_server('tcp://127.0.0.1:0');$port=(int)substr(strrchr(stream_socket_get_name($sock,false),':'),1);fclose($sock);
$srv=proc_open(['php','-S','127.0.0.1:'.$port,__DIR__.'/fixtures/paytr-mock.php'],[1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes);
usleep(400000);
try {
  $pay=new SaasPayment($db,$key,['paytrEndpoint'=>'http://127.0.0.1:'.$port.'/']);
  $commerce=new Commerce($db);
  $commerce->savePackage((object)['id'=>'plustest','create'=>true,'name'=>'Plus','description'=>'Plus paket','published'=>true,'features'=>'',
    'monthly'=>80000,'yearly'=>800000,'vat'=>'excluded','terms'=>(object)[],'modules'=>(object)array_fill_keys(array_keys(ClinicAccess::MODULES),'write')]);
  $pay->saveSettings((object)['enabled'=>true,'merchantId'=>'123456','key'=>'TestKey12345','salt'=>'TestSalt12345','test'=>true]);
  $db->exec("INSERT INTO center_management(id,kind,payload) VALUES ('".str_repeat('b',32)."','shop_bank','".json_encode(['enabled'=>'yes','beneficiary'=>'Soft Zimo','iban'=>'TR000000000000000000000001'])."')");
  $order=fn(string $req,string $method)=>$pay->order($actor,(object)['requestId'=>$req,'planId'=>'plustest','period'=>'yearly','method'=>$method],'192.0.2.1','https://vetzimo.test',$now);
  $status=fn(string $id)=>(string)$db->query('SELECT status FROM saas_order WHERE id='.$db->quote($id))->fetchColumn();
  $visible=fn(string $id)=>in_array($id,array_column($pay->orders($partner),'id'),true);
  $sign=fn($oid,$st,$tot)=>base64_encode(hash_hmac('sha256',$oid.'TestSalt12345'.$st.$tot,'TestKey12345',true));

  // 1) Havale bekleyen sipariş iptal edilir, bayinin listesinden çıkar, yönetici kaydında "cancelled" kalır; tekrar iptal güvenli
  $b=$order('aaaaaaaa-0000-4000-8000-000000000001','bank');
  ok($visible($b['id']),'Sipariş listede yok');
  $r=$pay->cancel($actor,(object)['id'=>$b['id']],$now);
  ok($r['ok'] && !$r['already'] && $status($b['id'])==='cancelled' && !$visible($b['id']),'Bekleyen havale iptal edilmedi/listede kaldı');
  ok(in_array('cancelled',array_column(array_filter($pay->adminOrders(),fn($o)=>$o['id']===$b['id']),'status'),true),'Yönetici kaydında iptal görünmüyor');
  ok($pay->cancel($actor,(object)['id'=>$b['id']],$now)['already']===true,'İkinci iptal hata verdi');
  fails(fn()=>$pay->reference($actor,(object)['id'=>$b['id'],'reference'=>'DEK-1']),409,'İptal edilen siparişe havale bildirildi');
  fails(fn()=>$pay->review((object)['id'=>$b['id'],'action'=>'approved','verified'=>true],$now),409,'İptal edilen havale onaylandı');

  // 2) Başka bayinin siparişi / geçersiz kimlik → 404
  $b2=$order('aaaaaaaa-0000-4000-8000-000000000002','bank');
  fails(fn()=>$pay->cancel(['partner_id'=>'baska-bayi']+$actor,(object)['id'=>$b2['id']],$now),404,'Başka bayinin siparişi iptal edildi');
  fails(fn()=>$pay->cancel($actor,(object)['id'=>'x'],$now),404,'Geçersiz kimlik');
  ok($status($b2['id'])==='pending','Başka bayi denemesi siparişi değiştirdi');

  // 3) Havale bildirimi yapılmış (kontrolde) ve ödenmiş sipariş kaldırılamaz
  $pay->reference($actor,(object)['id'=>$b2['id'],'reference'=>'DEK-2']);
  fails(fn()=>$pay->cancel($actor,(object)['id'=>$b2['id']],$now),409,'Kontroldeki havale iptal edildi');
  $pay->review((object)['id'=>$b2['id'],'action'=>'approved','verified'=>true],$now);
  fails(fn()=>$pay->cancel($actor,(object)['id'=>$b2['id']],$now),409,'Ödenmiş sipariş iptal edildi');
  ok($status($b2['id'])==='paid' && $visible($b2['id']),'Ödenmiş sipariş bozuldu');

  // 4) Başarısız ve reddedilen sipariş listeden kaldırılabilir
  $c=$order('aaaaaaaa-0000-4000-8000-000000000003','card');
  $pay->callback(['merchant_oid'=>$c['id'],'status'=>'failed','total_amount'=>'960000','hash'=>$sign($c['id'],'failed','960000')],$now);
  ok($status($c['id'])==='failed','Başarısız ödeme durumu');
  $pay->cancel($actor,(object)['id'=>$c['id']],$now);
  ok($status($c['id'])==='cancelled' && !$visible($c['id']),'Başarısız sipariş kaldırılmadı');
  $b3=$order('aaaaaaaa-0000-4000-8000-000000000004','bank');
  $pay->review((object)['id'=>$b3['id'],'action'=>'rejected'],$now);
  $pay->cancel($actor,(object)['id'=>$b3['id']],$now);
  ok($status($b3['id'])==='cancelled','Reddedilen sipariş kaldırılmadı');

  // 5) Kart: iptalden sonra banka başarılı derse paket açılır (para boşa gitmez); başarısız derse iptal kalır
  $terms0=(int)$db->query("SELECT COUNT(*) FROM clinic_subscription WHERE partner_id=".$db->quote($partner)." AND kind='paid'")->fetchColumn();
  $c2=$order('aaaaaaaa-0000-4000-8000-000000000005','card');
  $pay->cancel($actor,(object)['id'=>$c2['id']],$now);
  $pay->callback(['merchant_oid'=>$c2['id'],'status'=>'failed','total_amount'=>'960000','hash'=>$sign($c2['id'],'failed','960000')],$now);
  ok($status($c2['id'])==='cancelled','Başarısız bildirim iptali değiştirdi');
  $pay->callback(['merchant_oid'=>$c2['id'],'status'=>'success','total_amount'=>'960000','hash'=>$sign($c2['id'],'success','960000')],$now);
  $pay->callback(['merchant_oid'=>$c2['id'],'status'=>'success','total_amount'=>'960000','hash'=>$sign($c2['id'],'success','960000')],$now);
  $terms1=(int)$db->query("SELECT COUNT(*) FROM clinic_subscription WHERE partner_id=".$db->quote($partner)." AND kind='paid'")->fetchColumn();
  ok($status($c2['id'])==='paid' && $terms1===$terms0+1 && $visible($c2['id']),'İptal sonrası alınan ödeme paketi açmadı ya da çift açtı');

  // 6) Eşzamanlı: aynı siparişe 8 süreç aynı anda iptal → tek "C", geri kalanı "A"
  $c3=$order('aaaaaaaa-0000-4000-8000-000000000006','bank');
  $out=spawn(array_fill(0,8,['cancel',json_encode($actor),$c3['id']]));
  ok(count(array_filter($out,fn($o)=>$o==='C'))===1 && count(array_filter($out,fn($o)=>$o==='A'))===7 && $status($c3['id'])==='cancelled','Eşzamanlı iptal tutarsız: '.implode(',',$out));

  // 7) Yarış: iptal ↔ başarılı kart ödemesi (4 tur). Sonuç her turda: sipariş ödenmiş + tam bir paket dönemi.
  for ($i=7;$i<=10;$i++) {
    $before=(int)$db->query("SELECT COUNT(*) FROM clinic_subscription WHERE partner_id=".$db->quote($partner)." AND kind='paid'")->fetchColumn();
    $cx=$order(sprintf('aaaaaaaa-0000-4000-8000-%012d',$i),'card');
    $out=spawn([['cancel',json_encode($actor),$cx['id']],['pay',json_encode($actor),$cx['id'],'960000'],['cancel',json_encode($actor),$cx['id']],['pay',json_encode($actor),$cx['id'],'960000']]);
    $after=(int)$db->query("SELECT COUNT(*) FROM clinic_subscription WHERE partner_id=".$db->quote($partner)." AND kind='paid'")->fetchColumn();
    ok($status($cx['id'])==='paid' && $after===$before+1 && !preg_grep('/^[XT?]/',$out),'İptal/ödeme yarışı tutarsız: '.implode(',',$out).' durum='.$status($cx['id']).' dönem='.($after-$before));
  }

  // 8) Kaynak denetimleri: rota + yetki, mağaza düğmesi, Yıl Özeti yetkisi, satış sitesi yıllık varsayılan
  $root=dirname(__DIR__);
  $index=file_get_contents($root.'/public/index.php');
  ok(substr_count($index,"'/api/saas/store/cancel'")===2 && str_contains($index,"if (\$path==='/api/saas/store/cancel') reply(\$payment->cancel(\$actor,\$body,\$now));"),'İptal rotası');
  ok(substr_count($index,"Yıl Özeti yalnız bayi yöneticisine açıktır.")===2,'Yıl Özeti sunucu yetkisi (2 uç)');
  $app=file_get_contents($root.'/public/app.js');
  ok(substr_count($app,'function vzYr(e,seg){let lv=seg==="lv";if(!e||S.preview||S.role!=="dealer"||')===1,'Yıl Özeti istemci yetkisi');
  $shop=file_get_contents($root.'/public/center-shop.js');
  ok(str_contains($shop,'"/api/saas/store/cancel"') && str_contains($shop,'["pending","failed","rejected"].includes(row.status)') && str_contains($shop,'Evet, iptal et'),'Mağaza iptal düğmesi');
  $html=$commerce->marketPackages();
  ok(preg_match_all('~data-price="monthly" hidden~',$html)>=1 && !preg_match('~data-price="yearly"[^>]*hidden~',$html) && !str_contains($html,'donem=monthly') && str_contains($html,'donem=yearly'),'Satış sitesi yıllık varsayılan değil');
  ok(str_contains($html,'class="pk-save">−%16</em>'),'Yıllık kazanç rozeti yok/yanlış');
  $commerce->savePackage((object)['id'=>'aylikonly','create'=>true,'name'=>'Aylik','description'=>'Yalnız aylık','published'=>true,'features'=>'',
    'monthly'=>50000,'yearly'=>null,'vat'=>'excluded','terms'=>(object)[],'modules'=>(object)array_fill_keys(array_keys(ClinicAccess::MODULES),'write')]);
  ok(preg_match('~data-price="yearly"><strong>500,00 ₺</strong><small>Aylık · \+ KDV</small>~u',$commerce->marketPackages())===1,'Yıllık fiyatı olmayan paket yıllık görünümde aylık fiyatı göstermiyor');
  $page=file_get_contents($root.'/public/market-pages/'.hash('sha256','/platform/paketler').'.html');
  ok(str_contains($page,'data-period="monthly" aria-pressed="false">Aylık</button><button type="button" data-period="yearly" aria-pressed="true">Yıllık</button>'),'Paketler sayfasında Yıllık seçili değil');
  echo "saas-order-cancel: TAMAM (iptal, yetki, ödeme koruması, 8 eşzamanlı iptal, 4 iptal↔ödeme yarışı, yıllık varsayılan, Yıl Özeti yetkisi)\n";
} finally { proc_terminate($srv); }
