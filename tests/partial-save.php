<?php
declare(strict_types=1);
// Seçici kaydetme (PartialSave) her istekte tam yükleme yoluyla aynı kararı ve aynı sonucu üretmelidir.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,PartialSave,WorkspaceRepository,WorkspaceStream,WorkspaceSnapshot};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
final class StopBeforeWrite extends Exception { public function __construct(public object $next,public array $updates,public bool $partial){parent::__construct('stop');} }
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
(new Installer($db,dirname(__DIR__)))->install('Partial Test','05551000016','partial@example.test','Partial-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('y',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work); $repo=new WorkspaceRepository($db);
function cookies(array $login): array{return [SessionRepository::SESSION_COOKIE=>$login['token'],SessionRepository::DEVICE_COOKIE=>$login['device']];}
$dealer=cookies($login->signIn('05551000016','Partial-test-secret-42','192.0.2.20',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id']; $workspace='partner:'.$actor['partner_id'];
$data=$work->read($dealer,$now); $state=$data['state'];
$state->branches[]=(object)['id'=>'emek','name'=>'Emek','status'=>'Aktif','sharedWith'=>''];
$state->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Sahip A','phone'=>'05551000017'],(object)['id'=>'c2','branch'=>'merkez','name'=>'Sahip B','phone'=>'05551000018'],(object)['id'=>'c3','branch'=>'emek','name'=>'Sahip C','phone'=>'05551000019']];
$state->patients=[(object)['id'=>'p1','branch'=>'merkez','name'=>'Mia','owner'=>'c1'],(object)['id'=>'p2','branch'=>'merkez','name'=>'Luna','owner'=>'c2'],(object)['id'=>'p3','branch'=>'emek','name'=>'Emek','owner'=>'c3'],(object)['id'=>'p4','branch'=>'merkez','name'=>'Boş','owner'=>'c2']];
$state->exams=[(object)['id'=>'e1','branch'=>'merkez','patient'=>'p1','date'=>'2026-01-02','title'=>'Muayene','status'=>'Tamamlandı','clinician'=>'Hekim','next'=>'2026-12-20','nextTime'=>'10:00']];
$state->appointments=[(object)['id'=>'a1','branch'=>'merkez','patient'=>'p1','client'=>'c1','date'=>'2026-12-20','time'=>'10:00','service'=>'Kontrol','status'=>'Planlandı','controlExamId'=>'e1','clinician'=>'Hekim'],
  (object)['id'=>'a2','branch'=>'emek','patient'=>'p3','client'=>'c3','date'=>'2026-12-21','time'=>'11:00','service'=>'Aşı','status'=>'Planlandı']];
$items=fn($amount)=>json_encode([['name'=>'Hizmet','quantity'=>'1','price'=>$amount,'vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']]);
$state->sales=[(object)['id'=>'s1','branch'=>'merkez','client'=>'c1','date'=>'2026-01-02','detail'=>'Muayene','amount'=>'500','paid'=>'100','method'=>'Nakit','items'=>$items('500'),'stockAllocations'=>'[]']];
$state->collections=[(object)['id'=>'k1','branch'=>'merkez','sale'=>'s1','date'=>'2026-01-03','amount'=>'300']];
$api->save($dealer,$scope,$now,(object)['revision'=>$data['revision'],'state'=>$state]);
$staffToken=explode('/',$identity->invite($actor,$scope,(object)['phone'=>'05551000020','name'=>'Personel','role'=>'staff','branchId'=>'merkez','customerId'=>'','method'=>'in-person','verifiedInPerson'=>true,'modules'=>(object)['patients'=>'read','appointments'=>'write']],$now)['link'])[2];
$identity->redeem((object)['token'=>$staffToken,'password'=>'Staff-secret-42'],$now);
$staff=cookies($login->signIn('05551000020','Staff-secret-42','192.0.2.21',$now));
$staffScope=$identity->actor($staff,$now)['membership_id'];

$attempt=function(array $who,string $whoScope,object $patch,bool $partial) use($api,$repo,$workspace,$now): array {
    PartialSave::$enabled=$partial;
    ClinicApi::$beforeWrite=static function($next,$updates,$used){ throw new StopBeforeWrite($next,$updates,$used); };
    try { $api->save($who,$whoScope,$now,(object)['revision'=>$repo->revision($workspace),'patch'=>json_decode(json_encode($patch))]); return ['error'=>'yazmaya ulaşmadı']; }
    catch (StopBeforeWrite $stop) { return ['next'=>$stop->next,'updates'=>$stop->updates,'partial'=>$stop->partial]; }
    catch (RuntimeException $error) { return ['error'=>$error->getCode().' '.$error->getMessage()]; }
    finally { ClinicApi::$beforeWrite=null; PartialSave::$enabled=true; }
};
$checked=0;
$same=function(string $name,array $who,string $whoScope,object $patch,?bool $usesPartial=true) use($attempt,$api,$repo,$workspace,$now,&$checked) {
    $full=$attempt($who,$whoScope,$patch,false); $part=$attempt($who,$whoScope,$patch,true);
    ok(($full['error']??null)===($part['error']??null),"$name: tam '".($full['error']??'kabul')."', seçici '".($part['error']??'kabul')."'");
    $checked++;
    if(getenv('VERBOSE')) echo str_pad($name,48).($part['error']??('kabul'.(($part['partial']??false)?' · seçici':' · tam yol')))."\n";
    if(isset($full['error'])) return;
    if($usesPartial!==null) ok($part['partial']===$usesPartial,"$name: seçici yol ".($part['partial']?'beklenmedik':'kullanılmadı'));
    $before=$repo->load($workspace)['state'];
    foreach($full['next'] as $key=>$rows) {
        if(!is_array($rows)||!array_is_list($rows)) { ok(json_encode($rows)===json_encode($part['next']->$key??null),"$name: $key üst verisi farklı"); continue; }
        $f=array_column($rows,null,'id'); $p=array_column($part['next']->$key??[],null,'id'); $o=array_column($before->$key??[],null,'id');
        foreach($p as $id=>$row) ok(isset($f[$id]) && $f[$id]==$row,"$name: $key/$id farklı");
        foreach($f as $id=>$row) if(!isset($o[$id])||$o[$id]!=$row) ok(isset($p[$id]),"$name: $key/$id seçici sonuçta yok");
    }
    ok($full['updates']==$part['updates'],"$name: istemci güncellemeleri farklı");
    $api->save($who,$whoScope,$now,(object)['revision'=>$repo->revision($workspace),'patch'=>json_decode(json_encode($patch))]);
    $after=$repo->load($workspace)['state'];
    foreach($full['next'] as $key=>$rows) if(is_array($rows)&&array_is_list($rows)&&$key!=='activity') ok(json_encode($after->$key??[])===json_encode($rows),"$name: kayıttan sonra $key tam yoldan farklı");
};

$same('yeni randevu',$dealer,$scope,(object)['appointments'=>['prepend'=>[(object)['id'=>'a3','branch'=>'merkez','patient'=>'p2','client'=>'c2','date'=>'2026-12-22','time'=>'09:00','service'=>'Kontrol','status'=>'Planlandı']]]]);
$same('liste sonuna ekleme',$dealer,$scope,(object)['weights'=>['append'=>[(object)['id'=>'w1','branch'=>'merkez','patient'=>'p1','date'=>'2026-11-01','weight'=>'4.1']]]]);
$same('kontrol randevusu muayeneyle uyumsuz',$dealer,$scope,(object)['appointments'=>['update'=>[(object)['id'=>'a1','branch'=>'merkez','patient'=>'p1','client'=>'c1','date'=>'2026-12-23','time'=>'10:00','service'=>'Kontrol','status'=>'Planlandı','controlExamId'=>'e1','clinician'=>'Hekim']]]]);
$same('muayene kontrol tarihi bağlı randevuyla birlikte',$dealer,$scope,(object)[
    'exams'=>['update'=>[(object)['id'=>'e1','branch'=>'merkez','patient'=>'p1','date'=>'2026-01-02','title'=>'Muayene','status'=>'Tamamlandı','clinician'=>'Hekim','next'=>'2026-12-24','nextTime'=>'12:00']]],
    'appointments'=>['update'=>[(object)['id'=>'a1','branch'=>'merkez','patient'=>'p1','client'=>'c1','date'=>'2026-12-24','time'=>'12:00','service'=>'Kontrol','status'=>'Planlandı','controlExamId'=>'e1','clinician'=>'Hekim']]]]);
$same('ikinci kontrol randevusu',$dealer,$scope,(object)['appointments'=>['prepend'=>[(object)['id'=>'a4','branch'=>'merkez','patient'=>'p1','client'=>'c1','date'=>'2026-12-24','time'=>'12:00','service'=>'Kontrol','status'=>'Planlandı','controlExamId'=>'e1','clinician'=>'Hekim']]]]);
$same('açık bakiyeyi aşan tahsilat',$dealer,$scope,(object)['collections'=>['prepend'=>[(object)['id'=>'k2','branch'=>'merkez','sale'=>'s1','date'=>'2026-01-04','amount'=>'101']]]]);
$same('açık bakiyeye uygun tahsilat',$dealer,$scope,(object)['collections'=>['prepend'=>[(object)['id'=>'k3','branch'=>'merkez','sale'=>'s1','date'=>'2026-01-04','amount'=>'100']]]]);
$same('başka şubedeki hastaya bağlama',$dealer,$scope,(object)['exams'=>['prepend'=>[(object)['id'=>'e2','branch'=>'merkez','patient'=>'p3','date'=>'2026-01-05','title'=>'Muayene']]]]);
$same('hasta sahibi değişir (tam yol)',$dealer,$scope,(object)['patients'=>['update'=>[(object)['id'=>'p4','branch'=>'merkez','name'=>'Boş','owner'=>'c1','protocol'=>'HT-p4']]]],false);
$same('personel randevu ekler',$staff,$staffScope,(object)['appointments'=>['prepend'=>[(object)['id'=>'a5','branch'=>'merkez','patient'=>'p2','date'=>'2026-12-26','time'=>'15:00','service'=>'Kontrol','status'=>'Planlandı']]]]);
$same('personel hasta değiştiremez',$staff,$staffScope,(object)['patients'=>['update'=>[(object)['id'=>'p1','branch'=>'merkez','name'=>'Değişti','owner'=>'c1','protocol'=>'HT-p1']]]]);
$same('personel başka şubeye yazamaz',$staff,$staffScope,(object)['appointments'=>['prepend'=>[(object)['id'=>'a6','branch'=>'emek','patient'=>'p3','date'=>'2026-12-26','time'=>'16:00','service'=>'Kontrol','status'=>'Planlandı']]]]);
$same('personel başka şubenin kaydını güncelleyemez',$staff,$staffScope,(object)['appointments'=>['update'=>[(object)['id'=>'a2','branch'=>'emek','patient'=>'p3','client'=>'c3','date'=>'2026-12-21','time'=>'11:30','service'=>'Aşı','status'=>'Planlandı']]]]);
$all=$repo->load($workspace)['state'];
ok(count($all->patients)===4 && count($all->clients)===3 && count($all->appointments)===4,'Seçici kayıt gizli kayıtları silmemeli');
ok($all->appointments[0]->id==='a5' && $all->weights[0]->id==='w1','Yeni kayıt sırası korunmalı');
// Akıtılan açılış verisi, eski yoldaki (visibleFor + json) veriyle birebir aynı olmalı.
$db->prepare("UPDATE clinic_record SET record_data=JSON_REMOVE(record_data,'$.protocol') WHERE collection='patients' AND row_key='@p2'")->execute();
foreach ([['hekim',$dealer],['personel',$staff]] as [$label,$who]) {
    $who_actor=$work->actor($who,$now);
    $session=static fn(?object $visible)=>['branches'=>$visible->branches??[],'role'=>$who_actor['role']];
    ob_start();
    ok((new WorkspaceStream($db))->send($who_actor,$session),"$label: akıtma kullanılmadı");
    $streamed=ob_get_clean();
    $data=$work->visibleFor($who_actor);
    $expected=json_encode($data+['session'=>$session($data['state'])],JSON_UNESCAPED_UNICODE);
    $got=json_decode($streamed,true);
    ok(($got['session']['cacheSig'] ?? '')===WorkspaceStream::signature($who_actor),"$label: önbellek imzası yok");
    unset($got['session']['cacheSig']);
    ok($got===json_decode($expected,true),"$label: akıtılan veri eski yoldan farklı");
    // Yalnız değişenler: aynı revizyonda boş delta; yanlış imza tam yüklemeye düşer (false).
    ob_start();
    ok((new WorkspaceStream($db))->delta($who_actor,$session,(int)$got['revision'],WorkspaceStream::signature($who_actor)),"$label: delta kullanılmadı");
    $d=json_decode(ob_get_clean(),true);
    ok($d['delta']===true && $d['rows']===[] && $d['removed']===[] && $d['revision']===$got['revision'],"$label: boş delta yanlış");
    ob_start(); $wrong=(new WorkspaceStream($db))->delta($who_actor,$session,(int)$got['revision'],'yanlis'); ob_end_clean();
    ok(!$wrong && !$db->inTransaction(),"$label: yanlış imzalı delta kabul edildi");
    ok(!$db->inTransaction(),"$label: okuma işlemi açık kaldı");
    // Paylaşılan anlık görüntü (ilk açılış hızı): akıtılan veriyle birebir aynı; ikinci istek hazır dosyayı kullanır.
    $snaps=new WorkspaceSnapshot($db,str_repeat('k',32));
    $m1=$snaps->ensure($who_actor); ok($m1!==null,"$label: anlık görüntü hazırlanmadı");
    $file=glob(WorkspaceSnapshot::dir().'/*/'.$m1['key'].'.json.gz')[0] ?? '';
    ok($file!=='' && (fileperms($file)&0777)===0600,"$label: paket dosyası yok veya izinleri geniş");
    $snapState=json_decode(gzdecode((string)file_get_contents($file)),true)['state'] ?? null;
    ok($snapState===$got['state'] && $m1['revision']===$got['revision'],"$label: anlık görüntü akıtılan veriden farklı");
    $t1=filemtime($file); $m2=$snaps->ensure($who_actor); clearstatcache();
    ok($m2['key']===$m1['key'] && filemtime($file)===$t1,"$label: hazır anlık görüntü yeniden üretildi");
    ok(json_decode(json_encode($m1['branches']),true)==$got['session']['branches'],"$label: oturum şube bilgisi farklı");
    $url=$snaps->token($who_actor,$m1['key'],$now); parse_str((string)parse_url($url,PHP_URL_QUERY),$qq);
    ok(preg_match('/\A[a-f0-9]{32}\z/',$qq['m'])===1 && (int)$qq['e']===$now+WorkspaceSnapshot::TTL,"$label: paket bağlantısı imzası biçimsiz");
}
// Kayıt sonrası yeni revizyon → yeni anlık görüntü (eski veri asla sunulmaz).
$dealerActor=$work->actor($dealer,$now); $snaps=new WorkspaceSnapshot($db,str_repeat('k',32));
$before=$snaps->ensure($dealerActor);
$api->save($dealer,$scope,$now,(object)['revision'=>$repo->revision($workspace),'patch'=>json_decode(json_encode((object)['clients'=>['prepend'=>[(object)['id'=>'c9','branch'=>'merkez','name'=>'Yeni Sahip','phone'=>'05551000029']]]]))]);
$after=$snaps->ensure($dealerActor);
ok($after['key']!==$before['key'] && $after['revision']===$repo->revision($workspace),'Kayıttan sonra yeni anlık görüntü üretilmedi');
$af=glob(WorkspaceSnapshot::dir().'/*/'.$after['key'].'.json.gz')[0];
ok(in_array('Yeni Sahip',array_column(json_decode(gzdecode((string)file_get_contents($af)),true)['state']['clients'],'name'),true),'Yeni anlık görüntüde yeni kayıt yok');
// Tek uçuş: yeni revizyonu 8 süreç aynı anda ister → tek paket, aynı anahtar, artık geçici dosya kalmaz.
$api->save($dealer,$scope,$now,(object)['revision'=>$repo->revision($workspace),'patch'=>json_decode(json_encode((object)['clients'=>['prepend'=>[(object)['id'=>'c10','branch'=>'merkez','name'=>'Eşzamanlı','phone'=>'05551000030']]]]))]);
$procs=[];$pipes=[];
for($k=0;$k<8;$k++) $procs[]=proc_open([PHP_BINARY,'-r','require "'.__DIR__.'/bootstrap.php"; $db=VetNet\Cpanel\Database::connect(getenv("VETNET_TEST_DSN"),"root",""); $w=new VetNet\Cpanel\DealerWorkspace($db); $a=$w->actor(json_decode(getenv("C"),true),(int)getenv("N")); echo (new VetNet\Cpanel\WorkspaceSnapshot($db,str_repeat("k",32)))->ensure($a)["key"] ?? "yok";'],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$k],null,['VETNET_TEST_DSN'=>getenv('VETNET_TEST_DSN'),'VETNET_STORAGE'=>getenv('VETNET_STORAGE'),'C'=>json_encode($dealer),'N'=>(string)$now]);
$keys=[];foreach($procs as $k=>$p){$keys[]=trim(stream_get_contents($pipes[$k][1]));$err=stream_get_contents($pipes[$k][2]);proc_close($p);ok($err==='','Eşzamanlı süreç hatası: '.$err);}
ok(count(array_unique($keys))===1 && preg_match('/\A[a-f0-9]{40}\z/',$keys[0])===1,'Eşzamanlı istekler farklı paket aldı: '.implode(',',$keys));
ok(count(glob(WorkspaceSnapshot::dir().'/*/'.$keys[0].'.json.gz'))===1 && glob(WorkspaceSnapshot::dir().'/*/*.tmp')===[],'Eşzamanlı istekte yinelenen veya yarım paket kaldı');
echo "PASS seçici kaydetme $checked senaryoda tam yolla aynı karar ve aynı sonuç (hekim ve personel, şube yalıtımı, kontrol randevusu, tahsilat bakiyesi, sıra); akıtılan açılış verisi eski yolla aynı; paylaşılan anlık görüntü aynı veri, imzalı bağlantı, revizyonla yenilenme ve 8 eşzamanlı süreçte tek paket\n";
