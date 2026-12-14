<?php
declare(strict_types=1);
namespace VetNet\Cpanel;
use RuntimeException;

final class ClinicAccess
{
    public const MODULES = [
        'appointments'=>['appointments'],'clients'=>['clients','documents','visitors'],
        'patients'=>['patients','weights','exams','labs','treatments','prescriptions','stays','surgeries'],
        'followups'=>['followups','vaccineCatalog'],'sales'=>['sales'],
        'products'=>['products','suppliers','purchases','stockLots','stockMoves'],
        'collections'=>['collections'],'expenses'=>['expenses','payments'],'reports'=>[],
        'messages'=>['messages','templates'],'support'=>[],'esmm'=>[],
        'overviewClients'=>[],'overviewPatients'=>[],
    ];
    /** Paketle açılıp kapatılan ve bayi yöneticisinin rol bazında verebildiği özellikler (anahtar => etiket). */
    public const FEATURES = [
        'petClinic'=>'Kedi-köpek (pet) kliniği','livestock'=>'Büyükbaş, koyun, keçi (sürü sağlığı, arınma, üreme, süt)',
        'inbox'=>'Sohbet (WhatsApp, Instagram, Facebook, Telegram, SMS, e-posta)','phoneGateway'=>'Telefon bağlantısı (kendi hattından SMS ve WhatsApp)',
        'reminders'=>'Otomatik hatırlatmalar','bulkMessages'=>'Toplu mesaj','permits'=>'Müşteri onay formu (KVKK ve ileti izni)',
        'consents'=>'Dijital onam ve imza','edocs'=>'e-Fatura / e-Arşiv / e-SMM','bridge'=>'ATS (aşı takip) ve İTS (ilaç takip) · Bakanlık kayıtları',
        'icu'=>'Yoğun bakım panosu','surgery'=>'Ameliyat modülü','homeCare'=>'Evden takip','homeVisit'=>'Eve hizmet',
        'webSite'=>'Web sitesi oluşturucu','onlineBooking'=>'Web randevu','vebot'=>'VeBot asistan','voice'=>'Sesli komut',
        'xray'=>'Röntgen yapay zekâ yorumu','dicom'=>'DICOM görüntüleyici','labAi'=>'Laboratuvar yorum desteği','calculators'=>'Klinik hesaplayıcılar',
        'taskBoard'=>'İş takibi panosu','commission'=>'Prim raporu','debtReminders'=>'Borç hatırlatma','bulkPrice'=>'Toplu fiyat ve Excel',
        'invoiceImport'=>'Faturadan stok','okc'=>'Yazar kasa (ÖKC)','devices'=>'Laboratuvar ve görüntüleme cihazları (hemogram, biyokimya, kan gazı, idrar, röntgen, ultrason, MR)',
        'soap'=>'Gelişmiş SOAP muayene ve imzalı kayıt (BCS/MCS, ağrı, problem listesi, ayırıcı tanı, düzeltme eki)','dental'=>'Diş şeması (köpek ve kedi, Triadan numaralama)',
        'careTeam'=>'Ortak sahip, bakım veren ve ödeme sorumlusu (süreli erişim)','referral'=>'Sevk, ikinci görüş ve otomatik vaka özeti','chronic'=>'Kronik hastalık takibi ve bakım koçu (hasta sahibi günlüğü)',
        'splitPay'=>'Bölünmüş ödeme (tek satışa birden çok yöntemle tahsilat)','posRecon'=>'POS gün sonu mutabakatı','quotes'=>'Tedavi seçenekleri ve fiyat teklifi (hasta sahibi onayı)',
        'radar'=>'Klinik radar (dikkat gerektiren hastalar)','qualityReports'=>'Kalite raporları (kayıt, önleyici bakım, ilaç güvenliği, finans)','staffOps'=>'Ekip yükü ve personel becerileri',
        'emergencyCard'=>'Acil durum QR kartı (hasta sahibi ve klinik)','offline'=>'Bağlantısız çalışma (internet kesilince kayıtları görüntüleme)','qualityNetwork'=>'Klinik kalite ağı (anonim karşılaştırma)',
        'openApi'=>'Açık API (salt okuma) ve webhook',
        'queue'=>'Sıramatik (bekleme salonu sırası, TV ekranı ve kiosk)',
        'vaccinePacks'=>'Aşı paketleri (peşin satış, dozdan düşme, kalan doz)',
        'cashBoxes'=>'Çoklu kasa ve gün sonu (kasalar, aktarım, sayım, Z raporu)',
        'staffHr'=>'İzin, vardiya ve mesai (izin talebi/onayı, vardiya planı, giriş-çıkış)',
        'bossBoard'=>'Patron ekranı (yöneticinin tek bakış günlük özeti, hedef ve uyarılar)',
        'iys'=>'İYS ticari ileti onayları (İYS\'ye otomatik bildirim, ret takibi)',
    ];
    /** Hasta sahibi portalında gösterilebilecek bölümler. Yeni bölümler (evden takip, borç, belgeler) varsayılan olarak açıktır. */
    public const CUSTOMER_SECTIONS = ['vaccines','appointments','shares','exam','lab','xray','homeCare','balance','documents'];
    public const CUSTOMER_DEFAULT_ON = ['homeCare','balance','documents'];

