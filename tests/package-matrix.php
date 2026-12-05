<?php
declare(strict_types=1);
// Tüm paketler × tüm özellikler: bayiye her paket atanır; her özelliğin bayi yöneticisinde, personelde, oturum izinlerinde
// ve Evde Hizmet yayın yetkisinde Yazılım Paketleri ekranındaki işaretle birebir aynı olduğu doğrulanır. Ayrıca her özellik
// tek tek kapatılarak yalnız o özelliğin kapandığı (başka özelliğe karışmadığı) denenir.
use VetNet\Cpanel\{Database,Installer,DealerLogin,IdentityApi,ClinicAccess,Commerce,HomeVisit};
require __DIR__.'/bootstrap.php';
function ok(bool $value,string $message): void { if(!$value) throw new RuntimeException($message); }
$db=Database::connect(getenv('VETNET_TEST_DSN'),'root','');
(new Installer($db,dirname(__DIR__)))->install('Matris Test','05551000137','matris@example.test','Matris-test-secret-42');
$now=time();
$login=(new DealerLogin($db,str_repeat('m',32)))->signIn('05551000137','Matris-test-secret-42','192.0.2.137',$now);
$actor=(new IdentityApi($db))->actor([VetNet\Cpanel\SessionRepository::SESSION_COOKIE=>$login['token'],VetNet\Cpanel\SessionRepository::DEVICE_COOKIE=>$login['device']],$now);
$partner=$actor['partner_id'];
$commerce=new Commerce($db);
$config=['encryptionKey'=>str_repeat('e',32),'rateSecret'=>str_repeat('r',32),'cookieSecure'=>false];
$visits=new HomeVisit($db,$config);
$keys=array_keys(ClinicAccess::FEATURES);
$assign=function(string $plan) use($db,$commerce,$partner): void {
    $db->exec('DELETE FROM clinic_subscription WHERE partner_id='.$db->quote($partner));
    $db->beginTransaction();
    $commerce->assign((object)['partnerId'=>$partner,'plan'=>$plan,'kind'=>'assigned','starts_on'=>'2020-01-01','ends_on'=>'2099-01-01']);
    $db->commit();
};
$expect=static function(array $caps,string $key): bool {
    if ($key==='petClinic') return ($caps['petClinic'] ?? true)!==false || ($caps['livestock'] ?? false)!==true;
    if ($key==='livestock') return ($caps['livestock'] ?? false)===true;
    return ($caps[$key] ?? true)!==false;
};
$check=function(string $plan,array $caps) use($assign,$commerce,$actor,$partner,$keys,$expect,$visits): int {
    $assign($plan);
    $dealer=$commerce->packageActor($actor);
    $modules=ClinicAccess::modules($dealer);
    $staff=['role'=>'staff','partner_id'=>$partner,'modules'=>json_encode(array_fill_keys($keys,'write')),'packageFeatures'=>$dealer['packageFeatures'] ?? null];
    if ($staff['packageFeatures']===null) unset($staff['packageFeatures']);
    $n=0;
    foreach ($keys as $key) {
        $want=$expect($caps,$key);
        ok(ClinicAccess::feature($dealer,$key,true)===$want,"$plan › $key: bayi yöneticisinde ".($want?'açık':'kapalı').' olmalı');
        ok(($modules->$key ?? 'none')===($want?'write':'none'),"$plan › $key: oturum izni yanlış (".($modules->$key ?? '-').')');
        ok(ClinicAccess::feature($staff,$key,true)===$want,"$plan › $key: tam yetkili personelde yanlış");
        $n++;
    }
    ok($visits->entitled($partner)===$expect($caps,'homeVisit'),"$plan › Evde Hizmet yayın yetkisi paket işaretiyle aynı değil");
    return $n;
};
// 1) Kayıtlı bütün paketler (Ücretsiz, Pro, Plus, Özel, Büyükbaş, Pet+Büyükbaş ve merkezde eklenenler)
$total=0; $plans=$commerce->catalog();
ok(count($plans)>=4,'Paket kataloğu boş');
foreach ($plans as $id=>$plan) $total+=$check((string)$id,(array)($plan['capabilities'] ?? []));
// 2) Her özellik tek tek kapatılır: yalnız o kapanır, Evde Hizmet ancak kendi anahtarıyla kapanır
foreach ($keys as $off) {
    $caps=(object)array_fill_keys($keys,true); $caps->$off=false;
    if ($off==='petClinic') $caps->livestock=true;
    $commerce->savePackage((object)['id'=>'matris','create'=>!isset($commerce->catalog()['matris']),'name'=>'Matris','description'=>'Test','published'=>false,'features'=>'A',
        'monthly'=>100000,'yearly'=>null,'terms'=>(object)[],'capabilities'=>$caps,'modules'=>(object)array_fill_keys(array_keys(ClinicAccess::MODULES),'write')]);
    $total+=$check('matris',(array)$caps);
}
// 3) Merkez › Evde Hizmet Paket Yetkileri ile Yazılım Paketleri aynı anahtarı değiştirir (iki ekran çelişmez)
$caps=(object)array_fill_keys($keys,true);
$commerce->savePackage((object)['id'=>'matris','create'=>false,'name'=>'Matris','description'=>'Test','published'=>false,'features'=>'A',
    'monthly'=>100000,'yearly'=>null,'terms'=>(object)[],'capabilities'=>$caps,'modules'=>(object)array_fill_keys(array_keys(ClinicAccess::MODULES),'write')]);
$db->exec("INSERT INTO clinic_visit_package(plan_id,enabled) VALUES ('matris',0) ON DUPLICATE KEY UPDATE enabled=0");
$visits->syncPackageFlag('matris',false);
ok(($commerce->catalog()['matris']['capabilities']['homeVisit'] ?? null)===false && !$visits->planEntitled('matris'),'Evde Hizmet Paket Yetkileri kapatması Yazılım Paketleri ile eşleşmedi');
// 4) Paketsiz (abonelik yok) bayi: tüm özellikler açık, Evde Hizmet de açık
$db->exec('DELETE FROM clinic_subscription WHERE partner_id='.$db->quote($partner));
$db->exec('DELETE FROM clinic_visit_package');
$bare=$commerce->packageActor($actor);
ok(ClinicAccess::feature($bare,'inbox',true) && ClinicAccess::feature($bare,'homeVisit',true) && $visits->entitled($partner),'Paketsiz bayide özellikler açık olmalı');
echo "PASS paket matrisi: ".count($plans)." paket + ".count($keys)." tek tek kapatma, $total özellik denetimi (bayi, personel, oturum, Evde Hizmet)\n";
