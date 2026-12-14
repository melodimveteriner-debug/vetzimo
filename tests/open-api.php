<?php
declare(strict_types=1);
// Açık API (salt okuma) + webhook: uygunluk (ücretli abonelik, demo kapalı, paket anahtarı), anahtar oluşturma güvenliği
// (yönetici, şifre, koşul onayı, hassas kapsam onayı, IP listesi), yalnız GET, kapsam, iletişim bilgisi ayrımı, şube kısıtı,
// sayfalama, bayi ayrımı, iptal/süre/oluşturan ayrıldı, istek sınırı (paralel 8 süreç), en fazla 5 anahtar (paralel),
// webhook adres güvenliği (SSRF), olaylar yalnız kimlik taşır, imza, yeniden deneme, paralel kuyruk çalıştırma (tekrar yok).
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,OpenApi,ClinicChanges};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $f,int $code,string $like=''): bool { try { $f(); return false; } catch (RuntimeException $e) { return $e->getCode()===$code && ($like==='' || str_contains($e->getMessage(),$like)); } }
$dsn=getenv('VETNET_TEST_DSN');
$KEY=base64_encode(str_repeat('k',32));
$resolve=static fn(string $h)=>match(true){ str_contains($h,'internal-trap')=>['10.0.0.5'], str_contains($h,'loopback')=>['127.0.0.1'], default=>['93.184.216.34'] };
$now=time();
// Alt süreçler
if (($argv[1]??'')==='hit') { // istek sınırı
  $db=Database::connect($dsn,'root',''); $api=new OpenApi($db,$KEY); $codes=[];
  for($i=0;$i<10;$i++) $codes[]=$api->serve('GET','/api/v1',[],['authorization'=>'Bearer '.$argv[2]],'203.0.113.9',(int)$argv[3])[0];
  echo implode(',',$codes); exit(0);
}
if (($argv[1]??'')==='mk') { // paralel anahtar oluşturma
  $db=Database::connect($dsn,'root',''); usleep(random_int(0,30000));
  $ck=json_decode($argv[2],true); $actor=(new IdentityApi($db))->actor($ck,time());
  try { (new OpenApi($db,$KEY))->createKey($actor,$ck,(object)['name'=>'P'.$argv[3],'scopes'=>['patients:read'],'terms'=>true,'password'=>'Api-test-secret-4242','days'=>30],'203.0.113.1',time()); echo 'ok'; }
  catch (RuntimeException $e) { echo 'E'.$e->getCode(); } exit(0);
}
if (($argv[1]??'')==='pump') { // paralel kuyruk
  $db=Database::connect($dsn,'root',''); usleep(random_int(0,20000));
  $log=$argv[2];
  $s=(new OpenApi($db,$KEY))->pump((int)$argv[3],function($url,$ip,$body,$h) use ($log){ file_put_contents($log,json_decode($body,true)['id']."\n",FILE_APPEND|LOCK_EX); return 200; },$resolve);
  echo json_encode($s); exit(0);
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('API Test','05551000277','api@example.test','Api-test-secret-4242');
ClinicChanges::ensure($db);
$p=(string)$db->query("SELECT id FROM partner_account LIMIT 1")->fetchColumn();
$login=new DealerLogin($db,str_repeat('p',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $clinic=new ClinicApi($work);
$l=$login->signIn('05551000277','Api-test-secret-4242','192.0.2.70',time());
$ck=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$boss=$identity->actor($ck,time());
$api=new OpenApi($db,$KEY);
$req=fn(string $tok,string $path,array $q=[],string $m='GET',string $ip='203.0.113.9')=>$api->serve($m,$path,$q,$tok===''?[]:['authorization'=>'Bearer '.$tok],$ip,$now);
$spec=fn(array $o=[])=>(object)($o+['name'=>'Muhasebe','scopes'=>['clinic:read','patients:read','clients:read','sales:read','vaccines:read'],'terms'=>true,'password'=>'Api-test-secret-4242','days'=>365]);
$day=fn(int $d)=>date('Y-m-d',$now+$d*86400);

// Veri: 2 şube, 230 hasta, sahipler (telefonlu), satış, aşı
$d=$work->read($ck,time()); $st=$d['state'];
$branches=$st->branches; $b1=$branches[0]->id; $st->branches[]=(object)['id'=>'kuzey','name'=>'Kuzey','status'=>'Aktif'];
for($i=0;$i<230;$i++){ $br=$i%2?'kuzey':$b1;
  $st->clients[]=(object)['id'=>"c$i",'branch'=>$br,'name'=>"Sahip $i",'phone'=>'0555 100 '.str_pad((string)$i,4,'0',STR_PAD_LEFT),'nationalId'=>'9876543'.str_pad((string)$i,4,'0',STR_PAD_LEFT),'sms'=>'Var','notes'=>'özel not'];
  $st->patients[]=(object)['id'=>"p$i",'branch'=>$br,'name'=>"Pati $i",'owner'=>"c$i",'species'=>'Kedi','chip'=>'9000000000'.str_pad((string)$i,5,'0',STR_PAD_LEFT),'notes'=>'gizli klinik notu','photo'=>'data:image/png;base64,AAAA']; }
$st->sales[]=(object)['id'=>'s1','branch'=>$b1,'client'=>'c0','patient'=>'p0','date'=>$day(0),'amount'=>'500','paid'=>'500','detail'=>'Muayene','method'=>'Nakit','clinician'=>'Bayi Yönetici',
  'items'=>json_encode([['name'=>'Muayene','quantity'=>'1','price'=>'500','vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']]),'stockAllocations'=>'[]','discount'=>'0','discountType'=>'GenelToplamTL'];
$clinic->save($ck,$boss['membership_id'],time(),(object)['revision'=>$d['revision'],'state'=>$st]);

// 1) Uygunluk: abonelik yok → kapalı; deneme → kapalı; ücretli → açık; paket anahtarı kapalı → kapalı
ok(fails(fn()=>$api->createKey($boss,$ck,$spec(),'203.0.113.1',$now),403),'aboneliksiz bayi API anahtarı aldı');
$db->prepare('INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)')->execute([$p,'pro','Pro','trial',$day(-1),$day(10)]);
ok(fails(fn()=>$api->createKey($boss,$ck,$spec(),'203.0.113.1',$now),403,'ücretli'),'demo hesabı API anahtarı aldı');
$db->exec("DELETE FROM clinic_subscription");
$db->prepare('INSERT IGNORE INTO clinic_package_settings(plan_id,settings) VALUES (?,?)')->execute(['api-kapali',json_encode(['capabilities'=>['openApi'=>false]])]);
$db->prepare('INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)')->execute([$p,'api-kapali','Kapalı','paid',$day(-1),$day(10)]);
ok(fails(fn()=>$api->createKey($boss,$ck,$spec(),'203.0.113.1',$now),403,'paketinizde'),'paketinde kapalı bayi API anahtarı aldı');
$db->exec("DELETE FROM clinic_subscription");
$db->prepare('INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)')->execute([$p,'pro','Pro','paid',$day(-10),$day(300)]);
ok($api->overview($boss,$now)['eligible']===true,'ücretli bayi uygun görünmüyor');

// 2) Anahtar oluşturma güvenliği
$staff=$boss; $staff['role']='staff';
ok(fails(fn()=>$api->createKey($staff,$ck,$spec(),'203.0.113.1',$now),403),'personel API anahtarı oluşturdu');
ok(fails(fn()=>$api->createKey($boss,$ck,$spec(['terms'=>false]),'203.0.113.1',$now),422),'koşullar onaylanmadan anahtar oluştu');
ok(fails(fn()=>$api->createKey($boss,$ck,$spec(['scopes'=>[]]),'203.0.113.1',$now),422),'kapsamsız anahtar oluştu');
ok(fails(fn()=>$api->createKey($boss,$ck,$spec(['scopes'=>['clients:contact']]),'203.0.113.1',$now),422),'hassas kapsam ek onaysız verildi');
ok(fails(fn()=>$api->createKey($boss,$ck,$spec(['password'=>'yanlis']),'203.0.113.1',$now),403),'yanlış şifreyle anahtar oluştu');
ok(fails(fn()=>$api->createKey($boss,$ck,$spec(['ips'=>'10.0.0.1, bozuk']),'203.0.113.1',$now),422),'bozuk IP kabul edildi');
ok(fails(fn()=>$api->createKey($boss,$ck,$spec(['branch'=>'yok']),'203.0.113.1',$now),422),'olmayan şube kabul edildi');
$k1=$api->createKey($boss,$ck,$spec(),'203.0.113.1',$now); $t1=$k1['token'];
ok(preg_match('/\Avz_live_[a-z0-9]{12}_[A-Za-z0-9]{40}\z/',$t1)===1,'anahtar biçimi yanlış');
ok(!str_contains(json_encode($api->overview($boss,$now)),substr($t1,21)),'anahtarın gizli kısmı yeniden gösterildi');
ok(!str_contains(serialize($db->query('SELECT * FROM api_key')->fetchAll()),substr($t1,21)),'anahtar düz metin saklandı');

// 3) İstekler
ok($req('','/api/v1')[0]===401 && $req('vz_live_aaaaaaaaaaaa_'.str_repeat('A',40),'/api/v1')[0]===401,'anahtarsız/sahte anahtar kabul edildi');
ok($req($t1,'/api/v1',[],'POST')[0]===405 && $req($t1,'/api/v1/patients',[],'DELETE')[0]===405,'yazma isteği kabul edildi');
ok($req($t1,'/api/v1')[0]===200,'kök uç nokta açılmadı');
$c=$req($t1,'/api/v1/clinic'); ok($c[0]===200 && count($c[2]['data']['branches'])===2,'klinik bilgisi yanlış');
// Sayfalama: 230 hasta, 100'lük sayfalar, tekrar/kayıp yok
$seen=[]; $cur=null; $pages=0;
do { $r=$req($t1,'/api/v1/patients',array_filter(['limit'=>'100','cursor'=>$cur])); ok($r[0]===200,'hasta listesi açılmadı'); foreach($r[2]['data'] as $x) $seen[$x['id']]=($seen[$x['id']]??0)+1; $cur=$r[2]['next']; $pages++; } while($cur && $pages<10);
ok(count($seen)===230 && max($seen)===1 && $pages===3,'sayfalama eksik/tekrarlı: '.count($seen).' / '.$pages);
ok(count($req($t1,'/api/v1/patients',['limit'=>'5000'])[2]['data'])===100,'sayfa üst sınırı (100) uygulanmadı');
ok($req($t1,'/api/v1/patients',['cursor'=>'!!bozuk'])[0]===400,'bozuk imleç kabul edildi');
$one=$req($t1,'/api/v1/patients/p7'); ok($one[0]===200 && $one[2]['data']['chip']==='900000000000007' && $one[2]['data']['client']==='c7','tek hasta yanlış');
ok(!isset($one[2]['data']['notes']) && !isset($one[2]['data']['photo']) && !str_contains(json_encode($one[2]),'gizli'),'klinik notu/fotoğraf API ile dışarı çıktı');
$cl=$req($t1,'/api/v1/clients/c3')[2]['data'];
ok(!isset($cl['phone']) && !str_contains(json_encode($cl),'98765430003') && $cl['smsConsent']===true,'iletişim izni olmadan telefon/T.C. no verildi');
ok($req($t1,'/api/v1/appointments')[0]===403 && $req($t1,'/api/v1/bilinmeyen')[0]===404,'kapsam dışı/olmayan uç nokta açıldı');
$sale=$req($t1,'/api/v1/sales/s1')[2]['data']; ok($sale['amount']===500.0 && $sale['items'][0]['name']==='Muayene','satış yanlış');
// İletişim kapsamı + şube kısıtı + IP listesi
$k2=$api->createKey($boss,$ck,$spec(['name'=>'Kuzey','scopes'=>['clients:contact'],'sensitiveOk'=>true,'branch'=>'kuzey','ips'=>['198.51.100.0/24','2001:db8::/32']]),'203.0.113.1',$now)['token'];
ok($req($k2,'/api/v1/clients/c3',[],'GET','198.51.100.77')[2]['data']['phone']==='0555 100 0003','iletişim izniyle telefon gelmedi');
ok($req($k2,'/api/v1/clients/c3',[],'GET','2001:db8::5')[0]===200,'IPv6 aralığı kabul edilmedi');
ok($req($k2,'/api/v1/clients/c3',[],'GET','203.0.113.9')[0]===403,'izin listesi dışındaki IP kabul edildi');
ok($req($k2,'/api/v1/clients/c2',[],'GET','198.51.100.77')[0]===404,'şube kısıtlı anahtar başka şubeyi okudu');
ok($req($k2,'/api/v1/clients',['branch'=>$b1],'GET','198.51.100.77')[0]===403,'şube kısıtı parametreyle aşıldı');
$all=$req($k2,'/api/v1/clients',['limit'=>'100'],'GET','198.51.100.77')[2]; ok(count($all['data'])===100 && !array_filter($all['data'],fn($x)=>$x['branch']!=='kuzey'),'şube kısıtı listede uygulanmadı');
// Bayi ayrımı: başka bayinin anahtarı bu bayinin kaydını göremez
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-oth','OTH9','Diğer','o@example.test',1,NOW(),NOW())")->execute();
$db->prepare("INSERT INTO identity_account(id,kind,identifier,password_hash,verified_at) VALUES ('a-oth','phone','+905559990000','x',1)")->execute();
$db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,name,modules,status) VALUES ('m-oth','a-oth','p-oth','dealer','','Diğer','{}','active')")->execute();
$db->prepare('INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES (?,?,?,?,?,?)')->execute(['p-oth','pro','Pro','paid',$day(-1),$day(10)]);
$db->prepare("INSERT INTO api_key(id,partner_id,name,prefix,secret_hash,scopes,ip_allow,created_by,created_at,terms_at) VALUES ('kk-oth','p-oth','x','othothothoth',?,?,'[]','m-oth',?,?)")
  ->execute([hash('sha256',str_repeat('Z',40),true),json_encode(['patients:read']),$now,$now]);
$other='vz_live_othothothoth_'.str_repeat('Z',40);
ok($req($other,'/api/v1/patients/p7')[0]===404 && $req($other,'/api/v1/patients')[2]['data']===[],'başka bayinin anahtarı bu bayinin hastasını okudu');
// İptal, süre, oluşturan ayrıldı
$k3=$api->createKey($boss,$ck,$spec(['name'=>'Geçici','days'=>30]),'203.0.113.1',$now);
ok($api->serve('GET','/api/v1',[],['authorization'=>'Bearer '.$k3['token']],'1.1.1.1',$now+31*86400)[0]===401,'süresi dolan anahtar çalıştı');
$api->revokeKey($boss,(object)['id'=>$k3['id']],$now);
ok($req($k3['token'],'/api/v1')[0]===401,'iptal edilen anahtar çalıştı');
ok(fails(fn()=>$api->revokeKey(['role'=>'dealer','partner_id'=>'p-oth','account_id'=>'a-oth','membership_id'=>'m-oth'],(object)['id'=>$k1['id']],$now),404),'başka bayi anahtarı iptal etti');
$db->exec("UPDATE identity_membership SET status='revoked' WHERE id='m-oth'");
ok($req($other,'/api/v1')[0]===401 && $db->query("SELECT revoked_reason FROM api_key WHERE id='kk-oth'")->fetchColumn()==='creator_removed','yöneticisi ayrılan anahtar çalışmaya devam etti');
// Abonelik biterse kapanır
$db->exec("UPDATE clinic_subscription SET ends_on='".$day(-1)."' WHERE partner_id='$p'");
ok($req($t1,'/api/v1')[0]===403,'abonelik bitince API çalıştı');
$db->exec("UPDATE clinic_subscription SET ends_on='".$day(300)."' WHERE partner_id='$p'");
// Kayıt
ok((int)$db->query("SELECT COUNT(*) FROM api_request_log WHERE partner_id='$p'")->fetchColumn()>20,'istekler kaydedilmedi');

// 4) İstek sınırı: 8 süreç × 10 istek aynı dakikada → tam 60 başarılı
$k4=$api->createKey($boss,$ck,$spec(['name'=>'Sınır']),'203.0.113.1',$now)['token'];
$t=$now-($now%60)+5;
$ps=[]; for($i=0;$i<8;$i++) $ps[]=popen('php '.escapeshellarg(__FILE__).' hit '.escapeshellarg($k4).' '.$t.' 2>&1','r');
$codes=[]; foreach($ps as $h){ $codes=array_merge($codes,explode(',',trim((string)stream_get_contents($h)))); pclose($h); }
ok(count(array_filter($codes,fn($c)=>$c==='200'))===60 && count(array_filter($codes,fn($c)=>$c==='429'))===20,'dakikalık sınır paralelde yanlış: '.implode(',',array_count_values($codes)? array_map(fn($k,$v)=>"$k=$v",array_keys(array_count_values($codes)),array_count_values($codes)):[]));

// 5) En fazla 5 etkin anahtar: 8 paralel oluşturma (şu an 4 etkin: t1,k2,k4 + ... say)
$active=(int)$db->query("SELECT COUNT(*) FROM api_key WHERE partner_id='$p' AND revoked_at IS NULL")->fetchColumn();
$ps=[]; for($i=0;$i<8;$i++) $ps[]=popen('php '.escapeshellarg(__FILE__).' mk '.escapeshellarg(json_encode($ck)).' '.$i.' 2>&1','r');
$res=[]; foreach($ps as $h){ $res[]=trim((string)stream_get_contents($h)); pclose($h); }
ok(count(array_filter($res,fn($r)=>$r==='ok'))===OpenApi::MAX_KEYS-$active && (int)$db->query("SELECT COUNT(*) FROM api_key WHERE partner_id='$p' AND revoked_at IS NULL")->fetchColumn()===OpenApi::MAX_KEYS,'paralel anahtar sınırı aşıldı: '.implode('|',$res));

// 6) Webhook
ok(OpenApi::safeUrl('http://hooks.example.com/x',$resolve)===null && OpenApi::safeUrl('https://93.184.216.34/x',$resolve)===null
  && OpenApi::safeUrl('https://internal-trap.example.com/x',$resolve)===null && OpenApi::safeUrl('https://loopback.example.com/x',$resolve)===null
  && OpenApi::safeUrl('https://a.example.com:8443/x',$resolve)===null && OpenApi::safeUrl('https://u:p@a.example.com/x',$resolve)===null
  && OpenApi::safeUrl('https://printer.local/x',$resolve)===null && OpenApi::safeUrl('https://hooks.example.com/vz',$resolve)!==null,'webhook adres güvenliği (SSRF) yanlış');
ok(fails(fn()=>$api->createHook($boss,$ck,(object)['url'=>'https://internal-trap.example.com/h','events'=>['patients'],'password'=>'Api-test-secret-4242'],$now,$resolve),422),'iç ağa webhook eklendi');
$hook=$api->createHook($boss,$ck,(object)['url'=>'https://hooks.example.com/vz','events'=>['patients','sales'],'password'=>'Api-test-secret-4242'],$now,$resolve);
ok(str_starts_with($hook['secret'],'whsec_') && !str_contains(json_encode($hook['overview']),$hook['secret']),'webhook gizli anahtarı yanlış/yeniden gösterildi');
// Değişiklik: 1 hasta güncelle, 1 hasta sil, 1 sahip güncelle (sahip olayı abone değil)
$d=$work->read($ck,time()); $st=$d['state'];
foreach($st->patients as $x) if($x->id==='p1') $x->name='Pati Bir';
foreach($st->clients as $x) if($x->id==='c1') $x->name='Sahip Bir';
$rev=$clinic->save($ck,$boss['membership_id'],time(),(object)['revision'=>$d['revision'],'state'=>$st]);
$work->deleteRecord($ck,$boss['membership_id'],time(),(object)['collection'=>'patients','id'=>'p2','revision'=>$work->read($ck,time())['revision'],'confirm'=>true]);
$got=[]; $sigOk=true;
$sender=function($url,$ip,$body,$h) use (&$got,&$sigOk,$hook){ $got[]=json_decode($body,true);
  $sig=''; foreach($h as $x) if(str_starts_with($x,'X-VetZimo-Signature: ')) $sig=substr($x,21);
  preg_match('/t=(\d+),v1=([a-f0-9]{64})/',$sig,$m); $sigOk=$sigOk && $m && hash_equals(hash_hmac('sha256',$m[1].'.'.$body,$hook['secret']),$m[2]) && $ip==='93.184.216.34'; return 200; };
$api->pump($now,$sender,$resolve);
$types=array_map(fn($e)=>$e['type'].':'.($e['data']['id']??''),$got); sort($types);
ok($types===['patients.changed:p1','patients.deleted:p2'],'webhook olayları yanlış: '.implode(',',$types));
ok($sigOk,'webhook imzası/IP sabitleme doğrulanmadı');
ok(!str_contains(json_encode($got),'Pati Bir') && !str_contains(json_encode($got),'0555'),'webhook kişisel veri taşıdı');
$api->pump($now+1,$sender,$resolve); ok(count($got)===2,'aynı olay iki kez gönderildi');
// Başarısız teslim: yeniden denenir, sonra gönderilir
$d=$work->read($ck,time()); $st=$d['state']; foreach($st->patients as $x) if($x->id==='p3') $x->name='Pati Üç';
$clinic->save($ck,$boss['membership_id'],time(),(object)['revision'=>$d['revision'],'state'=>$st]);
$api->pump($now+2,fn()=>503,$resolve);
ok($db->query("SELECT CONCAT(status,attempts) FROM api_webhook_delivery WHERE type='patients.changed' ORDER BY id DESC LIMIT 1")->fetchColumn()==='pending1','başarısız teslim yeniden denemeye alınmadı');
$api->pump($now+3,$sender,$resolve); ok(count($got)===2,'yeniden deneme zamanı gelmeden gönderildi');
$api->pump($now+200,$sender,$resolve); ok(count($got)===3 && $got[2]['data']['id']==='p3','yeniden deneme gönderilmedi');
// Paralel kuyruk: 20 değişiklik, 6 süreç aynı anda pump → her olay tek kez
$d=$work->read($ck,time()); $st=$d['state']; foreach($st->patients as $x) if((int)substr($x->id,1)>=100 && (int)substr($x->id,1)<120) $x->name.=' *';
$clinic->save($ck,$boss['membership_id'],time(),(object)['revision'=>$d['revision'],'state'=>$st]);
$log=tempnam(sys_get_temp_dir(),'vzhook');
$ps=[]; for($i=0;$i<6;$i++) $ps[]=popen('php '.escapeshellarg(__FILE__).' pump '.escapeshellarg($log).' '.($now+400).' 2>&1','r');
foreach($ps as $h){ stream_get_contents($h); pclose($h); }
(new OpenApi($db,$KEY))->pump($now+401,function($u,$ip,$b) use ($log){ file_put_contents($log,json_decode($b,true)['id']."\n",FILE_APPEND|LOCK_EX); return 200; },$resolve);
$ids=array_filter(explode("\n",(string)file_get_contents($log))); @unlink($log);
ok(count($ids)===20 && count(array_unique($ids))===20,'paralel kuyrukta eksik/tekrarlı olay: '.count($ids).'/'.count(array_unique($ids)));
// Test olayı, durdur/sürdür, sil; başka bayi yönetemez
$api->hookAction($boss,'test',(object)['id'=>$hook['id']],$now+500); $api->pump($now+500,$sender,$resolve);
ok(end($got)['type']==='ping','test olayı gönderilmedi');
ok(fails(fn()=>$api->hookAction(['role'=>'dealer','partner_id'=>'p-oth','account_id'=>'a-oth','membership_id'=>'m-oth'],'delete',(object)['id'=>$hook['id']],$now),404),'başka bayi webhook sildi');
$api->hookAction($boss,'pause',(object)['id'=>$hook['id']],$now);
$d=$work->read($ck,time()); $st=$d['state']; foreach($st->patients as $x) if($x->id==='p5') $x->name='Beş';
$clinic->save($ck,$boss['membership_id'],time(),(object)['revision'=>$d['revision'],'state'=>$st]);
$n=count($got); $api->pump($now+600,$sender,$resolve); ok(count($got)===$n,'durdurulan webhook gönderdi');
$api->hookAction($boss,'resume',(object)['id'=>$hook['id']],$now); $api->pump($now+601,$sender,$resolve); ok(count($got)===$n,'sürdürünce eski olaylar toplu gönderildi');
$api->hookAction($boss,'delete',(object)['id'=>$hook['id']],$now);
ok((int)$db->query('SELECT COUNT(*) FROM api_webhook_delivery')->fetchColumn()===0,'silinen webhook kuyruğu kaldı');
// Arayüz ve yönlendirme bağlantıları
$idx=(string)file_get_contents(dirname(__DIR__).'/public/index.php');
ok(str_contains($idx,"\$path==='/api/v1' || str_starts_with(\$path,'/api/v1/')") && str_contains($idx,'/api/open-api'),'API yolları index.php içinde yok');
ok(isset(VetNet\Cpanel\ClinicAccess::FEATURES['openApi']) && in_array('openApi',VetNet\Cpanel\Commerce::PAID_ONLY,true),'paket anahtarı (openApi) yok ya da demoda açık');
// Tablo karakter sıralaması: veritabanı varsayılanı farklı olsa da tüm api_* tabloları aynı (birleştirmede hata olmasın)
$col=$db->query("SELECT DISTINCT table_collation FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE 'api\\_%'")->fetchAll(PDO::FETCH_COLUMN);
ok(count($col)===1,'api tablolarında farklı karakter sıralaması: '.implode(',',$col));
$db->query("SELECT COUNT(*) FROM api_rate r JOIN api_key k ON k.id=r.key_id")->fetchColumn();
echo "Açık API: TAMAM\n";
