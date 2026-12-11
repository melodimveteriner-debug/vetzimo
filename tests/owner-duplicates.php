<?php
declare(strict_types=1);
// Mükerrer kayıt engeli (bayi içi, tüm şubeler): hasta sahibi telefonu ve T.C. kimlik no, hasta mikroçip ve pasaport no.
// Tam kayıt ve kısmi kayıt (büyük klinik) yolları, eski mükerrerlerin düzenlenebilmesi, formda anlık denetim ucu,
// başka bayi ile çakışmama ve aynı numarayla eşzamanlı ekleme (yalnız biri kazanır).
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,PatientIdentity};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
function fails(callable $fn,string $m,?int $code=null): string { try { $fn(); } catch (RuntimeException $e) { if($code!==null && $e->getCode()!==$code) throw new LogicException($m.' (kod '.$e->getCode().': '.$e->getMessage().')'); return $e->getMessage(); } throw new LogicException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Mükerrer Test','05551000096','mukerrer@example.test','Mukerrer-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('d',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$dealer=$cookies($login->signIn('05551000096','Mukerrer-test-secret-42','192.0.2.90',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id'];
$save=function(callable $edit) use($work,$api,$dealer,$scope,$now){ $d=$work->read($dealer,$now); $s=$d['state']; $edit($s); return $api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'state'=>$s]); };
$patch=function(array $p) use($work,$api,$dealer,$scope,$now){ $d=$work->read($dealer,$now); return $api->save($dealer,$scope,$now,(object)['revision'=>$d['revision'],'patch'=>json_decode(json_encode((object)$p))]); };
$save(function($s){
  $s->branches[]=(object)['id'=>'sube2','name'=>'Şube 2','city'=>'Ankara','status'=>'Aktif'];
  $s->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Ayşe Deneme','phone'=>'0555 100 00 97','nationalId'=>'10000000146'],
               (object)['id'=>'c2','branch'=>'sube2','name'=>'Mehmet Örnek','phone'=>'05551000098']];
  $s->patients=[(object)['id'=>'p1','branch'=>'merkez','name'=>'Boncuk','species'=>'Kedi','owner'=>'c1','chip'=>'900000000000101','passport'=>'TR-PA 1001']];
});
// Birim: anahtarlar biçimden bağımsız
ok(PatientIdentity::phoneKey('+90 (555) 100-00-97')===PatientIdentity::phoneKey('05551000097'),'Telefon biçimi eşleşmedi');
ok(PatientIdentity::nationalKey('1000000014')==='','10 haneli T.C. kabul edildi');
// 1) Tam kayıt yolu: aynı telefon (başka biçim, başka şube) → engel
$m=fails(fn()=>$save(function($s){ $s->clients[]=(object)['id'=>'c3','branch'=>'sube2','name'=>'Kopya','phone'=>'+90 555 100 00 97']; }),'Aynı telefon başka şubede eklendi',409);
ok(str_starts_with($m,'Hasta sahibi önceden kayıtlı') && str_contains($m,'Ayşe Deneme'),'Telefon uyarısı: '.$m);
$m=fails(fn()=>$save(function($s){ $s->clients[]=(object)['id'=>'c3','branch'=>'merkez','name'=>'Kopya','phone'=>'05551000099','nationalId'=>'10000000146']; }),'Aynı T.C. eklendi',409);
ok(str_contains($m,'T.C. kimlik'),'T.C. uyarısı: '.$m);
// Aynı istekte iki yeni kayıt aynı telefonla
fails(fn()=>$save(function($s){ $s->clients[]=(object)['id'=>'c4','branch'=>'merkez','name'=>'A','phone'=>'05551000111']; $s->clients[]=(object)['id'=>'c5','branch'=>'sube2','name'=>'B','phone'=>'05551000111']; }),'Aynı istekte çift telefon',409);
// Mevcut kaydı düzenlemek (telefon değişmeden) serbest; başkasının telefonuna değiştirmek yasak
$save(function($s){ foreach($s->clients as $c) if($c->id==='c1') $c->city='İstanbul'; });
fails(fn()=>$save(function($s){ foreach($s->clients as $c) if($c->id==='c2') $c->phone='05551000097'; }),'Telefon başkasınınkine çevrildi',409);
// 2) Hasta: çip ve pasaport
$m=fails(fn()=>$save(function($s){ $s->patients[]=(object)['id'=>'p2','branch'=>'sube2','name'=>'Minnoş','species'=>'Kedi','owner'=>'c2','chip'=>'900 000 000 000 101']; }),'Aynı çip eklendi',409);
ok(str_starts_with($m,'Hasta önceden kayıtlı') && str_contains($m,'Boncuk'),'Çip uyarısı: '.$m);
$m=fails(fn()=>$save(function($s){ $s->patients[]=(object)['id'=>'p2','branch'=>'sube2','name'=>'Minnoş','species'=>'Kedi','owner'=>'c2','passport'=>'tr-pa1001']; }),'Aynı pasaport eklendi',409);
ok(str_contains($m,'pasaport'),'Pasaport uyarısı: '.$m);
// 3) Kısmi kayıt (büyük klinik yolu): sunucu yalnız değişen satırları okur, denetim veritabanı dizininden
$m=fails(fn()=>$patch(['clients'=>['prepend'=>[['id'=>'c6','branch'=>'merkez','name'=>'Yama','phone'=>'(0555) 100 00 98']]]]),'Kısmi kayıtta aynı telefon eklendi',409);
ok(str_contains($m,'Mehmet Örnek'),'Kısmi kayıt uyarısı: '.$m);
fails(fn()=>$patch(['patients'=>['prepend'=>[['id'=>'p3','branch'=>'merkez','name'=>'Yama','species'=>'Köpek','owner'=>'c1','chip'=>'900000000000101']]]]),'Kısmi kayıtta aynı çip eklendi',409);
fails(fn()=>$patch(['patients'=>['prepend'=>[['id'=>'p3','branch'=>'merkez','name'=>'Yama','species'=>'Köpek','owner'=>'c1','passport'=>'TR PA 1001']]]]),'Kısmi kayıtta aynı pasaport eklendi',409);
$patch(['clients'=>['prepend'=>[['id'=>'c7','branch'=>'merkez','name'=>'Yeni Kişi','phone'=>'05551000120','nationalId'=>'10000000210']]]]);
// 4) Eski veride zaten mükerrer olan kayıt düzenlenebilir (telefon değişmedikçe)
$db->exec("UPDATE clinic_record SET record_data=JSON_SET(record_data,'$.phone','05551000120') WHERE collection='clients' AND row_key='@c2'");
$st=$work->read($dealer,$now)['state']; $c2=array_values(array_filter($st->clients,fn($c)=>$c->id==='c2'))[0];
ok($c2->phone==='05551000120','Eski mükerrer hazırlanamadı');
$save(function($s){ foreach($s->clients as $c) if($c->id==='c2') $c->district='Çankaya'; });
// 5) Anlık denetim ucu (PatientIdentity::lookup): tüm şubeler, kendi kaydı hariç, başka bayi etkilemez
$pi=new PatientIdentity($db);
ok(($pi->lookup($actor['partner_id'],'clients','phone','+90 555 100 0097','')['id'] ?? '')==='c1','Uç telefonu bulamadı');
ok($pi->lookup($actor['partner_id'],'clients','phone','05551000097','c1')===null,'Uç kendi kaydını mükerrer saydı');
ok($pi->lookup($actor['partner_id'],'patients','chip','900000000000101','')!==null,'Uç çipi bulamadı');
ok($pi->lookup('baska-bayi-yok','clients','phone','05551000097','')===null,'Başka bayide çakışma bulundu');
fails(fn()=>$pi->lookup($actor['partner_id'],'clients','email','a@b.c',''),'Geçersiz alan kabul edildi',422);
// 6) Eşzamanlı: 8 süreç aynı telefonla yeni hasta sahibi ekler → yalnız biri kaydedilir
$code='require "'.__DIR__.'/bootstrap.php"; $db=VetNet\Cpanel\Database::connect(getenv("VETNET_TEST_DSN"),"root",""); $w=new VetNet\Cpanel\DealerWorkspace($db); $a=new VetNet\Cpanel\ClinicApi($w);
 $ck=unserialize(base64_decode($argv[1])); $i=$argv[3];
 try { for($t=0;$t<6;$t++){ $d=$w->read($ck,time()); try { $a->save($ck,$argv[2],time(),(object)["revision"=>$d["revision"],"patch"=>json_decode(json_encode(["clients"=>["prepend"=>[["id"=>"cc".$i,"branch"=>"merkez","name"=>"Eşzamanlı ".$i,"phone"=>"05551000555"]]]]))]); echo "OK"; exit; } catch (RuntimeException $e) { if (str_contains($e->getMessage(),"önceden kayıtlı")) { echo "DUP"; exit; } if ($e->getMessage()!=="Kayıt alanı güncellendi.") throw $e; usleep(random_int(5000,40000)); } } echo "RETRY"; } catch (Throwable $e) { echo "ERR:".$e->getMessage(); }';
$procs=[]; for($i=0;$i<8;$i++) $procs[]=popen('VETNET_TEST_DSN='.escapeshellarg($dsn).' php -r '.escapeshellarg($code).' '.escapeshellarg(base64_encode(serialize($dealer))).' '.escapeshellarg($scope).' '.$i.' 2>&1','r');
$outs=array_map(function($h){ $o=stream_get_contents($h); pclose($h); return trim($o); },$procs);
$st=$work->read($dealer,$now)['state'];
$same=array_filter($st->clients,fn($c)=>PatientIdentity::phoneKey($c->phone ?? '')==='5551000555');
ok(count($same)===1,'Eşzamanlı eklemede '.count($same).' kayıt oluştu: '.implode(',',$outs));
ok(count(array_filter($outs,fn($o)=>$o==='OK'))===1 && !array_filter($outs,fn($o)=>str_starts_with($o,'ERR')),'Eşzamanlı sonuçlar: '.implode(',',$outs));
echo "PASS Mükerrer engeli: telefon, T.C., çip, pasaport (tüm şubeler, tam ve kısmi kayıt), eski mükerrer düzenleme, anlık denetim ucu, eşzamanlı ekleme (".implode(',',$outs).")\n";
