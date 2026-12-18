<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

final class Commerce
{
    public function __construct(private readonly PDO $db) {}

    public static function plans(): array
    {
        return array_column(json_decode(file_get_contents(dirname(__DIR__).'/sales-plans.json'),true,32,JSON_THROW_ON_ERROR),null,'id');
    }

    /** Bu sayı ve üzeri "Sınırsız" demektir (paket sınırlarında rakam yerine sınırsız yazmak için). */
    public const UNLIMITED=999999;

    /** Paket sınırı: null = sınırsız. */
    public static function limit(mixed $value): ?int
    {
        return is_int($value) && $value < self::UNLIMITED ? $value : null;
    }

    public const TERMS=[
        'users'=>['Kullanıcı',100000],'branches'=>['Şube',100000],'patients'=>['Hasta kaydı',10000000],'clients'=>['Hasta sahibi kaydı',10000000],
        'storage'=>['Depolama (GB)',100000],'sms'=>['Aylık SMS gönderim sınırı',10000000],'whatsapp'=>['Aylık WhatsApp gönderim sınırı',10000000],
        'okc'=>['ÖKC hakkı',100000],'edoc'=>['E-dönüşüm hakkı',100000],
        'support'=>['Destek kapsamı',null],'trial'=>['Deneme süresi (gün)',365],'discount'=>['Yıllık indirim (%)',100],
    ];

    /** Eski paketler ve yerini alan güncel paket (eski paketteki abonelikler bir kez buraya taşınır). */
    public const LEGACY_PLANS=['baslangic'=>'pro','profesyonel'=>'plus','kurumsal'=>'ozel'];
    private static bool $legacyChecked=false;

