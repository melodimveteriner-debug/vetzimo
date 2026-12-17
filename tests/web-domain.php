<?php
declare(strict_types=1);
// Bayi web sitesi özel alan adı: merkezin "sunucuda hazır" onayı (config listesine gerek yok), bayinin kurulum talebi ve merkez bildirimi,
// doğrulanmış + yayındaki alan adında eski /web/kisa-ad adresinden kalıcı yönlendirme, alan adı değişince onayın düşmesi, bayiler arası çakışma yok,
// eşzamanlı talep ve onaylar.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,IdentityApi,WebBuilder,WebBuilderAdmin,Center};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,string $m,int $code=0): void { try { $f(); } catch (RuntimeException $e) { if($code && $e->getCode()!==$code) throw new RuntimeException($m.' (kod '.$e->getCode().')'); return; } throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Alan Test','05551000311','alan@example.test','Alan-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('s',32)); $identity=new IdentityApi($db);
$l=$login->signIn('05551000311','Alan-test-secret-42','192.0.2.60',$now);
$actor=$identity->actor([SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']],$now); $partner=$actor['partner_id'];
$config=['origin'=>'https://example.test','webBuilderServerIp'=>'203.0.113.7'];
$web=new WebBuilder($db,$config);
// Sahte DNS (ağ yok): ad => [tür => kayıtlar]
$GLOBALS['fakeDns']=[];
WebBuilder::$resolver=static fn(string $name,int $type): array=>$GLOBALS['fakeDns'][$name][$type]??[];
$nsRec=static fn(string ...$n): array=>array_map(static fn($t)=>['host'=>'x','type'=>'NS','target'=>$t],$n);
$web->create($actor,'patiklinik',['name'=>'Pati Klinik']);
$site=fn()=>$web->site($partner);
// ikinci bayi (çakışma kontrolü)
$copy=$db->query('SELECT * FROM partner_account WHERE id='.$db->quote($partner))->fetch(PDO::FETCH_ASSOC);
$copy=['id'=>$partner.'-b','name'=>'İkinci Bayi','code'=>$copy['code'].'B']+$copy;
foreach (['email','phone','slug','username'] as $k) if (isset($copy[$k]) && is_string($copy[$k]) && $copy[$k]!=='') $copy[$k]='b-'.$copy[$k];
$db->prepare('INSERT INTO partner_account('.implode(',',array_keys($copy)).') VALUES ('.implode(',',array_fill(0,count($copy),'?')).')')->execute(array_values($copy));
$web->create(['partner_id'=>$partner.'-b']+$actor,'ikinciklinik',['name'=>'İkinci Klinik']);
$db->exec("INSERT INTO identity_account(id,kind,identifier) VALUES ('merkez-1','center','merkez@example.test')");
$db->exec("INSERT INTO identity_center(account_id,workspace_id,is_owner) VALUES ('merkez-1','merkez',1)");
$host='www.patiklinik-test.com';
ok($web->serverAddress()==='203.0.113.7','Sunucu adresi ayardan okunmadı');
fails(fn()=>$web->requestDomain($site(),'',$now),'Alan adı yokken talep kabul edildi',422);
$web->domain($site(),$host);
ok($site()['custom_host']===$host && !$web->hostReady($host) && !WebBuilder::liveHost($db,$host),'Kaydedilen alan adı onaysız yayına alındı');
ok($web->canonicalBase($site())===null,'Onaysız alan adına yönlendirme var');
fails(fn()=>$web->domain($web->site($partner.'-b'),$host),'İki bayi aynı alan adını aldı',409);
// nameserver yönlendirmesi ve DNS durumu
ok($web->nameservers()===['thor1.ixirhost.com','thor2.ixirhost.com'],'Varsayılan nameserver adresleri yanlış');
ok((new WebBuilder($db,$config+['webBuilderNameservers'=>['NS1.Ornek.com.','kötü ad']]))->nameservers()===['ns1.ornek.com'],'Nameserver ayarı süzülmedi');
$GLOBALS['fakeDns']['patiklinik-test.com'][DNS_NS]=$nsRec('ns1.baskafirma.net','ns2.baskafirma.net');
$d=(new WebBuilder($db,$config))->dnsStatus($host);
ok(!$d['nsOk'] && $d['ns']===['ns1.baskafirma.net','ns2.baskafirma.net'] && !$d['aOk'],'Başka firmadaki nameserver tamam sayıldı');
ok(str_contains(WebBuilderAdmin::dnsBadge($d,$web->nameservers()),'henüz değişmedi'),'DNS rozeti yanlış');
$GLOBALS['fakeDns']['patiklinik-test.com'][DNS_NS]=$nsRec('THOR2.ixirhost.com.','thor1.ixirhost.com');
$d=(new WebBuilder($db,$config))->dnsStatus($host);
ok($d['nsOk'] && str_contains(WebBuilderAdmin::dnsBadge($d,[]),'tamam'),'thor1/thor2 nameserver tanınmadı');
$GLOBALS['fakeDns']['patiklinik-test.com'][DNS_NS]=$nsRec('thor1.ixirhost.com','ns9.saldirgan.net');
ok(!(new WebBuilder($db,$config))->dnsStatus($host)['nsOk'],'Karışık nameserver tamam sayıldı');
$GLOBALS['fakeDns'][$host][DNS_A]=[['ip'=>'203.0.113.7']];
ok((new WebBuilder($db,$config))->dnsStatus($host)['aOk'],'A kaydı eşleşmesi tanınmadı');
ok(str_contains(WebBuilderAdmin::centerSteps($host),'AutoSSL') && str_contains(WebBuilderAdmin::copyCode('a"b'),'data-copy="a&quot;b"'),'Merkez adımları/kopyala düğmesi eksik');
ok($web->requestDomain($site(),'DNS kayıtlarını ekledim',$now)===true,'İlk talep bildirilmedi');
$att=array_column((new Center($db,$config))->attention($config),null,'key');
ok(($att['web-domain']['count']??0)===1 && $att['web-domain']['tab']==='web-siteleri','Genel Bakış uyarısında alan adı talebi yok');
ok($db->query("SELECT href FROM app_notification WHERE title='Alan adı kurulum talebi'")->fetchColumn()==='/yonetim/web-siteleri?alan=1','Bildirim bağlantısı yanlış');
$n=(int)$db->query("SELECT COUNT(*) FROM app_notification WHERE title='Alan adı kurulum talebi'")->fetchColumn();
$centers=(int)$db->query("SELECT COUNT(*) FROM identity_account a JOIN identity_center c ON c.account_id=a.id WHERE a.kind='center' AND a.blocked=0")->fetchColumn();
ok($centers===1 && $n===1,"Merkeze talep bildirimi gitmedi ($n/$centers)");
ok($web->requestDomain($site(),'tekrar',$now+60)===false,'12 saat içinde tekrar bildirim gitti');
ok((int)$db->query("SELECT COUNT(*) FROM app_notification WHERE title='Alan adı kurulum talebi'")->fetchColumn()===$n,'Tekrar talep bildirimi çoğalttı');
ok($site()['domain_note']==='tekrar' && (int)$site()['domain_request_at']===$now+60,'Talep notu/zamanı kaydedilmedi');
// merkez onayı
$web->setHostLive($site(),true,$now+100);
ok($web->hostReady($host) && WebBuilder::liveHost($db,$host),'Merkez onayı alan adını açmadı');
ok((int)$site()['domain_request_at']===0 && (int)$site()['domain_live_at']===$now+100,'Onay sonrası talep kapanmadı');
fails(fn()=>$web->requestDomain($site(),'',$now+200),'Hazır alan adı için talep kabul edildi',409);
ok($web->canonicalBase($site())===null,'DNS doğrulanmadan yönlendirme başladı');
// doğrulama: TXT yok + nameserver başka yerde → anlaşılır hata; nameserver bizde → DNS adımı geçer (sertifika adımına ulaşır)
$GLOBALS['fakeDns']['patiklinik-test.com'][DNS_NS]=$nsRec('ns1.baskafirma.net');
try { (new WebBuilder($db,$config))->verifyDomain($site()); ok(false,'DNS yokken doğrulandı'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(),'thor1.ixirhost.com'),'DNS hata mesajı yanlış: '.$e->getMessage()); }
$GLOBALS['fakeDns']['patiklinik-test.com'][DNS_NS]=$nsRec('thor1.ixirhost.com','thor2.ixirhost.com');
try { (new WebBuilder($db,$config))->verifyDomain($site()); } catch (RuntimeException $e) { ok(!str_contains($e->getMessage(),'DNS'),'Nameserver yönlendirmesi doğrulamayı geçmedi: '.$e->getMessage()); }
$GLOBALS['fakeDns']['patiklinik-test.com'][DNS_NS]=[];
$GLOBALS['fakeDns']['_vetnet.'.$host][DNS_TXT]=[['txt'=>'vetnet='.$site()['domain_token']]];
try { (new WebBuilder($db,$config))->verifyDomain($site()); } catch (RuntimeException $e) { ok(!str_contains($e->getMessage(),'DNS'),'TXT kaydı doğrulamayı geçmedi: '.$e->getMessage()); }
$db->prepare('UPDATE clinic_web_site SET domain_verified=1 WHERE partner_id=?')->execute([$partner]); // HTTPS sertifikası (ağ olmadan)
$fresh=new WebBuilder($db,$config);
ok($fresh->canonicalBase($site())==='https://'.$host && $fresh->base($site())==='https://'.$host,'Doğrulanmış alan adına kalıcı adres verilmedi');
ok(!WebBuilder::liveHost($db,'www.ikinciklinik.com') && $fresh->canonicalBase($fresh->site($partner.'-b'))===null,'Diğer bayi etkilendi');
ok(!WebBuilder::liveHost($db,"x' OR 1=1 -- .com"),'Geçersiz alan adı kabul edildi');
// alan adı değişince onay düşer
$fresh->domain($site(),'www.yeni-patiklinik.com');
ok((int)$site()['host_live']===0 && (int)$site()['domain_verified']===0 && !WebBuilder::liveHost($db,$host) && $fresh->canonicalBase($site())===null,'Alan adı değişince eski onay kaldı');
$fresh->domain($site(),'www.yeni-patiklinik.com'); // aynı adı yeniden kaydetmek jetonu korur
// eşzamanlı: 8 süreç aynı anda talep + onay/durdurma
$fresh->setHostLive($site(),false,$now);
$tmp=sys_get_temp_dir().'/wd-'.getmypid(); $pids=[];
for($i=0;$i<8;$i++){ $pid=pcntl_fork(); if($pid===0){ try { $d=Database::connect($dsn,'root',''); $w=new WebBuilder($d,$config); $r=$w->site($partner);
    if($i%2){ $w->setHostLive($r,true,$now+$i); } else { try { $w->requestDomain($r,'eş '.$i,$now+$i); } catch (RuntimeException $e) { if($e->getCode()!==409) throw $e; } }
    file_put_contents("$tmp-$i",'ok'); } catch (\Throwable $e) { file_put_contents("$tmp-$i",$e->getMessage()); } posix_kill(getmypid(),SIGKILL); /* ebeveynin bağlantısını kapatmadan çık */ } $pids[]=$pid; }
foreach($pids as $p) pcntl_waitpid($p,$st);
for($i=0;$i<8;$i++){ ok(@file_get_contents("$tmp-$i")==='ok',"Eşzamanlı süreç $i hata verdi: ".@file_get_contents("$tmp-$i")); @unlink("$tmp-$i"); }
ok((int)$site()['host_live']===1 && WebBuilder::liveHost($db,'www.yeni-patiklinik.com'),'Eşzamanlı onay sonrası durum tutarsız');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_web_site WHERE custom_host='www.yeni-patiklinik.com'")->fetchColumn()===1,'Eşzamanlı işlem kayıt çoğalttı');
// kaldırma
$fresh->domain($site(),'');
ok($site()['custom_host']===null && (int)$site()['host_live']===0,'Alan adı kaldırılamadı');
echo "Özel alan adı testleri geçti\n";
