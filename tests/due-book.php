<?php
declare(strict_types=1);
// Vade defteri (Giderler › Tedarikçi faturaları / Vadesi yaklaşanlar ve Muhasebe › Alacaklar):
// - alıştan (tedarikçi + fatura no) ya da elle fatura: toplam, ödenen, vade; aynı fatura ikinci kez açılamaz;
// - ödeme kasaya tek işlemde yazılır: bağlı faturada alışlara (eskiden yeniye) tedarikçi ödemesi, elle faturada gider satırı; tarih + saat;
// - satışa alacak planı (senet / çek / ileri tarihli / açık hesap), taksit bölme, ay sonu taşmaz, plan açık bakiyeyi aşamaz;
// - tahsilat satışa bağlı tahsilat satırı (saatli) yazar; satış ekranından alınan tahsilat ve Alışlar'dan yapılan ödeme otomatik eşitlenir;
// - karşılıksız / iptal / yeniden aç / ertele; erteleme bildirimi yeniden kurar;
// - zil bildirimi 24 saat kala ve vadesi geçince; e-posta görevi atomik sahiplenir (paralel 4 görev = tek e-posta), özet ve kapalı modları;
// - paralel: aynı kayda 6 farklı ödeme, aynı istek kimliğiyle 4 tekrar, aynı satışa 5 eşzamanlı plan → bakiye asla aşılmaz;
// - yetki: personel şube kapsamı, yetkisiz personel, başka bayi; kaynak denetimi (rota, sınıf, istemci sayfaları, 13 dil).
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,DueBook,WorkspaceRepository,ClinicAlerts};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN');
$tz=new DateTimeZone('Europe/Istanbul');
$now=(new DateTimeImmutable('2026-12-14 11:00:00',$tz))->getTimestamp();

if (($argv[1]??'')==='act' || ($argv[1]??'')==='remind') {
  $db=Database::connect($dsn,'root',''); $db->query('SELECT 1'); $go=(float)getenv('VZ_GO'); while(microtime(true)<$go) usleep(100);
  $book=new DueBook($db);
  try {
    if ($argv[1]==='remind') {
      $log=(string)getenv('VZ_LOG');
      $mailer=new class($log){ public function __construct(private string $log){} public function send(string $c,string $to,string $s,string $b,bool $bg): void { file_put_contents($this->log,$to."\t".$s."\n",FILE_APPEND|LOCK_EX); } };
      $r=$book->remind(fn($p)=>[$mailer,'patron@example.test','Vade Test Kliniği'],'https://vetzimo.test',(int)$argv[2]);
      echo 'M'.$r['mails'];
    } else {
      $r=$book->act(json_decode((string)getenv('VZ_ACTOR'),true),(string)getenv('VZ_ACTION'),(object)json_decode((string)getenv('VZ_BODY'),true),(int)$argv[2]);
      echo !empty($r['duplicate'])?'D':'K';
    }
  } catch (Throwable $e) { echo 'E'.$e->getCode(); }
  exit(0);
}
function par(array $jobs,int $t,string $mode='act',array $extra=[]): array {
  $procs=[]; $pipes=[]; $go=sprintf('%.4f',microtime(true)+0.8);
  foreach ($jobs as $i=>$j) $procs[$i]=proc_open([PHP_BINARY,__FILE__,$mode,(string)$t],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,
    array_merge(getenv(),$extra,$mode==='act'?['VZ_ACTOR'=>json_encode($j[0]),'VZ_ACTION'=>$j[1],'VZ_BODY'=>json_encode($j[2])]:[],['VZ_GO'=>$go]));
  $res=[];
  foreach ($procs as $i=>$p) { $res[$i]=trim((string)stream_get_contents($pipes[$i][1])); $err=trim((string)stream_get_contents($pipes[$i][2])); proc_close($p); if ($err!=='') throw new RuntimeException('alt süreç hatası: '.$err); }
  return $res;
}
function fails(callable $f,int $code,string $label): void {
  try { $f(); } catch (RuntimeException $e) { ok($e->getCode()===$code,"$label: beklenen $code, gelen ".$e->getCode().' '.$e->getMessage()); return; }
  throw new RuntimeException("$label: hata bekleniyordu");
}

