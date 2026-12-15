<?php
declare(strict_types=1);
// Şube değişimi sonrası personel hesapları (CC4): personel ya da şube yöneticisi başka şubeye geçirildiğinde satışları, kârı,
// tahsil bekleyenleri, Prim/Ekip sıralaması ve Patron ekranı personel bölümü ANINDA yeni şubede görünür, eski şubenin personel
// listesinden çıkar. CF1: kişinin satış cirosu, kârı ve tahsilatı (kasa girişi) da yeni şubeye geçer; sonradan alınan tahsilat
// satışın yeni şubesine yazılır; tüm şubeler toplamı ve stok değişmez. İki şubeli kişide kendi şubelerinin satışı yerinde kalır.
// 6 eşzamanlı süreç (3 rapor okuyucu, 2 taşıyıcı, 1 satıcı): her raporda kişi ya tam toplamıyla görünür ya hiç; Merkez cirosu
// yalnız iki geçerli değerden birini alır (Buse orada ya da değil), asla ara değer olmaz.
use VetNet\Cpanel\{Database,Installer,DealerLogin,SessionRepository,DealerWorkspace,ClinicApi,IdentityApi,BusinessReport,StaffProfiles};
require __DIR__.'/bootstrap.php';
function ok(bool $v,string $m): void { if(!$v) throw new RuntimeException($m); }
$dsn=getenv('VETNET_TEST_DSN'); $db=Database::connect($dsn,'root','');
$now=time(); $login=new DealerLogin($db,str_repeat('m',32)); $identity=new IdentityApi($db); $work=new DealerWorkspace($db); $api=new ClinicApi($work);
$cookies=static fn(array $l)=>[SessionRepository::SESSION_COOKIE=>$l['token'],SessionRepository::DEVICE_COOKIE=>$l['device']];
$today=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('Y-m-d');
$first=substr($today,0,8).'01';
$sale=static fn(string $id,string $branch,string $who,string $paid='100')=>(object)['id'=>$id,'branch'=>$branch,'site'=>$branch,'client'=>'c-'.$branch,'date'=>$today,'amount'=>'100','paid'=>$paid,'detail'=>'Muayene','method'=>'Nakit','clinician'=>$who,
    'items'=>json_encode([['name'=>'Muayene','quantity'=>'1','price'=>'100','vat'=>'0','taxMode'=>'KDV Dahil','stock'=>'Hayır']]),'stockAllocations'=>'[]'];
$save=static function(array $c,callable $edit) use($work,$api,$identity,$now) {
    for ($try=0;$try<60;$try++) {
        $d=$work->read($c,$now); $st=$d['state']; $edit($st);
        try { $api->save($c,$identity->actor($c,$now)['membership_id'],$now,(object)['revision'=>$d['revision'],'state'=>$st]); return 'ok'; }
        catch (RuntimeException $e) { if ($e->getCode()!==409) return 'E'.$e->getCode().' '.$e->getMessage(); usleep(mt_rand(5000,30000)); }
    }
    return 'E409';
};
$staffOf=static function(array $rep): array { $o=[]; foreach($rep['staff']??[] as $s) $o[$s['name']]=$s; return $o; };

if (($argv[1] ?? '')==='child') {
    [$mode,$k]=[$argv[2],(int)$argv[3]];
    $dealer=$cookies($login->signIn('05551000750','Tasima-test-secret-42','192.0.2.'.(70+$k),$now));
    $actor=$identity->actor($dealer,$now); $scope=$actor['membership_id'];
    $rep=new BusinessReport($db); $err=[];
    $busesId=$argv[4] ?? '';
    for ($i=0;$i<8;$i++) {
        try {
            if ($mode==='read') {
                foreach (['merkez','sube2'] as $b) {
                    $r=$rep->build($actor,$first,$today,$b);
                    if ($b==='merkez' && !in_array((int)($r['kpi']['revenue'] ?? -1),[0,40000],true)) $err[]="merkez cirosu ara değerde: ".($r['kpi']['revenue'] ?? '?');
                    $s=$staffOf($r);
                    if (isset($s['Buse Test']) && (int)$s['Buse Test']['revenue']!==40000) $err[]="$b: Buse kısmi toplamla göründü: ".$s['Buse Test']['revenue'];
                }
            } elseif ($mode==='move') {
                $identity->manage($actor,$scope,'edit',(object)['membershipId'=>$busesId,'name'=>'Buse Test','branchId'=>($i+$k)%2?'sube2':'merkez'],$now);
            } else {
                $res=$save($dealer,function($st) use($sale,$k,$i){ $st->sales[]=$sale("z$k-$i",'sube2','Zeynep Test'); });
                if ($res!=='ok') $err[]='satış: '.$res;
            }
        } catch (RuntimeException $e) { if (!in_array($e->getCode(),[409,423],true)) $err[]=$mode.': '.$e->getCode().' '.$e->getMessage(); }
        catch (\PDOException $e) { if (!in_array((int)($e->errorInfo[1]??0),[1213,1205],true)) $err[]=$mode.': PDO '.$e->getMessage(); }
    }
    echo json_encode($err); exit(0);
}

