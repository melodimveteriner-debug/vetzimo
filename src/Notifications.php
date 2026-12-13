<?php
declare(strict_types=1);
namespace VetNet\Cpanel;
require_once __DIR__ . '/CenterSlots.php';
require_once __DIR__ . '/OutboundLimit.php';

use PDO;
use RuntimeException;

final class Notifications
{
    private const ID='00000000000000000000000000000002';
    private const DEFAULTS=['host'=>'','port'=>'465','username'=>'','sender'=>'','admin'=>'',
        'recipient'=>'','phoneId'=>'','apiVersion'=>'','template'=>'','language'=>'tr',
        'smtpEnabled'=>false,'waEnabled'=>false,'password'=>'','token'=>'','hourlyLimit'=>'300'];

    public function __construct(private readonly PDO $db,private readonly string $key,private readonly ?string $partner=null) {}

    private function scopeId(): string
    {
        return $this->partner===null?self::ID:substr(hash("sha256","dealer-notifications:".$this->partner),0,32);
    }

    private function read(): array
    {
        CenterSlots::repair($this->db);
        $q=$this->db->prepare("SELECT payload FROM center_management WHERE id=? AND kind='notifications'");
        $q->execute([$this->scopeId()]);
        $raw=$q->fetchColumn();
        return ($raw ? json_decode($raw,true,32,JSON_THROW_ON_ERROR) : [])+self::DEFAULTS;
    }

    public function dealer(string $partner): self
    {
        return new self($this->db,$this->key,$partner);
    }

    public function settings(): array
    {
        $data=$this->read();
        $data['hasPassword']=$data['password']!=='';
        $data['hasToken']=$data['token']!=='';
        unset($data['password'],$data['token']);
        return $data;
    }

    public function save(object $body): array
    {
        $current=$this->read();
        foreach (self::DEFAULTS as $key=>$default) {
            $value=$body->$key ?? $default;
            if (is_bool($default)) { $current[$key]=$value===true; continue; }
            if (!is_string($value) || strlen($value)>4096 || preg_match('/[\x00-\x1f\x7f]/',$value)) {
                throw new RuntimeException('Bildirim alanı geçersiz.',422);
            }
            if (in_array($key,['password','token'],true)) {
                if (($body->{'clear'.ucfirst($key)} ?? false)===true) $current[$key]='';
                elseif ($value!=='') $current[$key]=Totp::encrypt($value,$this->key);
                continue;
            }
            $current[$key]=trim($value);
        }
        foreach (['sender','admin'] as $field) {
            if ($current[$field]!=='' && !filter_var($current[$field],FILTER_VALIDATE_EMAIL)) throw new RuntimeException('E-posta adreslerini kontrol edin.',422);
        }
        if (!preg_match('/\A\d{1,6}\z/',$current['hourlyLimit'])) throw new RuntimeException('Saatlik gönderim sınırı 0 (sınırsız) veya pozitif bir sayı olmalıdır.',422);
        if (!in_array($current['port'],['465','587'],true) ||
            ($current['host']!=='' && !preg_match('/\A[a-z0-9.-]{1,253}\z/i',$current['host']))) {
            throw new RuntimeException('SMTP sunucu adı ve portu geçersiz.',422);
        }
        if ($current['smtpEnabled'] && (!$current['sender'] || !$current['admin'] || !$current['host'] || !$current['username'] || !$current['password'])) {
            throw new RuntimeException('SMTP için sunucu, hesap, parola ve e-posta adreslerini doldurun.',422);
        }
        if ($current['waEnabled']) $this->whatsappPayload($current);
        $q=$this->db->prepare("INSERT INTO center_management(id,kind,payload) VALUES (?,'notifications',?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)");
        $q->execute([$this->scopeId(),json_encode($current,JSON_THROW_ON_ERROR)]);
        return $this->settings();
    }

