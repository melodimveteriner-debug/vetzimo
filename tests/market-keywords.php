<?php
declare(strict_types=1);
// Satış sitesi sayfa SEO: anahtar kelimeler kaydı (sadeleştirme, tekrar atma, sınır) ve eşzamanlı kayıtlar.
use VetNet\Cpanel\{Database,Installer,Center,CenterManagement};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN');
$save=static function(PDO $db,string $keywords,string $title='VetZimo veteriner yazılımı'): void {
    (new CenterManagement($db,new Center($db,[])))->write('market',(object)['path'=>'/platform','title'=>$title,'description'=>'Klinikler için bulut yazılımı.','keywords'=>$keywords],['account_id'=>(string)$db->query('SELECT id FROM identity_account LIMIT 1')->fetchColumn()]);
};
if (($argv[1] ?? '')==='child') {
    $db=Database::connect($dsn,'root','');
    for ($i=0;$i<5;$i++) { try { $save($db,'eşzamanlı '.$argv[2].', kayıt '.$i); } catch (PDOException $e) { if (!str_contains($e->getMessage(),'Deadlock')) throw $e; } }
    exit(0);
}
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Anahtar Test','05551000199','anahtar@example.test','Anahtar-secret-42');
$m=new CenterManagement($db,new Center($db,[]));
$save($db,"veteriner yazılımı,  klinik   yönetimi ; Veteriner Yazılımı\naşı <b>takibi\"");
ok($m->market('/platform')['keywords']==='veteriner yazılımı, klinik yönetimi, aşı takibi','Sadeleştirme yanlış: '.$m->market('/platform')['keywords']);
$save($db,'');
ok($m->market('/platform')['keywords']==='','Boş anahtar kelime kabul edilmeli');
$save($db,implode(',',array_map(fn($i)=>'k'.$i,range(1,40))));
ok(count(explode(', ',$m->market('/platform')['keywords']))===30,'En çok 30 kelime');
try { $save($db,str_repeat('a',501)); ok(false,'Uzun alan kabul edildi'); } catch (RuntimeException $e) { ok($e->getCode()===422,'Uzun alan 422 olmalı'); }
// Eski istemci (keywords göndermeyen) kaydı bozulmamalı
(new CenterManagement($db,new Center($db,[])))->write('market',(object)['path'=>'/platform/ozellikler','title'=>'Özellikler','description'=>'Açıklama'],['account_id'=>(string)$db->query('SELECT id FROM identity_account LIMIT 1')->fetchColumn()]);
ok($m->market('/platform/ozellikler')['keywords']==='','Eksik alan boş kaydedilmeli');
$procs=[];
for ($i=0;$i<6;$i++) $procs[]=proc_open([PHP_BINARY,__FILE__,'child',(string)$i],[],$pipes,null,['VETNET_TEST_DSN'=>$dsn]);
foreach ($procs as $p) ok(proc_close($p)===0,'Eşzamanlı kayıt başarısız');
ok(preg_match('/\Aeşzamanlı [0-5], kayıt [0-4]\z/u',$m->market('/platform')['keywords'])===1,'Eşzamanlı sonuç tutarsız');
ok((int)$db->query("SELECT COUNT(*) FROM center_management WHERE kind='market' AND id=".$db->quote(substr(hash('sha256','/platform'),0,32)))->fetchColumn()===1,'Tek kayıt olmalı');
echo "PASS\n";
