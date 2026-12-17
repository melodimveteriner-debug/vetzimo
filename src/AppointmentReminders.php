<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

require_once __DIR__.'/SmsCompliance.php';
require_once __DIR__.'/PatientIdentity.php';

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

final class AppointmentReminders
{
    public function __construct(private readonly PDO $db) {}

    public static function jobs(object $state, string $clinic, int $now): array
    {
        $prefs = $state->preferences ?? (object)[];
        $branches = array_column($state->branches ?? [], null, 'id');
        $patients = array_column($state->patients ?? [], null, 'id');
        $clients = array_column($state->clients ?? [], null, 'id');
        $zone = new DateTimeZone('Europe/Istanbul');
        $today = (new DateTimeImmutable('@'.$now))->setTimezone($zone)->format('Y-m-d');
        // {klinik}: Ayarlar'daki klinik adı (yazdırma şablonlarıyla aynı), yoksa bayi hesabının adı.
        $clinic = self::clinicName((string)($prefs->clinic ?? ''), null) ?: $clinic;
        $jobs = [];
        // Mesaj Şablonları (#templates): hatırlatıcıda kanal başına seçilen şablon kullanılır.
        $templates = [];
        foreach ($state->templates ?? [] as $t) if (is_object($t) && isset($t->id) && trim((string)($t->message ?? '')) !== '') $templates[(string)$t->id] = $t;
        $defaults = [
            'appointments'=>'{hasta} için randevunuz {tarih}. {klinik}',
            'followups'=>'{hasta} için {tarih} tarihinde {islem} aşısı planlandı. {klinik}',
            'followupsOther'=>'{hasta} için {tarih} tarihinde {islem} planlandı. {klinik}',
            'patientBirthday'=>'{hasta} için mutlu yıllar dileriz. {klinik}',
            'customerBirthday'=>'Sayın {musteri}, doğum gününüz kutlu olsun. {klinik}',
        ];
        foreach (['appointments'=>'appointments','followups'=>'followups','followupsOther'=>'followups','patientBirthday'=>'patients','customerBirthday'=>'clients'] as $kind=>$collection) {
            $setting = 'customerReminder_'.$kind.'_';
            $legacy = $kind==='appointments' && !isset($prefs->{$setting.'mode'});
            // Parazit / kontrol (ultrason, röntgen vb.) / diğer takipler: kendi ayarı kaydedilene kadar aşı hatırlatıcısının
            // gönderim modu, süresi ve kanalları geçerlidir (metin ve şablon kendine özgüdür, "aşısı" yazmaz).
            $own = static fn(string $k) => $prefs->{$setting.$k} ?? ($kind==='followupsOther' && !isset($prefs->{$setting.'mode'}) ? ($prefs->{'customerReminder_followups_'.$k} ?? null) : null);
            if (($own('mode') ?? ($legacy && ($prefs->reminder_appointments ?? '')==='Evet' ? 'auto' : 'off'))!=='auto') continue;
            $birthday = str_ends_with($kind,'Birthday');
            foreach ($state->$collection ?? [] as $row) {
                if ($kind==='appointments' && !in_array($row->status ?? '', ['Planlandı','Onaylandı','Bekliyor'],true)) continue;
                if ($kind==='followups' && (($row->kind ?? '')!=='Aşı' || ($row->status ?? '')!=='Planlandı' || !empty($row->done))) continue;
                if ($kind==='followupsOther' && (($row->kind ?? '')==='Aşı' || ($row->kind ?? '')==='' || ($row->status ?? '')!=='Planlandı' || !empty($row->done))) continue;
                $branch = $branches[$row->branch] ?? null;
                if (!$branch || ($branch->status ?? '')==='Pasif') continue;
                if ($birthday && (substr($row->birth ?? '',5)!==substr($today,5) || ($row->birth ?? '') >= $today)) continue;
                $due = $birthday ? $today.' '.($prefs->{$setting.'schedule'} ?? '10:00') :
                    ($row->date ?? '').' '.($kind==='followups' || $kind==='followupsOther' ? '09:00' : ($row->time ?? ''));
                $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i',$due,$zone);
                if (!$date || $date->format('Y-m-d H:i')!==$due) continue;
                $at = $date->getTimestamp();
                $hours = max(1,min(168,(int)($own('schedule') ?? 24)));
                if ($birthday ? $at>$now : ($at<=$now || $at>$now+$hours*3600)) continue;
                $patient = $kind==='patientBirthday' ? $row : ($patients[$row->patient ?? ''] ?? null);
                if (!empty($row->patient) && (!$patient || $patient->branch!==$row->branch)) continue;
                $client = $kind==='customerBirthday' ? $row : ($clients[$patient ? ($patient->owner ?? '') : ($row->client ?? '')] ?? null);
                if (!$client || $client->branch!==$row->branch) continue;
                // Pasife alınmış hasta veya hasta sahibine otomatik hatırlatma gönderilmez.
                if (($client->status ?? '')==='Pasif' || ($patient->status ?? '')==='Pasif' || PatientIdentity::inactive($patient)) continue;
                $phone = DealerLogin::normalizePhone($client->phone ?? '');
                // Saat yalnız gerçek saati olan kayıtta (randevu) yazılır; aşı/takip ve doğum günü yalnız tarihtir.
                // Şablonda {saat} ayrıca kullanılmışsa {tarih} yalnız tarih olur (saat iki kez yazılmaz).
                $template = (string)($prefs->{$setting.'text'} ?? $defaults[$kind]);
                $timed = $kind==='appointments';
                $time = $timed ? $date->format('H:i') : '';
                $dateText = $date->format($timed && !str_contains($template,'{saat}') ? 'd.m.Y H:i' : 'd.m.Y');
                $parameters = array_map(static fn(string $value): string => trim(preg_replace('/\s+/u',' ',$value) ?? ''),
                    [$patient->name ?? $client->name,$dateText,self::clinicName($clinic,$branch)]);
                if (in_array('',$parameters,true)) continue;
                $vars = [
                    '{musteri}'=>$client->name,'{hasta}'=>$parameters[0],'{tarih}'=>$parameters[1],'{saat}'=>$time,
                    '{islem}'=>($row->title ?? $row->service ?? '') ?: ($kind==='followupsOther' ? self::followupLabel((string)($row->kind ?? '')) : ''), '{klinik}'=>$parameters[2],'{sube}'=>(string)($branch->name ?? ''),
                    // Mesaj Şablonları sayfasının alanları
                    '{sahip}'=>$client->name,'{asi}'=>$row->title ?? $row->service ?? '','{asi_tarihi}'=>$date->format('d.m.Y'),
                    '{klinik_telefon}'=>trim((string)(($branch->phone ?? '') ?: ($prefs->phone ?? ''))),'{bakiye}'=>'','{tutar}'=>'',
                ];
                $message = strtr($template,$vars);
                foreach (['sms','whatsapp','email'] as $channel) {
                    $permission = $channel==='email' ? 'emailPermission' : $channel;
                    if (($client->$permission ?? '')!=='Var') continue;
                    // Doğum günü kutlaması ticari iletidir: SMS/WhatsApp yalnız ticari ileti onayı (İYS) olan kişiye gider.
                    if ($birthday && $channel!=='email' && ($client->marketingConsent ?? '')!=='Var') continue;
                    if (($own($channel) ?? ($legacy ? ($prefs->{'reminder_'.$channel} ?? '') : ''))!=='Evet') continue;
                    if ($channel==='email' ? !filter_var($client->email ?? '',FILTER_VALIDATE_EMAIL) : !$phone) continue;
                    $chosen = self::pickTemplate($templates,$kind,$channel,(string)($prefs->{$setting.($channel==='whatsapp' ? 'tplWhatsapp' : 'tplSms')} ?? ''),(string)$row->branch);
                    $text = $chosen ? trim(preg_replace('/[ \t]+/u',' ',strtr((string)$chosen->message,$vars)) ?? '') : $message;
                    $jobs[] = ['appointment'=>$row->id,'kind'=>$kind,'branch'=>$row->branch,'due'=>$due,'phone'=>$phone,
                        'email'=>$client->email ?? '', 'channel'=>$channel,'parameters'=>$parameters,'message'=>$text,'template'=>$chosen ? (string)$chosen->id : '',
                        'waTemplate'=>$prefs->{$setting.'waTemplate'} ?? '','birthday'=>$birthday,
                        // Saatsiz kayıtlar (aşı) o gün akşama kadar geçerli: gönderim penceresi (ör. 10:00) sabahki
                        // iç saatten (09:00) sonra açılsa da mesaj süresi dolmadan gider.
                        'expires'=>$birthday || !$timed ? substr($due,0,10).' 21:00' : $due];
                }
            }
        }
        // Gebelik / doğum takibi: ultrason (30. gün), röntgen (45. gün), doğumdan 1 gün önce ve aylık parazit hatırlatmaları.
        // Klinik kapatmadıkça açıktır; SMS/WhatsApp müşteri izni varsa gider, uygulama bildirimi her zaman gönderilir.
        $setting='customerReminder_pregnancy_';
        if (($prefs->{$setting.'mode'} ?? 'auto')==='auto' && class_exists(Pregnancy::class)) {
            foreach ($state->_pregnancies ?? [] as $plan) {
                if (!empty($plan['ended'])) continue;
                $patient=$patients[$plan['patient']] ?? null;
                if (!$patient || PatientIdentity::inactive($patient)) continue;
                $branch=$branches[$patient->branch ?? ''] ?? null;
                if (!$branch || ($branch->status ?? '')==='Pasif') continue;
                $client=$clients[$patient->owner ?? ''] ?? null;
                if (!$client) continue;
                $phone=DealerLogin::normalizePhone($client->phone ?? '');
                foreach (Pregnancy::milestones($plan) as [$milestone,$day]) {
                    $due=$day.' 18:00';
                    $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$due,$zone);
                    if (!$date) continue;
                    $at=$date->getTimestamp();
                    if ($at<=$now || $at>$now+10*3600) continue;
                    $type=str_starts_with($milestone,'parasite')?'parasite':$milestone;
                    $message=strtr($prefs->{$setting.$type.'_text'} ?? Pregnancy::TEMPLATES[$type],['{hasta}'=>$patient->name ?? '','{musteri}'=>$client->name ?? '','{klinik}'=>self::clinicName($clinic,$branch),'{sube}'=>(string)($branch->name ?? ''),'{tarih}'=>$date->format('d.m.Y'),'{saat}'=>'']);
                    $parameters=[$patient->name ?? '',$date->format('d.m.Y'),self::clinicName($clinic,$branch)];
                    $base=['appointment'=>'preg:'.$patient->id.':'.$plan['mating'].':'.$milestone,'kind'=>'pregnancy','branch'=>$patient->branch,'due'=>$due,'phone'=>$phone,
                        'email'=>$client->email ?? '','parameters'=>$parameters,'message'=>$message,'waTemplate'=>$prefs->{$setting.'waTemplate'} ?? '','birthday'=>false,'expires'=>$day.' 21:00',
                        'client'=>$client->id ?? '','title'=>['us'=>'Ultrason zamanı','xray'=>'Röntgen zamanı','birth'=>'Küçük patiler yakında','parasite'=>'Parazit uygulaması'][$type]];
                    $jobs[]=$base+['channel'=>'app'];
                    foreach (['sms','whatsapp'] as $channel) {
                        if (($client->$channel ?? '')!=='Var' || !$phone) continue;
                        if (($prefs->{$setting.$channel} ?? 'Evet')!=='Evet') continue;
                        $jobs[]=$base+['channel'=>$channel];
                    }
                }
            }
        }
        usort($jobs, static fn(array $a,array $b): int => strcmp($a['due'],$b['due']));
        return $jobs;
    }

    /** Hatırlatma türüne göre Mesaj Şablonları'ndaki şablonu anahtar kelimeyle tanır. */
    private const TEMPLATE_WORDS = [
        'appointments'=>['randevu'], 'followups'=>['aşı','asi'], 'followupsOther'=>['kontrol','parazit','takip'], 'patientBirthday'=>['doğum gün','dogum gun'],
        'customerBirthday'=>['doğum gün','dogum gun'], 'welcome'=>['hoş geldin','hos geldin','hoşgeldin'],
        'balance'=>['bakiye','borç','borc','tahsilat'],
    ];

    /**
     * Gönderilecek şablon: elle seçilen şablon; seçim "ozel" ise yok (özel metin); seçim boşsa (Otomatik)
     * Mesaj Şablonları'nda adı/kategorisi hatırlatma türüne uyan şablon. Aynı kanalın şablonu, aynı şubenin
     * şablonu ve "yaklaşan" adlı aşı şablonu önceliklidir; "geciken" aşı şablonu yaklaşan aşıya kullanılmaz.
     */
    public static function pickTemplate(array $templates, string $kind, string $channel, string $selected, string $branch=''): ?object
    {
        if ($selected==='ozel') return null;
        if ($selected!=='' && isset($templates[$selected])) return $templates[$selected];
        $words = self::TEMPLATE_WORDS[$kind] ?? null;
        if (!$words) return null;
        $low = static fn(string $v): string => mb_strtolower(strtr($v,['İ'=>'i','I'=>'ı']),'UTF-8');
        $best = null; $score = 0;
        foreach ($templates as $t) {
            $text = $low((string)($t->name ?? '').' '.(string)($t->category ?? ''));
            $hit = false;
            foreach ($words as $w) if (str_contains($text,$w)) { $hit = true; break; }
            if (!$hit) continue;
            if ($kind==='followups' && (str_contains($text,'geciken') || str_contains($text,'gecikmiş'))) continue;
            if ($kind==='appointments' && str_contains($text,'aşı')) continue;
            if ($kind==='followupsOther' && (str_contains($text,'aşı') || str_contains($text,'asi') || str_contains($text,'geciken') || str_contains($text,'gecikmiş'))) continue;
            $tc = $low((string)($t->channel ?? 'SMS'));
            $value = 10 + ($tc===$channel ? 4 : ($channel==='email' ? 1 : 0))
                + ((string)($t->branch ?? '')===$branch ? 2 : 0)
                + (str_contains($text,'yaklaşan') || str_contains($text,'hatırlat') ? 1 : 0);
            if ($value > $score) { $best = $t; $score = $value; }
        }
        return $best;
    }

    /** Adı yazılmamış parazit/kontrol takibinde {islem} yerine geçen okunur ad. */
    private static function followupLabel(string $kind): string
    {
        return ['Parazit'=>'parazit uygulaması','Kontrol'=>'kontrol','Diğer'=>'takip'][$kind] ?? 'takip';
    }

    /** Mesajlardaki {klinik}: kliniğin (bayi hesabının) adı; şube adı ("Merkez") yalnız {sube} ile yazılır. */
    public static function clinicName(string $clinic, ?object $branch): string
    {
        $clinic = trim(preg_replace('/\s+/u',' ',$clinic) ?? '');
        return $clinic !== '' ? $clinic : trim((string)($branch->name ?? ''));
    }

    /**
     * Telefon/VetZimo yolundaki "reddedildi" hatırlatma yeniden kuyruğa alınabilir mi? Kuyruk kaydı referansını döndürür
     * (ilk deneme: anahtarın kendisi; sonraki: anahtar + ":rN"), devam edilmeyecekse ''. En çok 2 yeniden deneme.
     */
    private function resumable(array $prev, string $key, string $partner): string
    {
        if (($prev['status'] ?? '') !== 'rejected') return '';
        $reference = (string)($prev['provider_reference'] ?? '');
        // Yalnız kalıcı ret (422: geçersiz/demo numara, geçersiz mesaj) yeniden denenmez. Teknik hata (veritabanı, sunucu, eksik
        // tablo vb.) kalıcı sayılmaz: hatırlatma saati geçmediyse sonraki taramada yeniden kuyruğa alınır.
        if ($reference === 'err:422') return '';
        $q = $this->db->prepare("SELECT source_ref,status,error FROM phone_outbox WHERE partner_id=? AND source='reminder' AND (source_ref=? OR source_ref LIKE CONCAT(?,':r%')) ORDER BY id");
        $q->execute([$partner, $key, $key]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return $key; // eski sürümde kuyruğa alınamadan reddedilmiş: ilk kez kuyruğa alınır
        if (count($rows) > 2) return '';
        foreach ($rows as $r) if (in_array($r['status'], ['queued', 'claimed', 'sent', 'unknown'], true)) return '';
        $last = end($rows);
        $retry = ($last['status'] === 'cancelled' && str_starts_with((string)$last['error'], 'VetZimo SMS\'e geçildi'))
            || $last['status'] === 'failed'
            // Süresi dolan (ör. gönderim saati penceresi kaçırılan) hatırlatma, randevu/aşı saati henüz gelmediyse yeniden denenir.
            || $last['status'] === 'expired';
        return $retry ? $key.':r'.count($rows) : '';
    }

    /**
     * @param string|null $only yalnız bu bayi (istek sonrası pompa: zamanlanmış görev çalışmasa da hatırlatmalar kuyruğa girer).
     */
    public function run(array $connections, int $now, ?Notifications $notifications=null, ?string $only=null): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('cURL gerekli.');
        $lock = $this->db->query("SELECT GET_LOCK(CONCAT('vetnet-reminders-', MD5(DATABASE())), 0)")->fetchColumn();
        $stats = ['accepted'=>0, 'rejected'=>0, 'unknown'=>0];
        if ((int)$lock !== 1) return $stats;
        try {
            $read = $this->db->prepare('SELECT name FROM partner_account WHERE id=? AND active=1');
            $workspaces = new WorkspaceRepository($this->db);
            $exists = $this->db->prepare('SELECT status,provider_reference,UNIX_TIMESTAMP(created_at) AS made FROM clinic_appointment_reminder WHERE dispatch_key=?');
            $claim = $this->db->prepare("INSERT INTO clinic_appointment_reminder (dispatch_key,status) VALUES (?,'sending')");
            $finish = $this->db->prepare('UPDATE clinic_appointment_reminder SET status=?,provider_reference=? WHERE dispatch_key=?');
            $deadline = microtime(true) + 240;
            $refresh = $this->db->prepare("UPDATE phone_outbox SET body=?,expires_at=? WHERE source='reminder' AND (source_ref=? OR source_ref LIKE CONCAT(?,':r%')) AND partner_id=? AND status='queued'");
            // Telefon Bağlantısı açık klinikler: SMS kliniğin kendi hattından, WhatsApp kendi numarasından gider (sağlayıcı gerekmez).
            $gateway = class_exists(PhoneGateway::class) ? new PhoneGateway($this->db) : null;
            if ($only !== null) {
                // Tek bayi: yalnız onun yolu ve ayarı (diğer bayiler bu çalışmada okunmaz).
                $connections = [$only => $connections[$only] ?? []];
                $one = $gateway ? $gateway->routeOne($only) : null;
                $routes = $one ? [$only => $one] : [];
                if (!$routes && $connections[$only] === []) {
                    $pq = $this->db->prepare('SELECT 1 FROM clinic_pregnancy WHERE partner_id=? AND ended IS NULL LIMIT 1');
                    try { $pq->execute([$only]); if (!$pq->fetchColumn()) return $stats; } catch (\PDOException) { return $stats; }
                }
            } else {
            $routes = $gateway ? $gateway->routesAll() : [];
            foreach ($routes as $partner => $route) $connections[$partner] ??= [];
            // Etkin gebelik takibi olan bayiler: uygulama bildirimi sağlayıcı olmadan da gider.
            try { foreach ($this->db->query('SELECT DISTINCT partner_id FROM clinic_pregnancy WHERE ended IS NULL')->fetchAll(PDO::FETCH_COLUMN) as $partner) $connections[$partner] ??= []; } catch (\PDOException) {}
            }
            // Çok bayide süre (240 sn) dolarsa hep aynı bayiler geride kalmasın: başlangıç her dakika kayar.
            if (count($connections) > 1) {
                $keys = array_keys($connections);
                $shift = intdiv($now, 60) % count($keys);
                $connections = array_replace(array_flip(array_merge(array_slice($keys, $shift), array_slice($keys, 0, $shift))), $connections);
            }
            $records = new ClinicRecords($this->db);
            foreach ($connections as $partner => $settings) {
              // Bir bayideki beklenmedik hata (bozuk kayıt vb.) diğer bayilerin hatırlatmalarını durdurmaz; sonucu kaydedilir.
              $scan = ['due'=>0, 'queued'=>0, 'already'=>0, 'credit'=>0, 'rejected'=>0, 'sent'=>0, 'waiting'=>0, 'closed'=>0, 'healed'=>0, 'failed'=>0, 'why'=>''];
              try {
                $read->execute([$partner]);
                $row = $read->fetch();
                if (!$row) continue;
                // Paket "Otomatik hatırlatmalar" özelliğini kapatmışsa bu bayiye hatırlatma gönderilmez.
                if ((((new Commerce($this->db))->packageActor(['partner_id'=>$partner,'role'=>'dealer']))['packageFeatures']['reminders'] ?? true) === false) continue;
                // Büyük klinikte tüm kayıtlar belleğe alınmaz: yalnız önümüzdeki 8 günün randevu/aşı kayıtları, bunların hasta ve
                // sahipleri, gebelik takibindeki hastalar ve bugünün doğum günleri okunur (bellek sınırında tarama sessizce durmaz).
                $plans = class_exists(Pregnancy::class) ? (new Pregnancy($this->db))->forPatients($partner) : [];
                $planPatients = array_values(array_map(static fn(array $p): string => (string)($p['patient'] ?? ''), array_filter($plans, static fn(array $p): bool => empty($p['ended']))));
                $state = $records->reminderState('partner:'.$partner, $now, $planPatients)
                    ?? $workspaces->load('partner:'.$partner)['state'];
                if (!$state) continue;
                $state->_pregnancies = $plans;
                // İmzalı müşteri onay formu varsa SMS/WhatsApp/e-posta izni olarak o esas alınır.
                if (class_exists(ClientPermit::class)) (new ClientPermit($this->db))->overlay($partner, $state->clients ?? []);
                // Telefon Bağlantısı'nda "SMS ve WhatsApp birlikte" açıksa otomatik hatırlatmalar iki kanaldan da gider.
                if (!empty($routes[$partner]['both']) && isset($state->preferences)) {
                    foreach (['appointments','followups','followupsOther','patientBirthday','customerBirthday'] as $kind) {
                        if (($state->preferences->{'customerReminder_'.$kind.'_mode'} ?? '')==='auto' &&
                            (($state->preferences->{'customerReminder_'.$kind.'_sms'} ?? '')==='Evet' || ($state->preferences->{'customerReminder_'.$kind.'_whatsapp'} ?? '')==='Evet')) {
                            $state->preferences->{'customerReminder_'.$kind.'_sms'}='Evet';
                            $state->preferences->{'customerReminder_'.$kind.'_whatsapp'}='Evet';
                        }
                    }
                }
                foreach (self::jobs($state, $row['name'], $now) as $job) {
                    if (microtime(true) > $deadline) return $stats;
                    if ($job['channel']==='app') {
                        // Hasta sahibi uygulamasına bildirim (Hasta sahibi hesabı varsa).
                        $key = hash('sha256', json_encode([$partner,$job['appointment'],'app'], JSON_THROW_ON_ERROR));
                        $exists->execute([$key]);
                        if ($exists->fetchColumn() || !class_exists(AppHub::class)) continue;
                        $claim->execute([$key]);
                        $members=$this->db->prepare("SELECT m.id,m.account_id FROM identity_membership m JOIN identity_account a ON a.id=m.account_id AND a.blocked=0
                            WHERE m.partner_id=? AND m.customer_id=? AND m.role='customer' AND m.status='active'");
                        $members->execute([$partner,$job['client']]);
                        $hub=new AppHub($this->db,[]);$sent=false;
                        foreach ($members->fetchAll() as $m) $sent=$hub->notify($m['account_id'],$m['id'],'customer','vaccines',$job['title'],$job['message'],'/hasta-sahibi','preg:'.$key,$now) || $sent;
                        $finish->execute([$sent?'accepted':'rejected','app',$key]);
                        $stats[$sent?'accepted':'rejected']++;
                        continue;
                    }
                    // Doğum günü kutlaması ticari iletidir (İYS 11): SMS'e klinik adı + ücretsiz ret satırı eklenir.
                    if (!empty($job['birthday']) && $job['channel']==='sms') $job['message'] = SmsCompliance::commercial((string)$job['message'], (string)($job['parameters'][2] ?? $row['name']), $optOut ??= SmsCompliance::optOut($this->db));
                    $provider = $settings[$job['channel']] ?? null;
                    $email = $job['channel']==='email';
                    $viaPhone = !$email && $gateway && !empty($routes[$partner][$job['channel']]);
                    if (!$viaPhone && ($email ? (!$notifications || !$notifications->settings()['smtpEnabled']) : !is_array($provider))) continue;
                    if (!$job['birthday'] && (strtotime($job['due'].' +03:00') ?: 0) <= time()) continue;
                    $scan['due']++;
                    $key = hash('sha256', json_encode([$partner,$job['branch'],$job['appointment'],($job['birthday'] ? substr($job['due'],0,10) : $job['due']),$job['channel'],...($job['kind']==='appointments'?[]:[$job['kind']])], JSON_THROW_ON_ERROR));
                    $exists->execute([$key]);
                    $prev = $exists->fetch(PDO::FETCH_ASSOC);
                    $ref = $key;
                    if ($prev && $viaPhone && $prev['status']==='sending' && (int)$prev['made'] < time()-900) {
                        // Takılı kalan kayıt: kuyruğa alınırken süreç yarıda kesilmiş (zaman aşımı/bellek). Kuyrukta canlı kaydı
                        // varsa "gönderildi/sırada" olarak işaretlenir, yoksa yeniden denenebilir hale getirilir; sonsuza dek "zaten
                        // sırada" sayılıp hiç gitmeyen hatırlatma kalmaz.
                        $live = $this->db->prepare("SELECT id FROM phone_outbox WHERE partner_id=? AND source='reminder' AND (source_ref=? OR source_ref LIKE CONCAT(?,':r%')) AND status IN ('queued','claimed','sent','unknown') ORDER BY id DESC LIMIT 1");
                        $live->execute([$partner, $key, $key]);
                        $liveId = $live->fetchColumn();
                        if ($liveId) $finish->execute(['accepted', 'phone:'.$liveId, $key]);
                        else $this->db->prepare("UPDATE clinic_appointment_reminder SET status='rejected',provider_reference='' WHERE dispatch_key=? AND status='sending'")->execute([$key]);
                        $exists->execute([$key]);
                        $prev = $exists->fetch(PDO::FETCH_ASSOC);
                        $scan['healed']++;
                    }
                    if ($prev) {
                        // Henüz gönderilmemiş (kuyrukta) hatırlatma güncel metin ve süreyle yenilenir: şablon/klinik adı
                        // düzeltmesi ya da eski "09:00" süresi yüzünden mesaj yanlış gitmez veya süresi dolmaz.
                        if ($viaPhone) $refresh->execute([$job['message'], strtotime(($job['expires'] ?? $job['due']).' +03:00') ?: null, $key, $key, $partner]);
                        // Yarım kalan hatırlatma devam eder: yol değişiminde (telefon → VetZimo SMS) kredi yetmediği için iptal edilen,
                        // kuyruğa alınamayıp "reddedildi" kalan ya da bir kez başarısız olan mesaj, randevu/aşı saati geçmediyse yeniden
                        // kuyruğa alınır. Kişinin elle iptal ettiği, aynı mesajın zaten gittiği ve geçersiz numara tekrar denenmez.
                        if (!$viaPhone || !($ref = $this->resumable($prev, $key, $partner))) { $scan['already']++; $scan[$this->stage($prev, $partner)]++; continue; }
                    }
                    if ($viaPhone) {
                        if ($prev) {
                            $again = $this->db->prepare("UPDATE clinic_appointment_reminder SET status='sending' WHERE dispatch_key=? AND status='rejected'");
                            $again->execute([$key]);
                            if ($again->rowCount() !== 1) continue;
                        } else $claim->execute([$key]);
                        try {
                            $expires = strtotime(($job['expires'] ?? $job['due']).' +03:00') ?: null;
                            $id = $gateway->enqueue($partner, $job['channel'], $job['phone'], $job['message'], 'reminder', $ref, 1, $now, $expires, '', !empty($job['birthday']) ? '11' : '');
                            $finish->execute(['accepted', 'phone:'.$id, $key]);
                            $stats['accepted']++; $scan['queued']++;
                        } catch (\Throwable $failure) {
                            if ($failure->getCode() === 429) {
                                // SMS kredisi/aylık hak yetmedi: kalıcı "reddedildi" yazılmaz; kredi yüklenince bir sonraki çalışmada
                                // (randevu saatine kadar) yeniden kuyruğa alınır.
                                if ($prev) $this->db->prepare("UPDATE clinic_appointment_reminder SET status='rejected' WHERE dispatch_key=? AND status='sending'")->execute([$key]);
                                else $this->db->prepare('DELETE FROM clinic_appointment_reminder WHERE dispatch_key=? AND status=\'sending\'')->execute([$key]);
                                $scan['credit']++;
                                continue;
                            }
                            $code = (int)$failure->getCode();
                            $finish->execute(['rejected', 'err:'.$code, $key]); $stats['rejected']++;
                            if ($code === 422) { $scan['rejected']++; continue; } // kalıcı ret (geçersiz numara vb.): yeniden denenmez
                            // Teknik hata: nedeni kaydedilir (ekranda görünür) ve hatırlatma sonraki taramada yeniden denenir.
                            $scan['failed']++;
                            $scan['why'] = mb_substr(get_class($failure).': '.$failure->getMessage(), 0, 110);
                            error_log('VetZimo hatırlatma kuyruğu ('.$partner.'): '.$scan['why']);
                        }
                        continue;
                    }
                    $request = $email ? null : self::request($provider, $job, $key);
                    if (!$email && $request === null) {
                        $stats['rejected']++;
                        continue;
                    }
                    $claim->execute([$key]);
                    if ($email) {
                        $reference = '';
                        try {
                            $notifications->send('smtp',$job['email'],'VetZimo klinik hatırlatması',$job['message'],true);
                            $status = 'accepted';
                        } catch (\Throwable $failure) {
                            if ($failure->getCode() === 429) {
                                // Kota doldu: kayıt geri alınır, hatırlatma bir sonraki çalışmada yeniden denenir.
                                $this->db->prepare('DELETE FROM clinic_appointment_reminder WHERE dispatch_key=? AND status=\'sending\'')->execute([$key]);
                                continue;
                            }
                            $status = 'unknown';
                        }
                    } else {
                        [$status,$reference] = self::send($request, $job['channel']);
                    }
                    $finish->execute([$status,$reference,$key]);
                    $stats[$status]++;
                    if ($status === 'accepted') $scan['queued']++; elseif ($status === 'rejected') $scan['rejected']++;
                }
                self::saveScan($this->db, (string)$partner, $now, $scan, '');
              } catch (\Throwable $e) {
                error_log('VetZimo hatırlatma taraması ('.$partner.'): '.get_class($e).': '.$e->getMessage());
                self::saveScan($this->db, (string)$partner, $now, $scan, get_class($e));
              }
            }
            return $stats;
        } finally {
            $this->db->query("SELECT RELEASE_LOCK(CONCAT('vetnet-reminders-', MD5(DATABASE())))");
        }
    }

    /** "Zaten sırada" sayılan hatırlatmanın gerçek durumu: gönderildi, kuyrukta bekliyor ya da kapandı (iptal/geçersiz/tekrar). */
    private function stage(array $prev, string $partner): string
    {
        $status = (string)($prev['status'] ?? '');
        if ($status === 'rejected') return 'closed';
        if ($status === 'sending') return 'waiting';
        $ref = (string)($prev['provider_reference'] ?? '');
        if (str_starts_with($ref, 'phone:')) {
            $q = $this->db->prepare('SELECT status FROM phone_outbox WHERE id=? AND partner_id=?');
            $q->execute([(int)substr($ref, 6), $partner]);
            $o = (string)$q->fetchColumn();
            if (in_array($o, ['queued', 'claimed'], true)) return 'waiting';
            if (in_array($o, ['failed', 'expired', 'cancelled'], true)) return 'closed';
        }
        return 'sent';
    }

    private static bool $scanTable = false;

    /** Bayinin son otomatik hatırlatma taraması (Telefon Bağlantısı ekranında gösterilir). */
    private static function saveScan(PDO $db, string $partner, int $now, array $scan, string $error): void
    {
        try {
            if (!self::$scanTable) {
                $db->exec('CREATE TABLE IF NOT EXISTS clinic_reminder_scan (partner_id VARCHAR(80) NOT NULL PRIMARY KEY, scanned_at INT UNSIGNED NOT NULL,
                    due INT UNSIGNED NOT NULL DEFAULT 0, queued INT UNSIGNED NOT NULL DEFAULT 0, already INT UNSIGNED NOT NULL DEFAULT 0,
                    credit INT UNSIGNED NOT NULL DEFAULT 0, rejected INT UNSIGNED NOT NULL DEFAULT 0, error VARCHAR(120) NOT NULL DEFAULT \'\',
                    last_queued_at INT UNSIGNED NOT NULL DEFAULT 0, detail VARCHAR(200) NOT NULL DEFAULT \'\') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
                // 269 sürümünde oluşturulan tabloya ayrıntı sütunu eklenir (zaten varsa hata yok sayılır).
                try { $db->exec("ALTER TABLE clinic_reminder_scan ADD COLUMN detail VARCHAR(200) NOT NULL DEFAULT ''"); } catch (\PDOException) {}
                self::$scanTable = true;
            }
            $detail = json_encode(['sent'=>$scan['sent'] ?? 0, 'waiting'=>$scan['waiting'] ?? 0, 'closed'=>$scan['closed'] ?? 0, 'healed'=>$scan['healed'] ?? 0]
                + (!empty($scan['failed']) ? ['failed'=>$scan['failed'], 'why'=>mb_substr((string)$scan['why'], 0, 110)] : []), JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
            if (mb_strlen((string)$detail) > 200) $detail = json_encode(['sent'=>$scan['sent'] ?? 0, 'waiting'=>$scan['waiting'] ?? 0, 'closed'=>$scan['closed'] ?? 0, 'healed'=>$scan['healed'] ?? 0, 'failed'=>$scan['failed'] ?? 0]);
            $db->prepare('INSERT INTO clinic_reminder_scan (partner_id,scanned_at,due,queued,already,credit,rejected,error,last_queued_at,detail) VALUES (?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE scanned_at=VALUES(scanned_at),due=VALUES(due),queued=VALUES(queued),already=VALUES(already),credit=VALUES(credit),
                rejected=VALUES(rejected),error=VALUES(error),last_queued_at=IF(VALUES(queued)>0,VALUES(scanned_at),last_queued_at),detail=VALUES(detail)')
                ->execute([$partner, $now, $scan['due'], $scan['queued'], $scan['already'], $scan['credit'], $scan['rejected'], mb_substr($error, 0, 120), $scan['queued'] > 0 ? $now : 0, $detail]);
        } catch (\PDOException) {}
    }

    /** @return array{at:int,due:int,queued:int,already:int,credit:int,rejected:int,error:string,lastQueued:int}|null */
    public static function lastScan(PDO $db, string $partner): ?array
    {
        try {
            $q = $db->prepare('SELECT * FROM clinic_reminder_scan WHERE partner_id=?');
            $q->execute([$partner]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException) { return null; }
        if (!$r) return null;
        $detail = (array)json_decode((string)($r['detail'] ?? ''), true);
        return ['at'=>(int)$r['scanned_at'], 'due'=>(int)$r['due'], 'queued'=>(int)$r['queued'], 'already'=>(int)$r['already'],
            'credit'=>(int)$r['credit'], 'rejected'=>(int)$r['rejected'], 'error'=>$r['error'] !== '' ? 'error' : '', 'lastQueued'=>(int)$r['last_queued_at']]
            + array_map('intval', array_intersect_key($detail, ['sent'=>1, 'waiting'=>1, 'closed'=>1, 'healed'=>1, 'failed'=>1]))
            + (isset($detail['why']) ? ['why'=>mb_substr((string)$detail['why'], 0, 110)] : []);
    }

    public static function request(array $provider, array $job, string $key): ?array
    {
        [$patient,$date,$clinic] = $job['parameters'];
        if (DemoSeed::fakePhone((string)($job['phone'] ?? ''))) return null; // demo örnek numarası: gönderilmez
        if ($job['channel'] === 'sms') {
            $account = $provider['account'] ?? '';
            $password = $provider['password'] ?? '';
            $sender = $provider['sender'] ?? '';
            if (!preg_match('/\A[1-9][0-9]{9}\z/', $account) || $password === '' ||
                !preg_match("/\A[A-Za-z0-9ÇĞİÖŞÜçğıöşü .&'()-]{3,11}\z/u", $sender)) return null;
            return ['https://api.netgsm.com.tr/sms/rest/v2/send', 'Basic '.base64_encode($account.':'.$password),
                ['msgheader'=>$sender, 'encoding'=>'UNICODE', 'iysfilter'=>!empty($job['birthday'])?'11':'0', 'referansID'=>substr($key,0,32),
                    'messages'=>[['no'=>substr($job['phone'],3), 'msg'=>SmsCompliance::clean((string)($job['message'] ?? "$patient için randevunuz $date. $clinic"))]]]];
        }
        $version = $provider['version'] ?? '';
        $phoneId = $provider['phoneId'] ?? '';
        $token = $provider['token'] ?? '';
        $template = ($job['waTemplate'] ?? '') ?: (($job['kind'] ?? 'appointments')==='appointments' ? ($provider['template'] ?? '') : '');
        $language = $provider['language'] ?? 'tr';
        if (!preg_match('/\Av[0-9]{1,3}\.0\z/', $version) || !preg_match('/\A[0-9]{5,30}\z/', $phoneId) ||
            !preg_match('/\A[\x21-\x7e]+\z/', $token) || !preg_match('/\A[a-z0-9_]{1,128}\z/', $template) ||
            !preg_match('/\A[a-z]{2,3}(?:_[A-Z]{2})?\z/', $language)) return null;
        $parameters = array_map(static fn(string $text): array => ['type'=>'text','text'=>$text], $job['parameters']);
        return ["https://graph.facebook.com/$version/$phoneId/messages", 'Bearer '.$token,
            ['messaging_product'=>'whatsapp','to'=>substr($job['phone'],1),'type'=>'template',
                'template'=>['name'=>$template,'language'=>['code'=>$language],
                    'components'=>[['type'=>'body','parameters'=>$parameters]]]]];
    }

    public static function send(array $request, string $channel): array
    {
        [$url,$auth,$body] = $request;
        $curl = curl_init($url);
        curl_setopt_array($curl,[CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>json_encode($body,JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: '.$auth],
            CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>12,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2]);
        $raw = curl_exec($curl);
        $http = (int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        unset($curl); // curl_close PHP 8.5 itibarıyla kullanımdan kalktı
        $data = is_string($raw) ? json_decode($raw,true) : null;
        if ($channel === 'sms') {
            $code = str_pad((string)($data['code'] ?? ''),2,'0',STR_PAD_LEFT);
            $reference = (string)($data['jobid'] ?? '');
            if ($http >= 200 && $http < 300 && in_array($code,['00','01','02'],true) &&
                preg_match('/\A[0-9]{1,40}\z/',$reference)) return ['accepted',$reference];
            if (in_array($code,['20','30','40','50','51','70','80','85'],true)) return ['rejected',''];
        } else {
            $reference = (string)($data['messages'][0]['id'] ?? '');
            if ($http >= 200 && $http < 300 && preg_match('/\A[A-Za-z0-9_.=+\/-]{1,191}\z/',$reference)) {
                return ['accepted',$reference];
            }
        }
        return [$http >= 400 && $http < 500 ? 'rejected' : 'unknown',''];
    }
}