    private function whatsappPayload(array $s): array
    {
        // Hangi alanın hatalı olduğu tek tek söylenir (eskiden tek genel mesaj vardı).
        $checks=[
            [preg_match('/\A[1-9][0-9]{7,14}\z/',$s['recipient']),'WhatsApp alıcı numarasını ülke koduyla, başında + veya 0 olmadan yazın (ör. 905551234567).'],
            [preg_match('/\A[0-9]{5,30}\z/',$s['phoneId']),'Gönderen Phone Number ID yalnız rakamlardan oluşur (Meta › WhatsApp › API Kurulumu).'],
            [preg_match('/\Av[0-9]{1,3}\.0\z/',$s['apiVersion']),'Graph API sürümünü v23.0 biçiminde yazın.'],
            [preg_match('/\A[a-z0-9_]{1,128}\z/',$s['template']),'Şablon adı küçük harf, rakam ve alt çizgiden oluşur (ör. hello_world).'],
            [preg_match('/\A[a-z]{2,3}(?:_[A-Z]{2})?\z/',$s['language']),'Şablon dil kodunu tr veya en_US biçiminde yazın.'],
            [$s['token']!=='','WhatsApp erişim belirtecini (token) girin.'],
        ];
        foreach ($checks as [$valid,$message]) if (!$valid) throw new RuntimeException($message,422);
        return ['messaging_product'=>'whatsapp','to'=>$s['recipient'],'type'=>'template',
            'template'=>['name'=>$s['template'],'language'=>['code'=>$s['language']]]];
    }

