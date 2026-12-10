<?php
declare(strict_types=1);
// Sahipsiz hayvan numarası: aynı adla açılan kayıtlar benzersiz S-numarası alır, numara değişmez, ad düzenlense de önek kalır,
// eski numarasız kayıtlar bir kez numaralanır ve bayiler birbirinin numarasını etkilemez.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,WorkspaceRepository,StrayNumber};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
(new Installer($db,dirname(__DIR__)))->install('Stray Test','05551000071','stray@example.test','Stray-test-secret-42');
$now=time(); $login=new DealerLogin($db,str_repeat('d',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000071','Stray-test-secret-42','192.0.2.71',$now);
$dealer=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id'];
$save=function(object $state) use($api,$work,$dealer,$scope,$now){ $data=$work->read($dealer,$now); $api->save($dealer,$scope,$now,(object)['revision'=>$data['revision'],'state'=>$state]); return $work->read($dealer,$now)['state']; };
$names=fn(object $s)=>array_column($s->patients,'name','id');

// Başka bir bayinin çalışma alanında yüksek numaralı sahipsiz kayıt: bu bayinin numaralarını etkilememeli.
$repo=new WorkspaceRepository($db);
$other=json_decode(json_encode($work->read($dealer,$now)['state']));
$other->patients=[(object)['id'=>'x1','branch'=>'merkez','name'=>'S-050 · Yabancı','species'=>'Kedi','stray'=>'Evet','strayNo'=>'50','owner'=>'']];
$other->stays=[];
$repo->save('partner:baska-bayi-test',0,$other);

// Eski (numarasız) sahipsiz kayıtlar
$state=$work->read($dealer,$now)['state'];
$state->patients=[
  (object)['id'=>'p1','branch'=>'merkez','name'=>'Sahipsiz Kedi','species'=>'Kedi','stray'=>'Evet','owner'=>'','registered'=>'2026-01-02'],
  (object)['id'=>'p2','branch'=>'merkez','name'=>'Sahipsiz Kedi','species'=>'Kedi','stray'=>'Evet','owner'=>'','registered'=>'2026-01-01'],
];
$state=$save($state);
$n=$names($state);
ok(preg_match('/\AS-\d{3} · Sahipsiz Kedi\z/u',$n['p1']) && preg_match('/\AS-\d{3} · Sahipsiz Kedi\z/u',$n['p2']) && $n['p1']!==$n['p2'],'Aynı adlı sahipsiz kayıtlar ayrı numara almadı: '.json_encode($n,JSON_UNESCAPED_UNICODE));
ok(!str_contains($n['p1'].$n['p2'],'S-05'),'Başka bayinin numarası bu bayiyi etkiledi');

// Yeni sahipsiz kayıt bir sonraki numarayı alır; aynı istekte iki kayıt da ayrı numara alır
$state->patients[]=(object)['id'=>'p3','branch'=>'merkez','name'=>'Sahipsiz Kedi','species'=>'Kedi','stray'=>'Evet','owner'=>''];
$state->patients[]=(object)['id'=>'p4','branch'=>'merkez','name'=>'Sahipsiz Kedi','species'=>'Kedi','stray'=>'Evet','owner'=>''];
$state=$save($state); $n=$names($state);
$nums=array_map(fn($x)=>(int)substr($x,2,3),$n);
ok(count(array_unique($nums))===4 && max($nums)===4 && min($nums)===1,'Numaralar benzersiz/sıralı değil: '.json_encode($n,JSON_UNESCAPED_UNICODE));

// Ad düzenlenince (önek silinse bile) numara korunur; numarayı değiştirme girişimi yok sayılır
foreach($state->patients as $p) if($p->id==='p3'){ $p->name='Tekir'; $p->strayNo='99'; unset($p->strayNo); $keep=$nums['p3']; }
$state=$save($state); $n=$names($state);
ok($n['p3']===sprintf('S-%03d · Tekir',$keep),'Ad düzenlenince numara kayboldu: '.$n['p3']);
foreach($state->patients as $p) if($p->id==='p3') $p->strayNo='77';
$state=$save($state); $n=$names($state);
ok($n['p3']===sprintf('S-%03d · Tekir',$keep),'Numara elle değiştirilebildi');

// Sahipli hasta numara almaz
$state->clients=[(object)['id'=>'c1','branch'=>'merkez','name'=>'Ayşe','phone'=>'05551000072']];
$state->patients[]=(object)['id'=>'p5','branch'=>'merkez','name'=>'Pamuk','species'=>'Köpek','owner'=>'c1'];
$state=$save($state); $n=$names($state);
ok($n['p5']==='Pamuk','Sahipli hasta numaralandı');

// Diğer bayinin kaydı değişmedi ve onun sıradaki numarası kendi verisinden hesaplanır
ok(StrayNumber::highest($db,'partner:baska-bayi-test')===50,'Diğer bayinin numarası değişti');
ok(StrayNumber::highest($db,'partner:'.$actor['partner_id'])===4,'Bu bayinin en büyük numarası yanlış');

// Toplu numaralandırma (eski kayıtlar): numarası olmayan kayıtları kayıt tarihine göre numaralar, ikinci çağrıda bir şey yapmaz
$st=(object)['patients'=>[(object)['id'=>'a','stray'=>'Evet','name'=>'B','registered'=>'2026-02-01'],(object)['id'=>'b','stray'=>'Evet','name'=>'A','registered'=>'2026-01-01'],(object)['id'=>'c','stray'=>'Evet','name'=>'C','strayNo'=>'7']]];
ok(StrayNumber::backfill($db,'partner:yok',$st)===2 && $st->patients[1]->name==='S-008 · A' && $st->patients[0]->name==='S-009 · B','Toplu numaralandırma sırası yanlış');
ok(StrayNumber::backfill($db,'partner:yok',$st)===0,'Toplu numaralandırma tekrar çalıştı');
echo "PASS sahipsiz hayvan numarası: benzersiz, kalıcı, bayiler arası ayrı\n";
