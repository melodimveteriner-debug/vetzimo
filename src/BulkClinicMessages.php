<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

require_once __DIR__.'/SmsCompliance.php';

require_once __DIR__.'/PhoneGateway.php';
require_once __DIR__.'/PatientIdentity.php';

use PDO;
use RuntimeException;

final class BulkClinicMessages
{
    public function __construct(private readonly PDO $db,private readonly array $config) {}

    private static function channelGrant(array $actor,string $channel,bool $send): bool
    {
        return in_array($channel,['sms','whatsapp'],true) &&
            ClinicAccess::allowed($actor,'messages',$send) &&
            ClinicAccess::action($actor,$channel.($send?'Send':'History'),$send);
    }

    /** @param string $via '' = tümü, 'phone' = telefon hattı (ve eski sağlayıcı toplu gönderimleri), 'vetzimo' = VetZimo SMS */
    public function history(array $actor,string $channel,string $via='',int $now=0): array
    {
        if (!self::channelGrant($actor,$channel,false)) throw new RuntimeException('Bu kanalın geçmişini görüntüleme izniniz yok.',403);
        if (!in_array($via,['','phone','vetzimo'],true) || ($via==='vetzimo' && $channel!=='sms')) throw new RuntimeException('Geçersiz gönderim yolu.',422);
        $params=[$actor['partner_id'],$channel];
        $scope='';
        if ($actor['role']!=='dealer') { $scope=' AND branch_id=?'; $params[]=$actor['branch_id']; }
        // Telefon hattından giden toplu mesajlar kuyruk kaydıyla (alıcı ve metinle) listelenir; burada yalnız sağlayıcıyla gidenler.
        $q=$this->db->prepare("SELECT id,channel,client_id,masked_phone,status,units,created_at,'bulk' AS kind,'' AS `by` FROM clinic_bulk_message
            WHERE partner_id=? AND channel=? AND units>0".$scope.' ORDER BY created_at DESC,id DESC LIMIT 200');
        $q->execute($params);
        $items=$via==='vetzimo'?[]:$q->fetchAll(PDO::FETCH_ASSOC);
        // Telefon hattından / VetZimo SMS'ten giden tekil mesajlar (hatırlatma, davet, gelen kutusu yanıtı, deneme) şubeye bağlı değildir;
        // Telefon Bağlantısı gönderim kuyruğunu görebilen herkes (bayi yöneticisi, müşteri yetkili şube/personel) geçmişte de aynı kayıtları görür.
        if ($actor['role']==='dealer' || (in_array($actor['role'],['branch','staff'],true) && ClinicAccess::allowed($actor,'clients',false))) {
            $items=[...$items,...(new PhoneGateway($this->db))->history($actor['partner_id'],$channel,200,$via)];
            usort($items,static fn($a,$b)=>strcmp($b['created_at'],$a['created_at']));
        }
        $out=['items'=>array_slice($items,0,300)];
        if ($channel==='sms') $out['vetzimo']=(new PhoneGateway($this->db))->vetzimoSummary($actor['partner_id'],$now?:time());
        return $out;
    }

    public function bulk(array $actor,object $input,bool $preview): array
    {
        $channel=$input->channel??null;
        if (!is_string($channel) || !self::channelGrant($actor,$channel,true) ||
            !ClinicAccess::allowed($actor,'clients') || !ClinicAccess::allowed($actor,'patients')) {
            throw new RuntimeException('Bu kanalı kullanmak için gönderim, müşteri ve hasta izinleri gerekir.',403);
        }
        $request=$input->requestId??'';
        $iys=$input->iysfilter??'0';
        $targets=$input->targets??null;
        $branch=$input->branchId??null;
        if (!is_string($branch) || !is_array($targets) || !$targets || count($targets)>($preview?60:8) ||
            !in_array($iys,['0','11','12'],true) || (!$preview && (!is_string($request) ||
            !preg_match('/\A[A-Za-z0-9-]{16,80}\z/D',$request) || ($input->confirm??null)!==true))) {
            throw new RuntimeException('Gönderim bilgilerini ve onayı kontrol edin.',422);
        }
        $partner=$actor['partner_id'];
        $provider=$this->config['appointmentReminderConnections'][$partner][$channel]??[];
        // Telefon Bağlantısı açıksa mesaj kliniğin kendi hattından gider: kredi düşmez, WhatsApp'ta onaylı şablon gerekmez.
        $gateway=new PhoneGateway($this->db);
        $viaPhone=(bool)$gateway->route($partner,$channel);
        // VetZimo SMS (Netgsm): mesaj başına parça sayısı kadar SMS kredisi gerekir; kredi kuyruğa alınırken düşer.
        $viaNetgsm=$channel==='sms' && $viaPhone && $gateway->smsVia($partner)==='netgsm';
        $ascii=$viaNetgsm && $gateway->settings($partner)['smsAscii'];
        $credit=$viaNetgsm?max(0,(new AddonPackages($this->db))->balance($partner,AddonPackages::VSMS)):0;
        // Ticari ileti (İYS 11/12): işletme adı ve ücretsiz ret satırı otomatik eklenir (ticari elektronik ileti kuralları).
        $commercial=$channel==='sms' && SmsCompliance::isCommercial($iys);
        $optOut=$commercial?(string)((new SmsProvider($this->db))->settings()['optOut']??SmsCompliance::DEFAULT_OPT_OUT):'';
        if (!$preview) $this->db->beginTransaction();
        try {
            if (!$preview) {
                $lock=$this->db->prepare('SELECT id FROM partner_account WHERE id=? FOR UPDATE');
                $lock->execute([$partner]); $lock->fetchColumn();
            }
            $state=(new WorkspaceRepository($this->db))->only('partner:'.$partner,['clients','patients','followups','sales','collections','templates']);
            (new ClientPermit($this->db))->overlay($partner,$state->clients??[]);
            $visible=ClinicAccess::visible($state,$actor);
            $clinic=ClinicAccess::branch($visible,$branch);
            if (!$clinic) throw new RuntimeException('Seçilen şubeye erişiminiz yok.',403);
            $dataBranch=($clinic->sharedWith??'')?:$clinic->id;
            $records=static fn($key)=>array_column(array_values(array_filter($visible->$key??[],
                static fn($row)=>$row->branch===$dataBranch)),null,'id');
            $templateId=$input->templateId??'';
            $template=is_string($templateId)?($records('templates')[$templateId]??null):null;
            $body=$template?($template->message??''):(($channel==='sms' || $viaPhone) && is_string($input->message??null)?trim($input->message):'');
            if (!preg_match('/\A.{1,912}\z/usD',$body) || ($template && $template->channel!==($channel==='sms'?'SMS':'WhatsApp'))) {
                throw new RuntimeException('Bu kanala ait geçerli bir mesaj metni veya şablon seçin.',422);
            }
            // Spam koruması: kısaltma servisi bağlantısı (bit.ly vb.) ve birden çok bağlantı toplu SMS'te kabul edilmez.
            if ($channel==='sms') SmsCompliance::bulkGuard($body);
            $brandName=$channel==='sms'?$gateway->partnerName($partner):'';
            if (!$viaPhone && $channel==='whatsapp' && ($body!==($provider['bulkBody']??null) || empty($provider['bulkTemplate']))) {
                throw new RuntimeException('Yönetimde tanımlanan onaylı WhatsApp toplu şablonunu seçin.',422);
            }
            $clients=$records('clients'); $patients=$records('patients');
            $vaccines=ClinicAccess::allowed($actor,'followups')?$records('followups'):[];
            $balance=$preview?0:$this->balance($partner,$channel);
            // {bakiye}: müşterinin açık borcu (satış - peşin tahsilat - sonraki tahsilatlar). Borcu olmayan alıcı atlanır.
            $debts=[];
            if (str_contains($body,'{bakiye}')) {
                if (!ClinicAccess::allowed($actor,'sales')) throw new RuntimeException('Bakiye alanı için satış görüntüleme izni gerekir.',403);
                $collected=[];
                foreach ($records('collections') as $row) $collected[$row->sale??'']=($collected[$row->sale??'']??0)+Finance::money($row->amount??'0');
                foreach ($records('sales') as $sale) {
                    if (($sale->client??'')==='') continue;
                    $debts[$sale->client]=($debts[$sale->client]??0)+Finance::money($sale->amount??'0')-Finance::money($sale->paid??'0')-($collected[$sale->id]??0);
                }
            }
            $results=[]; $phones=[];
            foreach ($targets as $target) {
                if (!$target instanceof \stdClass || !is_string($target->client??null) ||
                    !is_string($target->patient??'') || !is_string($target->vaccine??'')) throw new RuntimeException('Alıcı bilgisi geçersiz.',422);
                $client=$clients[$target->client]??null;
                $patient=$patients[$target->patient??'']??null;
                $vaccine=$vaccines[$target->vaccine??'']??null;
                $phone=DealerLogin::normalizePhone($client->phone??'');
                $result=['client'=>$client->id??'','patient'=>$patient->id??'','vaccine'=>$vaccine->id??'','name'=>$client->name??'','status'=>'skipped'];
                if (!$client || $phone==='' || ($client->$channel??'')!=='Var' || ($viaPhone && $iys!=='0' && ($client->marketingConsent??'')!=='Var') ||
                    (!empty($target->patient) && (!$patient || $patient->owner!==$client->id || PatientIdentity::inactive($patient))) ||
                    (!empty($target->vaccine) && (!$vaccine || $vaccine->patient!==($patient->id??'') || ($vaccine->kind??'')!=='Aşı' ||
                    ($vaccine->status??'')==='İptal')) || isset($phones[$phone])) {
                    $results[]= $result+['reason'=>!$client?'Müşteri kaydı bulunamadı.':($phone===''?'Geçerli cep telefonu yok.':(($client->$channel??'')!=='Var'?($channel==='sms'?'SMS':'WhatsApp').' izni yok.':
                        (($viaPhone && $iys!=='0' && ($client->marketingConsent??'')!=='Var')?'Ticari ileti onayı yok.':(isset($phones[$phone])?'Bu numaraya listede zaten bir mesaj var.':'Seçilen hasta veya aşı bu müşteriye ait değil.'))))];continue;
                }
                $date=($vaccine->done??'')?:($vaccine->date??'');
                $values=['sahip'=>$client->name,'hasta'=>$patient->name??'','asi'=>$vaccine->title??'',
                    'asi_tarihi'=>preg_match('/\A\d{4}-\d{2}-\d{2}\z/D',$date)?implode('.',array_reverse(explode('-',$date))):'',
                    'klinik'=>$clinic->name,'klinik_telefon'=>($clinic->phone??'')?:($state->preferences->phone??''),
                    'bakiye'=>($debts[$client->id]??0)>0?number_format(($debts[$client->id])/100,2,',','.'):''];
                $variables=[];$missing=[];
                $filled=preg_replace_callback('/\{([a-z_]+)\}/',static function($m) use ($values,&$variables,&$missing) {
                    $value=trim($values[$m[1]]??'');
                    if ($value==='') $missing[$m[1]]=true;
                    $variables[]=$value;
                    return $value;
                },$body);
                if ($missing || preg_match('/[{}]/',$filled) || strlen($filled)>3800) {
                    // Hangi alanın neden boş kaldığı açıkça yazılır; kullanıcı alıcıyı düzeltir ya da listeden çıkarır.
                    $why=['sahip'=>'müşteri adı boş','hasta'=>'bu alıcı için hasta seçilmedi','asi'=>'bu alıcı için aşı seçilmedi',
                        'asi_tarihi'=>'seçilen aşının tarihi yok','klinik'=>'klinik adı ayarlı değil',
                        'klinik_telefon'=>'klinik telefonu Ayarlar › Klinik bilgilerinde girilmemiş','bakiye'=>'müşterinin açık borcu yok'];
                    $reason=$missing?'Doldurulamayan alan: '.implode('; ',array_map(static fn($k)=>'{'.$k.'} — '.($why[$k]??'bu alan desteklenmiyor'),array_keys($missing))).'.'
                        :(strlen($filled)>3800?'Mesaj çok uzun.':'Metinde tanınmayan { } işareti var.');
                    $results[]=$result+['reason'=>$reason,'missing'=>array_keys($missing)];continue;
                }
                // SMS uyumu: işaretler sadeleştirilir; ticari iletiye kimlik + ret satırı eklenir (önizleme ve gönderim aynı metni kullanır).
                if ($channel==='sms') $filled=$commercial?SmsCompliance::commercial($filled,(string)($clinic->name??''),$optOut):SmsCompliance::clean($filled);
                // Gönderen kimliği (klinik adı) metinde yoksa başa eklenir; kuyruk da aynısını yapar, kredi önizlemeyle aynı kalır.
                if ($channel==='sms') $filled=SmsCompliance::brand($filled,$brandName);
                if ($channel==='sms' && $viaPhone && ($why=$gateway->bulkCap($partner,$phone,time()))!=='') {$results[]=$result+['reason'=>$why];continue;}
                $phones[$phone]=true;
                $characters=preg_match_all('/./us',$filled)+preg_match_all('/[\x{10000}-\x{10FFFF}]/u',$filled);
                $units=$viaPhone?0:($channel==='whatsapp'?1:($characters<=70?1:(int)ceil($characters/67)));
                $segments=$viaNetgsm?SmsProvider::plan($ascii?PhoneGateway::gsm($filled):$filled)['segments']:0;
                $proof=hash_hmac('sha256',json_encode([$actor['membership_id'],$partner,$branch,$channel,$iys,$client->id,$phone,$filled,$variables],
                    JSON_THROW_ON_ERROR),$this->config['rateSecret']);
                $result['body']=$filled;$result['units']=$viaNetgsm?$segments:$units;
                // Önizlemede gösterilen gerçek düşüm: VetZimo SMS parça kredisi, telefon hattında mesaj başına 1 hak, sağlayıcıda birim.
                $result['cost']=$viaNetgsm?$segments:($viaPhone?1:$units);
                if ($preview) {
                    $result['status']='ready';$result['proof']=$proof;
                } elseif (!is_string($target->proof??null) || !hash_equals($proof,$target->proof)) {
                    $result['reason']='Alıcı veya içerik değişti. Yeniden önizleyin.';
                } else {
                    $id=hash('sha256',implode('|',[$partner,$actor['membership_id'],$branch,$channel,$request,$phone]));
                    $existing=$this->db->prepare('SELECT status FROM clinic_bulk_message WHERE id=?');
                    $existing->execute([$id]);
                    if ($status=$existing->fetchColumn()) {
                        $result['status']=$status;
                    } elseif ($viaNetgsm && $credit<$segments) {
                        $result['reason']='VetZimo SMS krediniz yetersiz (bu mesaj '.$segments.' kredi). Ek paketlerden SMS paketi alın.';
                    } elseif (!$viaNetgsm && !$this->afford($partner,$channel,$viaPhone?1:$units,$balance,$id)) {
                        $result['reason']=($channel==='sms'?'SMS':'WhatsApp').' hakkınız bitmiştir. Ek paket alarak gönderime devam edebilirsiniz.';
                    } else {
                        $job=['channel'=>$channel,'phone'=>$phone,'message'=>$filled,'parameters'=>$variables,
                            'iys'=>$iys,'waTemplate'=>$provider['bulkTemplate']??'', 'approvedBodyHash'=>hash('sha256',$body),'via'=>$viaPhone?'phone':'provider'];
                        if (!$viaPhone && !$this->providerRequest($provider,$job,$id)) throw new RuntimeException('Kanal sağlayıcısı bu bayi için hazır değil.',422);
                        $this->db->prepare('INSERT INTO clinic_bulk_message(id,partner_id,branch_id,data_branch,membership_id,channel,client_id,masked_phone,payload,units)
                            VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$id,$partner,$branch,$dataBranch,$actor['membership_id'],$channel,$client->id,
                                '+90 ••• ••• •• '.substr($phone,-2),json_encode($job,JSON_THROW_ON_ERROR),$units]);
                        if ($viaNetgsm) $credit-=$segments; else $balance=max(0,$balance-($viaPhone?1:$units));
                        $result['status']='queued';$result['_id']=$id;
                    }
                }
                $results[]=$result;
            }
            if (!$preview) {
                $this->db->commit();
                // Telefon hattı / VetZimo SMS: kayıtlar zamanlanmış görevi beklemeden hemen gönderim kuyruğuna alınır.
                $mine=array_values(array_filter(array_map(static fn($r)=>$r['status']==='queued'?($r['_id']??''):'',$results)));
                if ($viaPhone && $mine) { try { $this->deliver($partner,$mine); } catch (\Throwable $e) { error_log('VetZimo toplu mesaj: '.get_class($e)); }
                    $st=$this->db->prepare('SELECT status FROM clinic_bulk_message WHERE id=?');
                    foreach ($results as &$r) if (isset($r['_id'])) { $st->execute([$r['_id']]); $r['status']=(string)($st->fetchColumn()?:$r['status']); } unset($r); }
                foreach ($results as &$r) unset($r['_id']); unset($r);
            }
            $out=['results'=>$results,'channel'=>$channel,'route'=>$viaNetgsm?'netgsm':($viaPhone?'phone':'provider')];
            if ($preview) {
                if ($channel==='sms') {
                    // BTK / İYS / operatör süzgeci uyarıları (SmsCompliance::lint) ve "Metni düzelt" için sadeleştirilmiş şablon.
                    $sample=''; foreach ($results as $r) if (($r['body']??'')!=='') { $sample=$r['body']; break; }
                    $tips=SmsCompliance::lint($body,$sample,$commercial,$ascii);
                    if ($viaPhone && !$viaNetgsm) $tips[]='phoneline';
                    $out['tips']=$tips;
                    if (!$template && SmsCompliance::clean($body)!==trim($body)) $out['fixed']=SmsCompliance::clean($body);
                }
                // Önizleme ekranı: kullanılabilir kredi (null = sınırsız). VetZimo SMS'te ek paket kredisi; diğerlerinde aylık hak + ek paket.
                if ($viaNetgsm) {
                    $out['available']=$credit;
                    // İstenmeyen ileti (spam) süzgecine takılmamak için: yavaş gönderim bilgisi ve metne özel uyarılar.
                    $out['pace']=['perMinute'=>SmsProvider::BULK_PER_MINUTE,'perHour'=>SmsProvider::BULK_PER_HOUR];
                } else { $left=$this->balance($partner,$channel); $out['available']=$left>=1000000000?null:$left+max(0,(new AddonPackages($this->db))->balance($partner,$channel)); }
            }
            return $out;
        } catch (\Throwable $error) {
            if (!$preview && $this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    /** Klinik "Kredi ve limitler" ekranı için kanal bağlantı durumu. */
    public function session(array $actor): array
    {
        $connections=$this->config['appointmentReminderConnections'][$actor['partner_id']]??[];
        $gateway=new PhoneGateway($this->db);
        return ['role'=>$actor['role'],'provider'=>[
            'sms'=>!empty($connections['sms']) || (bool)$gateway->route($actor['partner_id'],'sms'),
            'whatsapp'=>!empty($connections['whatsapp']) || (bool)$gateway->route($actor['partner_id'],'whatsapp'),
        ],'phone'=>['sms'=>(bool)$gateway->route($actor['partner_id'],'sms'),'whatsapp'=>$gateway->route($actor['partner_id'],'whatsapp')]];
    }

    /** Bayi hesabı: profil, kanal bakiyeleri, kullanım, kredi hareketleri ve gönderim özeti. */
    public function account(array $actor): array
    {
        if ($actor['role']!=='dealer') throw new RuntimeException('Kredi ve limit bilgileri yalnızca bayi yöneticisine açıktır.',403);
        $partner=$actor['partner_id'];
        $q=$this->db->prepare('SELECT id,code,name,email,contact,phone,city,active,created_at,last_seen FROM partner_account WHERE id=?');
        $q->execute([$partner]);
        $account=$q->fetch(PDO::FETCH_ASSOC);
        if (!$account) throw new RuntimeException('Bayi hesabı bulunamadı.',404);
        $account['active']=(int)$account['active'];
        $session=$this->session($actor)['provider'];
        // Gün ve ay sınırları Türkiye saatine göre hesaplanır.
        $local=new \DateTimeImmutable('now',new \DateTimeZone('Europe/Istanbul'));
        $gateway=new PhoneGateway($this->db);
        try { $phoneSettings=$gateway->settings($partner); } catch (\Throwable) { $phoneSettings=null; }
        $dayUsage=$gateway->usedSince($partner,$local->setTime(0,0)->getTimestamp());
        $monthUsage=$gateway->usedSince($partner,$local->modify('first day of this month')->setTime(0,0)->getTimestamp());
        $limits=[];
        foreach (['sms','whatsapp'] as $channel) {
            $balance=max(0,$this->balance($partner,$channel));
            $dayUsed=$dayUsage[$channel];
            $monthUsed=$monthUsage[$channel];
            // Üst sınır paketteki aylık gönderim sınırıdır (boşsa sınırsız).
            // Günlük üst sınır: telefon hattının günlük gönderim ayarı (Telefon Bağlantısı › Ayarlar); aylık kalan hak günlük sınır değildir.
            $dayCap=$phoneSettings&&$gateway->route($partner,$channel)?(int)($phoneSettings[$channel==='sms'?'smsPerDay':'waPerDay']??0):null;
            $limits[]=['channel'=>$channel,'unlimited'=>$balance>=1000000000,'balance'=>$balance>=1000000000?null:$balance,'day_used'=>$dayUsed,'day_cap'=>$dayCap?:null,
                'month_used'=>$monthUsed,'month_cap'=>$balance>=1000000000?null:$monthUsed+$balance,'enabled'=>$session[$channel]?1:0];
        }
        $addon=new AddonPackages($this->db);
        $credits=$addon->balances($partner);
        foreach ($limits as &$limit) $limit['credit']=$credits[$limit['channel']]??0;
        unset($limit);
        $rows=$addon->ledger($partner,50);
        // Son gönderilen 50 mesaj: alıcı (ad uygulamada kayıtlı müşteriden eşlenir), telefon, metin, tarih-saat, durum.
        $recent=(new PhoneGateway($this->db))->history($partner,'',50);
        $counts=$this->db->prepare('SELECT channel,status,COUNT(*) AS count FROM clinic_bulk_message WHERE partner_id=? AND units>0 GROUP BY channel,status ORDER BY channel,status');
        $counts->execute([$partner]);
        $all=array_map(static fn($row)=>[...$row,'count'=>(int)$row['count']],$counts->fetchAll(PDO::FETCH_ASSOC));
        // Telefon hattından giden tekil mesajlar da özete girer.
        $phone=$this->db->prepare("SELECT channel,CASE status WHEN 'claimed' THEN 'sending' ELSE status END AS status,COUNT(*) AS count FROM phone_outbox
            WHERE partner_id=? AND channel IN ('sms','whatsapp') AND source<>'center' GROUP BY 1,2 ORDER BY 1,2");
        $phone->execute([$partner]);
        foreach ($phone->fetchAll(PDO::FETCH_ASSOC) as $row) $all[]=[...$row,'count'=>(int)$row['count']];
        return ['account'=>$account,'limits'=>$limits,'ledger'=>$rows,'counts'=>$all,'recent'=>$recent,'credits'=>$credits,'addonsAvailable'=>$addon->eligible($partner)];
    }

    /** Mesajın bedeli aylık haktan karşılanır; yetmeyen kısım ek krediden düşülür. Kredi de yetmezse hiçbiri düşülmez. */
    private function afford(string $partner,string $channel,int $cost,int $balance,string $id): bool
    {
        if ($cost<=$balance) return true;
        $addon=new AddonPackages($this->db);
        $need=$cost-max(0,$balance);
        if ($addon->balance($partner,$channel)<$need) return false;
        for ($i=0;$i<$need;$i++) $addon->consume($partner,$channel,$need===1?'bulk:'.$id:'bulk:'.$id.':'.$i,time());
        return true;
    }

    /** Kalan aylık gönderim hakkı: paketteki aylık sınır − bu ay telefon hattı ve sağlayıcıyla gönderilenler. Sınır yoksa sınırsız. */
    private function balance(string $partner,string $channel): int
    {
        $usage=(new PhoneGateway($this->db))->monthlyUsage($partner,time())[$channel];
        if ($usage['limit']===null) return 1000000000;
        return max(0,$usage['limit']-$usage['used']);
    }

    private function providerRequest(array $provider,array $job,string $id): ?array
    {
        $validate=$job;
        $validate['parameters']=$job['channel']==='sms'?['','','']:[...$job['parameters'],'','',''];
        if ($job['channel']==='whatsapp' && (($provider['bulkTemplate']??'')!==$job['waTemplate'] ||
            !hash_equals($job['approvedBodyHash'],hash('sha256',$provider['bulkBody']??'')))) return null;
        $request=AppointmentReminders::request($provider,$validate,$id);
        if (!$request) return null;
        if ($job['channel']==='sms') $request[2]['iysfilter']=$job['iys'];
        elseif ($job['parameters']) $request[2]['template']['components'][0]['parameters']=array_slice($request[2]['template']['components'][0]['parameters'],0,count($job['parameters']));
        else unset($request[2]['template']['components']);
        return $request;
    }

    /**
     * Sıradaki toplu mesajları gönderir. Telefon hattı / VetZimo SMS yolundakiler yalnız gönderim kuyruğuna (phone_outbox)
     * alınır (hızlıdır, kredi orada ayrılır); eski sağlayıcı yolundakiler doğrudan gönderilir.
     * $partner verilirse yalnız o bayinin (istek sonrası pompa / gönderim isteği), $ids verilirse yalnız o kayıtların işi yapılır.
     */
    public function deliver(?string $partner=null, array $ids=[], int $limit=300): void
    {
        if (!function_exists('curl_init')) return;
        $lock="CONCAT('vetzimo-bulk-',MD5(DATABASE()))";
        // Başka süreç çalışıyorsa kısa süre beklenir (gönderim isteğinin kendi kayıtları sıradaki çalışmaya kalmasın).
        if (!(int)$this->db->query("SELECT GET_LOCK($lock,".($ids?3:0).")")->fetchColumn()) return;
        try {
            // An interrupted provider call has an unknown result and must not be sent a second time.
            if (!$ids) $this->db->exec("UPDATE clinic_bulk_message SET status='unknown',payload='{}' WHERE status='sending'");
            $where="status='queued'";$args=[];
            if ($partner!==null) {$where.=' AND partner_id=?';$args[]=$partner;}
            if ($ids) {$where.=' AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')';array_push($args,...array_values($ids));}
            $pick=$this->db->prepare("SELECT * FROM clinic_bulk_message WHERE $where ORDER BY created_at,id LIMIT ".max(1,min(1000,$limit)));
            $pick->execute($args);
            $pending=$pick->fetchAll();
            $deadline=microtime(true)+50;$slow=0;
            foreach ($pending as $row) {
                // Eski sağlayıcı yolu ağ çağrısı yapar: tek çalışmada en çok 30 tanesi ve 50 saniye (kalanlar sonraki çalışmada).
                if (microtime(true)>$deadline) break;
                $isPhone=(json_decode($row['payload'],true)['via']??'')==='phone';
                if (!$isPhone && ++$slow>30) continue;
                $q=$this->db->prepare("SELECT m.*,p.name AS partner_name FROM identity_membership m JOIN partner_account p ON p.id=m.partner_id
                    WHERE m.id=? AND m.partner_id=? AND m.status='active' AND p.active=1");
                $q->execute([$row['membership_id'],$row['partner_id']]);
                $member=$q->fetch();
                if ($member) $member=(new Commerce($this->db))->packageActor($member);
                $job=json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR);
                $provider=$this->config['appointmentReminderConnections'][$row['partner_id']][$row['channel']]??[];
                $viaPhone=($job['via']??'')==='phone';
                $request=$viaPhone?['phone']:$this->providerRequest($provider,$job,$row['id']);
                $status='rejected';$reference='';
                if ($member && $request && self::channelGrant($member,$row['channel'],true) && ClinicAccess::allowed($member,'clients') &&
                    ClinicAccess::allowed($member,'patients') && ($member['role']==='dealer' || $member['branch_id']===$row['branch_id'])) {
                    $state=(new WorkspaceRepository($this->db))->only('partner:'.$row['partner_id'],['clients']);
                    (new ClientPermit($this->db))->overlay($row['partner_id'],$state->clients??[]);
                    $branch=ClinicAccess::branch($state,$row['branch_id']);
                    $client=array_column($state->clients??[],null,'id')[$row['client_id']]??null;
                    $channel=$row['channel'];
                    if ($branch && (($branch->sharedWith??'')?:$branch->id)===$row['data_branch'] && $client &&
                        $client->branch===$row['data_branch'] && ($client->$channel??'')==='Var' &&
                        DealerLogin::normalizePhone($client->phone??'')===$job['phone']) {
                        $this->db->prepare("UPDATE clinic_bulk_message SET status='sending' WHERE id=?")->execute([$row['id']]);
                        if ($viaPhone) {
                            try {$reference='phone:'.(new PhoneGateway($this->db))->enqueue($row['partner_id'],$channel,$job['phone'],$job['message'],'bulk',$row['id'],2,time(),time()+3*86400,'',(string)($job['iys']??''));$status='accepted';}
                            catch (\Throwable) {$status='rejected';}
                        } else {
                            try {[$status,$reference]=AppointmentReminders::send($request,$channel);}
                            catch (\Throwable) {$status='unknown';}
                        }
                    }
                }
                $this->db->prepare("UPDATE clinic_bulk_message SET status=?,provider_ref=?,payload='{}' WHERE id=?")
                    ->execute([$status,$reference,$row['id']]);
            }
        } finally {
            $this->db->query("SELECT RELEASE_LOCK($lock)");
        }
    }
}