(new Installer($db,dirname(__DIR__)))->install('Şube Taşıma Test','05551000750','tasima@example.test','Tasima-test-secret-42');
$dealer=$cookies($login->signIn('05551000750','Tasima-test-secret-42','192.0.2.60',$now));
$actor=$identity->actor($dealer,$now); $scope=$actor['membership_id']; $partner=$actor['partner_id'];
ok($save($dealer,function($st){
    $st->branches[]=(object)['id'=>'sube2','name'=>'Emek Şube','city'=>'Ankara','status'=>'Aktif'];
    $st->clients[]=(object)['id'=>'c-merkez','branch'=>'merkez','name'=>'Ayşe Kaya','phone'=>'05321112233'];
})==='ok','Şube eklenemedi');
ok($save($dealer,function($st){ $st->clients[]=(object)['id'=>'c-sube2','branch'=>'sube2','name'=>'Mehmet Er','phone'=>'05321112244']; })==='ok','Müşteri eklenemedi');
$mods=(object)['sales'=>'write','collections'=>'write','clients'=>'write','patients'=>'write'];
$invite=function(string $phone,string $name,string $role,string $branch) use($identity,$actor,$scope,$mods,$now,$db,$partner) {
    $identity->invite($actor,$scope,(object)['phone'=>$phone,'name'=>$name,'role'=>$role,'branchId'=>$branch,'method'=>'staff-password','password'=>'Personel-secret-77','modules'=>$mods],$now);
    $q=$db->prepare("SELECT m.id FROM identity_membership m JOIN identity_account a ON a.id=m.account_id WHERE a.identifier=? AND m.partner_id=? AND m.branch_id=?");
    $q->execute(['+90'.substr($phone,1),$partner,$branch]); return (string)$q->fetchColumn();
};
$buse=$invite('05551000751','Buse Test','staff','merkez');
$kerem=$invite('05551000752','Kerem Yönetici','branch','merkez');
$invite('05551000753','Zeynep Test','staff','sube2');
ok($buse!=='' && $kerem!=='','Üyelikler oluşmadı');
// Satışlar: Buse 3 tahsil + 1 tahsil bekleyen (Merkez), Kerem 2 (Merkez), Zeynep 1 (Emek)
ok($save($dealer,function($st) use($sale){
    foreach ([1,2,3] as $i) $st->sales[]=$sale("b$i",'merkez','Buse Test');
    $st->sales[]=$sale('b4','merkez','Buse Test','0');
    foreach ([1,2] as $i) $st->sales[]=$sale("k$i",'merkez','Kerem Yönetici');
    $st->sales[]=$sale('z0','sube2','Zeynep Test');
})==='ok','Satışlar kaydedilemedi');
$rep=new BusinessReport($db);
$m=$rep->build($actor,$first,$today,'merkez'); $e=$rep->build($actor,$first,$today,'sube2');
$sm=$staffOf($m); $se=$staffOf($e);
ok(isset($sm['Buse Test'],$sm['Kerem Yönetici']) && !isset($se['Buse Test']),'Başlangıçta personel yanlış şubede: '.json_encode(array_keys($sm)).' / '.json_encode(array_keys($se)));
ok((int)$sm['Buse Test']['revenue']===30000 && (int)$sm['Buse Test']['count']===3,'Buse toplamı yanlış: '.json_encode($sm['Buse Test']));
$mRev=(int)$m['kpi']['revenue']; $eRev=(int)$e['kpi']['revenue'];
ok($mRev===50000 && $eRev===10000,"Şube cirosu yanlış: $mRev / $eRev");

