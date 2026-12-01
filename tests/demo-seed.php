<?php
declare(strict_types=1);
// Demo örnek verisi: şablon sunucunun tüm kayıt doğrulamalarından (finans, klinik kayıt, ilaç güvenliği) geçer; demo açılınca
// bir kez eklenir (6 eşzamanlı deneme tek ekleme), demo sınırına sayılmaz, gebelik + onam örnekleri oluşur;
// ücretli/atanmış döneme geçişte örnek kayıtlar ve onlara bağlı kayıtlar kaldırılır, kullanıcının bağımsız kaydı kalır.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,DemoSeed,WorkspaceRepository,Commerce};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Demo Test','05551000160','demo@example.test','Demo-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('f',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$cookies($login->signIn('05551000160','Demo-test-secret-42','192.0.2.160',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id']; $partner=(string)$actor['partner_id'];
// 1) Şablon, uygulamanın normal kayıt yolundan (ClinicApi::save) tüm doğrulamalarla kaydedilebilmeli
$d=$work->read($dealer,$now); $s=$d['state'];
$hadUsers=property_exists($s,'users'); $origUsers=$hadUsers?$s->users:null;
$added=DemoSeed::merge($s,$now);
ok($added>150,'Örnek kayıt sayısı az: '.$added);
if ($hadUsers) $s->users=$origUsers; else unset($s->users); // personel adları ClinicApi ile değil ayarlardan yazılır; doğrulama dışı
// Yoğun bakım talimat/vital/infüzyon geçmişi istemciden yalnız 'bekliyor' olarak açılabilir (StayCarePlan mührü); örnek geçmiş
// doğrudan depoya yazılır, burada adım 2'de doğrulanır.
foreach ($s->stays as $x) if (($x->demoSeed ?? '')==='1') unset($x->careOrders,$x->icuVitals,$x->icuInfusions);
// Uygulamada ürün açılış stoğuyla önce kaydedilir, 'Önceki stok bakiyesi' partisi sonraki kayıtta açılır: iki adımda kaydet.
$first=json_decode(json_encode($d['state'])); $orig=$work->read($dealer,$now)['state'];
foreach (get_object_vars($first) as $k=>$v) if (is_array($v) && $k!=='products' && $k!=='suppliers') $first->$k=$orig->$k ?? [];
$first->preferences=$orig->preferences ?? new stdClass(); $first->vaccineCatalog ??= []; $s->vaccineCatalog ??= [];
foreach ($s->stockLots as $l) if (str_starts_with($l->id,'initial-')) foreach ($first->products as $pr) if ($pr->id===$l->product) $pr->stock=$l->received;
$rev=$api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$first]);
$rev=$api->save($dealer,$scope,$now,(object)['revision'=>$rev,'state'=>$s]);
ok($rev>0,'Örnek veri doğrulamadan geçmedi');
$st=$work->read($dealer,$now)['state'];
foreach (['clients'=>10,'patients'=>12,'appointments'=>15,'exams'=>10,'labs'=>13,'sales'=>10,'collections'=>10,'purchases'=>10,'payments'=>10,'expenses'=>10,'prescriptions'=>10,'treatments'=>10,'surgeries'=>4,'stays'=>3] as $k=>$n)
  ok(count(array_filter($st->$k,fn($r)=>($r->demoSeed ?? '')==='1'))===$n,"$k sayısı $n değil: ".count($st->$k));