    /** Bir kez çalışır: eski paketlerdeki süren abonelikleri karşılık gelen güncel pakete taşır ve eski paketleri listelerden kaldırır. */
    private function retireLegacyPlans(): void
    {
        if (self::$legacyChecked) return;
        self::$legacyChecked=true;
        try {
            // Önceki sürümün işareti 08 numarasına (merkez iletişim kaydı) yazılmıştı: varsa kaldırılır / merkez iletişime geri döner.
            $old=$this->db->query("SELECT payload FROM center_management WHERE id='00000000000000000000000000000008' AND kind='legacy_plans'")->fetchColumn();
            if ($old!==false) {
                if (isset(json_decode((string)$old,true)['phone'])) $this->db->exec("UPDATE center_management SET kind='center_contact' WHERE id='00000000000000000000000000000008'");
                else $this->db->exec("DELETE FROM center_management WHERE id='00000000000000000000000000000008' AND kind='legacy_plans'");
            }
            $q=$this->db->prepare("SELECT 1 FROM center_management WHERE id=? AND kind='legacy_plans'");
            $q->execute(['0000000000000000000000000000a002']);
            if ($q->fetchColumn()) return;
            $names=array_column(self::plans(),'name','id');
            foreach ($this->db->query('SELECT plan_id,settings FROM clinic_package_settings')->fetchAll(PDO::FETCH_KEY_PAIR) as $id=>$json) {
                $names[$id]=json_decode((string)$json,true)['name'] ?? ($names[$id] ?? $id);
            }
            $today=(new \DateTimeImmutable('now',new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
            foreach (self::LEGACY_PLANS as $old=>$new) {
                $this->db->prepare('UPDATE clinic_subscription SET plan_id=?,plan_name=? WHERE plan_id=? AND ends_on>=?')->execute([$new,$names[$new] ?? $new,$old,$today]);
                $this->db->prepare("UPDATE clinic_package_settings SET settings=JSON_SET(settings,'$.deleted',true,'$.published',false) WHERE plan_id=?")->execute([$old]);
            }
            $this->db->prepare("INSERT IGNORE INTO center_management(id,kind,payload) VALUES (?,'legacy_plans','{\"done\":true}')")->execute(['0000000000000000000000000000a002']);
        } catch (\PDOException) { /* tablolar henüz yoksa sonraki istekte denenir */ self::$legacyChecked=false; }
    }

    /** Satış kartında görünen maddeler (merkezde düzenlenebilir; boşsa bunlar kullanılır). */
    private const LIVESTOCK_FEATURES=[
        'buyukbas'=>['Sığır, manda, koyun ve keçi','Süt ve et arınma takibi','Üreme, doğum ve sünger takibi','Toplu uygulama ve stoktan düşüm'],
        'pet-buyukbas'=>['Kedi-köpek ve büyükbaş tek girişte','Üst menüden tek tıkla geçiş','Ortak müşteri, stok, satış ve kasa','Plus paketinin tüm kedi-köpek özellikleri'],
    ];
    private const DEMO_LIVESTOCK_FEATURE='Büyükbaş, koyun ve keçi paneli dahil';

    /** Bir kez çalışır: önceki kurulumda boş kalan büyükbaş paket maddelerini doldurur. */
    private function fillLivestockFeatures(): void
    {
        try {
            $q=$this->db->prepare("SELECT 1 FROM center_management WHERE id=? AND kind='livestock_features'");
            $q->execute(['0000000000000000000000000000a004']);
            if ($q->fetchColumn()) return;
            if ($this->db->inTransaction()) return; // çağıranın işlemine karışma; sonraki istekte çalışır
            $this->db->beginTransaction();
            $rows=$this->db->query("SELECT plan_id,settings FROM clinic_package_settings WHERE plan_id IN ('buyukbas','pet-buyukbas','ucretsiz') FOR UPDATE")->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($rows as $id=>$json) {
                $s=json_decode((string)$json,true);
                if (!is_array($s)) continue;
                $f=array_values(array_filter((array)($s['features'] ?? []),'is_string'));
                if (isset(self::LIVESTOCK_FEATURES[$id]) && !$f) $f=self::LIVESTOCK_FEATURES[$id];
                else continue;
                $s['features']=$f;
                $this->db->prepare('UPDATE clinic_package_settings SET settings=? WHERE plan_id=?')->execute([json_encode($s,JSON_THROW_ON_ERROR),$id]);
            }
            $this->db->prepare("INSERT IGNORE INTO center_management(id,kind,payload) VALUES (?,'livestock_features','{\"done\":true}')")->execute(['0000000000000000000000000000a004']);
            $this->db->commit();
        } catch (\PDOException) { if ($this->db->inTransaction()) $this->db->rollBack(); /* tablolar henüz yoksa sonraki istekte denenir */ }
    }

    /** Bir kez çalışır: önceki kurulumda Kurumsal pakette kapalı kalan büyükbaş yetkisini açar (en üst paket her alanı kapsar). */
    private function enterpriseLivestock(): void
    {
        try {
            $q=$this->db->prepare("SELECT 1 FROM center_management WHERE id=? AND kind='livestock_enterprise'");
            $q->execute(['0000000000000000000000000000a005']);
            if ($q->fetchColumn()) return;
            $json=$this->db->query("SELECT settings FROM clinic_package_settings WHERE plan_id='ozel'")->fetchColumn();
            $s=$json===false?null:json_decode((string)$json,true);
            if (is_array($s) && isset($s['capabilities']) && ($s['capabilities']['livestock'] ?? null)===false) {
                $s['capabilities']['livestock']=true;
                $this->db->prepare("UPDATE clinic_package_settings SET settings=? WHERE plan_id='ozel'")->execute([json_encode($s,JSON_THROW_ON_ERROR)]);
            }
            $this->db->prepare("INSERT IGNORE INTO center_management(id,kind,payload) VALUES (?,'livestock_enterprise','{\"done\":true}')")->execute(['0000000000000000000000000000a005']);
        } catch (\PDOException) { /* tablolar henüz yoksa sonraki istekte denenir */ }
    }

    /**
     * Bir kez çalışır: demo (Ücretsiz) paketinde büyükbaş kapatılır, satış maddesi kaldırılır ve demo hesaplarındaki
     * örnek büyükbaş işletmeleri silinir (bayinin kendi girdiği büyükbaş kayıtlarına dokunulmaz).
     */
    private function demoWithoutLivestock(): void
    {
        try {
            $q=$this->db->prepare("SELECT 1 FROM center_management WHERE id=? AND kind='demo_no_livestock'");
            $q->execute(['0000000000000000000000000000a006']);
            if ($q->fetchColumn()) return;
            if ($this->db->inTransaction()) return; // çağıranın işlemine karışma; sonraki istekte çalışır
            $this->db->beginTransaction();
            $json=$this->db->query("SELECT settings FROM clinic_package_settings WHERE plan_id='ucretsiz' FOR UPDATE")->fetchColumn();
            $s=$json===false?null:json_decode((string)$json,true);
            if (is_array($s)) {
                if (isset($s['capabilities']) && is_array($s['capabilities'])) $s['capabilities']['livestock']=false;
                if (isset($s['features']) && is_array($s['features'])) $s['features']=array_values(array_filter($s['features'],static fn($x)=>$x!==self::DEMO_LIVESTOCK_FEATURE));
                $this->db->prepare("UPDATE clinic_package_settings SET settings=? WHERE plan_id='ucretsiz'")->execute([json_encode($s,JSON_THROW_ON_ERROR)]);
            }
            $this->db->prepare("INSERT IGNORE INTO center_management(id,kind,payload) VALUES (?,'demo_no_livestock','{\"done\":true}')")->execute(['0000000000000000000000000000a006']);
            $this->db->commit();
        } catch (\PDOException) { if ($this->db->inTransaction()) $this->db->rollBack(); return; }
        // Örnek sürüler: yalnız örnek olarak işaretlenmiş işletmeler silinir.
        try {
            $lv=new Livestock($this->db);
            foreach ($this->db->query("SELECT partner_id FROM lv_settings WHERE data LIKE '%demoFarms%'")->fetchAll(PDO::FETCH_COLUMN) as $p) {
                try { $lv->clearDemo((string)$p); } catch (\Throwable $e) { error_log('Demo büyükbaş temizliği: '.$e->getMessage()); }
            }
        } catch (\PDOException) { /* büyükbaş tabloları yoksa temizlenecek örnek de yoktur */ }
    }

    /** Demo (Ücretsiz) paketinin satış maddeleri: yönetim panelinden değiştirilebilir. */
    private const DEMO_PRO_FEATURES=['Pro paketin tüm kedi-köpek özellikleri','Örnek verilerle hazır klinik','Kart bilgisi gerekmez','Ödeme gerektiren entegrasyonlar ücretli sürümde'];
    /** Demo süresince ekranda olup ödeme gerektiren (ücretli dönemde açılan) özellikler. */
    public const PAID_ONLY=['okc','bridge','devices','edocs','phoneGateway','openApi'];

    /**
     * Bir kez çalışır: Ücretsiz (demo) paketinin tickleri, demonun gerçekte açtığı kapsamla eşitlenir (Pro modül ve sınırları,
     * tüm kedi-köpek özellikleri, büyükbaş kapalı). Bundan sonra demo bu paketin yönetim panelindeki ticklerini izler.
     */
    private function demoProTicks(): void
    {
        try {
            $q=$this->db->prepare("SELECT 1 FROM center_management WHERE id=? AND kind='demo_pro_ticks'");
            $q->execute(['0000000000000000000000000000a007']);
            if ($q->fetchColumn()) return;
            if ($this->db->inTransaction()) return;
            $this->db->beginTransaction();
            $json=$this->db->query("SELECT settings FROM clinic_package_settings WHERE plan_id='ucretsiz' FOR UPDATE")->fetchColumn();
            $s=$json===false?null:json_decode((string)$json,true);
            if (is_array($s)) {
                $demo=self::demoSettings($this->db,['rank'=>0]);
                $days=(int)((json_decode((string)$this->db->query("SELECT payload FROM center_management WHERE kind='demo_auto' LIMIT 1")->fetchColumn(),true) ?: [])['days'] ?? 14) ?: 14;
                $s['modules']=$demo['modules'];
                $s['capabilities']=$demo['capabilities'];
                $s['terms']=array_replace((array)($demo['terms'] ?? []),['trial'=>$days,'discount'=>0]);
                $s['description']='Pro paketin kedi-köpek kliniği özelliklerini örnek verilerle '.$days.' gün ücretsiz deneyin.';
                $s['features']=self::DEMO_PRO_FEATURES;
                $s['demoTicks']=true;
                $this->db->prepare("UPDATE clinic_package_settings SET settings=? WHERE plan_id='ucretsiz'")->execute([json_encode($s,JSON_THROW_ON_ERROR)]);
            }
            $this->db->prepare("INSERT IGNORE INTO center_management(id,kind,payload) VALUES (?,'demo_pro_ticks','{\"done\":true}')")->execute(['0000000000000000000000000000a007']);
            $this->db->commit();
        } catch (\PDOException) { if ($this->db->inTransaction()) $this->db->rollBack(); }
    }

    /** Bir kez çalışır: büyükbaş paketlerinin kapsamını Plus paketinin modüllerinden kurar (fiyat merkezde girilir, "fiyat sorunuz"). */
    private function seedLivestockPlans(): void
    {
        try {
            $q=$this->db->prepare("SELECT 1 FROM center_management WHERE id=? AND kind='livestock_plans'");
            $q->execute(['0000000000000000000000000000a003']);
            if ($q->fetchColumn()) return;
            $plus=json_decode((string)$this->db->query("SELECT settings FROM clinic_package_settings WHERE plan_id='plus'")->fetchColumn(),true) ?: [];
            $modules=$plus['modules'] ?? array_fill_keys(array_keys(ClinicAccess::MODULES),'write');
            $caps=array_fill_keys(array_keys(ClinicAccess::FEATURES),true);
            foreach (($plus['capabilities'] ?? []) as $k=>$v) if (isset($caps[$k])) $caps[$k]=$v===true;
            $plans=self::plans();
            foreach (['buyukbas'=>false,'pet-buyukbas'=>true] as $id=>$pet) {
                $c=$caps; $c['livestock']=true; $c['petClinic']=$pet;
                if (!$pet) foreach (['dental','icu','surgery','homeCare','homeVisit','emergencyCard','careTeam','chronic'] as $k) $c[$k]=false;
                $settings=['name'=>$plans[$id]['name'],'description'=>$plans[$id]['description'],'published'=>true,'features'=>self::LIVESTOCK_FEATURES[$id],'vat'=>'excluded','monthly'=>null,'yearly'=>null,
                    'rank'=>(int)($plus['rank'] ?? 2)+($pet?2:1),'terms'=>$plus['terms'] ?? [],'modules'=>$modules,'capabilities'=>$c];
                $this->db->prepare('INSERT IGNORE INTO clinic_package_settings(plan_id,settings) VALUES (?,?)')->execute([$id,json_encode($settings,JSON_THROW_ON_ERROR)]);
            }
            // Sıra: … Plus → Büyükbaş, Koyun, Keçi → Kedi-Köpek + Büyükbaş → Kurumsal.
            $ozel=json_decode((string)$this->db->query("SELECT settings FROM clinic_package_settings WHERE plan_id='ozel'")->fetchColumn(),true);
            if (is_array($ozel) && (int)($ozel['rank'] ?? 50)<=(int)($plus['rank'] ?? 2)+2) { $ozel['rank']=(int)($plus['rank'] ?? 2)+3; $this->db->prepare("UPDATE clinic_package_settings SET settings=? WHERE plan_id='ozel'")->execute([json_encode($ozel,JSON_THROW_ON_ERROR)]); }
            // Mevcut paketlerde büyükbaş kapalı olarak işaretlenir (paket düzenleyicide görünür).
            foreach ($this->db->query("SELECT plan_id,settings FROM clinic_package_settings WHERE plan_id NOT IN ('buyukbas','pet-buyukbas')")->fetchAll(PDO::FETCH_KEY_PAIR) as $id=>$json) {
                $s=json_decode((string)$json,true);
                if (!is_array($s) || !isset($s['capabilities']) || array_key_exists('livestock',$s['capabilities'])) continue;
                // Ücretsiz paket = demo paketi: yalnız kedi-köpek görünür, büyükbaş demoda kapalıdır.
                // Kurumsal en üst pakettir: büyükbaş da dahildir (Kedi-Köpek + Büyükbaş'tan geçişte panel kaybolmaz).
                $s['capabilities']=['petClinic'=>true,'livestock'=>$id==='ozel']+$s['capabilities'];
                $this->db->prepare('UPDATE clinic_package_settings SET settings=? WHERE plan_id=?')->execute([json_encode($s,JSON_THROW_ON_ERROR),$id]);
            }
            $this->db->prepare("INSERT IGNORE INTO center_management(id,kind,payload) VALUES (?,'livestock_plans','{\"done\":true}')")->execute(['0000000000000000000000000000a003']);
        } catch (\PDOException) { /* tablolar henüz yoksa sonraki istekte denenir */ }
    }

    public function catalog(): array
    {
        $this->retireLegacyPlans();
        $this->seedLivestockPlans();
        $this->fillLivestockFeatures();
        $this->enterpriseLivestock();
        $this->demoWithoutLivestock();
        $this->demoProTicks();
        $plans=self::plans();
        foreach ($this->db->query('SELECT plan_id,settings FROM clinic_package_settings') as $row) {
            $id=$row['plan_id'];
            $settings=json_decode($row['settings'],true,32,JSON_THROW_ON_ERROR);
            // Merkezden silinen paket hiçbir listede ve satış sitesinde görünmez.
            if (($settings['deleted'] ?? false)===true) { unset($plans[$id]); continue; }
            // Yönetim paneli ve satış sitesi Tahsilat iznini bayinin gerçekte aldığı düzeyde görür (packageActor ile aynı kural).
            if (isset($settings['modules']) && is_array($settings['modules']) && (!isset($settings['modules']['collections'])
                || ($settings['modules']['collections']==='none' && ($settings['collectionsSet'] ?? false)!==true))) {
                $settings['modules']['collections']=self::collectionsLevel($settings['modules']);
            }
            $plans[$id]=array_replace($plans[$id] ?? ['id'=>$id,'terms'=>(object)[]],$settings);
        }
        return $plans;
    }

    /** Paketi siler. Süren/ileri tarihli aboneliği veya bekleyen ödemesi olan paket silinemez; geçmiş kayıtlar korunur. */
    public function deletePackage(object $body): string
    {
        $id=$this->field($body,'id',32,true);
        $catalog=$this->catalog();
        if (!isset($catalog[$id])) throw new RuntimeException('Paket bulunamadı.',404);
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
        $q=$this->db->prepare('SELECT COUNT(DISTINCT partner_id) FROM clinic_subscription WHERE plan_id=? AND ends_on>=?');
        $q->execute([$id,$today]);
        if (($n=(int)$q->fetchColumn())>0) throw new RuntimeException($n.' bayinin bu pakette süren aboneliği var. Önce bayileri başka pakete geçirin; abonelikler bitince paket silinebilir.',409);
        try {
            $q=$this->db->prepare("SELECT COUNT(*) FROM saas_order WHERE plan_id=? AND status NOT IN ('paid','failed','rejected','cancelled','expired')");
            $q->execute([$id]);
            if ((int)$q->fetchColumn()>0) throw new RuntimeException('Bu paket için bekleyen ödeme var. Önce Ödeme Onayları ekranında sonuçlandırın.',409);
        } catch (\PDOException $e) { if ($e->getCode()!=='42S02') throw $e; }
        $published=array_filter($catalog,static fn(array $p): bool=>($p['published'] ?? true)!==false && $p['id']!==$id);
        if (($catalog[$id]['published'] ?? true)!==false && !$published) throw new RuntimeException('Satış sitesinde en az bir yayında paket kalmalıdır.',409);
        $this->db->prepare('INSERT INTO clinic_package_settings(plan_id,settings) VALUES (?,?) ON DUPLICATE KEY UPDATE settings=VALUES(settings)')
            ->execute([$id,json_encode(['deleted'=>true,'published'=>false,'name'=>(string)($catalog[$id]['name'] ?? $id)],JSON_THROW_ON_ERROR)]);
        return (string)($catalog[$id]['name'] ?? $id);
    }

    public function savePackage(object $body): void
    {
        $id=$this->field($body,'id',32,true);
        if (!preg_match('/\A[a-z0-9][a-z0-9-]{0,31}\z/',$id)) throw new RuntimeException('Paket kodu geçersiz.',422);
        $create=($body->create ?? false)===true;
        if (isset($this->catalog()[$id])===$create) throw new RuntimeException($create?'Paket kodu zaten kullanılıyor.':'Paket bulunamadı.',409);
        $settings=['name'=>$this->field($body,'name',120,true),'description'=>$this->field($body,'description',800,true),
            'published'=>($body->published ?? false)===true,'features'=>array_values(array_filter(array_map('trim',preg_split('/\R/u',$this->field($body,'features',2500))))),
            'vat'=>($body->vat ?? '')==='excluded'?'excluded':'included'];
        $rank=$body->rank ?? ($this->catalog()[$id]['rank'] ?? null);
        if ($rank!==null) {
            if (!is_int($rank) || $rank<0 || $rank>99) throw new RuntimeException('Paket seviyesi 0–99 olmalıdır.',422);
            $settings['rank']=$rank;
        }
        foreach (['monthly','yearly'] as $key) {
            $price=$body->$key ?? null;
            if ($price!==null && (!is_int($price) || $price<0 || $price>999999999)) throw new RuntimeException('Paket fiyatı geçersiz.',422);
            $settings[$key]=$price;
        }
        $terms=$body->terms ?? (object)[];
        if (!$terms instanceof \stdClass) throw new RuntimeException('Paket kapsamı geçersiz.',422);
        $settings['terms']=[];
        foreach (self::TERMS as $key=>[$label,$max]) {
            $value=$terms->$key ?? null;
            if ($value===null || $value==='') continue;
            if ($max===null) {
                if (!is_string($value) || !preg_match('/\A.{1,160}\z/u',$value)) throw new RuntimeException($label.' geçersiz.',422);
            } elseif (!in_array($key,['trial','discount'],true) && ($value==='unlimited' || (is_int($value) && $value>=self::UNLIMITED))) {
                // 999999 ve üzeri her sınır alanında (kullanıcı, şube, depolama, ÖKC dahil) "sınırsız" demektir.
                $value='unlimited';
            } elseif (!is_int($value) || $value<0 || $value>$max) {
                throw new RuntimeException($label.' geçersiz.',422);
            }
            $settings['terms'][$key]=$value;
        }
        $modules=$body->modules ?? null;
        $settings['modules']=[];
        foreach (array_keys(ClinicAccess::MODULES) as $key) {
            $grant=$modules->$key ?? 'none';
            if (!in_array($grant,['none','read','write'],true)) throw new RuntimeException('Modül yetkisi geçersiz.',422);
            $settings['modules'][$key]=$grant;
        }
        // Tahsilat: formda açıkça seçildiyse o düzey korunur (Kapalı dahil); gönderilmediyse Satış/Muhasebe düzeyinden türetilir.
        $settings['collectionsSet']=is_object($modules) && isset($modules->collections);
        if (!$settings['collectionsSet']) $settings['modules']['collections']=self::collectionsLevel($settings['modules']);
        // Özellikler: işaretlenmeyen özellik bu paketteki bayilerde kapalıdır (menüde görünmez, sunucu da reddeder).
        $caps=$body->capabilities ?? null;
        $settings['capabilities']=[];
        foreach (array_keys(ClinicAccess::FEATURES) as $key) $settings['capabilities'][$key]=!is_object($caps) || ($caps->$key ?? false)===true;
        // Hediye SMS: pakete yeni abonelik açıldığında (hediye açıkken) bayiye bir kez yüklenir.
        $gift=$body->giftSms ?? 0;
        if (!is_int($gift) || $gift<0 || $gift>1000000) throw new RuntimeException('Hediye SMS adedi 0 ile 1.000.000 arasında olmalıdır.',422);
        $settings['giftSms']=$gift;
        $settings['giftText']=mb_substr(trim(preg_replace('/\s+/u',' ',is_string($body->giftText ?? null)?$body->giftText:'')),0,160);
        // Ücretsiz paket = demo: yönetim panelindeki tickleri demo hesaplarında aynen uygulanır.
        if ($id==='ucretsiz') $settings['demoTicks']=true;
        // Silinmiş bir paket kodu yeniden kullanılırsa eski (silindi) kaydının yerine yazılır.
        $reuse=$create && $this->db->query('SELECT 1 FROM clinic_package_settings WHERE plan_id='.$this->db->quote($id))->fetchColumn();
        $this->db->prepare('INSERT INTO clinic_package_settings(plan_id,settings) VALUES (?,?)'.($create && !$reuse?'':' ON DUPLICATE KEY UPDATE settings=VALUES(settings)'))
            ->execute([$id,json_encode($settings,JSON_THROW_ON_ERROR)]);
    }

    /** Tahsilat izni seçilmemişse Satış veya Muhasebe izninden hangisi yüksekse o düzeydedir. */
    public static function collectionsLevel(array $modules): string
    {
        $rank=['none'=>0,'read'=>1,'write'=>2];
        $level=max($rank[$modules['expenses'] ?? 'none'] ?? 0,$rank[$modules['sales'] ?? 'none'] ?? 0);
        return (string)array_search($level,$rank,true);
    }

    public function packageActor(array $actor): array
    {
        $day=(new \DateTimeImmutable('now',new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
        $q=$this->db->prepare('SELECT s.kind,p.settings FROM clinic_subscription s LEFT JOIN clinic_package_settings p ON p.plan_id=s.plan_id
            WHERE s.partner_id=? AND s.starts_on<=? AND s.ends_on>=? ORDER BY (s.kind=\'upgrade\') DESC,s.starts_on DESC,s.id DESC LIMIT 1');
        $q->execute([$actor['partner_id'],$day,$day]);
        $row=$q->fetch(\PDO::FETCH_ASSOC) ?: ['kind'=>'','settings'=>''];
        $settings=json_decode((string)$row['settings'],true);
        // Demo (deneme dönemi): kedi-köpek kliniğinin tüm özellikleri Pro seviyesinde açık; büyükbaş kapalı. Ajan, entegrasyon ve
        // indirmeler ücretli dönem gerektirdiği için (AppDownloads::paid) ekranda "Ücretli versiyona entegre edilmiştir" görünür.
        if ($row['kind']==='trial') {
            $settings=self::demoSettings($this->db,is_array($settings)?$settings:[]);
            $actor['packageDemo']=true;
        }
        if (isset($settings['modules'])) {
            $actor['packageModules']=$settings['modules'];
            // Tahsilat ayrı modül oldu; eski paketlerde Muhasebe veya Satış hangisi açıksa o düzeyde gelir. Yönetim panelinde
            // Tahsilat satırı yokken kaydedilen paketlere yanlışlıkla "Kapalı" yazılmıştı: açıkça seçilmediyse yine türetilir.
            if (!isset($actor['packageModules']['collections'])
                || ($actor['packageModules']['collections']==='none' && ($settings['collectionsSet'] ?? false)!==true)) {
                $actor['packageModules']['collections']=self::collectionsLevel($settings['modules']);
            }
        }
        if (isset($settings['capabilities']) && is_array($settings['capabilities'])) $actor['packageFeatures']=array_map(static fn($v)=>$v===true,$settings['capabilities']);
        $terms=(array)($settings['terms'] ?? []);
        $actor['packageLimits']=['sms'=>self::limit($terms['sms'] ?? null),'whatsapp'=>self::limit($terms['whatsapp'] ?? null),
            'patients'=>self::limit($terms['patients'] ?? null),'clients'=>self::limit($terms['clients'] ?? null),
            'users'=>self::limit($terms['users'] ?? null),'branches'=>self::limit($terms['branches'] ?? null),'storage'=>self::limit($terms['storage'] ?? null)];
        // Satın alınan ek paketler (kullanıcı, şube, hasta, hasta sahibi kaydı, depolama) paket sınırına eklenir.
        if (class_exists(AddonPackages::class) && !empty($actor['partner_id'])) $actor['packageLimits']=(new AddonPackages($this->db))->raise((string)$actor['partner_id'],$actor['packageLimits']);
        return $actor;
    }

    /** Demo paketi: Pro paketin modül ve sınırları (deneme paketi Pro'dan üstse onunki), tüm kedi-köpek özellikleri açık, büyükbaş kapalı. */
    private static function demoSettings(PDO $db,array $own): array
    {
        // Ücretsiz (demo) paketi yönetim panelinde düzenlenir: tickleri ne ise demo onu açar.
        if (($own['demoTicks'] ?? false)===true && isset($own['modules'],$own['capabilities'])) return $own;
        static $pro=null;
        if ($pro===null) { $pro=json_decode((string)$db->query("SELECT settings FROM clinic_package_settings WHERE plan_id='pro'")->fetchColumn(),true); if (!is_array($pro)) $pro=[]; }
        $base=(int)($own['rank'] ?? 0)>(int)($pro['rank'] ?? 1) || !isset($pro['modules']) ? $own : $pro;
        $base['modules']=array_map(static fn($v)=>$v==='none'?'write':$v,(array)($base['modules'] ?? []));
        foreach (array_keys(ClinicAccess::MODULES) as $k) $base['modules'][$k]??='write';
        $base['capabilities']=array_fill_keys(array_keys(ClinicAccess::FEATURES),true);
        $base['capabilities']['livestock']=false;
        $base['capabilities']['petClinic']=true;
        return $base;
    }

    private const GIFT_ID='0000000000000000000000000000a008';

    /** Hediye SMS genel ayarı: açık/kapalı ve hediyenin türü (VetZimo SMS ya da kendi hattından ek SMS hakkı). */
    public function giftSettings(): array
    {
        try {
            $q=$this->db->prepare("SELECT payload FROM center_management WHERE id=? AND kind='sms_gift'");
            $q->execute([self::GIFT_ID]);
            $s=json_decode((string)$q->fetchColumn(),true) ?: [];
        } catch (\PDOException) { $s=[]; }
        return ['enabled'=>($s['enabled'] ?? false)===true,'kind'=>in_array($s['kind'] ?? '',['vsms','sms'],true)?$s['kind']:'vsms',
            'changedAt'=>(int)($s['changedAt'] ?? 0),'changedBy'=>(string)($s['changedBy'] ?? '')];
    }

    public function saveGiftSettings(object $body,string $actor,int $now): array
    {
        $kind=$body->kind ?? 'vsms';
        if (!in_array($kind,['vsms','sms'],true)) throw new RuntimeException('Hediye türü geçersiz.',422);
        $payload=['enabled'=>($body->enabled ?? false)===true,'kind'=>$kind,'changedAt'=>$now,'changedBy'=>mb_substr($actor,0,120)];
        $this->db->prepare("INSERT INTO center_management(id,kind,payload) VALUES (?,'sms_gift',?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)")
            ->execute([self::GIFT_ID,json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        return $this->giftSettings();
    }

    /** Hediye SMS özeti: verilen toplam, bayi sayısı ve son hediyeler (merkez paneli). */
    public function giftStats(): array
    {
        try {
            $sum=$this->db->query("SELECT COUNT(*) n,COUNT(DISTINCT partner_id) p,COALESCE(SUM(delta),0) s FROM clinic_addon_ledger WHERE ref LIKE 'gift:%'")->fetch(PDO::FETCH_ASSOC) ?: [];
            $last=$this->db->query("SELECT l.partner_id,p.name,l.kind,l.delta,l.reason,l.created_at FROM clinic_addon_ledger l LEFT JOIN partner_account p ON p.id=l.partner_id WHERE l.ref LIKE 'gift:%' ORDER BY l.id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) { $sum=[]; $last=[]; }
        return ['grants'=>(int)($sum['n'] ?? 0),'partners'=>(int)($sum['p'] ?? 0),'total'=>(int)($sum['s'] ?? 0),'recent'=>$last];
    }

    /**
     * Yeni açılan (yönetici ataması veya ödeme) dönem için paket hediyesini yükler. Hediye kapalıysa ya da pakette hediye yoksa
     * hiçbir şey yapılmaz; daha önce verilmiş hediyeler kredi defterinde kalır ve kullanılmaya devam eder. Demo dönemine hediye verilmez.
     */
    public function grantGift(string $partner,string $planId,int $subscriptionId,string $kind,int $now): int
    {
        if (!in_array($kind,['assigned','paid'],true) || $subscriptionId<1) return 0;
        $g=$this->giftSettings();
        if (!$g['enabled']) return 0;
        $plan=$this->catalog()[$planId] ?? null;
        $amount=(int)($plan['giftSms'] ?? 0);
        if (!$plan || $amount<1) return 0;
        $ref='gift:sub:'.$subscriptionId;
        // Aynı dönem için eşzamanlı iki çağrı çift hediye yüklemesin: işlem içindeyse bayi satırı kilitlenir.
        if ($this->db->inTransaction()) $this->db->prepare('SELECT id FROM partner_account WHERE id=? FOR UPDATE')->execute([$partner]);
        // Kilitli okuma: işlem içinde son işlenmiş satırları görür (anlık görüntü değil).
        $q=$this->db->prepare('SELECT 1 FROM clinic_addon_ledger WHERE partner_id=? AND ref=?'.($this->db->inTransaction()?' FOR UPDATE':''));
        try { $q->execute([$partner,$ref]); if ($q->fetchColumn()) return 0; } catch (\PDOException $e) { if ($e->getCode()!=='42S02') throw $e; }
        (new AddonPackages($this->db))->add($partner,$g['kind'],$amount,'Paket hediyesi: '.$plan['name'].' · '.number_format($amount,0,',','.').' SMS',$ref,$now,'Hediye SMS');
        return $amount;
    }

    public function publishedCatalog(): array
    {
        return array_filter($this->catalog(),static fn(array $plan): bool=>($plan['published'] ?? true)!==false);
    }

    /** Satış sitesi karşılaştırmasında modül satırları (paketin modül iznine göre ✓ / ✗). */
    public const MODULE_ROWS=[
        'clients'=>'Hasta sahibi kartları, belgeler ve ziyaretçiler','patients'=>'Hasta kartı, muayene, tetkik, reçete ve tedavi',
        'appointments'=>'Randevu takvimi','followups'=>'Aşı takvimi ve takip','sales'=>'Satış ve tahsilat','products'=>'Ürün, stok ve alış',
        'expenses'=>'Kasa ve muhasebe','reports'=>'Raporlar','messages'=>'SMS ve WhatsApp şablonları','support'=>'VetZimo destek talepleri','esmm'=>'e-SMM portal erişimi',
    ];

    /**
     * Son eklenen özellikler: satış sitesi ve bayi mağazasında ayrı karşılaştırma tablosu. Yeni bir paket anahtarı açmaz;
     * her satır var olan bir paket ayarına bağlıdır (all = her pakette, cap: = paket özelliği, mod: = temel modül).
     * Yuvarlak gösterge (featureScore) bu satırları saymaz; sayısı değişmez.
     */
    public const HIGHLIGHT_ROWS=[
        'Yıl Özeti: sesli ve görselli klinik yıl hikâyesi'=>'all',
        'Özel gün ve hafta temaları (Klinik Nabzı)'=>'all',
        'Raporlar merkezi: satış, kasa ve şube ayrımlı raporlar'=>'mod:reports',
        'Alacaklar (senet, çek, ileri tarihli) ve gider vadeleri'=>'mod:expenses',
        'Barkod ve ilaç karekoduyla hızlı satış'=>'mod:sales',
        'Kendi alan adınızla klinik web sitesi'=>'cap:webSite',
        'Senkronizasyon protokolleri ve kulak implantı'=>'cap:livestock',
        'Saha güzergahı, gerçek yol rotası ve Hekim Çağır'=>'cap:livestock',
        'Rasyon hazırlayıcı ve yem deposu'=>'cap:livestock',
    ];

    /** @return array<string,bool> Son eklenen özellik satırları: paketin ayarına göre var / yok. */
    public static function highlights(array $plan): array
    {
        $out=[];
        foreach (self::HIGHLIGHT_ROWS as $label=>$rule) {
            if ($rule==='all') { $out[$label]=true; continue; }
            [$kind,$key]=explode(':',$rule,2);
            $out[$label]=$kind==='mod'
                ? (($plan['modules'][$key] ?? (isset($plan['modules'])?'none':'write'))!=='none')
                // Büyükbaş yalnız paketinde açıkça seçiliyse açılır (ClinicAccess::feature ile aynı kural).
                : ($key==='livestock' ? (($plan['capabilities']['livestock'] ?? false)===true) : (($plan['capabilities'][$key] ?? true)!==false));
        }
        return $out;
    }

    /**
     * Paketin özellik sayısı: satış sitesindeki karşılaştırma tablosunun ✓ / ✗ satırlarıyla birebir aynı (temel modüller +
     * özellikler). Yönetim paneli, satış sitesi ve bayi mağazasındaki yuvarlak göstergeler bu tek hesabı kullanır.
     * @return array{on:int,total:int}
     */
    public static function featureScore(array $plan): array
    {
        $on=0;
        foreach (array_keys(self::MODULE_ROWS) as $k) if ((($plan['modules'][$k] ?? (isset($plan['modules'])?'none':'write')))!=='none') $on++;
        // Tablodaki yeşil tikler sayılır; demo sütunundaki "Ücretli sürümde" hücreleri pakette çalışmadığı için sayılmaz.
        $demo=($plan['id'] ?? '')==='ucretsiz';
        foreach (array_keys(ClinicAccess::FEATURES) as $k) if ((($plan['capabilities'][$k] ?? true))!==false && !($demo && in_array($k,self::PAID_ONLY,true))) $on++;
        return ['on'=>$on,'total'=>count(self::MODULE_ROWS)+count(ClinicAccess::FEATURES)];
    }

    /** Yuvarlak özellik göstergesi (satış sitesi kartı). */
    private static function scoreRing(array $plan): string
    {
        ['on'=>$on,'total'=>$total]=self::featureScore($plan);
        $p=$total?(int)round($on/$total*100):0;
        return '<div class="pk-ring" style="--p:'.$p.'"><b>'.$on.'/'.$total.'</b><small>özellik</small></div>';
    }

    /** Paket karşılaştırması: kartlar + tüm özelliklerin satır satır ✓ / ✗ tablosu + sınırlar (999999 ve üzeri = Sınırsız). */
    public function marketPackages(): string
    {
        $e=static fn(string $text)=>htmlspecialchars($text,ENT_QUOTES,'UTF-8');
        $plans=array_values($this->publishedCatalog());
        usort($plans,static fn($a,$b)=>[(int)($a['rank'] ?? 50),(int)($a['yearly'] ?? 0)]<=>[(int)($b['rank'] ?? 50),(int)($b['yearly'] ?? 0)]);
        if (!$plans) return '<p>Şu anda yayında paket yok.</p>';
        $tick='<span class="pk-yes" aria-label="Var"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="11"/><path d="M7 12.5l3.2 3.2L17 9"/></svg></span>';
        $cross='<span class="pk-no" aria-label="Yok"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="11"/><path d="M8.5 8.5l7 7M15.5 8.5l-7 7"/></svg></span>';
        $paid='<span class="pk-paid"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="10.5" width="14" height="10" rx="2.5"/><path d="M8.5 10.5V8a3.5 3.5 0 0 1 7 0v2.5"/></svg><small>Ücretli sürümde</small></span>';
        $limit=static function(mixed $v) use($e,$cross): string {
            if ($v==='unlimited' || (is_int($v) && $v>=self::UNLIMITED)) return '<span class="pk-limit unlimited">Sınırsız</span>';
            if ($v===0) return $cross;
            if (is_int($v)) return '<span class="pk-limit"><small>Sınırlı</small> '.number_format($v,0,',','.').'</span>';
            return '<span class="pk-limit muted">'.($v===null||$v===''?'—':$e((string)$v)).'</span>';
        };
        $cards='';
        $gift=$this->giftSettings();
        foreach ($plans as $n=>$plan) {
            $featured=($plan['id'] ?? '')==='plus' ? ' featured' : '';
            $cards.='<article class="pk-card'.$featured.'" style="--i:'.$n.'">'.($featured?'<span class="pk-badge">En çok tercih edilen</span>':'').'<div class="pk-head"><div><h2>'.$e($plan['name']).'</h2><p>'.$e($plan['description']).'</p></div>'.self::scoreRing($plan).'</div>';
            foreach (['monthly'=>'Aylık','yearly'=>'Yıllık'] as $key=>$label) {
                $price=$plan[$key];
                // Sayfa yıllık açılır: yıllık fiyatı girilmemiş pakette "Fiyat eklenecek" yerine aylık fiyat gösterilir.
                if ($key==='yearly' && $price===null && is_int($plan['monthly'] ?? null)) { $price=$plan['monthly']; $label='Aylık'; }
                $free=(int)($plan['rank'] ?? -1)===0 && $price===null && ($plan['id'] ?? '')==='ucretsiz';
                // Kurumsal (en üst seviye) teklifle satılır; diğer ücretli paketlerde fiyat girilmemişse "Fiyat eklenecek" yazar.
                $quote=($plan['id'] ?? '')==='ozel';
                $amount=$free?'Ücretsiz':($price===null?($quote?'Teklif isteyin':'Fiyat eklenecek'):number_format($price/100,2,',','.').' ₺');
                $vat=$plan['vat']==='included'?'KDV dahil':'+ KDV';
                // Yıllık fiyat aylığın 12 katından düşükse kazanç oranı (dilden bağımsız, yalnız rakam) gösterilir.
                $save=$key==='yearly' && is_int($price) && is_int($plan['monthly'] ?? null) && $plan['monthly']>0 && $price<$plan['monthly']*12
                    ? '<em class="pk-save">−%'.max(1,(int)floor(100-$price*100/($plan['monthly']*12))).'</em>' : '';
                $note=$free?'<span>'.max(1,(int)(((array)($plan['terms'] ?? []))['trial'] ?? 14)).'</span> <span>günlük deneme</span>':($price===null?($quote?$label:$label.' · '.$vat):$label.' · '.$vat);
                $cards.='<div class="pk-price" data-price="'.$key.'"'.($key==='monthly'?' hidden':'').'><strong>'.$amount.'</strong><small>'.$note.'</small>'.$save.'</div>';
            }
            $giftN=(int)($plan['giftSms'] ?? 0);
            if ($gift['enabled'] && $giftN>0) {
                $giftText=trim((string)($plan['giftText'] ?? ''));
                $cards.='<div class="pk-gift"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="9" width="17" height="11.5" rx="2"/><path d="M3.5 13h17M12 9v11.5M12 9c-1.6-3.6-5.6-4.2-5.6-1.7C6.4 9 9.6 9 12 9zm0 0c1.6-3.6 5.6-4.2 5.6-1.7C17.6 9 14.4 9 12 9z"/></svg>'
                    .($giftText!==''?'<span>'.$e($giftText).'</span>':'<span><strong>'.number_format($giftN,0,',','.').'</strong> <span>SMS hediye</span></span>').'</div>';
            }
            if (!empty($plan['features'])) $cards.='<ul class="pk-points"><li>'.implode('</li><li>',array_map($e,$plan['features'])).'</li></ul>';
            $pid=(string)($plan['id'] ?? '');
            $buyable=$pid!=='ucretsiz' && $pid!=='ozel';
            if ($buyable) {
                // Pro, Plus ve fiyatı girilmiş diğer paketler: doğrudan ödeme ekranı (kart / havale)
                $cards.='<a class="button '.($featured?'primary':'outline').'" data-plan-link href="/platform/satin-al?plan='.rawurlencode($pid).'&amp;donem=yearly">Satın Alın</a></article>';
            } else {
                $cards.='<a class="button '.($featured?'primary':'outline').'" data-plan-link href="/platform/deneme?plan='.rawurlencode($pid).'&amp;donem=yearly">'.($pid==='ucretsiz'?'Ücretsiz başlayın':($pid==='ozel'?'Teklif isteyin':'Bilgi alın')).'</a></article>';
            }
        }
        $head='<thead><tr><th scope="col">Özellik</th>';
        foreach ($plans as $plan) $head.='<th scope="col">'.$e($plan['name']).'</th>';
        $head.='</tr></thead>';
        $row=0;
        $section=static function(string $title) use(&$row,$plans): string { $row++; return '<tr class="pk-section" style="--r:'.$row.'"><th colspan="'.(count($plans)+1).'" scope="colgroup">'.htmlspecialchars($title,ENT_QUOTES,'UTF-8').'</th></tr>'; };
        $body=$section('Kullanım sınırları');
        foreach (['patients'=>'Hasta kaydı','clients'=>'Hasta sahibi kaydı','sms'=>'Aylık SMS (kendi hattınızdan)','whatsapp'=>'Aylık WhatsApp','users'=>'Kullanıcı','branches'=>'Şube','support'=>'Destek'] as $k=>$label) {
            $row++; $body.='<tr style="--r:'.$row.'"><th scope="row">'.$e($label).'</th>';
            foreach ($plans as $plan) $body.='<td>'.$limit(((array)($plan['terms'] ?? []))[$k] ?? null).'</td>';
            $body.='</tr>';
        }
        if ($gift['enabled'] && array_filter($plans,static fn($p)=>(int)($p['giftSms'] ?? 0)>0)) {
            $row++; $body.='<tr style="--r:'.$row.'"><th scope="row">'.$e('Hediye SMS (pakete bir kez yüklenir)').'</th>';
            foreach ($plans as $plan) $body.='<td>'.$limit((int)($plan['giftSms'] ?? 0)>0?(int)$plan['giftSms']:0).'</td>';
            $body.='</tr>';
        }
        $body.=$section('Temel modüller');
        foreach (self::MODULE_ROWS as $k=>$label) {
            $row++; $body.='<tr style="--r:'.$row.'"><th scope="row">'.$e($label).'</th>';
            foreach ($plans as $plan) { $g=$plan['modules'][$k] ?? (isset($plan['modules'])?'none':'write'); $body.='<td>'.($g==='none'?$cross:$tick).'</td>'; }
            $body.='</tr>';
        }
        $body.=$section('Özellikler');
        foreach (ClinicAccess::FEATURES as $k=>$label) {
            $row++; $body.='<tr style="--r:'.$row.'"><th scope="row">'.$e($label).'</th>';
            foreach ($plans as $plan) {
                $on=($plan['capabilities'][$k] ?? true)!==false;
                // Demo sütunu: ödeme gerektiren entegrasyonlar ekranda görünür ama ücretli sürümde çalışır.
                $body.='<td>'.($on && ($plan['id'] ?? '')==='ucretsiz' && in_array($k,self::PAID_ONLY,true)?$paid:($on?$tick:$cross)).'</td>';
            }
            $body.='</tr>';
        }
        $legend='<p class="pk-legend">'.$tick.' Pakette var '.$cross.' Pakette yok · Sınırlar aylık gönderim ve toplam kayıt sayısıdır.</p>'
            .'<p class="pk-legend">'.$paid.' Demoda ekranı görünür; ödeme gerektiren entegrasyonlar ücretli sürümde çalışır.</p>';
        // Son eklenen özellikler: ayrı tablo (yukarıdaki halka sayısı ana tabloyla birebir kalır).
        $new='';
        foreach (self::HIGHLIGHT_ROWS as $label=>$rule) {
            $row++; $new.='<tr style="--r:'.$row.'"><th scope="row">'.$e($label).'</th>';
            foreach ($plans as $plan) $new.='<td>'.(self::highlights($plan)[$label]?$tick:$cross).'</td>';
            $new.='</tr>';
        }
        return '<link rel="stylesheet" href="/market-plans.css?v=7"><div class="pk-cards">'.$cards.'</div>'
            .'<section class="pk-compare"><h2 class="sub-title">Paketleri karşılaştırın</h2>'.$legend
            .'<div class="table-scroll pk-table" tabindex="0" role="region" aria-label="Paket karşılaştırması"><table>'.$head.'<tbody>'.$body.'</tbody></table></div>'
            .'<h3 class="pk-new-title"><span class="pk-new-badge">Yeni</span> <span>Son eklenen özellikler</span></h3>'
            .'<div class="table-scroll pk-table pk-new" tabindex="0" role="region" aria-label="Son eklenen özellikler"><table>'.$head.'<tbody>'.$new.'</tbody></table></div></section>';
    }

    public function submit(object $body, string $key, ?Notifications $notifications=null, bool $autoDemo=false): array
    {
        $id = $body->requestId ?? '';
        if (!is_string($id) || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/',$id)
            || ($body->read ?? '') !== 'on' || ($body->notice ?? '') !== 'basvuru-v1' || !empty($body->website)) {
            throw new RuntimeException('Başvuru onayını ve bilgilerinizi kontrol edin.',422);
        }
        $kind = $body->kind ?? '';
        $billing = $body->billing ?? '';
        $plan = $body->plan ?? '';
        if (!in_array($kind,['demo','trial','contact'],true) || !in_array($billing,['monthly','yearly'],true)
            || !is_string($plan) || ($plan !== '' && !isset($this->publishedCatalog()[$plan]))) {
            throw new RuntimeException('Başvuru türü veya paket geçersiz.',422);
        }
        $email = $this->field($body,'email',254,true);
        $phone = $this->field($body,'phone',24,$kind !== 'contact');
        if (!filter_var($email,FILTER_VALIDATE_EMAIL) || ($phone !== '' && !preg_match('/\A[0-9+() .-]{7,24}\z/',$phone))) {
            throw new RuntimeException('E-posta veya telefon geçersiz.',422);
        }
        $fields = [$kind,$this->field($body,'name',120,true),$this->field($body,'clinic',160,true),$email,$phone,
            $this->field($body,'message',2000),$this->field($body,'currentProgram',160),$plan,$billing,'basvuru-v1'];
        $fingerprint = hash_hmac('sha256',json_encode($fields,JSON_THROW_ON_ERROR),$key);
        $stmt = $this->db->prepare('INSERT INTO clinic_lead(id,kind,name,clinic,email,phone,message,current_program,plan_id,billing,notice_version,fingerprint) VALUES(?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id');
        $stmt->execute([$id,...$fields,$fingerprint]);
        $created=$stmt->rowCount()===1;
        $stmt = $this->db->prepare('SELECT fingerprint FROM clinic_lead WHERE id=?');
        $stmt->execute([$id]);
        if (!hash_equals($fingerprint,(string)$stmt->fetchColumn())) throw new RuntimeException('Başvuru numarası başka bilgilerle kullanıldı.',409);
        if ($created && in_array($kind,['demo','trial'],true) && $notifications) {
            try { $notifications->demoApplication($email,$fields[2],!$autoDemo); }
            catch (\Throwable $error) { error_log('VetZimo notification: '.get_class($error)); }
        }
        return ['reference'=>$id];
    }

    public function leads(): array
    {
        return $this->db->query('SELECT id,kind,name,clinic,email,phone,message,current_program,plan_id,billing,stage,created_at FROM clinic_lead ORDER BY created_at DESC,id LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function leadDetail(string $id): array
    {
        $query=$this->db->prepare('SELECT id,kind,name,clinic,email,phone,message,current_program,plan_id,billing,stage,created_at FROM clinic_lead WHERE id=?');
        $query->execute([$id]);
        $lead=$query->fetch();
        if (!$lead) throw new RuntimeException('Başvuru bulunamadı.',404);
        $history=$this->db->prepare('SELECT id,actor,stage,note,trial_partner,created_at FROM clinic_lead_review WHERE lead_id=? ORDER BY id DESC LIMIT 200');
        $history->execute([$id]);
        return ['lead'=>$lead,'history'=>$history->fetchAll()];
    }

    /** Toplu işlem kimlikleri: benzersiz, 36 karakter, en çok $max adet. */
    public function leadIds(mixed $ids,int $max): array
    {
        if (!is_array($ids) || !$ids) throw new RuntimeException('En az bir başvuru seçin.',422);
        $ids=array_values(array_unique($ids,SORT_REGULAR));
        if (count($ids)>$max) throw new RuntimeException('Tek seferde en çok '.$max.' başvuru işlenebilir.',422);
        foreach ($ids as $id) if (!is_string($id) || !preg_match('/\A[0-9a-f-]{36}\z/i',$id)) throw new RuntimeException('Başvuru kimliği geçersiz.',422);
        return $ids;
    }

    /** Olumsuz işaretlemeden önce: demosu açılmış başvuru geri çevrilmez. */
    public function assertOpen(string $id): void
    {
        $q=$this->db->prepare('SELECT 1 FROM clinic_lead_review WHERE lead_id=? AND trial_partner IS NOT NULL LIMIT 1');
        $q->execute([$id]);
        if ($q->fetchColumn()) throw new RuntimeException('Demo hesabı açılmış başvuru olumsuz yapılamaz.',409);
    }

    /**
     * Başvuruları ve geçmişlerini siler. Açılmış demo / bayi hesapları silinmez.
     * Son 24 saatteki doğrulama kayıtları kalır: aynı telefonla günlük 3 demo sınırı silerek aşılamaz.
     */
    public function deleteLeads(array $ids,int $now): int
    {
        // Eşzamanlı toplu silmelerde kilitlenme (1213) olursa işlem kısa beklemeyle yeniden denenir; her başvuru yine tek kez sayılır.
        for ($try=1;;$try++) {
            try { $n=$this->deleteLeadsOnce($ids); break; }
            catch (\PDOException $e) {
                if ($try>=5 || !in_array((int)($e->errorInfo[1] ?? 0),[1213,1205],true)) throw $e;
                usleep(random_int(20000,80000)*$try);
            }
        }
        // Eski doğrulama kayıtlarının temizliği ayrı ve kilitsiz: silme işlemlerini birbirine bağlamaz (son 24 saat günlük sınır için kalır).
        try { $this->db->prepare('DELETE v FROM demo_verification v LEFT JOIN clinic_lead l ON l.id=v.lead_id WHERE l.id IS NULL AND v.sent_at<?')->execute([$now-86400]); }
        catch (\PDOException) { /* bir sonraki silmede yeniden denenir */ }
        return $n;
    }

    private function deleteLeadsOnce(array $ids): int
    {
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $this->db->beginTransaction();
        try {
            $lock=$this->db->prepare("SELECT id FROM clinic_lead WHERE id IN ($marks) ORDER BY id FOR UPDATE");
            $lock->execute($ids);
            $found=$lock->fetchAll(PDO::FETCH_COLUMN);
            if ($found) {
                $m=implode(',',array_fill(0,count($found),'?'));
                $this->db->prepare("DELETE FROM clinic_lead_review WHERE lead_id IN ($m)")->execute($found);
                $this->db->prepare("DELETE FROM clinic_lead WHERE id IN ($m)")->execute($found);
            }
            $this->db->commit();
            return count($found);
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    public function review(object $body,array $actor,Center $center,int $now): array
    {
        $id=$this->field($body,'id',36,true);
        $note=$this->field($body,'note',1200);
        $stage=$body->stage ?? '';
        $action=$body->action ?? 'stage';
        if (!in_array($stage,['new','contacted','qualified','won','lost'],true) || !in_array($action,['stage','trial','demo'],true)) {
            throw new RuntimeException('Başvuru işlemi geçersiz.',422);
        }
        $this->db->beginTransaction();
        try {
            $lock=$this->db->prepare('SELECT id FROM clinic_lead WHERE id=? FOR UPDATE');
            $lock->execute([$id]);
            if (!$lock->fetchColumn()) throw new RuntimeException('Başvuru bulunamadı.',404);
            ['lead'=>$lead,'history'=>$history]=$this->leadDetail($id);
            if (($body->version ?? null)!==(string)($history[0]['id'] ?? '0')) throw new RuntimeException('Başvuru değişti. Ayrıntıları yeniden açın.',409);
            $partner=null;
            $activation=null;
            if ($action!=='stage') {
                if (!in_array($lead['kind'],['demo','trial'],true) || $lead['stage']==='lost'
                    || ($body->verified ?? false)!==true) throw new RuntimeException('Başvuruyu değerlendirin ve kimlik kontrolünü onaylayın.',422);
                $prior=$this->db->prepare('SELECT id FROM clinic_lead_review WHERE lead_id=? AND trial_partner IS NOT NULL LIMIT 1');
                $prior->execute([$id]);
                if ($prior->fetchColumn()) throw new RuntimeException('Bu başvuru için deneme dönemi zaten açıldı.',409);
                if ($action==='demo') {
                    $activation=$center->create($actor,(object)['name'=>$lead['clinic'],'phone'=>$lead['phone'],'email'=>$lead['email']],$now);
                    $partner=$activation['id'];
                } else {
                    $partner=$this->field($body,'partnerId',32,true);
                    $partnerLock=$this->db->prepare('SELECT id FROM partner_account WHERE id=? AND active=1 FOR UPDATE');
                    $partnerLock->execute([$partner]);
                    if (!$partnerLock->fetchColumn()) throw new RuntimeException('Etkin bayi bulunamadı.',404);
                    $phone=DealerLogin::normalizePhone($lead['phone']);
                    $query=$this->db->prepare("SELECT 1 FROM identity_membership m JOIN identity_account a ON a.id=m.account_id
                        WHERE m.partner_id=? AND m.role='dealer' AND m.status='active' AND a.kind='phone'
                        AND a.identifier=? AND a.verified_at>0 AND a.blocked=0 LIMIT 1");
                    $query->execute([$partner,$phone]);
                    if (!$phone || !$query->fetchColumn()) throw new RuntimeException('Başvuru telefonu doğrulanmış bayi yöneticisiyle eşleşmiyor.',422);
                }
                $days=filter_var($body->days ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>90]]);
                if (!$days) throw new RuntimeException('Deneme süresi 1–90 gün olmalıdır.',422);
                $start=new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul'));
                $this->assign((object)['partnerId'=>$partner,'plan'=>$body->plan ?? '','kind'=>'trial',
                    'starts_on'=>$start->format('Y-m-d'),'ends_on'=>$start->modify('+'.($days-1).' days')->format('Y-m-d')]);
                $stage='won';
            }
            if ($stage!==$lead['stage'] || $note!=='' || $partner!==null) {
                $this->db->prepare('UPDATE clinic_lead SET stage=? WHERE id=?')->execute([$stage,$id]);
                $this->db->prepare('INSERT INTO clinic_lead_review(lead_id,actor,stage,note,trial_partner) VALUES (?,?,?,?,?)')
                    ->execute([$id,$actor['identifier'],$stage,$note,$partner]);
            }
            $this->db->commit();
            return ['activation'=>$activation['link'] ?? null,'email'=>$activation ? $lead['email'] : null,'name'=>$activation['name'] ?? null,'phone'=>$activation['phone'] ?? null];
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    public function assign(object $body, bool $replace = false): void
    {
        $partner = $this->field($body,'partnerId',80,true);
        $plan = $this->catalog()[$this->field($body,'plan',32,true)] ?? null;
        $start = $this->field($body,'starts_on',10,true);
        $end = $this->field($body,'ends_on',10,true);
        $kind = $body->kind ?? '';
        if (!$plan) throw new RuntimeException('Seçilen paket bulunamadı. Sayfayı yenileyip tekrar deneyin.',422);
        if (!in_array($kind,['trial','assigned'],true)) throw new RuntimeException('Dönem türünü seçin.',422);
        if (!$this->validDay($start) || !$this->validDay($end)) throw new RuntimeException('Başlangıç ve bitiş tarihlerini seçin.',422);
        if ($start > $end) throw new RuntimeException('Bitiş tarihi ('.implode('.',array_reverse(explode('-',$end))).') başlangıçtan ('.implode('.',array_reverse(explode('-',$start))).') önce olamaz. Yılı kontrol edin.',422);
        $stmt = $this->db->prepare('SELECT id FROM partner_account WHERE id=? FOR UPDATE');
        $stmt->execute([$partner]);
        if (!$stmt->fetchColumn()) throw new RuntimeException('Bayi bulunamadı.',404);
        // Geçişten önceki etkin dönem: demo yeni açılıyorsa örnek veri eklenir; demodan üst pakete (ya da atanmış/ücretli döneme)
        // geçişte demodan gelen tüm kayıtlar silinir.
        $today = (new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
        $pq = $this->db->prepare("SELECT plan_id,kind FROM clinic_subscription WHERE partner_id=? AND kind<>'upgrade' AND starts_on<=? AND ends_on>=? ORDER BY starts_on DESC,id DESC LIMIT 1");
        $pq->execute([$partner,$today,$today]);
        $prev = $pq->fetch(PDO::FETCH_ASSOC) ?: null;
        $seedDemo = $kind==='trial' && (!$prev || ($prev['kind']==='trial' && $prev['plan_id']===$plan['id']));
        $stmt = $this->db->prepare("SELECT id,starts_on,ends_on FROM clinic_subscription WHERE partner_id=? AND kind<>'upgrade' AND starts_on<=? AND ends_on>=? FOR UPDATE");
        $stmt->execute([$partner,$end,$start]);
        $overlap = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($overlap && !$replace) throw new RuntimeException('Bu tarihler mevcut bir dönemle çakışıyor.',409);
        // Yönetici ataması: seçilen aralıkla çakışan dönemler yeni dönemle değiştirilir (öncesi kırpılır, sonrası kaydırılır).
        $before = (new \DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
        $after = (new \DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d');
        foreach ($overlap as $t) {
            if ($t['starts_on'] < $start) $this->db->prepare('UPDATE clinic_subscription SET ends_on=? WHERE id=?')->execute([$before,$t['id']]);
            elseif ($t['ends_on'] > $end) $this->db->prepare('UPDATE clinic_subscription SET starts_on=? WHERE id=?')->execute([$after,$t['id']]);
            else $this->db->prepare('DELETE FROM clinic_subscription WHERE id=?')->execute([$t['id']]);
        }
        $this->db->prepare('INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES(?,?,?,?,?,?)')
            ->execute([$partner,$plan['id'],$plan['name'],$kind,$start,$end]);
        $this->grantGift($partner,(string)$plan['id'],(int)$this->db->lastInsertId(),$kind,time());
        (new PartnerLifecycle($this->db))->reopen($partner);
        // Demo (deneme) açılışında örnek klinik verisi eklenir; ücretli/atanmış döneme geçişte örnek veriler kaldırılır (boş veritabanı).
        try {
            $seed=new DemoSeed($this->db); $repo=new WorkspaceRepository($this->db);
            $seedDemo ? $seed->apply($repo,$partner,time()) : $seed->clear($repo,$partner);
        } catch (\Throwable $e) { error_log('VetZimo demo seed '.$partner.': '.get_class($e).' '.$e->getMessage()); }
        // Süreli deneme, temel dönemin bitişini aşamaz.
        $q = $this->db->prepare("SELECT MAX(ends_on) FROM clinic_subscription WHERE partner_id=? AND kind<>'upgrade'");
        $q->execute([$partner]);
        $limit = (string)$q->fetchColumn();
        $this->db->prepare("UPDATE clinic_subscription SET ends_on=? WHERE partner_id=? AND kind='upgrade' AND ends_on>?")->execute([$limit,$partner,$limit]);
        $this->db->prepare("DELETE FROM clinic_subscription WHERE partner_id=? AND kind='upgrade' AND ends_on<starts_on")->execute([$partner]);
    }

    /**
     * Süreli deneme paketi: bayi seçilen paketi N gün kullanır, süre dolunca kendi paketine (alttaki döneme) kendiliğinden döner.
     * Ayrı 'upgrade' dönemi olarak tutulur; geçerli paket belirlenirken öncelik alır. Temel dönemin bitişini aşamaz.
     */
    public function upgradeTrial(object $body): array
    {
        $partner = $this->field($body,'partnerId',80,true);
        $plan = $this->catalog()[$this->field($body,'plan',32,true)] ?? null;
        $days = filter_var($body->days ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>365]]);
        if (!$plan) throw new RuntimeException('Denenecek paketi seçin.',422);
        if (!$days) throw new RuntimeException('Deneme süresi 1–365 gün olmalıdır.',422);
        $stmt = $this->db->prepare('SELECT id FROM partner_account WHERE id=? FOR UPDATE');
        $stmt->execute([$partner]);
        if (!$stmt->fetchColumn()) throw new RuntimeException('Bayi bulunamadı.',404);
        $today = new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul'));
        $day = $today->format('Y-m-d');
        $q = $this->db->prepare("SELECT plan_id,plan_name,ends_on FROM clinic_subscription WHERE partner_id=? AND kind<>'upgrade' AND starts_on<=? AND ends_on>=? ORDER BY starts_on DESC,id DESC LIMIT 1");
        $q->execute([$partner,$day,$day]);
        $base = $q->fetch(PDO::FETCH_ASSOC);
        if (!$base) throw new RuntimeException('Bayinin etkin bir paketi yok. Önce bir dönem tanımlayın; deneme bitince bu pakete dönülür.',422);
        if ($base['plan_id'] === $plan['id']) throw new RuntimeException('Bayi zaten bu paketi kullanıyor; farklı bir paket seçin.',422);
        if (SaasPayment::rank($plan) <= SaasPayment::rank($this->catalog()[$base['plan_id']] ?? null)) {
            throw new RuntimeException('Süreli deneme yalnız bayinin mevcut paketinden ('.$base['plan_name'].') daha üst bir paket için açılabilir.',422);
        }
        $q = $this->db->prepare("SELECT MAX(ends_on) FROM clinic_subscription WHERE partner_id=? AND kind<>'upgrade' AND ends_on>=?");
        $q->execute([$partner,$day]);
        $limit = (string)$q->fetchColumn();
        $end = $today->modify('+'.($days-1).' days')->format('Y-m-d');
        if ($end > $limit) $end = $limit;
        $this->endUpgrade($partner);
        $this->db->prepare('INSERT INTO clinic_subscription(partner_id,plan_id,plan_name,kind,starts_on,ends_on) VALUES(?,?,?,?,?,?)')
            ->execute([$partner,$plan['id'],$plan['name'],'upgrade',$day,$end]);
        return ['plan'=>$plan['name'],'ends'=>$end,'returnsTo'=>$base['plan_name']];
    }

    /** Etkin veya planlanmış süreli denemeyi bitirir; bayi hemen kendi paketine döner. */
    public function endUpgrade(string $partner): int
    {
        $day = (new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
        $yesterday = (new \DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
        $n = $this->db->prepare("DELETE FROM clinic_subscription WHERE partner_id=? AND kind='upgrade' AND starts_on>=?");
        $n->execute([$partner,$day]);
        $m = $this->db->prepare("UPDATE clinic_subscription SET ends_on=? WHERE partner_id=? AND kind='upgrade' AND ends_on>=?");
        $m->execute([$yesterday,$partner,$day]);
        return $n->rowCount()+$m->rowCount();
    }

    public function subscription(string $partner): array
    {
        $day = (new \DateTimeImmutable('now',new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
        $stmt = $this->db->prepare("SELECT id,plan_id,plan_name,kind,starts_on,ends_on FROM clinic_subscription WHERE partner_id=? ORDER BY starts_on DESC,(kind='upgrade') DESC,id DESC");
        $stmt->execute([$partner]);
        $terms = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $current = null;
        $scheduled = false;
        foreach ($terms as &$term) {
            $term['status'] = $term['starts_on'] > $day ? 'scheduled' : ($term['ends_on'] < $day ? 'expired' : 'active');
            if ($term['status'] === 'active' && (!$current || ($term['kind'] === 'upgrade' && $current['kind'] !== 'upgrade'))) $current = $term;
            if ($term['status'] === 'scheduled') $scheduled = true;
        }
        unset($term);
        return ['day'=>$day,'terms'=>$terms,'current'=>$current,'status'=>$current ? 'active' : ($scheduled ? 'scheduled' : ($terms ? 'expired' : 'unmanaged'))];
    }

    private function field(object $body,string $name,int $limit,bool $required=false): string
    {
        $value = $body->$name ?? '';
        if (!is_string($value) || !preg_match('/\A.{0,'.$limit.'}\z/us',trim($value)) || ($required && trim($value) === '')) {
            throw new RuntimeException('Form alanlarını kontrol edin.',422);
        }
        return trim($value);
    }

    private function validDay(string $value): bool
    {
        return preg_match('/\A(20[0-9]{2})-([0-9]{2})-([0-9]{2})\z/',$value,$parts) === 1 &&
            checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1]);
    }
}