    /** @param bool $background Arka plan kuyruğu (hatırlatma vb.): saatlik kotanın yalnız %80'ini kullanabilir. */
    public function send(string $channel,?string $recipient=null,string $subject='VetZimo bildirim testi',string $message='VetZimo bağlantı testi.',bool $background=false): void
    {
        if (!function_exists('curl_init')) throw new RuntimeException('Hosting hesabında PHP cURL uzantısını etkinleştirin.',503);
        $s=$this->read();
        if ($channel==='whatsapp') {
            if (!$s['waEnabled']) throw new RuntimeException('WhatsApp bağlantısı kapalı.',422);
            $payload=$this->whatsappPayload($s);
            $url='https://graph.facebook.com/'.$s['apiVersion'].'/'.$s['phoneId'].'/messages';
            $curl=curl_init($url);
            curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($payload,JSON_THROW_ON_ERROR),
                CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$this->secret($s['token'],'WhatsApp erişim belirteci')]]);
        } elseif ($channel==='smtp') {
            if (!$s['smtpEnabled']) throw new RuntimeException('SMTP bağlantısı kapalı.',422);
            $recipient ??= $s['admin'];
            if (!filter_var($recipient,FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Alıcı e-posta adresi geçersiz.',422);
            $ip=gethostbyname($s['host']);
            if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE)) {
                throw new RuntimeException('SMTP sunucusu için genel bir IPv4 adresi bulunamadı.',422);
            }
            $scheme=$s['port']==='465'?'smtps':'smtp';
            $curl=curl_init($scheme.'://'.$s['host'].':'.$s['port']);
            $payload="From: <".$s['sender'].">\r\nTo: <".$recipient.">\r\nDate: ".gmdate(DATE_RFC2822).
                "\r\nSubject: =?UTF-8?B?".base64_encode($subject)."?=\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n".
                "Content-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($message));
            $stream=fopen('php://temp','w+b');
            fwrite($stream,$payload);
            rewind($stream);
            curl_setopt_array($curl,[CURLOPT_RESOLVE=>[$s['host'].':'.$s['port'].':'.$ip],CURLOPT_USE_SSL=>CURLUSESSL_ALL,
                CURLOPT_USERNAME=>$s['username'],CURLOPT_PASSWORD=>$this->secret($s['password'],'SMTP parolası'),
                CURLOPT_MAIL_FROM=>'<'.$s['sender'].'>',CURLOPT_MAIL_RCPT=>['<'.$recipient.'>'],CURLOPT_UPLOAD=>true,
                CURLOPT_INFILE=>$stream,CURLOPT_INFILESIZE=>strlen($payload)]);
        } else throw new RuntimeException('Bildirim kanalı geçersiz.',422);
        if (class_exists(OutboundLimit::class)) {
            $hourly=preg_match('/\A\d{1,6}\z/',(string)($s['hourlyLimit'] ?? ''))?(int)$s['hourlyLimit']:300;
            OutboundLimit::take($this->db,$this->scopeId(),$channel,$hourly,$background);
        }
        try {
            curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROXY=>'']);
            $result=curl_exec($curl);
            $code=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
            if ($result===false || $code<200 || $code>=300) {
                $provider=$channel==='whatsapp' && is_string($result) ? (int)(json_decode($result,true)['error']['code'] ?? 0) : 0;
                $errno=curl_errno($curl);
                throw new RuntimeException(self::explain($channel,$code,$errno,$provider).' (Yanıt: '.$code.', bağlantı: '.$errno.($provider?', Meta: '.$provider:'').')',502);
            }
        } finally {
            unset($curl); // curl_close PHP 8.5 itibarıyla kullanımdan kalktı
            if (isset($stream)) fclose($stream);
        }
    }

    /** Kayıtlı gizli değeri çözer; çözülemezse (anahtar değişmiş / kayıt bozuk) ne yapılacağını söyler. */
    private function secret(string $box,string $label): string
    {
        if ($box==='') throw new RuntimeException($label.' kayıtlı değil; ayarlara yazıp kaydedin.',422);
        try { return Totp::decrypt($box,$this->key); }
        catch (RuntimeException) { throw new RuntimeException('Kayıtlı '.$label.' okunamadı; ayarlara yeniden yazıp kaydedin.',422); }
    }

    /** Sağlayıcı ve bağlantı hata kodlarını yöneticinin anlayacağı, ne yapılacağını söyleyen Türkçe açıklamaya çevirir. */
    private static function explain(string $channel,int $code,int $errno,int $provider): string
    {
        if ($channel==='smtp') return match (true) {
            $code===535 || $errno===67 => 'E-posta sunucusu kullanıcı adı veya parolayı kabul etmedi. SMTP kullanıcı adı genellikle tam e-posta adresidir; '.
                'hosting panelinde bu e-posta hesabının parolasını kontrol edin, parolayı buraya yeniden yazıp kaydedin ve tekrar test edin',
            $errno===6 => 'SMTP sunucusu bulunamadı; sunucu adını kontrol edin (ör. mail.alanadiniz.com)',
            $errno===7 => 'SMTP sunucusuna bağlanılamadı; portu (465 veya 587) ve sunucunun dış bağlantıya açık olduğunu kontrol edin',
            $errno===28 => 'SMTP sunucusu zamanında yanıt vermedi; portu değiştirip (465 ↔ 587) yeniden deneyin',
            in_array($errno,[35,51,58,60],true) => 'Güvenli bağlantı (SSL/TLS) kurulamadı; sunucu adının sertifikadaki adla aynı olduğunu kontrol edin veya diğer portu deneyin',
            in_array($code,[550,551,553,554],true) => 'Sunucu gönderen veya alıcı adresini reddetti; gönderen e-posta, SMTP hesabıyla aynı alan adında olmalıdır',
            in_array($code,[421,450,451,452],true) => 'Sunucu gönderimi geçici olarak erteledi (kota veya yoğunluk); biraz sonra tekrar deneyin',
            default => 'E-posta sunucusu gönderimi kabul etmedi',
        };
        return match (true) {
            $provider===190 || $code===401 => 'WhatsApp erişim belirtecinin (token) süresi dolmuş veya geçersiz; Meta panelinden kalıcı belirteç oluşturup yeniden girin',
            $provider===131030 => 'Alıcı numara Meta test listesinde değil; numarayı Meta › WhatsApp › API Kurulumu bölümünde alıcı olarak ekleyin',
            $provider===132001 => 'Şablon bulunamadı; şablon adını ve dil kodunu Meta’da onaylı şablonla birebir aynı yazın',
            in_array($provider,[10,200,3],true) || $code===403 => 'WhatsApp hesabının bu işlem için izni yok; belirtecin whatsapp_business_messaging iznini kontrol edin',
            $provider===100 => 'Phone Number ID veya Graph API sürümü hatalı; Meta › WhatsApp › API Kurulumu sayfasındaki değerleri kullanın',
            $provider===131047 => 'Alıcıyla 24 saatlik görüşme penceresi kapalı; yalnız onaylı şablon gönderilebilir',
            $errno!==0 => 'Meta sunucusuna bağlanılamadı; biraz sonra tekrar deneyin',
            default => 'WhatsApp Cloud API gönderimi kabul etmedi',
        };
    }

    public function demoApplication(string $email,string $clinic,bool $applicant=true): void
    {
        $settings=$this->read();
        $jobs=[];
        if ($settings['smtpEnabled']) {
            // Otomatik demo açıkken başvurana ayrıca aktivasyon e-postası gider; "alındı" e-postası gönderilmez.
            if ($applicant) $jobs[]=['smtp',$email,'Demo başvurunuz alındı','Demo başvurunuz alındı. En kısa sürede sizinle iletişime geçeceğiz.'];
            $jobs[]=['smtp',null,'Yeni VetZimo demo başvurusu','Yeni başvuru: '.$clinic.'. Başvuruyu yönetim panelinden inceleyin.'];
        }
        if ($settings['waEnabled']) $jobs[]=['whatsapp'];
        foreach ($jobs as $job) {
            try { $this->send(...$job); }
            catch (\Throwable $error) { error_log('VetZimo demo notification: '.($error instanceof RuntimeException && $error->getCode()===502 ? $error->getMessage() : get_class($error))); }
        }
    }
}