$today=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
ok(count(array_filter($st->appointments,fn($a)=>$a->date===$today))>=7,'Bugünün randevuları eksik (tarih kaydırma hatalı)');
$kinds=array_unique(array_column(array_map(fn($x)=>(array)$x,$st->labs),'kind'));
foreach (['Hemogram','Biyokimya','Kan gazı','İdrar tahlili','Röntgen','MR','Tomografi'] as $k) ok(in_array($k,$kinds,true),"Tetkik türü eksik: $k");
$services=array_column(array_map(fn($x)=>(array)$x,$st->appointments),'service');
foreach (['Tıraş','MR','EKO','Check-up','Ameliyat','muayene'] as $w) ok((bool)array_filter($services,fn($x)=>stripos($x,$w)!==false),"Randevu türü eksik: $w");
ok(count(array_unique(array_column(array_map(fn($x)=>(array)$x,$st->appointments),'clinician')))>=4,'Birden çok hekim yok');
ok((bool)array_filter($st->patients,fn($p)=>($p->chronic ?? '')!=='') && (bool)array_filter($st->patients,fn($p)=>($p->allergies ?? '')!==''),'Kronik/alerjili hasta yok');
// 2) Sıfırdan: ayrı bir demo bayisi → Commerce::assign(trial) örnek veriyi ekler, 6 eşzamanlı apply tek ekleme
$db->exec("DELETE r FROM clinic_record r JOIN clinic_record_set s ON s.id=r.set_id WHERE s.workspace_id='partner:$partner'"); foreach (['clinic_record_set','clinic_directory'] as $t) $db->exec("DELETE FROM $t WHERE workspace_id='partner:$partner'"); $db->exec("DELETE FROM clinic_workspace WHERE user_id='partner:$partner'");
$commerce=new Commerce($db);
$plan=array_key_first($commerce->catalog());
$start=(new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul')));
$db->exec("DELETE FROM clinic_subscription WHERE partner_id='$partner'");
$script=__DIR__.'/demo-seed-worker.php';
file_put_contents($script,'<?php require __DIR__."/bootstrap.php"; use VetNet\Cpanel\{Database,DemoSeed,WorkspaceRepository};
$db=Database::connect(getenv("VETNET_TEST_DSN"),"root",""); echo (new DemoSeed($db))->apply(new WorkspaceRepository($db),$argv[1],time())?"1":"0";');
$procs=[];$outs=[];
for($i=0;$i<6;$i++){ $procs[$i]=proc_open([PHP_BINARY,$script,$partner],[1=>['pipe','w'],2=>['pipe','w']],$pp); $outs[$i]=[$pp[1],$pp[2]]; }
$res=[]; foreach($procs as $i=>$pr){ $res[]=stream_get_contents($outs[$i][0]).stream_get_contents($outs[$i][1]); proc_close($pr); }
unlink($script);
ok(count(array_filter($res,fn($x)=>$x==='1'))===1 && count(array_filter($res,fn($x)=>$x==='0'))===5,'Eşzamanlı eklemede sonuç hatalı: '.implode('|',$res));
$st=(new WorkspaceRepository($db))->load('partner:'.$partner)['state'];
ok((bool)array_filter($st->stays,fn($x)=>($x->careOrders ?? '')!=='' && ($x->icuVitals ?? '')!=='' && str_contains($x->careOrders,'verifiedBy')),'Yoğun bakım kaydı yok');
ok(count($st->patients)===12 && DemoSeed::isSeeded($st),'Eşzamanlı eklemede kayıt çoğaldı: '.count($st->patients));
ok((int)$db->query("SELECT COUNT(*) FROM clinic_pregnancy WHERE partner_id='$partner'")->fetchColumn()===2,'Gebelik örnekleri yok');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_consent WHERE partner_id='$partner'")->fetchColumn()===3,'Onam örnekleri yok');
// 3) Demo sınırı: hasta sahibi hakkı 10 iken örnek 10 kayıt sayılmaz, kullanıcı kendi kaydını ekleyebilir
$d=$work->read($dealer,$now); $s=$d['state']; $s->vaccineCatalog ??= [];
$s->clients[]=(object)['id'=>'my-c1','branch'=>'merkez','name'=>'Gerçek Müşteri','phone'=>'05551000199'];
$s->patients[]=(object)['id'=>'my-p1','branch'=>'merkez','name'=>'Gerçek Hasta','species'=>'Kedi','sex'=>'Dişi','owner'=>'my-c1'];
$s->exams[]=(object)['id'=>'my-e1','branch'=>'merkez','patient'=>'demo-p01','date'=>$today,'title'=>'Kullanıcının örnek hastaya muayenesi','status'=>'Tamamlandı'];
$api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$s]);
// 4) Ücretli / atanmış döneme geçiş → örnek kayıtlar + bağlı kayıtlar silinir, bağımsız kullanıcı kaydı kalır
$commerce->assign((object)['partnerId'=>$partner,'plan'=>$plan,'kind'=>'assigned','starts_on'=>$start->format('Y-m-d'),'ends_on'=>$start->modify('+30 days')->format('Y-m-d')],true);
$st=(new WorkspaceRepository($db))->load('partner:'.$partner)['state'];
ok(!DemoSeed::isSeeded($st),'Geçişte örnek işareti kalmış');
foreach (get_object_vars($st) as $k=>$rows) if (is_array($rows)) foreach ($rows as $r) ok(!is_object($r) || ($r->demoSeed ?? '')!=='1','Geçişte örnek kayıt kaldı: '.$k);
ok(count($st->clients)===1 && count($st->patients)===1 && $st->patients[0]->id==='my-p1','Kullanıcının kendi kaydı silinmiş / fazla kayıt kalmış');
ok(!array_filter($st->exams,fn($e)=>$e->id==='my-e1'),'Örnek hastaya bağlı kayıt kalmış');
ok((int)$db->query("SELECT COUNT(*) FROM clinic_pregnancy WHERE partner_id='$partner'")->fetchColumn()===0 && (int)$db->query("SELECT COUNT(*) FROM clinic_consent WHERE partner_id='$partner'")->fetchColumn()===0,'Gebelik/onam örnekleri kaldı');
ok($work->read($dealer,$now)['revision']>0,'Çalışma alanı okunamıyor');
echo "demo örnek verisi: tamam\n";