$db=Database::connect($dsn,'root','');
(new Installer($db,dirname(__DIR__)))->install('Vade Defteri Test','05551000531','vdt@example.test','Vdt-test-secret-5353');
$login=new DealerLogin($db,str_repeat('v',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$l=$login->signIn('05551000531','Vdt-test-secret-5353','192.0.2.53',$now);
$cookies=[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$boss=$identity->actor($cookies,$now); $p=(string)$boss['partner_id'];
$data=$work->read($cookies,$now); $s=$data['state'];
$s->branches=[(object)['id'=>'merkez','name'=>'Merkez','status'=>'Aktif'],(object)['id'=>'kuzey','name'=>'Kuzey','status'=>'Aktif']];
$s->clients[]=(object)['id'=>'c1','branch'=>'merkez','name'=>'Senetli Müşteri','phone'=>'05551000532'];
$s->clients[]=(object)['id'=>'c2','branch'=>'kuzey','name'=>'Çekli Müşteri','phone'=>'05551000533'];
$s->suppliers[]=(object)['id'=>'su1','branch'=>'merkez','name'=>'Deneme Ecza Deposu'];
$item=fn(string $amt)=>json_encode([['name'=>'Hizmet','quantity'=>'1','price'=>$amt,'vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']],JSON_UNESCAPED_UNICODE);
$s->sales[]=(object)['id'=>'sale-1','branch'=>'merkez','date'=>'2026-12-10','client'=>'c1','detail'=>'Ameliyat','amount'=>'3000.00','paid'=>'0.00','method'=>'Nakit','items'=>$item('3000.00'),'createdAt'=>gmdate('c',$now-7200)];
$s->sales[]=(object)['id'=>'sale-2','branch'=>'kuzey','date'=>'2026-12-11','client'=>'c2','detail'=>'Sürü aşısı','amount'=>'1200.00','paid'=>'0.00','method'=>'Nakit','items'=>$item('1200.00'),'createdAt'=>gmdate('c',$now-7200)];
$s->sales[]=(object)['id'=>'sale-3','branch'=>'merkez','date'=>'2026-12-12','client'=>'c1','detail'=>'Peşin','amount'=>'500.00','paid'=>'500.00','method'=>'Nakit','items'=>$item('500.00'),'createdAt'=>gmdate('c',$now-7200)];
$s->purchases[]=(object)['id'=>'pu1','branch'=>'merkez','date'=>'2026-12-01','supplier'=>'su1','invoice'=>'F-1','amount'=>'1000.00','paid'=>'0.00','detail'=>'Aşı'];
$s->purchases[]=(object)['id'=>'pu2','branch'=>'merkez','date'=>'2026-12-02','supplier'=>'su1','invoice'=>'F-1','amount'=>'500.00','paid'=>'0.00','detail'=>'Serum'];
$s->purchases[]=(object)['id'=>'pu3','branch'=>'merkez','date'=>'2026-12-03','supplier'=>'su1','invoice'=>'F-2','amount'=>'800.00','paid'=>'0.00','detail'=>'Mama'];
$repo=new WorkspaceRepository($db);
$cur=$repo->load('partner:'.$p);
ok($repo->save('partner:'.$p,(int)$cur['revision'],$s,$cur['state'])!==null,'başlangıç verisi kaydedilmeli');
$db->prepare("INSERT INTO partner_account(id,code,name,email,active,created_at,updated_at) VALUES ('p-oth','OTH7','Diğer Klinik','oth7@example.test',1,NOW(),NOW())")->execute();

$mk=function(string $id,string $role,string $branch,string $modules='{}',string $partner='') use ($db,$p) {
  $db->prepare("INSERT INTO identity_account(id,kind,identifier,blocked) VALUES (?,'phone',?,0)")->execute(['a-'.$id,'0555'.random_int(1000000,9999999)]);
  $db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,branch_id,name,modules,status) VALUES (?,?,?,?,?,?,?,'active')")->execute([$id,'a-'.$id,$partner?:$p,$role,$branch,'Test '.$id,$modules]);
};
$A=fn(string $id,string $role,string $branch,string $modules='{}',string $partner='')=>['partner_id'=>$partner?:$p,'membership_id'=>$id,'account_id'=>'a-'.$id,'role'=>$role,'branch_id'=>$branch,'name'=>'Test '.$id,'identifier'=>'','modules'=>$modules];
$W='{"expenses":"write","collections":"write","sales":"write"}';
$mk('m-muh','staff','merkez',$W); $mk('m-kuz','staff','kuzey',$W); $mk('m-yok','staff','merkez'); $mk('m-sat','staff','merkez','{"sales":"write"}'); $mk('m-od','dealer','','{}','p-oth');
$muh=$A('m-muh','staff','merkez',$W); $kuz=$A('m-kuz','staff','kuzey',$W); $yok=$A('m-yok','staff','merkez'); $sat=$A('m-sat','staff','merkez','{"sales":"write"}'); $oth=$A('m-od','dealer','','{}','p-oth');
$book=new DueBook($db);
$state=fn()=>$repo->load('partner:'.$p)['state'];
$due=function(string $id) use ($db): array { $q=$db->prepare('SELECT * FROM clinic_due WHERE id=?'); $q->execute([$id]); return $q->fetch(PDO::FETCH_ASSOC) ?: []; };
$sum=fn(array $rows,string $f,string $v)=>array_sum(array_map(fn($r)=>(int)round((float)$r->amount*100),array_filter($rows,fn($r)=>($r->$f??'')===$v)));

// 1) Alıştan fatura: iki alış satırı tek fatura, tutar/ödenen/vade
$r=$book->act($boss,'payable',(object)['purchases'=>['pu1','pu2'],'dueDate'=>'2026-12-15','dueTime'=>'10:00','note'=>'30 gün vadeli'],$now);
$F1=$r['id']; $f=$due($F1);
ok($f['amount_cents']==150000 && $f['paid_cents']==0 && $f['doc_no']==='F-1' && $f['party_name']==='Deneme Ecza Deposu' && $f['doc_date']==='2026-12-01' && $f['branch_id']==='merkez','alış faturası: '.json_encode($f,JSON_UNESCAPED_UNICODE));
ok(json_decode($f['refs'],true)==['pu1','pu2'] || json_decode($f['refs'],true)==['pu2','pu1'],'fatura alışlara bağlı');
ok((int)$f['remind_at']===(new DateTimeImmutable('2026-12-14 10:00:00',$tz))->getTimestamp(),'hatırlatma vadeden 24 saat önce');
fails(fn()=>$book->act($boss,'payable',(object)['purchases'=>['pu1'],'dueDate'=>'2026-12-20'],$now),409,'aynı fatura ikinci kez');
fails(fn()=>$book->act($boss,'payable',(object)['purchases'=>['pu1','pu3'],'dueDate'=>'2026-12-20'],$now),422,'farklı faturalar karışamaz');
fails(fn()=>$book->act($boss,'payable',(object)['purchases'=>['pu3'],'dueDate'=>'2026-11-20'],$now),422,'vade fatura tarihinden önce');
fails(fn()=>$book->act($boss,'payable',(object)['purchases'=>['yok-boyle'],'dueDate'=>'2026-12-20'],$now),422,'olmayan alış');
fails(fn()=>$book->act($yok,'payable',(object)['purchases'=>['pu3'],'dueDate'=>'2026-12-20'],$now),403,'yetkisiz personel fatura açamaz');
fails(fn()=>$book->act($kuz,'payable',(object)['purchases'=>['pu3'],'dueDate'=>'2026-12-20'],$now),403,'başka şubenin faturası');

// 2) Elle fatura: Türkçe tutar, şube zorunlu (çok şube), aynı numara ikinci kez açılamaz
fails(fn()=>$book->act($boss,'payable',(object)['supplierName'=>'Elle Firma','invoiceNo'=>'E-9','invoiceDate'=>'2026-12-01','total'=>'2.400,00','dueDate'=>'2026-12-20'],$now),422,'bayi yöneticisi şube seçmeli');
$r=$book->act($boss,'payable',(object)['supplierName'=>'Elle Firma','invoiceNo'=>'E-9','invoiceDate'=>'2026-12-01','total'=>'2.400,00','dueDate'=>'2026-12-20','branch'=>'merkez'],$now);
$F2=$r['id']; $f=$due($F2);
ok($f['amount_cents']==240000 && $f['due_time']==='09:00' && $f['refs']==='[]' && $f['site_id']==='merkez','elle fatura: '.json_encode($f,JSON_UNESCAPED_UNICODE));
fails(fn()=>$book->act($muh,'payable',(object)['supplierName'=>'Elle Firma','invoiceNo'=>'E-9','invoiceDate'=>'2026-12-01','total'=>'10','dueDate'=>'2026-12-20'],$now),409,'aynı elle fatura');
fails(fn()=>$book->act($muh,'payable',(object)['supplierName'=>'X','invoiceNo'=>'E-10','invoiceDate'=>'2026-12-01','total'=>'10','dueDate'=>'2026-12-20','dueTime'=>'25:00'],$now),422,'saat biçimi');
$rid=bin2hex(random_bytes(16));
$a1=$book->act($muh,'payable',(object)['supplierName'=>'Personel Firma','invoiceNo'=>'P-1','invoiceDate'=>'2026-12-05','total'=>'300','dueDate'=>'2026-12-25','requestId'=>$rid],$now);
$a2=$book->act($muh,'payable',(object)['supplierName'=>'Personel Firma','invoiceNo'=>'P-1','invoiceDate'=>'2026-12-05','total'=>'300','dueDate'=>'2026-12-25','requestId'=>$rid],$now);
ok(!empty($a2['duplicate']) && $a2['ids']===[$a1['id']],'aynı istek kimliği ikinci kayıt açmaz');
ok($due($a1['id'])['branch_id']==='merkez','personelin faturası kendi şubesine');

// 3) Bağlı faturaya ödeme: eskiden yeniye dağıtım, saat, mali defter
$r=$book->act($boss,'pay',(object)['id'=>$F1,'amount'=>'1.100,00','method'=>'Havale','date'=>'2026-12-14','time'=>'10:45'],$now);
ok($r['paid']===110000 && $r['status']==='open','kısmi ödeme');
$pays=array_values(array_filter($state()->payments??[],fn($x)=>($x->dueItem??'')===$F1));
ok(count($pays)===2 && $sum($pays,'purchase','pu1')===100000 && $sum($pays,'purchase','pu2')===10000,'ödeme alışlara eskiden yeniye dağıtılmalı: '.json_encode($pays,JSON_UNESCAPED_UNICODE));
ok($pays[0]->time==='10:45' && $pays[0]->method==='Havale' && $pays[0]->branch==='merkez' && str_contains($pays[0]->notes,'F-1'),'ödeme satırı alanları');
$fe=$db->prepare("SELECT COALESCE(SUM(amount_cents),0) FROM finance_entry WHERE partner_id=? AND source_type='payments'"); $fe->execute([$p]); ok((int)$fe->fetchColumn()===-110000,'mali defter eksi tutar');
fails(fn()=>$book->act($boss,'pay',(object)['id'=>$F1,'amount'=>'500'],$now),422,'kalan bakiyeyi aşan ödeme');
fails(fn()=>$book->act($boss,'pay',(object)['id'=>$F1,'amount'=>'10','date'=>'2026-12-20'],$now),422,'ileri tarihli ödeme');
fails(fn()=>$book->act($boss,'pay',(object)['id'=>$F1,'amount'=>'10','method'=>'Bitcoin'],$now),422,'yöntem');
fails(fn()=>$book->act($kuz,'pay',(object)['id'=>$F1,'amount'=>'10'],$now),403,'başka şubenin faturasına ödeme');
fails(fn()=>$book->act($oth,'pay',(object)['id'=>$F1,'amount'=>'10'],$now),404,'başka bayi göremez');

// 4) PARALEL: kalan 400 TL'ye 6 süreç 100'er TL öder → tam 4 başarılı; aynı istek kimliğiyle 4 tekrar → tek satır
$res=par(array_map(fn($i)=>[$boss,'pay',['id'=>$F1,'amount'=>'100','method'=>'Nakit']],range(1,6)),$now);
ok(count(array_filter($res,fn($x)=>$x==='K'))===4 && count(array_filter($res,fn($x)=>$x==='E409'||$x==='E422'))===2,'6 paralel ödeme: 4 başarılı, 2 ret: '.implode(',',$res));
$f=$due($F1); ok($f['paid_cents']==150000 && $f['status']==='paid','fatura kapanmalı');
$pays=array_values(array_filter($state()->payments??[],fn($x)=>($x->dueItem??'')===$F1));
ok($sum($pays,'purchase','pu1')===100000 && $sum($pays,'purchase','pu2')===50000,'alışlar fazla ödenmemeli');
$rid=bin2hex(random_bytes(16));
$res=par(array_map(fn($i)=>[$boss,'pay',['id'=>$F2,'amount'=>'200','requestId'=>$rid,'date'=>'2026-12-14']],range(1,4)),$now);
ok(count(array_filter($res,fn($x)=>$x==='K'))===1 && count(array_filter($res,fn($x)=>$x==='D'))===3,'aynı istek kimliği tek kayıt: '.implode(',',$res));
$exp=array_values(array_filter($state()->expenses??[],fn($x)=>($x->dueItem??'')===$F2));
ok(count($exp)===1 && $exp[0]->amount==='200.00' && $exp[0]->type==='Gider' && $exp[0]->category===DueBook::EXPENSE_CATEGORY && $exp[0]->group==='Klinik işletme' && $exp[0]->vendor==='Elle Firma' && $exp[0]->docNo==='E-9','elle fatura ödemesi gider satırı: '.json_encode($exp,JSON_UNESCAPED_UNICODE));
$book->act($boss,'pay',(object)['id'=>$F2,'method'=>'Çek'],$now);
$f=$due($F2); ok($f['status']==='paid' && $f['paid_cents']==240000,'boş tutar = kalanın tamamı');
$exp=array_values(array_filter($state()->expenses??[],fn($x)=>($x->dueItem??'')===$F2));
ok(count($exp)===2 && $exp[1]->method==='Diğer','Çek yöntemi giderde Diğer olarak yazılır');
fails(fn()=>$book->act($boss,'pay',(object)['id'=>$F2,'amount'=>'1'],$now),409,'kapanan faturaya ödeme');

// 5) Eşitleme: fatura Alışlar ekranından ödenirse vade kaydı kapanır
$F3=$book->act($boss,'payable',(object)['purchases'=>['pu3'],'dueDate'=>'2026-12-31'],$now)['id'];
$cur=$repo->load('partner:'.$p); $st=$cur['state']; $orig=unserialize(serialize($st));
$st->payments[]=(object)['id'=>'pay-ext','branch'=>'merkez','purchase'=>'pu3','date'=>'2026-12-14','amount'=>'800.00','method'=>'Nakit'];
ok($repo->save('partner:'.$p,(int)$cur['revision'],$st,$orig)!==null,'dış ödeme kaydı');
$ov=$book->overview($boss,['side'=>'payable'],$now);
$x=array_values(array_filter($ov['items'],fn($i)=>$i['id']===$F3))[0];
ok($x['status']==='paid' && $x['open']===0 && str_contains(end($x['history'])['text'],'Alışlar'),'dış ödeme eşitlenmeli: '.json_encode($x,JSON_UNESCAPED_UNICODE));
ok($ov['canWrite']===true && count($ov['branches'])===2 && in_array('Çek',$ov['methods'],true),'liste meta');
fails(fn()=>$book->overview($yok,['side'=>'payable'],$now),403,'yetkisiz personel faturaları göremez');
$ovk=$book->overview($kuz,['side'=>'payable'],$now);
ok(!array_filter($ovk['items'],fn($i)=>$i['branch']==='merkez'),'kuzey personeli merkez faturalarını görmez');

// 6) Alacak planı: 3 taksit senet, ay sonu taşmaz, son taksit kalanı alır
fails(fn()=>$book->act($yok,'receivable',(object)['sale'=>'sale-1','kind'=>'Senet','dueDate'=>'2027-01-31'],$now),403,'yetkisiz personel plan açamaz');
fails(fn()=>$book->act($muh,'receivable',(object)['sale'=>'sale-1','kind'=>'Uydurma','dueDate'=>'2027-01-31'],$now),422,'tür');
fails(fn()=>$book->act($muh,'receivable',(object)['sale'=>'sale-1','kind'=>'Çek','dueDate'=>'2027-01-31'],$now),422,'çekte banka zorunlu');
fails(fn()=>$book->act($muh,'receivable',(object)['sale'=>'sale-1','kind'=>'Senet','dueDate'=>'2026-12-01'],$now),422,'vade satıştan önce');
fails(fn()=>$book->act($muh,'receivable',(object)['sale'=>'sale-3','kind'=>'Senet','dueDate'=>'2027-01-31'],$now),422,'ödenmiş satış');
fails(fn()=>$book->act($muh,'receivable',(object)['sale'=>'sale-2','kind'=>'Senet','dueDate'=>'2027-01-31'],$now),403,'başka şubenin satışı');
fails(fn()=>$book->act($muh,'receivable',(object)['sale'=>'sale-1','kind'=>'Senet','dueDate'=>'2027-01-31','amount'=>'3000,01'],$now),422,'plan bakiyeyi aşamaz');
$r=$book->act($sat,'receivable',(object)['sale'=>'sale-1','kind'=>'Senet','count'=>3,'every'=>1,'dueDate'=>'2027-01-31','dueTime'=>'14:30','docNo'=>'S-7','drawer'=>'Senetli Müşteri','amount'=>'1.000,00'],$now);
ok(count($r['ids'])===3,'satış yetkili personel plan açabilir');
$inst=array_map($due,$r['ids']);
ok(array_column($inst,'due_date')===['2027-01-31','2027-02-28','2027-03-31'],'ay sonu taşmamalı: '.implode(',',array_column($inst,'due_date')));
ok(array_map('intval',array_column($inst,'amount_cents'))===[33333,33333,33334] && array_column($inst,'doc_no')===['S-7-1','S-7-2','S-7-3'],'taksit tutarları/numaraları');
ok($inst[0]['party_name']==='Senetli Müşteri' && $inst[0]['seq_total']==3 && $inst[0]['branch_id']==='merkez','alacak alanları');
$S1=$r['ids'][0];
// kalan 2000 TL: ileri tarihli ödeme (boş tutar = planlanmamış bakiyenin tamamı), sonra plan dolu
$r=$book->act($muh,'receivable',(object)['sale'=>'sale-1','kind'=>'İleri tarihli ödeme','dueDate'=>'2026-12-15'],$now);
$I1=$r['id']; ok($due($I1)['amount_cents']==200000,'planlanmamış kalan bakiye');
fails(fn()=>$book->act($muh,'receivable',(object)['sale'=>'sale-1','kind'=>'Açık hesap','dueDate'=>'2027-01-31'],$now),422,'bakiyenin tamamı planlıyken yeni plan');

// 7) PARALEL: 1200 TL'lik satışa 5 süreç 500'er TL plan açar → en çok 2 başarılı
$res=par(array_map(fn($i)=>[$kuz,'receivable',['sale'=>'sale-2','kind'=>'Çek','bank'=>'Örnek Bankası Kuzey','docNo'=>'CK-'.$i,'dueDate'=>'2027-01-10','amount'=>'500']],range(1,5)),$now);
ok(count(array_filter($res,fn($x)=>$x==='K'))===2,'paralel plan bakiyeyi aşmamalı: '.implode(',',$res));
$q=$db->prepare("SELECT SUM(amount_cents),COUNT(*) FROM clinic_due WHERE partner_id=? AND sale_id='sale-2' AND status='open'"); $q->execute([$p]); [$tot,$cnt]=$q->fetch(PDO::FETCH_NUM);
ok((int)$tot===100000 && (int)$cnt===2,'sale-2 planı 1000 TL');

// 8) Tahsilat: saatli tahsilat satırı, satış bakiyesi düşer, şube kapsamı
fails(fn()=>$book->act($yok,'collect',(object)['id'=>$S1],$now),403,'tahsilat yetkisi olmayan personel');
fails(fn()=>$book->act($kuz,'collect',(object)['id'=>$S1],$now),403,'başka şube tahsil edemez');
$r=$book->act($muh,'collect',(object)['id'=>$S1,'method'=>'Kart','time'=>'16:05'],$now);
ok($r['status']==='paid','ilk taksit tahsil edildi');
$col=array_values(array_filter($state()->collections??[],fn($x)=>($x->dueItem??'')===$S1));
ok(count($col)===1 && $col[0]->sale==='sale-1' && $col[0]->amount==='333.33' && $col[0]->time==='16:05' && $col[0]->method==='Kart' && str_contains($col[0]->notes,'Senet S-7-1 (1/3)'),'tahsilat satırı: '.json_encode($col,JSON_UNESCAPED_UNICODE));
$fe=$db->prepare("SELECT COALESCE(SUM(amount_cents),0) FROM finance_entry WHERE partner_id=? AND source_type='collections'"); $fe->execute([$p]); ok((int)$fe->fetchColumn()===33333,'mali defter artı tutar');
$au=$db->prepare("SELECT COUNT(*) FROM clinic_audit WHERE partner_id=? AND action IN ('due.paid','due.collected')"); $au->execute([$p]); ok((int)$au->fetchColumn()>=6,'denetim izi');
// varsayılan saat: boşsa sunucu saati (İstanbul)
$book->act($muh,'collect',(object)['id'=>$inst[1]['id'],'amount'=>'100'],$now);
$col=array_values(array_filter($state()->collections??[],fn($x)=>($x->dueItem??'')===$inst[1]['id']));
ok($col[0]->time==='11:00','boş saat = şimdiki saat');

// 9) Satış ekranından tahsilat → en erken vadeli alacaktan düşer
$cur=$repo->load('partner:'.$p); $st=$cur['state']; $orig=unserialize(serialize($st));
$st->collections[]=(object)['id'=>'col-ext','branch'=>'merkez','sale'=>'sale-1','date'=>'2026-12-14','time'=>'12:00','amount'=>'250.00','method'=>'Nakit'];
ok($repo->save('partner:'.$p,(int)$cur['revision'],$st,$orig)!==null,'dış tahsilat kaydı');
$ov=$book->overview($muh,['side'=>'receivable'],$now);
$byId=array_column($ov['items'],null,'id');
// açık: I1 200000 (vade 15.12), S2 33333-10000, S3 33334; satış açık bakiyesi = 300000-33333-10000-25000 = 231667; plan açık = 200000+23333+33334 = 256667 → 25000 fazla en erken vadeden (I1) düşer
ok($byId[$I1]['paid']===25000 && $byId[$I1]['status']==='open' && str_contains(end($byId[$I1]['history'])['text'],'Satış ekranından'),'satış ekranı tahsilatı eşitlenmeli: '.json_encode($byId[$I1],JSON_UNESCAPED_UNICODE));
ok(!array_filter($ov['items'],fn($i)=>$i['branch']==='kuzey'),'merkez personeli kuzey alacaklarını görmez');

// 10) Durumlar: karşılıksız / iptal / yeniden aç; erteleme
$C=$db->query("SELECT id FROM clinic_due WHERE sale_id='sale-2' AND status='open' ORDER BY doc_no LIMIT 1")->fetchColumn();
fails(fn()=>$book->act($muh,'status',(object)['side'=>'receivable','id'=>$I1,'status'=>'bounced'],$now),422,'açık hesap / ileri tarih karşılıksız olamaz');
$book->act($kuz,'status',(object)['side'=>'receivable','id'=>$C,'status'=>'bounced','note'=>'Bankadan iade'],$now);
ok($due($C)['status']==='bounced','çek karşılıksız');
fails(fn()=>$book->act($kuz,'collect',(object)['id'=>$C],$now),409,'karşılıksız kayda tahsilat');
$book->act($kuz,'status',(object)['side'=>'receivable','id'=>$C,'status'=>'open'],$now);
ok($due($C)['status']==='open','yeniden açıldı');
$book->act($muh,'update',(object)['side'=>'receivable','id'=>$I1,'dueDate'=>'2026-12-28','dueTime'=>'11:30','note'=>'Müşteri istedi'],$now);
$x=$due($I1); ok($x['due_date']==='2026-12-28' && (int)$x['remind_at']===(new DateTimeImmutable('2026-12-27 11:30:00',$tz))->getTimestamp() && $x['note']==='Müşteri istedi','erteleme');
fails(fn()=>$book->act($muh,'update',(object)['side'=>'receivable','id'=>$I1,'dueDate'=>'2026-11-01'],$now),422,'erteleme belge tarihinden önce olamaz');

// 11) Zil bildirimi: 24 saat kala ve vadesi geçince
$F4=$book->act($boss,'payable',(object)['supplierName'=>'Yarın Firma','invoiceNo'=>'Y-1','invoiceDate'=>'2026-12-10','total'=>'750','dueDate'=>'2026-12-15','dueTime'=>'09:00','branch'=>'merkez'],$now)['id'];
$F5=$book->act($boss,'payable',(object)['supplierName'=>'Geçmiş Firma','invoiceNo'=>'G-1','invoiceDate'=>'2026-12-01','total'=>'90','dueDate'=>'2026-12-13','branch'=>'kuzey'],$now)['id'];
$al=array_column($book->alerts($boss,$now),null,'key');
ok(isset($al["due:$F4:soon"]) && $al["due:$F4:soon"]['href']==="#giderler/fatura/$F4" && $al["due:$F4:soon"]['title']==='Fatura vadesi doluyor','yaklaşan fatura zilde: '.json_encode(array_keys($al)));
ok(isset($al["due:$F5:late"]) && $al["due:$F5:late"]['tone']==='danger','geçmiş fatura zilde');
ok(!array_filter(array_keys($al),fn($k)=>str_contains($k,$F1)),'kapanan fatura zilde yok');
$alk=array_column($book->alerts($kuz,$now),null,'key');
ok(isset($alk["due:$F5:late"]) && !isset($alk["due:$F4:soon"]),'kuzey yalnız kendi şubesini görür');
ok($book->alerts($yok,$now)===[],'yetkisiz personel bildirim almaz');
$alc=array_column((new ClinicAlerts($db))->list($boss,$now)['items'],null,'key');
ok(isset($alc["due:$F4:soon"]),'ClinicAlerts listesinde vade bildirimi');

// 12) E-posta görevi: 4 paralel görev → kayıt başına tek e-posta (atomik sahiplenme), alıcı başına tek e-posta
$db->exec("INSERT INTO clinic_contact(membership_id,email,pending_email,expires) VALUES ('m-kuz','kuzey@example.test','',0)");
$log=sys_get_temp_dir().'/due-mail-'.getmypid().'.log'; @unlink($log);
$res=par(range(1,4),$now,'remind',['VZ_LOG'=>$log]);
$lines=array_filter(explode("\n",(string)@file_get_contents($log)));
$to=array_map(fn($l)=>explode("\t",$l)[0],$lines);
ok(count(array_filter($to,fn($t)=>$t==='patron@example.test'))===1,'patrona tek e-posta: '.implode(' | ',$lines).' / '.implode(',',$res));
ok(count(array_filter($to,fn($t)=>$t==='kuzey@example.test'))===1,'yetkili kuzey personeline tek e-posta');
$q=$db->prepare("SELECT COUNT(*) FROM clinic_due WHERE partner_id=? AND id IN (?,?) AND notified_at>0"); $q->execute([$p,$F4,$F5]); ok((int)$q->fetchColumn()===2,'gönderilenler işaretli');
ok((int)$due($F5)['overdue_notified_at']>0,'geçmiş vade aşaması işaretli');
$again=$book->remind(fn($x)=>[null,'',''],'https://vetzimo.test',$now);
ok($again['items']===0,'ikinci çalışmada tekrar yok');
[$s0,$b0]=$book->compose('Klinik',"https://vetzimo.test",[$due($F4)+['late'=>false],$due($F5)+['late'=>true]],$now);
ok(str_contains($s0,'ödenecek 840,00 ₺') && str_contains($b0,"https://vetzimo.test/clinic#giderler/fatura/$F4") && str_contains($b0,'Vadesi geçen tedarikçi faturaları'),'e-posta içeriği');
// erteleme sonrası yeniden hatırlatılır
$book->act($boss,'update',(object)['side'=>'payable','id'=>$F4,'dueDate'=>'2026-12-15','dueTime'=>'08:00'],$now);
ok((int)$due($F4)['notified_at']===0,'vade değişince bildirim yeniden kurulur');
// e-posta kapalı: işaretlenir ama gönderilmez
$db->prepare("INSERT INTO clinic_mail_pref(partner_id,prefs) VALUES (?,?) ON DUPLICATE KEY UPDATE prefs=VALUES(prefs)")->execute([$p,json_encode(['cats'=>['dueDates'=>'off']])]);
$cnt=count($lines); par([1],$now,'remind',['VZ_LOG'=>$log]);
ok(count(array_filter(explode("\n",(string)@file_get_contents($log))))===$cnt && (int)$due($F4)['notified_at']>0,'kapalı kategoride e-posta yok');
@unlink($log);

// 13) Silinen satış: alacak iptal olur; başka bayi kendi listesinde hiçbir şey görmez
ok($book->overview($oth,['side'=>'receivable'],$now)['items']===[] && $book->overview($oth,['side'=>'payable'],$now)['items']===[],'bayi izolasyonu');
fails(fn()=>$book->act($oth,'collect',(object)['id'=>$S1],$now),404,'başka bayi tahsil edemez');
fails(fn()=>$book->act($boss,'zorla',(object)[],$now),404,'bilinmeyen işlem');
fails(fn()=>$book->overview(['role'=>'customer','partner_id'=>$p,'account_id'=>'x'],[],$now),403,'hasta sahibi');

// 14) Kaynak denetimi
$root=dirname(__DIR__);
$idx=file_get_contents($root.'/public/index.php');
ok(str_contains($idx,"'DueBook'") && str_contains($idx,'/api/due-book'),'rota ve sınıf yüklemesi');
ok(str_contains(file_get_contents($root.'/src/ClinicAlerts.php'),'DueBook'),'zil kaynağı');
ok(str_contains(file_get_contents($root.'/src/CronGuard.php'),"'due-reminders'") && is_file($root.'/bin/due-reminders.php'),'zamanlanmış görev');
ok(str_contains(file_get_contents($root.'/src/ClinicMailPrefs.php'),"'dueDates'"),'e-posta kategorisi');
ok((bool)glob($root.'/database/migrations/*-due-book.sql'),'göç dosyası');
$acc=file_get_contents($root.'/public/accounting.js');
foreach (['/api/due-book','alacaklar','vadesi-yaklasanlar','Tedarikçi faturaları'] as $k) ok(str_contains($acc,$k),"accounting.js: $k");
$app=file_get_contents($root.'/public/app.js');
foreach (['"alacaklar"','vzDuePlanUI','vzDuePlanSend'] as $k) ok(str_contains($app,$k),"app.js: $k");
foreach (['en','de','es','fr','it','nl','pt','id','ru','zh','ja','ko','fa'] as $lang) { $j=json_decode(file_get_contents($root."/public/ui-copy/$lang.json"),true); foreach (['Alacaklar','Vadesi yaklaşanlar','Tedarikçi faturaları','Ödeme planı','Satışlar ve tahsilat','Saat'] as $k) ok(isset($j[$k]) && $j[$k]!=='',"çeviri eksik: $lang $k"); }
$nob=$boss; $nob['role']='staff'; $nob['branch_id']=''; ok($book->alerts($nob,$now)===[],'şubesi belirsiz personelde zil listesi bozulmaz');
echo "due-book: tamam\n";