$aRev=(int)$rep->build($actor,$first,$today,null)['kpi']['revenue'];
ok($aRev===60000,"Tüm şubeler cirosu yanlış: $aRev");
$mStock=$rep->build($actor,$first,$today,'merkez')['stock']['value'] ?? null;
// 1) Personel şubesi değişir → personel listesi, tahsil bekleyen, Prim sıralaması VE ciro/kasa anında Emek Şube'de
$identity->manage($actor,$scope,'edit',(object)['membershipId'=>$buse,'name'=>'Buse Test','branchId'=>'sube2'],$now);
$m=$rep->build($actor,$first,$today,'merkez'); $e=$rep->build($actor,$first,$today,'sube2');
$sm=$staffOf($m); $se=$staffOf($e);
ok(!isset($sm['Buse Test']),'Taşınan personel eski şubenin listesinde kaldı');
ok(isset($se['Buse Test']) && (int)$se['Buse Test']['revenue']===30000 && (int)$se['Buse Test']['count']===3,'Taşınan personel yeni şubede tam toplamla görünmedi: '.json_encode($se['Buse Test'] ?? null));
ok(isset($e['staffPending']['Buse Test']) && !isset($m['staffPending']['Buse Test']),'Tahsil bekleyen satış yeni şubeye geçmedi');
ok((int)$m['kpi']['revenue']===$mRev-30000 && (int)$e['kpi']['revenue']===$eRev+30000,'Ciro yeni şubeye geçmedi: '.$m['kpi']['revenue'].' / '.$e['kpi']['revenue']);
ok((int)$m['kpi']['cashIn']===$mRev-30000 && (int)$e['kpi']['cashIn']===$eRev+30000,'Kasa girişi yeni şubeye geçmedi: '.$m['kpi']['cashIn'].' / '.$e['kpi']['cashIn']);
ok(($m['stock']['value'] ?? null)===$mStock,'Stok değeri değişti (stok fiziksel şubede kalmalı)');
$all=$rep->build($actor,$first,$today,null);
ok((int)$all['kpi']['revenue']===$aRev,'Tüm şubeler toplamı değişti');
$bk=[]; foreach (($all['branchBreakdown'] ?? []) as $r0) $bk[$r0['id'] ?? '']=(int)($r0['revenue'] ?? -1);
ok(($bk['merkez'] ?? -1)===20000 && ($bk['sube2'] ?? -1)===40000,'Şube kırılımı yeni şubeyi göstermedi: '.json_encode($bk));
$ls=$rep->sales($actor,$first,$today,'sube2',1,50); $ids=array_column($ls['rows'],'id'); sort($ids);
ok($ids===['b1','b2','b3','b4','z0'],'Satış listesi ciroyla aynı şubeyi göstermedi: '.json_encode($ids));
ok(count($rep->sales($actor,$first,$today,'merkez',1,50)['rows'])===2,'Eski şubenin satış listesinde taşınan satış kaldı');
// Sonradan alınan tahsilat (Merkez'de kayıtlı) satışın yeni şubesinin kasasına yazılır
ok($save($dealer,function($st) use($today){ $st->collections[]=(object)['id'=>'col-b4','branch'=>'merkez','site'=>'merkez','sale'=>'b4','client'=>'c-merkez','date'=>$today,'amount'=>'100','method'=>'Nakit']; })==='ok','Tahsilat kaydedilemedi');
$m=$rep->build($actor,$first,$today,'merkez'); $e=$rep->build($actor,$first,$today,'sube2');
ok((int)$e['kpi']['cashIn']===$eRev+40000 && (int)$m['kpi']['cashIn']===$mRev-30000,'Sonradan alınan tahsilat yeni şubeye yazılmadı: '.$m['kpi']['cashIn'].' / '.$e['kpi']['cashIn']);
ok((int)$e['kpi']['revenue']===$eRev+40000,'Tahsil edilen satış yeni şubenin cirosuna girmedi');
$eRev+=10000; // b4 artık tahsil edildi
ok(isset($sm['Kerem Yönetici']),'Diğer personel etkilendi');
$all=$rep->build($actor,$first,$today,null);
ok((int)$staffOf($all)['Buse Test']['revenue']===40000,'Tüm şubeler raporunda kişi toplamı yanlış (3 satış + sonradan tahsil edilen 1)');
// Prim / Ekip sıralaması (şube grupları) anında yeni şubede
$sp=new StaffProfiles($db);
$board=$sp->overview($actor,$now)['board'] ?? [];
$groups=[]; foreach (($board['groups'] ?? []) as $g) $groups[$g['id']]=array_column($g['rows'],'name');
ok(in_array('Buse Test',$groups['sube2'] ?? [],true) && !in_array('Buse Test',$groups['merkez'] ?? [],true),'Prim şube sıralaması anında değişmedi: '.json_encode($groups));
$cards=$sp->cards($actor,$now);
$bc=null; foreach (($cards['members'] ?? []) as $c) if (is_array($c) && ($c['name'] ?? '')==='Buse Test') $bc=$c;
ok($bc!==null && (int)$bc['sales']===4,'Personel kartı satış adedi yanlış: '.json_encode($bc));

