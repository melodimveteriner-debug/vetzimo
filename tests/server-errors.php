<?php
declare(strict_types=1);
// Sunucu hata kaydı: hata kodu döner, son 30 hata saklanır, açık işlem geri alınır, veritabanı yoksa yalnız kod döner;
// 8 eşzamanlı kayıtta tablo bozulmaz.
use VetNet\Cpanel\{Database,Installer,ServerErrors};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN');
if (($argv[1] ?? '')==='child') { $db=Database::connect($dsn,'root',''); for($i=0;$i<10;$i++) ServerErrors::record($db,new RuntimeException('eşzamanlı '.$argv[2]),'/api/x'); exit(0); }
$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Hata Test','05551000190','hata@example.test','Hata-test-secret-42');
ok(preg_match('/\A[0-9A-F]{6}\z/',ServerErrors::record(null,new Exception('x'),'/a'))===1,'Veritabanısız kod yok');
$db->beginTransaction();
$ref=ServerErrors::record($db,new PDOException("SQLSTATE[42S22]: Column not found\n bilinmeyen"),'/api/cpanel-center/market-text?page=/platform&gizli=1');
ok(!$db->inTransaction(),'Açık işlem geri alınmadı');
$e=ServerErrors::recent($db)[0];
ok($e['ref']===$ref && $e['path']==='/api/cpanel-center/market-text' && str_contains($e['message'],'Column not found bilinmeyen') && $e['type']==='PDOException' && $e['php']===PHP_VERSION,'Kayıt eksik: '.json_encode($e));
for($i=0;$i<40;$i++) ServerErrors::record($db,new Error('e'.$i),'/b');
ok(count(ServerErrors::recent($db))===30 && ServerErrors::recent($db)[0]['message']==='e39','Son 30 tutulmuyor');
$procs=[]; for($i=0;$i<8;$i++) $procs[]=proc_open([PHP_BINARY,__FILE__,'child',(string)$i],[1=>['pipe','w'],2=>['pipe','w']],$pp,null,['VETNET_TEST_DSN'=>$dsn]+getenv());
foreach($procs as $p) ok(proc_close($p)===0,'Eşzamanlı süreç hata verdi');
$list=ServerErrors::recent($db); ok(count($list)===30 && str_starts_with($list[0]['message'],'eşzamanlı'),'Eşzamanlı kayıtta liste bozuldu');
echo "sunucu hata kaydı: tamam\n";