    /**
     * Bir işin olmazsa olmazları: satış yapan kişi kataloğu ve müşteriyi görmeden satış giremez; satışın
     * tahsilatı (Tahsilat izni) eski kayıtlarda Muhasebe veya Satış izninden türetilir. Açıkça verilen daha yüksek
     * izin hiçbir zaman düşürülmez; açıkça "Kapalı" seçilmiş Tahsilat izni korunur.
     */
    private static function implied(object $modules): void
    {
        $rank=['none'=>0,'read'=>1,'write'=>2];
        $at=static fn(string $key)=>$rank[$modules->$key ?? 'none'] ?? 0;
        $raise=static function(string $key,string $to) use($modules,$rank,$at): void { if ($at($key)<$rank[$to]) $modules->$key=$to; };
        if (!isset($modules->collections)) $modules->collections=array_search(max($at('expenses'),$at('sales')),$rank,true);
        if ($at('sales')>=1) { $raise('products','read'); $raise('clients','read'); }
        if ($at('collections')>=1) $raise('sales','read');
    }

    /** Özellik erişimi: paket kapatmışsa kimse kullanamaz; bayi yöneticisi pakete kadar, şube/personel kendi izni kadar (izin yoksa açık). */
    public static function feature(array $actor,string $key,bool $write=false): bool
    {
        // Pet kliniği kapalı bir paket yalnız büyükbaş paketinde anlamlıdır; ikisi birden kapanırsa pet açık kalır (yanlışlıkla boş panel olmaz).
        if ($key==='petClinic') return ($actor['packageFeatures']['petClinic'] ?? true)!==false || ($actor['packageFeatures']['livestock'] ?? false)!==true;
        if (!isset(self::FEATURES[$key]) || ($actor['packageFeatures'][$key] ?? true)===false) return false;
        // Büyükbaş alanı yalnız paketinde açıkça satın alınmışsa açılır; paket ayarı olmayan (geliştirme/eski) kurulumlarda açıktır.
        if ($key==='livestock' && isset($actor['packageFeatures']) && is_array($actor['packageFeatures']) && ($actor['packageFeatures']['livestock'] ?? false)!==true) return false;
        if (($actor['role'] ?? '')==='dealer') return true;
        if (!in_array($actor['role'] ?? '',['branch','staff'],true)) return false;
        $grants=json_decode($actor['modules'] ?? '{}',true) ?: [];
        $value=$grants[$key] ?? 'write';
        return $write ? $value==='write' : in_array($value,['read','write'],true);
    }

    public const DELETE_GRANTS = [
        'patients'=>'deletePatients','clients'=>'deleteClients','appointments'=>'deleteAppointments',
        'products'=>'deleteProducts','sales'=>'deleteSales','collections'=>'deleteCollections','initialPayments'=>'deleteCollections',
        'expenses'=>'deleteCash','payments'=>'deleteCash',
        'messages'=>'deleteMessages','templates'=>'deleteTemplates','stays'=>'deletePatients',
    ];
    public const ACTION_GRANTS = [
        ...self::DELETE_GRANTS,'homeVisit'=>'deleteHomeVisit','overviewSales'=>'overviewSales',
        'smsSend'=>'smsSend','whatsappSend'=>'whatsappSend','smsHistory'=>'smsHistory','whatsappHistory'=>'whatsappHistory',
        'backup'=>'backup','dataImport'=>'dataImport','spreadsheet'=>'spreadsheet','cashCorrect'=>'cashCorrect',
    ];

    public static function action(array $actor,string $grant,bool $write=false): bool
    {
        if ($actor['role']==='dealer') return true;
        if (!in_array($actor['role'],['branch','staff'],true)) return false;
        $value=self::modules($actor)->$grant??'none';
        return $write?$value==='write':in_array($value,['read','write'],true);
    }

