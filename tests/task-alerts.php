<?php
declare(strict_types=1);
// İş Takibi bildirimi: bana ya da tüm ekibe başkası tarafından atanan açık görev sağ üstte uyarı olarak düşer; kendi
// oluşturduğum, tamamlanan, başkasına atanan veya 14 günden eski görev düşmez; görev yeniden atanınca anahtar değişir
// (yeniden bildirilir); 6 eşzamanlı istek aynı listeyi verir.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,Commerce,ClinicAlerts,WorkspaceRepository};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN');
$boot=function() use ($dsn) {
    $db=Database::connect($dsn,'root','');$now=time();
    $l=(new DealerLogin($db,str_repeat('t',32)))->signIn('05551000711','Gorev-test-4242','192.0.2.172',$now);
    $cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
    return [$db,$cookies,(new Commerce($db))->packageActor((new IdentityApi($db))->actor($cookies,$now)),$now];
};
$tasks=fn($db,$actor,$now)=>array_values(array_filter((new ClinicAlerts($db))->list($actor,$now)['items'] ?? (new ClinicAlerts($db))->list($actor,$now),fn($i)=>$i['kind']==='task'));
if (($argv[1] ?? '')==='child') { [$db,,$actor,$now]=$boot(); echo json_encode(array_column($tasks($db,$actor,$now),'key')); exit(0); }
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Görev Test','05551000711','gorev@example.test','Gorev-test-4242');
[$db,$cookies,$actor,$now]=$boot();$work=new DealerWorkspace($db);$api=new ClinicApi($work);
$me=$actor['name'];$ws='partner:'.$actor['partner_id'];$repo=new WorkspaceRepository($db);
$iso=fn($t)=>gmdate('c',$t);
$d=$work->read($cookies,$now);$st=$d['state'];
$mk=fn($id,$who,$status,$by,$at,$title)=>(object)['id'=>$id,'branch'=>'merkez','title'=>$title,'status'=>$status,'priority'=>'Normal','assignee'=>$who,'order'=>'1','createdBy'=>$by,'createdAt'=>$iso($at),'updatedBy'=>$by,'updatedAt'=>$iso($at)];
$st->tasks=[ $mk('t1',$me,'Yapılacak','Elif K.',$now-3600,'Aşı kartlarını yazdır'),
  $mk('t2','@team','Yapılıyor','Elif K.',$now-7200,'Depo sayımı'),
  $mk('t3',$me,'Tamamlandı','Elif K.',$now-600,'Bitti'),
  $mk('t4','Başka Kişi','Yapılacak','Elif K.',$now-600,'Başkasının işi'),
  $mk('t5',$me,'Yapılacak',$me,$now-600,'Kendi notum'),
  $mk('t6',$me,'Yapılacak','Elif K.',$now-20*86400,'Eski görev') ];
// ClinicApi kaydeden kişiyi damgalar; "başkası atadı" durumunu kurmak için doğrudan depoya yazılır.
ok($repo->save($ws,$d['revision'],$st)!==null,'Durum kaydedilemedi');
$list=$tasks($db,$actor,$now);
ok(array_column($list,'title','key')===['task:t1:'.($now-3600)=>'Size görev atandı','task:t2:'.($now-7200)=>'Ekibe yeni görev'],'Görev uyarıları yanlış: '.json_encode($list,JSON_UNESCAPED_UNICODE));
ok(str_contains($list[0]['body'],'Aşı kartlarını yazdır') && $list[0]['href']==='#is-takibi','Uyarı metni/bağlantı yanlış');
// Yeniden atama → yeni anahtar
$d=$work->read($cookies,$now);$st=$d['state'];foreach($st->tasks as $t) if($t->id==='t4'){ $t->assignee=$me; $t->updatedAt=$iso($now-60); }
$repo->save($ws,$d['revision'],$st);
ok(in_array('task:t4:'.($now-60),array_column($tasks($db,$actor,$now),'key'),true),'Yeniden atanan görev bildirilmedi');
// 6 eşzamanlı istek
$procs=[];$pp=[];for($k=0;$k<6;$k++)$procs[]=proc_open([PHP_BINARY,__FILE__,'child'],[1=>['pipe','w'],2=>['pipe','w']],$pp[$k],null,['VETNET_TEST_DSN'=>$dsn]);
$outs=[];foreach($procs as $k=>$p){$outs[]=stream_get_contents($pp[$k][1]);$e=stream_get_contents($pp[$k][2]);proc_close($p);ok($e==='','Alt süreç: '.$e);}
ok(count(array_unique($outs))===1 && count(json_decode($outs[0],true))===3,'Eşzamanlı listeler farklı: '.implode(' | ',$outs));
echo "Görev bildirimi testleri geçti\n";