// 2) Şube yöneticisi de taşınır
$identity->manage($actor,$scope,'edit',(object)['membershipId'=>$kerem,'name'=>'Kerem Yönetici','branchId'=>'sube2'],$now);
$sm=$staffOf($rep->build($actor,$first,$today,'merkez')); $se=$staffOf($rep->build($actor,$first,$today,'sube2'));
ok(!isset($sm['Kerem Yönetici']) && (int)($se['Kerem Yönetici']['revenue'] ?? 0)===20000,'Şube yöneticisi taşınınca hesapları geçmedi');
ok((int)$rep->build($actor,$first,$today,'merkez')['kpi']['revenue']===0 && (int)$rep->build($actor,$first,$today,'sube2')['kpi']['revenue']===$eRev+50000,'Şube yöneticisinin cirosu geçmedi');
$board=$sp->overview($actor,$now)['board'] ?? [];
$groups=[]; foreach (($board['groups'] ?? []) as $g) $groups[$g['id']]=array_column($g['rows'],'name');
ok(in_array('Kerem Yönetici',$groups['sube2'] ?? [],true),'Şube yöneticisi Prim sıralamasında yeni şubede değil');

// 3) İki şubeli kişi: Merkez'e de eklenince Merkez satışları Merkez'de, Emek'te tekrar sayılmaz
$identity->manage($actor,$scope,'add-branch',(object)['membershipId'=>$kerem,'branchId'=>'merkez'],$now);
$sm=$staffOf($rep->build($actor,$first,$today,'merkez')); $se=$staffOf($rep->build($actor,$first,$today,'sube2'));
ok((int)($sm['Kerem Yönetici']['revenue'] ?? 0)===20000,'İki şubeli kişinin kendi şubesindeki satışı yerinde görünmedi');
ok((int)($se['Kerem Yönetici']['revenue'] ?? 0)===0,'İki şubeli kişinin satışı iki şubede birden sayıldı');
ok((int)$rep->build($actor,$first,$today,'merkez')['kpi']['revenue']===20000,'İki şubeli kişinin cirosu kaydın şubesinde kalmadı');
// Geri: tekrar yalnız Emek
$q=$db->prepare("SELECT id FROM identity_membership WHERE partner_id=? AND name='Kerem Yönetici' AND branch_id='merkez'"); $q->execute([$partner]);
$identity->manage($actor,$scope,'revoke',(object)['membershipId'=>(string)$q->fetchColumn()],$now);
$se=$staffOf($rep->build($actor,$first,$today,'sube2'));
ok((int)($se['Kerem Yönetici']['revenue'] ?? 0)===20000,'Şubeden çıkarılınca satışlar kalan şubeye dönmedi');

// 4) Eşzamanlı: 3 okuyucu, 2 taşıyıcı (Buse ileri-geri), 1 satıcı (Emek'e satış)
$procs=[]; $php=PHP_BINARY;
$spec=[['read',1],['read',2],['read',3],['move',4,$buse],['move',5,$buse],['sell',6]];
foreach ($spec as $sp2) { $cmd=array_merge([$php,__FILE__,'child'],array_map('strval',$sp2)); $p=proc_open($cmd,[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,getenv()+['VETNET_TEST_DSN'=>$dsn]); $procs[]=[$p,$pipes,$sp2[0]]; }
$errs=[];
foreach ($procs as [$p,$pipes,$mode]) { $out=stream_get_contents($pipes[1]); $er=stream_get_contents($pipes[2]); proc_close($p); $j=json_decode(trim($out),true); if (!is_array($j)) $errs[]="$mode çıktı: ".substr($out.$er,0,300); else foreach($j as $x) $errs[]=$x; }
ok(!$errs,'Eşzamanlı hatalar: '.implode(' | ',array_slice($errs,0,5)));
$identity->manage($actor,$scope,'edit',(object)['membershipId'=>$buse,'name'=>'Buse Test','branchId'=>'sube2'],$now);
$m=$rep->build($actor,$first,$today,'merkez'); $e=$rep->build($actor,$first,$today,'sube2');
ok((int)$m['kpi']['revenue']===0,'Eşzamanlı işlem sonrası Merkez cirosu yanlış: '.$m['kpi']['revenue']);
ok((int)$e['kpi']['revenue']===$eRev+50000+8*10000,'Eşzamanlı satışlar eksik: '.$e['kpi']['revenue']);
ok((int)$rep->build($actor,$first,$today,null)['kpi']['revenue']===$aRev+10000+8*10000,'Eşzamanlı sonrası toplam yanlış');
ok((int)($staffOf($e)['Zeynep Test']['count'] ?? 0)===9 && (int)($staffOf($e)['Buse Test']['revenue'] ?? 0)===40000,'Eşzamanlı sonrası personel toplamları yanlış');
ok(!isset($staffOf($m)['Buse Test']),'Eşzamanlı sonrası Buse eski şubede');

echo "staff-branch-move: tamam (taşıma, ciro/kasa/tahsilat yeni şubede, stok yerinde, şube yöneticisi, iki şube, prim sıralaması, kart, 6 eşzamanlı süreç)\n";