    public static function deleteAllowed(array $actor,string $collection): bool
    {
        // İş Takibi: tamamlanan görevi yalnız bayi ve şube yöneticisi siler (arşiv yok).
        if ($collection==='tasks') return in_array($actor['role'],['dealer','branch'],true) && self::allowed($actor,'tasks',true);
        // Aşı ve takip kaydı: modülde yazma + (bayi/şube yöneticisi ya da randevu silme yetkisi olan personel).
        if ($collection==='followups') return self::allowed($actor,'followups',true) && (in_array($actor['role'],['dealer','branch'],true) || self::action($actor,'deleteAppointments',true));
        if ($collection==='clinicNotes') return in_array($actor['role'],['dealer','branch','staff'],true);
        $grant=self::DELETE_GRANTS[$collection]??'';
        if ($grant==='' || !self::action($actor,$grant,true)) return false;
        if ($collection==='initialPayments') return self::allowed($actor,'sales',true) && self::allowed($actor,'collections',true);
        return self::allowed($actor,$collection,true);
    }
    public static function branch(object $state,string $id): ?object
    {
        foreach ($state->branches ?? [] as $row) if ($row->id === $id && ($row->status ?? '') !== 'Pasif') return $row;
        return null;
    }
    public static function valid(array $actor,?object $state): bool
    {
        if (!$state) return $actor['role'] === 'dealer';
        if ($actor['role'] === 'dealer') return true;
        $branch=self::branch($state,$actor['branch_id']);
        if (!$branch) return false;
        if ($actor['role'] !== 'customer') return in_array($actor['role'],['staff','branch'],true);
        foreach ($state->clients ?? [] as $client) {
            if ($client->id === $actor['customer_id'] && $client->branch === (($branch->sharedWith ?? '') ?: $branch->id) &&
                DealerLogin::normalizePhone($client->phone ?? '') === $actor['identifier']) return true;
        }
        return false;
    }
    public static function modules(array $actor): object
    {
        $modules=json_decode($actor['modules'] ?? '{}',false,32,JSON_THROW_ON_ERROR);
        if (in_array($actor['role'] ?? '',['branch','staff'],true)) self::implied($modules);
        foreach ($actor['packageModules'] ?? [] as $key=>$cap) {
            if ($actor['role']==='dealer' || $cap==='none') $modules->$key=$cap;
            elseif ($cap==='read' && ($modules->$key ?? '')==='write') $modules->$key='read';
        }
        if (in_array($actor['role'] ?? '',['dealer','branch','staff'],true)) {
            foreach (array_keys(self::FEATURES) as $key) {
                $modules->$key=self::feature($actor,$key,true)?'write':(self::feature($actor,$key)?'read':'none');
            }
        } elseif (($actor['role'] ?? '')==='customer') {
            foreach (self::CUSTOMER_DEFAULT_ON as $key) if (!isset($modules->$key)) $modules->$key='read';
        }
        return $modules;
    }
    public static function module(string $collection): ?string
    {
        foreach(self::MODULES as $module=>$keys) if(in_array($collection,$keys,true)) return $module;
        return null;
    }
    public static function allowed(array $actor,string $collection,bool $write=false): bool
    {
        if ($actor['role']==='dealer' && (!isset($actor['packageModules']) || self::module($collection)===null)) return !in_array($collection,['users','dealers'],true);
        if (!in_array($actor['role'],['dealer','branch','staff'],true)) return false;
        // Notlar ve alınacaklar: kliniğin ortak listesi; tüm ekip (bayi, şube yöneticisi, personel) ekler, düzenler, siler.
        if($collection==='clinicNotes') return true;
        // İş takibi panosu: klinik ekibinin ortak listesi; "İş takibi panosu" izni kapalıysa görülmez ve değiştirilemez.
        if($collection==='tasks') return self::feature($actor,'taskBoard',$write);
        // Ameliyat kayıtları hasta modülüne bağlıdır ama "Ameliyat modülü" izni kapalıysa erişilemez.
        if($collection==='surgeries' && !self::feature($actor,'surgery',$write)) return false;
        $module=self::module($collection);
        $grant=self::modules($actor)->{$module ?? ''} ?? 'none';
        return $write ? $grant==='write' : in_array($grant,['read','write'],true);
    }
    public static function visible(object $state,array $actor): object
    {
        if (!self::valid($actor,$state) || $actor['role']==='customer') throw new RuntimeException('Klinik erişimi doğrulanamadı.',403);
        if ($actor['role']==='dealer') {
            $out=clone $state;
            foreach (self::MODULES as $collections) foreach ($collections as $key) {
                if (isset($out->$key) && !self::allowed($actor,$key)) $out->$key=[];
            }
            return $out;
        }
        $branch=self::branch($state,$actor['branch_id']);
        $dataId=$branch->sharedWith ?? $branch->id;
        if ($dataId==='') $dataId=$branch->id;
        $out=(object)['version'=>1,'demo'=>false,'branches'=>[$branch],'preferences'=>$state->preferences];
        foreach ($state as $key=>$rows) {
            if (!is_array($rows) || $key==='branches') continue;
            $out->$key=self::allowed($actor,$key)?array_values(array_filter($rows,fn($r)=>($r->branch ?? '')===$dataId)):[];
        }
        return $out;
    }
}
