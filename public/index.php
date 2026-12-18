<?php
declare(strict_types=1);

use VetNet\Cpanel\ClinicApi;
use VetNet\Cpanel\ClinicAccess;
use VetNet\Cpanel\IdentityApi;
use VetNet\Cpanel\Center;
use VetNet\Cpanel\Database;
use VetNet\Cpanel\DealerLogin;
use VetNet\Cpanel\DealerWorkspace;
use VetNet\Cpanel\SessionRepository;

require_once dirname(__DIR__).'/src/autoload.php';
require_once dirname(__DIR__).'/src/StaffPlan.php';

foreach (['CenterSlots','AddonPackages','ClinicGuide','ClinicLegal','PartnerLifecycle','PartnerHub','SiteContact','MarketFooter','MarketContactPage','AppHub','AppDownloads','DemoAuto','MarketVerification','ServerErrors','CenterContact','SubscriptionReminders','OwnerPayment','ClinicRecords','ClinicChanges','ColdStorage','OutboundLimit','CronGuard','SystemHealth','BusinessReport','AppPush','DeviceHub','VisitTracker','ReviewLink','UiLocale','Totp','AppointmentReminders','Center','CenterManagement','MarketText','SaasPayment','DealerAgreement','CenterAnalytics','CenterDashboard','FamilyPhotos','StaffProfiles','PetListings','PasswordResets','VaccineContinuation','SaleDiscounts','ClinicAlerts','Notifications','ClinicContact','Weather','ExternalImport','ClinicTransfer','BulkClinicMessages','ClinicAccess','WebBuilder','WebBuilderAdmin','WebThemeDemo','Pregnancy','DailyNote','WebBuilderPublic','WebBooking','WebBuilderRoutes','HomeCare','HomeVisit','HomeVisitPages','PartnerIntake','DeliveryNotice','WorkspaceRepository','Database','DealerLogin','SessionRepository','DealerWorkspace','WorkspaceStream','WorkspaceSnapshot','Finance','PatientIdentity','DrugSafety','ClinicalRecord','CareTeam','CarePlan','FinanceOps','EmergencyCard','QualityNetwork','ClinicApi','StaffMail','IdentityApi','ClinicConsent','TeamTotp','WebInbox','MinistryBridge','SiteLegal','OmniInbox','SmsProvider','PhoneGateway','ClientPermit','SignDevice','PermitCampaign','PrintTemplates','Support','VetDrugCatalog','Livestock','LivestockHerd','LivestockFarm','LivestockFeed','LivestockRecords','LivestockForms','DemoSeed','Commerce','Appearance','MarketSeo','MarketI18n','OpenApi','WaitQueue','VaccinePacks','CashBoxes','ExpenseBook','StaffHr','BossBoard','IysConsent','SmsPump','ServerTick','ClinicMailPrefs','DueBook'] as $class) {
    require_once dirname(__DIR__) . '/src/' . $class . '.php';
}

function reply(array $body, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

/** Tarayıcıda açılan sayfa (API değil) hata verirse: "Oops!" sayfası, üzgün kedi-köpek ve güvenli dönüş bağlantısı. */
function wantsPage(): bool {
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    return in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET','HEAD'], true) && !str_starts_with($uri, '/api/')
        && str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html');
}
function oopsPage(int $status, string $message): never {
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    [$home, $label] = match (true) {
        str_starts_with($uri, '/platform') => ['/platform', 'Ana sayfaya dön'],
        str_starts_with($uri, '/clinic') => ['/clinic#overview', 'Genel bakışa dön'],
        str_starts_with($uri, '/yonetim') => ['/yonetim', 'Yönetim paneline dön'],
        str_starts_with($uri, '/hasta-sahibi'), str_starts_with($uri, '/app') => ['/app', 'Giriş sayfasına dön'],
        default => ['/', 'Ana sayfaya dön'],
    };
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $title = $status === 404 ? 'Aradığınız sayfayı bulamadık' : ($status >= 500 ? 'Bir şeyler ters gitti' : 'Bu sayfa açılamadı');
    $detail = $status >= 500 ? 'Sunucu isteğinizi şu an tamamlayamadı. Birkaç dakika sonra yeniden deneyin.' : $message;
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; frame-ancestors 'self'; form-action 'none'");
    echo '<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
        .'<title>Oops! · '.$e($title).'</title><link rel="icon" href="/favicon.ico?v=51"><link rel="stylesheet" href="/oops.css?v=1"></head><body><main class="oops">'
        .'<div class="oops-photo"><img src="/onboard-sad.webp?v=1" alt="Hüzünlü bir kedi ve köpek" width="960" height="600"><span class="oops-rain" aria-hidden="true"></span></div>'
        .'<h1>Oops!</h1><h2>'.$e($title).'</h2><p>'.$e($detail).'</p>'
        .'<div class="oops-actions"><a class="oops-btn" href="'.$e($home).'">'.$e($label).'</a></div>'
        .'<small>Hata kodu: '.$status.'</small></main></body></html>';
    exit;
}

/** Satış sitesi üst çubuğu: belirgin "Giriş yap" düğmesi (/app). Önceden üretilmiş sayfalara sunulurken eklenir. */
function marketLogin(string $html): string {
    if (str_contains($html,'class="head-login"')) return $html;
    $icon='<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4M10 17l5-5-5-5M15 12H3"/></svg>';
    $link='<a href="/app" class="head-login">'.$icon.'<span>Giriş yap</span></a>';
    $out=preg_replace('~<a href="/platform/deneme" class="button primary head-trial"~',$link.'$0',$html,1,$n);
    if (!$n) $out=preg_replace('~(<div class="head-actions"[^>]*>)~',$link.'$1',$html,1,$n);
    if (!$n || !is_string($out)) return $html;
    $css='<style>.head-login{display:inline-flex;align-items:center;gap:.45rem;min-height:44px;padding:.55rem 1.05rem;border-radius:999px;'
        .'border:1.5px solid var(--accent,#166345);color:var(--accent,#166345);background:var(--card,#fff);font-weight:750;font-size:.9rem;'
        .'text-decoration:none;white-space:nowrap;box-shadow:0 6px 18px #12392614;transition:background .2s,color .2s,transform .2s}'
        .'.head-login:hover,.head-login:focus-visible{background:var(--accent-bg,#176345);color:var(--inverse,#fff);transform:translateY(-1px)}'
        .'.head-login svg{flex:none}@media(max-width:760px){.head-login{min-height:40px;padding:.45rem .8rem;font-size:.85rem}}'
        .'@media(max-width:420px){.head-actions .theme{max-width:8.5rem}}'
        // Mobilde dil ve tema düğmeleri betikle sonradan gelir; yerini baştan ayır ki başlık yüklenirken kaymasın.
        .'@media(max-width:760px){.header-inner .head-actions{min-width:6.6rem;min-height:44px;justify-content:flex-end;order:2;margin-left:auto}'
        // Telefonda sabit iki satır: 1) logo + Giriş yap, 2) sağda dil, tema, Menü. Genişliğe göre tek başına alt satıra düşen düğme kalmaz.
        .'.header-inner{row-gap:.3rem}.header-inner::after{content:"";order:1;flex-basis:100%;height:0}.header-inner .head-login{margin-left:auto}'
        .'.header-inner .nav-toggle{order:3}.header-inner nav{order:4}}'
        // "Bir kliniğin günü" sahneleri aynı hücrede üst üste durur: panel hep en uzun sahne boyunda kalır, sahne değişince alttaki içerik kaymaz.
        .'.lp-panel{grid-template-areas:"scene"}.lp-panel [data-scene]{display:grid;grid-area:scene;visibility:hidden;animation:none}'
        .'.lp-panel [data-scene].on{visibility:visible;animation:lp-in .5s ease both}</style>';
    $css.='<style>.head-theme{display:inline-grid;place-items:center;width:44px;height:44px;flex:none;border-radius:50%;border:1.5px solid var(--line,#d9e5dc);'
        .'background:var(--card,#fff);color:var(--text,#142b24);cursor:pointer;transition:transform .2s,background .2s}.head-theme:hover,.head-theme:focus-visible{transform:rotate(-12deg);border-color:var(--accent,#166345)}'
        .'.head-actions{flex-wrap:nowrap;gap:.6rem}.head-actions .head-trial{white-space:nowrap}'
        .'@media(max-width:1440px){.header-inner nav a{padding-inline:.4rem}.header-inner nav{gap:.1rem}}'
        .'@media(max-width:1320px){.header-inner nav a{font-size:.9rem;padding-inline:.3rem}.vetzimo-wordmark{width:128px;height:auto}}'
        .'@media(min-width:1051px) and (max-width:1300px){.header-inner{flex-wrap:wrap;row-gap:.45rem;padding-block:.4rem}.head-actions{margin-left:auto}}</style>'
        .'<script type="module" src="/market-header.js?v=1"></script>';
    return preg_replace('~</head>~',$css.'</head>',$out,1) ?? $out;
}

/** Paket veya rol bu özelliği kapatmışsa isteği reddeder. */
function requireFeature(array $actor,string $key,bool $write=false): void {
    if (in_array($actor['role'] ?? '',['dealer','branch','staff'],true) && !VetNet\Cpanel\ClinicAccess::feature($actor,$key,$write)) {
        throw new RuntimeException('Bu özellik paketinizde veya kullanıcı yetkinizde kapalı.',403);
    }
}
function input(int $limit): object {
    if (!preg_match('~\Aapplication/json(?:\s*;|\z)~i', $_SERVER['CONTENT_TYPE'] ?? '')) {
        throw new RuntimeException('JSON içerik bekleniyor.', 415);
    }
    $raw = file_get_contents('php://input', false, null, 0, $limit + 1);
    if ($raw === false || strlen($raw) > $limit) throw new RuntimeException('İstek çok büyük.', 413);
    try {
        $value = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('JSON içeriği geçersiz.', 400);
    }
    if (!$value instanceof stdClass) throw new RuntimeException('JSON nesnesi bekleniyor.', 400);
    return $value;
}

function marketAndPanelFavicon(string $html,string $assets): string {
    return preg_replace('~<link\s+rel="icon"[^>]*>~',
        '<link rel="icon" href="/favicon.ico?v=51" type="image/x-icon">',$html,1) ?? $html;
}

function sessionCookie(string $name, string $value, int $expires): void {
    setcookie($name, $value, [
        // Lax: SMS, e-posta, bildirim veya başka uygulamadan gelen bağlantıyla açılınca oturum korunur.
        // Değişiklik yapan istekler ayrıca Origin denetimiyle korunur (aşağıda).
        'expires'=>$expires, 'path'=>'/', 'secure'=>true, 'httponly'=>true, 'samesite'=>'Lax',
    ]);
}

ini_set('display_errors','0');
// JSON yanıtlarını sıkıştır (büyük çalışma alanlarında aktarımı ~10 kat küçültür).
if (extension_loaded('zlib') && !ini_get('zlib.output_compression')) ini_set('zlib.output_compression','1');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

try {
    $configPath = getenv('VETNET_CPANEL_CONFIG') ?: dirname(__DIR__) . '/config.php';
    $secure = in_array($_SERVER['HTTPS'] ?? '', ['on','1'], true);
    // Adres çubuğuna yalnız "vetzimo.com" yazıldığında (iPhone/iPad Safari http ile açar) ya da www ile gelindiğinde
    // boş hata yerine kalıcı olarak güvenli ana adrese yönlendir. Gövde gönderen istekler yönlendirilmez.
    $requestHost = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET','HEAD'], true) && preg_match('/\A[a-z0-9.-]{1,253}(?::\d{1,5})?\z/', $requestHost)) {
        $mainOrigin = is_file($configPath) ? (string)((require $configPath)['origin'] ?? '') : '';
        $mainHost = strtolower((string)parse_url($mainOrigin, PHP_URL_HOST));
        $bareHost = preg_replace('/:\d+\z/', '', $requestHost);
        $target = null;
        if ($mainHost !== '' && $bareHost === 'www.'.$mainHost) $target = rtrim($mainOrigin, '/');
        elseif (!$secure) $target = ($mainHost !== '' && $bareHost === $mainHost) ? rtrim($mainOrigin, '/') : 'https://'.$bareHost;
        if ($target !== null) {
            $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
            header('Location: '.$target.(str_starts_with($uri, '/') && !str_starts_with($uri, '//') ? $uri : '/'), true, 301);
            exit;
        }
    }
    if (!$secure) {
        throw new RuntimeException('HTTPS bağlantısı gerekli.', 400);
    }
    if (!is_file($configPath)) throw new RuntimeException('PHP yapılandırması eksik.', 503);
    $config = require $configPath;
    VetNet\Cpanel\StaffMail::configure((string)($config['encryptionKey'] ?? ''));
    VetNet\Cpanel\SmsProvider::configure($config);
    $origin = $config['origin'];
    $method = $_SERVER['REQUEST_METHOD'];
    // REQUEST_URI is a request target. Leading // is part of its path.
    [$rawPath,$queryString] = array_pad(explode('?',$_SERVER['REQUEST_URI'],2),2,'');
    $path = '/'.ltrim($rawPath,'/');
    if ($method==='GET' && $rawPath!==$path && in_array(rtrim($path,'/'),['/clinic','/yonetim','/app','/giris','/hasta-sahibi'],true)) {
        header('Location: '.rtrim($path,'/').($queryString!=='' ? '?'.$queryString : ''),true,308);
        exit;
    }
    if (in_array($path, ['/app/','/giris/','/hasta-sahibi/','/yonetim/','/clinic/'], true)) {
        header('Location: '.rtrim($path,'/'),true,308);
        exit;
    }
    // Giriş adresi /app oldu. Eski /giris bağlantıları (e-postalardaki etkinleştirme bağlantıları dahil)
    // kalıcı olarak yönlenir; tarayıcı # sonrasını korur.
    // Klinik paneli /clinic oldu. Eski /klinik bağlantıları (bildirim ve e-posta bağlantıları dahil) kalıcı yönlenir.
    if ($path === '/klinik' || str_starts_with($path,'/klinik/')) {
        header('Location: /clinic'.substr($path,7).($queryString!=='' ? '?'.$queryString : ''),true,$method==='GET'||$method==='HEAD'?301:308);
        exit;
    }
    if ($path === '/giris') {
        header('Location: /app'.($queryString!=='' ? '?'.$queryString : ''),true,$method==='GET'||$method==='HEAD'?301:308);
        exit;
    }
    if (preg_match('~\A(?:/api/(?:vebot(?:/|$)|ops/tools/?$)|/platform/ozellikler/vebot/?$)~i',$path)) {
        throw new RuntimeException('Sayfa bulunamadı.',404);
    }
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $originHost = strtolower((string)parse_url($origin, PHP_URL_HOST));
    $originPort = parse_url($origin, PHP_URL_PORT) ?? 443;
    $primaryHost = $host === $originHost.':'.$originPort || ($originPort===443 && $host===$originHost);
    $externalWeb = !$primaryHost && VetNet\Cpanel\WebBuilder::acceptsHost($config,$host);
    if (!$primaryHost && !$externalWeb && preg_match('/\A[a-z0-9.-]{4,253}\z/D',$host)) {
        // Yönetim panelinden "sunucuda hazır" işaretlenen bayi alan adları (config listesine elle ekleme gerekmez).
        try { $externalWeb = VetNet\Cpanel\WebBuilder::liveHost(Database::connect($config['dsn'],$config['username'],$config['password']),$host); } catch (\Throwable) {}
    }
    if (!$primaryHost && !$externalWeb) throw new RuntimeException('Site bulunamadı.',404);
    if ($primaryHost && $path==='/.well-known/assetlinks.json' && in_array($method,['GET','HEAD'],true)) {
        header('Content-Type: application/json; charset=utf-8');
        $hashes=array_values(array_unique(array_values(array_filter((array)($config['androidWebAppFingerprints']??[]),
            static fn($fingerprint)=>is_string($fingerprint)&&preg_match('/\A(?:[A-F0-9]{2}:){31}[A-F0-9]{2}\z/D',$fingerprint)))));
        $links=$hashes?[['relation'=>['delegate_permission/common.handle_all_urls'],
            'target'=>['namespace'=>'android_app','package_name'=>'com.vetzimo.vetzimo',
                'sha256_cert_fingerprints'=>$hashes]]]:[];
        if ($method==='GET') echo json_encode($links,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        exit;
    }
    if ($primaryHost && $path==='/uygulama' && in_array($method,['GET','HEAD'],true)) {
        header("Content-Security-Policy: default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
        header('Content-Type: text/html; charset=utf-8');
        if ($method==='GET') readfile(__DIR__.'/vetzimo-kurulum.html');
        exit;
    }
    // Gelen kutusu webhook'ları (Meta, Telegram, SMS ve e-posta sağlayıcıları): imza veya gizli anahtarla doğrulanır, çerez kullanmaz.
    if (!$externalWeb && preg_match('~\A/api/inbox/hook/([a-f0-9]{40})\z~',$path,$hookMatch) && in_array($method,['GET','POST'],true)) {
        $raw=(string)file_get_contents('php://input',false,null,0,524289);
        if (strlen($raw)>524288) { http_response_code(413); exit; }
        $headers=[];
        foreach ($_SERVER as $name=>$value) if (str_starts_with($name,'HTTP_') && is_string($value)) $headers[strtolower(str_replace('_','-',substr($name,5)))]=$value;
        $hookDb=Database::connect($config['dsn'],$config['username'],$config['password']);
        [$hookCode,$hookType,$hookBody]=(new VetNet\Cpanel\OmniInbox($hookDb,(string)($config['encryptionKey'] ?? ''),$origin,$config['inboxEndpoints'] ?? []))
            ->hook($hookMatch[1],$method,$_GET,$headers,$raw,time());
        http_response_code($hookCode);
        header('Content-Type: '.$hookType.'; charset=utf-8');
        header('Cache-Control: no-store');
        echo $hookBody;
        exit;
    }
    // Açık API (salt okuma): çerez değil API anahtarıyla doğrulanır; tarayıcıdan çağrılmak için değildir (CORS başlığı verilmez).
    if (!$externalWeb && ($path==='/api/v1' || str_starts_with($path,'/api/v1/'))) {
        $apiHeaders=[];
        foreach ($_SERVER as $name=>$value) if (str_starts_with($name,'HTTP_') && is_string($value)) $apiHeaders[strtolower(str_replace('_','-',substr($name,5)))]=$value;
        $apiDb=Database::connect($config['dsn'],$config['username'],$config['password']);
        [$apiCode,$apiOut,$apiBody]=(new VetNet\Cpanel\OpenApi($apiDb,(string)($config['encryptionKey'] ?? '')))
            ->serve($method,$path,$_GET,$apiHeaders,(string)($_SERVER['REMOTE_ADDR'] ?? ''),time());
        http_response_code($apiCode);
        header('Content-Type: application/json; charset=utf-8');
        foreach ($apiOut as $hn=>$hv) header($hn.': '.$hv);
        if ($method!=='HEAD') echo json_encode($apiBody,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        exit;
    }
    // Bakanlık köprüsü ajanı tarayıcı değildir (Origin göndermez) ve çerezle değil kendi anahtarıyla doğrulanır.
    // TEB Sanal POS dönüşü: bankanın ödeme sayfasından tarayıcının gönderdiği form (Origin bankadır, çerez kullanılmaz).
    // Paket kararı imzalı dönüşe değil bankanın API'sindeki kesin duruma göre verilir; hata olursa zamanlanmış görev tekrar sorar.
    if (!$externalWeb && $path==='/api/saas/teb/return' && $method==='POST') {
        $tebNow=time();
        $tebResult='checking';
        try {
            $tebDb=Database::connect($config['dsn'],$config['username'],$config['password']);
            (new DealerLogin($tebDb,$config['rateSecret']))->throttle('teb-return:'.($_SERVER['REMOTE_ADDR'] ?? ''),$tebNow);
            $tebRaw=(string)file_get_contents('php://input',false,null,0,16385);
            $tebResult=(new VetNet\Cpanel\SaasPayment($tebDb,(string)($config['encryptionKey'] ?? ''),$config))->tebReturn($tebRaw,$tebNow);
        } catch (\Throwable $tebError) { error_log('VetZimo TEB return: '.get_class($tebError)); }
        header('Location: /clinic#kredi-magazasi/'.match($tebResult){'paid'=>'odeme-tamam','failed'=>'odeme-hata',default=>'odeme-kontrol'},true,303);
        exit;
    }
    // Hasta sahibi kart ödemesi (bayinin kendi TEB Sanal POS'u) dönüşü: aynı ilke, tahsilat yalnız banka teyidiyle yazılır.
    if (!$externalWeb && $path==='/api/owner-pay/teb/return' && $method==='POST') {
        $tebNow=time();
        $ownerTeb=['result'=>'checking','link'=>true];
        try {
            $tebDb=Database::connect($config['dsn'],$config['username'],$config['password']);
            (new DealerLogin($tebDb,$config['rateSecret']))->throttle('owner-teb-return:'.($_SERVER['REMOTE_ADDR'] ?? ''),$tebNow);
            $ownerTeb=(new VetNet\Cpanel\OwnerPayment($tebDb,(string)($config['encryptionKey'] ?? ''),$config))->tebReturn((string)file_get_contents('php://input',false,null,0,16385),$tebNow);
        } catch (\Throwable $tebError) { error_log('VetZimo owner TEB return: '.get_class($tebError)); }
        header('Location: /odeme-sonuc?d='.$ownerTeb['result'].($ownerTeb['link']?'':'&k=app'),true,303);
        exit;
    }
    $bridgeAgent=!$externalWeb && (str_starts_with($path,'/api/bridge/agent/') || str_starts_with($path,'/api/phone/agent/') || $path==='/api/saas/paytr/callback' || $path==='/api/owner-pay/paytr' || str_starts_with($path,'/api/partner-intake/')) && !isset($_SERVER['HTTP_ORIGIN']);
    // "Referrer-Policy: no-referrer" altında tarayıcılar sayfa içi (gezinen) form gönderiminde Origin'i "null" yollar.
    // Bu durumda tarayıcının kendisinin eklediği, sayfanın değiştiremediği Sec-Fetch-Site başlığı aynı kaynağı kanıtlar.
    $sameSiteNullOrigin=($_SERVER['HTTP_ORIGIN'] ?? '')==='null' && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')==='same-origin';
    if ($method !== 'GET' && !$bridgeAgent && !$sameSiteNullOrigin && !hash_equals($externalWeb ? 'https://'.$host : $origin, $_SERVER['HTTP_ORIGIN'] ?? '')) {
        if (!$externalWeb && $path==='/clinic/evde-hizmet' && in_array($_GET['gorunum']??'',['ayarlar','bildirim-ayarlari'],true)) {
            VetNet\Cpanel\HomeVisitPages::settingsError('İstek kaynağı doğrulanamadı. Ayarları VetZimo üzerinden yeniden açıp kaydetmeyi deneyin.',403);
        }
        if (!$externalWeb && $path==='/web-sitem') {
            VetNet\Cpanel\WebBuilderRoutes::editorError('Formun kaynağı doğrulanamadı. Web Sitem bölümünü VetZimo panelinden yeniden açın ve tekrar deneyin.',403);
        }
        throw new RuntimeException('İstek kaynağı doğrulanamadı.', 403);
    }
    // Satış sitesi "Satın Alın": giriş yapmış bayi doğrudan ödeme ekranına (seçilen paket ve dönemle) gider;
    // giriş yapılmamışsa seçim 30 dakikalık çerezde tutulur, girişten sonra ödeme ekranı açılır.
    if (!$externalWeb && $method === 'GET' && rtrim($path,'/') === '/platform/satin-al') {
        $buyPlan=(string)($_GET['plan'] ?? '');
        $buyPeriod=($_GET['donem'] ?? '')==='monthly' ? 'monthly' : 'yearly';
        if (!preg_match('/\A[a-z0-9][a-z0-9-]{0,31}\z/',$buyPlan)) { header('Location: /platform/paketler',true,302); exit; }
        $buyDb=Database::connect($config['dsn'],$config['username'],$config['password']);
        // Yalnız satışta (yayında, silinmemiş) olan paket satın alınabilir; ad katalogdan gelir (merkezde değiştirilen ad da görünür).
        $buyInfo=(new VetNet\Cpanel\Commerce($buyDb))->catalog()[$buyPlan] ?? null;
        if (!is_array($buyInfo) || ($buyInfo['published'] ?? true)===false || ($buyInfo['deleted'] ?? false)===true || $buyPlan==='ucretsiz') { header('Location: /platform/paketler',true,302); exit; }
        $buyName=mb_substr(trim((string)($buyInfo['name'] ?? $buyPlan)),0,120);
        $buyActor=(new SessionRepository($buyDb))->resolve($_COOKIE,time());
        $buyHash='#kredi-magazasi/paket-'.$buyPlan.'-'.$buyPeriod;
        if (($buyActor['role'] ?? '')==='dealer') { header('Location: /clinic'.$buyHash,true,302); exit; }
        // Hesabı olmayan: telefon doğrulama + sözleşme + şifre ile hesap açılır; girişten sonra seçilen paketin ödeme adımı açılır.
        setcookie('vz_buy',$buyPlan.'-'.$buyPeriod,['expires'=>time()+7*86400,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
        header('Location: /platform/deneme?plan='.rawurlencode($buyPlan).'&donem='.$buyPeriod.'&satin-al=1&ad='.rawurlencode($buyName),true,302);
        exit;
    }
    if (!$externalWeb && in_array($method,['GET','HEAD'],true) && preg_match('~\A/(?:yandex_[0-9a-f]{6,40}|google[0-9a-f]{8,40})\.html\z~',$path)) {
        // Arama motoru doğrulama dosyaları (Yandex Webmaster / Google Search Console "HTML dosyası" yöntemi): Satış Sitesi Stüdyosu'ndaki kayıtlı koddan.
        $verifyFile=(new VetNet\Cpanel\MarketVerification(Database::connect($config['dsn'],$config['username'],$config['password'])))->file($path);
        if ($verifyFile===null) throw new RuntimeException('Sayfa bulunamadı.',404);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-cache');
        header('X-Content-Type-Options: nosniff');
        echo $verifyFile;
        exit;
    }
    if (!$externalWeb && in_array($method,['GET','HEAD'],true) && ($path === '/robots.txt' || $path === '/sitemap.xml')) {
        // Arama motorları: satış sitesi açık, uygulama/API/kişisel bağlantılar kapalı; site haritası sayfa dosyalarından üretilir.
        header('Cache-Control: public, max-age=3600');
        header('X-Content-Type-Options: nosniff');
        if ($path === '/robots.txt') { header('Content-Type: text/plain; charset=utf-8'); echo VetNet\Cpanel\MarketSeo::robots((string)$origin); exit; }
        header('Content-Type: application/xml; charset=utf-8');
        $seoPages=json_decode((string)@file_get_contents(rtrim($config['assets'],'/').'/cpanel-market-pages.json'),true) ?: [];
        echo VetNet\Cpanel\MarketSeo::sitemap((string)$origin,$seoPages,rtrim($config['assets'],'/').'/market-pages',array_keys(VetNet\Cpanel\SiteLegal::DOCS));
        exit;
    }
    // Satış sitesi dil sürümleri: /en/, /de/platform/ozellikler … sunucuda çevrilmiş ayrı sayfalardır (arama motorları her dili ayrı dizine ekler).
    $marketLang='tr';
    $langSplit=null;
    if (!$externalWeb && in_array($method,['GET','HEAD'],true) && ($path === '/' || $path === '/platform' || str_starts_with($path,'/platform/') || ($langSplit=VetNet\Cpanel\MarketI18n::split($path)) !== null)) {
        $langPath=$langSplit[1] ?? ($path==='/' ? '/platform' : rtrim($path,'/'));
        $pathLang=$langSplit[0] ?? 'tr';
        $wanted=$_GET['lang'] ?? null;
        $isBot=VetNet\Cpanel\MarketSeo::isBot((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $cookieLang=$_COOKIE['vetzimo_ui_lang'] ?? null;
        $target=null;
        if (is_string($wanted) && ($wanted==='tr' || in_array($wanted,VetNet\Cpanel\MarketI18n::LANGS,true))) {
            // Dil seçici: seçimi hatırla ve o dilin adresine geç.
            if (!$isBot) setcookie('vetzimo_ui_lang',$wanted,['expires'=>time()+31536000,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
            $target=VetNet\Cpanel\MarketI18n::url($wanted,$langPath);
        } elseif ($wanted==='auto' && $pathLang!=='tr') {
            // "Otomatik": seçim unutulur, asıl adreste tarayıcı diline göre gösterilir.
            $target=VetNet\Cpanel\MarketI18n::url('tr',$langPath).'?lang=auto';
        } elseif ($wanted===null && $pathLang==='tr' && !$isBot && is_string($cookieLang) && in_array($cookieLang,VetNet\Cpanel\MarketI18n::LANGS,true) && VetNet\Cpanel\MarketI18n::translatable($langPath)) {
            $target=VetNet\Cpanel\MarketI18n::url($cookieLang,$langPath);
        } elseif ($pathLang!=='tr' && $path!==VetNet\Cpanel\MarketI18n::url($pathLang,$langPath)) {
            // /en → /en/, /en/platform → /en/, sondaki eğik çizgi; Türkçe kalan sayfalar öneksiz adrese.
            header('Location: '.VetNet\Cpanel\MarketI18n::url($pathLang,$langPath),true,301);
            exit;
        }
        if ($target!==null && $target!==$path) {
            header('Cache-Control: no-store');
            header('Location: '.$target,true,302);
            exit;
        }
        if ($pathLang!=='tr') { $marketLang=$pathLang; $path=$langPath; }
    }
    if (!$externalWeb && $method === 'GET' && ($path === '/' || $path === '/platform' || str_starts_with($path,'/platform/'))) {
        $marketPath=$path==='/' ? '/platform' : rtrim($path,'/');
        if (preg_match('~\A/platform/yasal(?:/([a-z-]+))?\z~',$marketPath,$legalMatch)) {
            $legalSlug=$legalMatch[1] ?? null;
            if ($legalSlug!==null && !VetNet\Cpanel\SiteLegal::siteSlug($legalSlug)) throw new RuntimeException('Sayfa bulunamadı.',404);
            $shellFile=rtrim($config['assets'],'/').'/market-pages/'.hash('sha256','/platform/hakkimizda').'.html';
            if (!is_file($shellFile)) throw new RuntimeException('Sayfa bulunamadı.',404);
            header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; object-src 'none'; base-uri 'none'; frame-ancestors 'self'; form-action 'self'");
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-cache');
            $marketDb = Database::connect($config['dsn'],$config['username'],$config['password']);
            $theme = (new VetNet\Cpanel\Appearance($marketDb))->read();
            $marketLegal=new VetNet\Cpanel\SiteLegal($marketDb);
            $html=$marketLegal->page($legalSlug,marketAndPanelFavicon(file_get_contents($shellFile),$config['assets']));
            $html=$marketLegal->applyFooter(VetNet\Cpanel\MarketFooter::apply($html,$marketLegal->company(),time()),time());
            $palette = htmlspecialchars($theme['palette'],ENT_QUOTES,'UTF-8');
            $html = preg_replace('~<html lang="tr"[^>]*>~', '<html lang="tr" data-site-palette="'.$palette.'" data-theme-lock="'.($theme['locked']?'true':'false').'" data-theme="'.($palette ?: 'classic').'">', $html, 1);
            $html = VetNet\Cpanel\MarketSeo::apply($html,$marketPath,(string)$origin,true,$marketLegal->company());
            $html = (new VetNet\Cpanel\MarketVerification($marketDb))->apply($html);
            echo VetNet\Cpanel\UiLocale::page(marketLogin($html),$config);
            exit;
        }
        // Klinik rehberi satış sitesinden kaldırıldı; içerik yalnız ücretli paketlerde uygulama içinde (Diğer › Klinik Rehberi).
        if ($marketPath==='/platform/blog' || str_starts_with($marketPath,'/platform/blog/')) { header('Location: /platform',true,301); exit; }
        $key = hash('sha256',$marketPath);
        $file = rtrim($config['assets'],'/').'/market-pages/'.$key.'.html';
        if (!is_file($file)) throw new RuntimeException('Sayfa bulunamadı.',404);
        header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; object-src 'none'; base-uri 'none'; frame-ancestors 'self'; form-action 'self'");
        header('Content-Type: text/html; charset=utf-8');
        $marketDb = Database::connect($config['dsn'],$config['username'],$config['password']);
        $theme = (new VetNet\Cpanel\Appearance($marketDb))->read();
        $html = marketAndPanelFavicon(file_get_contents($file),$config['assets']);
        $page = (new VetNet\Cpanel\CenterManagement($marketDb,new Center($marketDb,$config)))->market($marketPath);
        if ($page) {
            // Stüdyo eski sürümü boş SEO alanlarını menü adıyla ("Ana sayfa", "VetZimo · Ana sayfa") kaydediyordu;
            // bu yer tutucular arama başlığını ve H1'i ezmesin, sayfanın kendi SEO metni kullanılsın.
            if (VetNet\Cpanel\MarketSeo::placeholder($marketPath,(string)($page['title'] ?? ''),(string)($page['description'] ?? ''))) { $page['title']=''; $page['description']=''; }
            // Yönetici başlığı Türkçe yazılır; diğer dillerde katalogdaki çevirisi, yoksa sayfanın çevrilmiş SEO metni kullanılır.
            if ($marketLang!=='tr' && $page['title']!=='') {
                $adminMap=VetNet\Cpanel\MarketI18n::catalog($config['assets'],$marketLang);
                $adminT=static function(string $v) use ($adminMap): ?string {
                    $v=trim($v); if ($v==='') return null;
                    $done=VetNet\Cpanel\MarketI18n::lookup($v,$adminMap);
                    if ($done===null && preg_match('~\A(VetZimo\s*[|·:–-]\s*)(.+)\z~u',$v,$m)) { $rest=VetNet\Cpanel\MarketI18n::lookup($m[2],$adminMap); if ($rest!==null) $done=$m[1].$rest; }
                    return $done;
                };
                $seoDef=VetNet\Cpanel\MarketSeo::PAGES[VetNet\Cpanel\MarketSeo::ALIASES[$marketPath] ?? $marketPath] ?? null;
                $title=$adminT((string)$page['title']);
                if ($title===null) { $page['title']=''; $page['description']=''; }
                else {
                    $page['title']=$title;
                    $page['description']=$adminT((string)($page['description'] ?? '')) ?? ($seoDef ? VetNet\Cpanel\MarketI18n::lookup($seoDef[1],$adminMap) : null) ?? (string)$page['description'];
                    $page['keywords']='';
                }
            }
        }
        if ($page) {
            $fields=[];
            $html=VetNet\Cpanel\MarketText::transform($html,$page['edits'] ?? [],$fields);
          if ($page['title']!=='') {
            $title=htmlspecialchars($page['title'],ENT_QUOTES,'UTF-8');
            $description=htmlspecialchars($page['description'],ENT_QUOTES,'UTF-8');
            $html=preg_replace_callback('~<title>.*?</title>~s',static fn()=>'<title>'.$title.(stripos($title,'VetZimo')===false?' · VetZimo':'').'</title>',$html,1);
            $keywords=htmlspecialchars((string)($page['keywords'] ?? ''),ENT_QUOTES,'UTF-8');
            $html=preg_replace_callback('~<meta name="description" content="[^"]*">~',static fn()=>'<meta name="description" content="'.$description.'">'.($keywords!==''?'<meta name="keywords" content="'.$keywords.'">':''),$html,1);
            // Başlık sayfadaki renk geçişli stili korur; uzun SEO başlıkları sayfaya sığacak boyutta yazılır.
            $longTitle=mb_strlen($page['title'],'UTF-8')>28;
            $html=preg_replace_callback('~(<h1)([^>]*>).*?(</h1>)~s',static fn($m)=>$m[1].(!str_contains($m[2],'class=')?' class="lp-seo-h1'.($longTitle?' lp-h1-long':'').'"':'').$m[2].'<em class="grad">'.$title.'</em>'.$m[3],$html,1);
          }
            if (!empty($page['section_title']) || !empty($page['section_text'])) {
                $escape=static fn(string $value)=>htmlspecialchars($value,ENT_QUOTES,'UTF-8');
                $section='<section class="block"><h2>'.$escape($page['section_title'] ?? '').'</h2><p>'.
                    nl2br($escape($page['section_text'] ?? '')).'</p>';
                $sectionUrl=$page['section_url'] ?? '';
                if (filter_var($sectionUrl,FILTER_VALIDATE_URL) && strtolower((string)parse_url($sectionUrl,PHP_URL_SCHEME))==='https') $section.='<a class="button outline" href="'.$escape($sectionUrl).'">Ayrıntıları incele</a>';
                $html=preg_replace_callback('~</main>~',static fn()=>$section.'</section></main>',$html,1);
            }
        }
        if ($marketPath==='/platform/paketler') {
            $cards=(new VetNet\Cpanel\Commerce($marketDb))->marketPackages();
            $html=preg_replace_callback('~<!-- vetnet-package-catalog -->.*?<!-- /vetnet-package-catalog -->~s',static fn()=>$cards,$html,1);
        }
        $html=str_replace(['VeTNeT','VETNET'],['VetZimo','VETZIMO'],$html);
        $marketLegal=new VetNet\Cpanel\SiteLegal($marketDb);
        if ($marketPath==='/platform/iletisim') $html=VetNet\Cpanel\MarketContactPage::apply($html,$marketLegal->company());
        $html=VetNet\Cpanel\MarketFooter::apply($html,$marketLegal->company(),time());
        $html=$marketLegal->applyFooter($html,time());
        $palette = htmlspecialchars($theme['palette'],ENT_QUOTES,'UTF-8');
        $html = preg_replace('~<html lang="tr"[^>]*>~', '<html lang="tr" data-site-palette="'.$palette.'" data-theme-lock="'.($theme['locked']?'true':'false').'" data-theme="'.($palette ?: 'classic').'">', $html, 1);
        $marketMap=$marketLang==='tr' ? [] : VetNet\Cpanel\MarketI18n::catalog($config['assets'],$marketLang);
        $html = VetNet\Cpanel\MarketSeo::apply($html,$marketPath,(string)$origin,!empty($page['title']),$marketLegal->company(),null,$marketLang,$marketMap);
        $html = (new VetNet\Cpanel\MarketVerification($marketDb))->apply($html);
        $html = marketLogin($html);
        $html=$marketLang!=='tr' ? VetNet\Cpanel\MarketI18n::render($html,$marketLang,$marketMap) : VetNet\Cpanel\MarketI18n::faqLd($html);
        echo VetNet\Cpanel\UiLocale::page($html,$config,$marketLang==='tr' ? null : $marketLang);
        exit;
    }
    // Genel Bakış › Dikkat gerektirenler: alan adı talepleri ayrı sayfada (Web Sitesi Yönetimi › Özel alan adları).
    if (!$externalWeb && $method === 'GET' && $path === '/yonetim' && ($_GET['tab'] ?? '') === 'web-siteleri') {
        header('Location: /yonetim/web-siteleri?alan=1', true, 303);
        exit;
    }
    if (!$externalWeb && $method === 'GET' && in_array($path, ['/clinic', '/app','/hasta-sahibi','/yonetim'], true)) {
        if ($path === '/clinic') {
            $db = Database::connect($config['dsn'], $config['username'], $config['password']);
            $actor = (new SessionRepository($db))->resolve($_COOKIE, time());
            if (!in_array($actor['role'] ?? '',['dealer','branch','staff'],true)) {
                header('Location: /app', true, 303);
                exit;
            }
            // Satış sitesinden "Satın Alın" ile gelip giriş yapan bayi: seçtiği paketin ödeme adımına geçer.
            $buyIntent=(string)($_COOKIE['vz_buy'] ?? '');
            if ($buyIntent!=='') {
                setcookie('vz_buy','',['expires'=>1,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
                if (($actor['role'] ?? '')==='dealer' && preg_match('/\A[a-z0-9][a-z0-9-]{0,31}-(?:monthly|yearly)\z/',$buyIntent)) {
                    header('Location: /clinic#kredi-magazasi/paket-'.$buyIntent, true, 303);
                    exit;
                }
            }
        }
        $file = rtrim($config['assets'], '/') . (match ($path) {
            '/clinic' => '/index.html',
            '/yonetim' => '/identity-merkez-20261123-r65.html',
            default => '/identity.html',
        });
        if (!is_readable($file)) throw new RuntimeException('VetZimo arayüz dosyaları eksik.', 503);
        header("Content-Security-Policy: default-src 'self'; script-src 'self' 'wasm-unsafe-eval'; worker-src 'self'; frame-src 'self' https://www.paytr.com; connect-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; media-src 'self' blob:; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
        header('Content-Type: text/html; charset=utf-8');
        // Yüklü uygulamalar (Android/iOS/masaüstü/PWA) sürüm etiketi aynı kalıp içeriği değişen dosyaları "değişmez" önbellekte
        // tutabiliyor; bu beyaz ekrana yol açar. Her cihaz dönem değişince bir kez HTTP önbelleğini temizler.
        // Yalnız "cache": oturum, çerezler ve cihazdaki şifreli çalışma alanı önbelleği silinmez.
        $cacheEpoch = '20261204b';
        if (($_COOKIE['vz_cv'] ?? '') !== $cacheEpoch) {
            header('Clear-Site-Data: "cache"');
            setcookie('vz_cv',$cacheEpoch,['expires'=>time()+400*86400,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
        }
        $html = marketAndPanelFavicon(file_get_contents($file),$config['assets']);
        $pwa = '<link rel="manifest" href="/vetzimo.webmanifest"><link rel="apple-touch-icon" href="/vetzimo-pwa-192.png"><script defer src="/pwa-install.js?v=68"></script>';
        echo VetNet\Cpanel\UiLocale::page(str_ireplace('</head>',$pwa.'</head>',$html),$config);
        exit;
    }
    if (!$externalWeb && $path === '/api/identity/config' && $method === 'GET') {
        reply(['preview'=>false,'clinic'=>null,'captchaSiteKey'=>'']);
    }
    if (!$externalWeb && str_starts_with($path,'/api/locations/')) {
        if ($method!=='GET') {
            header('Allow: GET');
            reply(['error'=>'Yalnızca listeleme desteklenir.'],405);
        }
        if (!preg_match('~\A/api/locations/(districts|neighborhoods)/([1-9][0-9]{0,5})\z~D',$path,$location)) {
            reply(['error'=>'Adres listesi bulunamadı.'],404);
        }
        if (!is_readable(dirname(__DIR__).'/database/visit-addresses.json')) {
            reply(['error'=>'Adres veri dosyası yüklenemedi.'],503);
        }
        $items=array_map(static fn(array $entry): array=>['id'=>$entry[0],'name'=>$entry[1]],
            VetNet\Cpanel\HomeVisit::location($location[1],(int)$location[2]));
        if (class_exists(Collator::class)) {
            $turkish=new Collator('tr_TR');
            usort($items,static fn(array $a,array $b): int=>$turkish->compare($a['name'],$b['name']));
        }
        reply(['items'=>$items]);
    }
    // Oluşturulan klinik siteleri (kendi alan adındakiler dahil) ve yönetim ekranları seçilen dilde açılır.
    if ($externalWeb || preg_match('~\A/(?:web|siteler|web-tema)/~',$path) || !$externalWeb && preg_match('~\A/(?:web-sitem(?:/.*)?|yonetim/web-siteleri|(?:clinic/|klinik/|yonetim/|hasta-sahibi/)?evde-hizmet(?:/takip)?)\z~D',$path)) {
        ob_start(static fn(string $html): string => stripos($html,'<!doctype html')===0
            ? VetNet\Cpanel\UiLocale::page($html,$config) : $html);
    }
    $db = Database::connect($config['dsn'], $config['username'], $config['password']);
    $now = time();
    // Sunucu saati: otomatik mesajlar (hatırlatma, toplu mesaj, KVKK kampanyası, VetZimo SMS) hiçbir kliniğin açık tarayıcısına bağlı
    // değildir; herhangi bir istek, yanıttan sonra dakikada en çok bir kez (tüm sunucuda tek istek) tüm bayilerin görevini başlatır.
    VetNet\Cpanel\ServerTick::kick($db,dirname(__DIR__),$config,(string)$origin);
    // Ortak web sitelerinden (ör. Melodim) imzalı randevu / evde hizmet başvurusu: çerez yok, HMAC ile doğrulanır.
    if (!$externalWeb && str_starts_with($path,'/api/partner-intake/') && VetNet\Cpanel\PartnerIntake::configured($config)) {
        (new VetNet\Cpanel\PartnerIntake($db,$config))->handle($method,(string)$_SERVER['REQUEST_URI'],$now);
    }
    $sessions = new SessionRepository($db);
    $workspaces = new DealerWorkspace($db);
    if (!$externalWeb && in_array($path,['/.well-known/assetlinks.json','/.well-known/apple-app-site-association'],true) && $method==='GET') {
        $doc=(new VetNet\Cpanel\AppPush($db,$config))->wellKnown(basename($path));
        header('Content-Type: application/json'); header('Cache-Control: public, max-age=3600');
        echo json_encode($doc,JSON_UNESCAPED_SLASHES); exit;
    }
    if (!$externalWeb && ($path==='/download' || str_starts_with($path,'/download/') || $path==='/indir' || str_starts_with($path,'/indir/')) && in_array($method,['GET','HEAD'],true)) {
        // İndirme merkezi: her indirme sayılır; dosyalara doğrudan erişim kapalıdır. Ajanlar yalnız ücretli bayilere.
        $downloads=new VetNet\Cpanel\AppDownloads($db,dirname(__DIR__),(string)$config['rateSecret']);
        $key=substr($path,strlen(str_starts_with($path,'/indir')?'/indir':'/download'));
        $key=trim($key,'/');
        if ($key==='manifest.json') {
            header('Cache-Control: no-cache');
            reply(['files'=>$downloads->publicCatalog()]);
        }
        // Eski bağlantılar: /indir/<anahtar>, /indir/<dosya adı>, /download/<dosya adı>, /download/agents/<dosya> → güncel /download/<anahtar>.
        $legacy=VetNet\Cpanel\AppDownloads::legacyKey($key);
        if ($legacy!==null && ($legacy!==$key || str_starts_with($path,'/indir'))) {
            $qs=is_string($_GET['src'] ?? null) && in_array($_GET['src'],VetNet\Cpanel\AppDownloads::SOURCES,true) ? '?src='.$_GET['src'] : '';
            header('Cache-Control: no-store');
            header('Location: /download/'.$legacy.$qs,true,301);
            exit;
        }
        if ($key==='' || str_starts_with($path,'/indir')) {
            if ($key==='' && ($_GET['src'] ?? '')==='qr' && $method==='GET') {
                try { $downloads->count(VetNet\Cpanel\AppDownloads::PAGE,'qr',(string)($_SERVER['REMOTE_ADDR'] ?? ''),(string)($_SERVER['HTTP_USER_AGENT'] ?? ''),$now); }
                catch (\Throwable $error) { error_log('VetZimo download page count: '.get_class($error)); }
            }
            header('Cache-Control: no-store');
            header('Location: /platform/uygulama-indir',true,302);
            exit;
        }
        if (!preg_match('~\A[a-z0-9-]{2,24}\z~',$key)) throw new RuntimeException('İndirme bulunamadı.',404);
        $actor=null;
        if ((VetNet\Cpanel\AppDownloads::APPS[$key][2] ?? '')==='paid') {
            try { $actor=(new VetNet\Cpanel\IdentityApi($db))->actor($_COOKIE,$now); } catch (RuntimeException) { $actor=null; }
        }
        if ($key==='agent' && $actor) $downloads->freshAgent((string)$origin);
        $downloads->serve($key,$_SERVER,$actor,$now);
    }
    if (!$externalWeb && $path==='/api/clinic/agents' && $method==='GET') {
        try { $agentActor=(new VetNet\Cpanel\IdentityApi($db))->actor($_COOKIE,$now); } catch (RuntimeException) { $agentActor=null; }
        if (!$agentActor) throw new RuntimeException('Oturum doğrulanamadı.',401);
        header('Cache-Control: private, no-store');
        $agentDownloads=new VetNet\Cpanel\AppDownloads($db,dirname(__DIR__),(string)$config['rateSecret']);
        if ($agentDownloads->agentAccess($agentActor)) $agentDownloads->freshAgent((string)$origin);
        reply($agentDownloads->agents($agentActor));
    }
    if (!$externalWeb && str_starts_with($path,'/api/app/')) {
        // Uygulama merkezi: Android, iOS, masaüstü ve web aynı oturumla çalışır (çerez, aynı köken).
        $hub=new VetNet\Cpanel\AppHub($db,$config);
        $sessionDevice=base64_encode(hash('sha256',(string)($_COOKIE[SessionRepository::DEVICE_COOKIE]??''),true));
        if ($path==='/api/app/release' && $method==='GET') {
            reply($hub->release((string)($_GET['platform']??''),(int)($_GET['build']??0)));
        }
        $actor=$sessions->resolve($_COOKIE,$now);
        if ($path==='/api/app/error' && $method==='POST') {
            (new DealerLogin($db,$config['rateSecret']))->throttle('app-error:'.($_SERVER['REMOTE_ADDR']??''),$now);
            $hub->error($actor,input(9000),$sessionDevice,$now);
            reply(['ok'=>true]);
        }
        if (!$actor) throw new RuntimeException('Oturum doğrulanamadı.',401);
        if (($actor['kind']??'')==='phone') $actor=(new IdentityApi($db))->actor($_COOKIE,$now);
        // Aynı tarayıcıda başka sekme farklı üyeliğe geçtiyse eski sekme o üyeliğin bildirimlerini okuyamaz.
        if ($method==='GET' && ($_SERVER['HTTP_X_VETNET_SCOPE']??'')!=='' && !hash_equals((string)(($actor['kind']??'')==='center'?$actor['account_id']:$actor['membership_id']),$_SERVER['HTTP_X_VETNET_SCOPE']))
            throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        if ($method==='POST' && ($actor['kind']??'')==='phone' && !hash_equals((string)$actor['membership_id'],$_SERVER['HTTP_X_VETNET_SCOPE']??''))
            throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        if ($method==='POST' && ($actor['kind']??'')==='center' && !hash_equals((string)$actor['account_id'],$_SERVER['HTTP_X_VETNET_SCOPE']??''))
            throw new RuntimeException('Merkez oturumu değişti.',409);
        if ($path==='/api/app/config' && $method==='GET') reply($hub->settings($actor));
        if ($path==='/api/app/device' && $method==='POST') {
            $body=input(6000);
            if (($body->action??'')==='revoke') { $hub->revokeDevice($actor,(string)($body->id??'')); reply($hub->settings($actor)); }
            // Uygulama izinlerinde bildirim kapatıldı: yalnız bu oturum cihazının kayıtları devre dışı kalır.
            if (($body->action??'')==='mute') { $hub->forgetSession($sessionDevice); reply(['ok'=>true]); }
            // Ayarlar › Bildirimler › "Bana deneme bildirimi gönder": kişinin kendi telefonlarına sesli deneme bildirimi.
            if (($body->action??'')==='test') reply($hub->teamTest($actor,'',new VetNet\Cpanel\AppPush($db,$config),$now));
            reply($hub->register($actor,$sessionDevice,$body,$now));
        }
        // Ekip bildirim durumu: kimin telefonu kayıtlı, son bildirim ulaştı mı, gelmiyorsa neden (bayi ve şube yöneticisi).
        if ($path==='/api/app/team' && $method==='GET') reply($hub->team($actor,(new VetNet\Cpanel\AppPush($db,$config))->status(),$now));
        if ($path==='/api/app/team' && $method==='POST') {
            $body=input(2048);
            reply($hub->teamTest($actor,(string)($body->membership??''),new VetNet\Cpanel\AppPush($db,$config),$now));
        }
        if ($path==='/api/app/preferences' && $method==='POST') reply($hub->preferences($actor,$sessionDevice,input(4096)));
        if ($path==='/api/app/notifications' && $method==='GET')
            reply($hub->inbox($actor,isset($_GET['before'])?(string)$_GET['before']:null,isset($_GET['category'])?(string)$_GET['category']:null,($_GET['unread']??'')==='1'));
        if ($path==='/api/app/notifications' && $method==='POST') reply($hub->mark($actor,input(8192),$now));
        if ($path==='/api/app/deletion' && in_array($method,['GET','POST'],true)) {
            if (($actor['kind']??'')!=='phone') throw new RuntimeException('Bu hesap uygulama üzerinden silinemez.',422);
            if ($method==='POST') {
                (new DealerLogin($db,$config['rateSecret']))->throttle('app-deletion:'.($_SERVER['REMOTE_ADDR']??''),$now);
                $body=input(2048);
                if (($body->confirm??false)!==true || !is_string($body->password??null)) throw new RuntimeException('Onay ve şifre gerekli.',422);
                (new IdentityApi($db))->reauth($_COOKIE,$actor,$body->password,$now);
                $actor=$sessions->resolve($_COOKIE,$now);
                reply($hub->deletion($actor,$now,true));
            }
            reply($hub->deletion($actor,$now,false));
        }
        throw new RuntimeException('İşlem bulunamadı.',404);
    }
    if (!$externalWeb && $path==='/api/center/app-management' && in_array($method,['GET','POST'],true)) {
        $actor=$sessions->resolve($_COOKIE,$now);
        if (!$actor || $actor['kind']!=='center' || !(int)$actor['is_owner'] || !hash_equals($actor['account_id'],$_SERVER['HTTP_X_VETNET_SCOPE']??'')) throw new RuntimeException('Merkez yetkisi gerekli.',403);
        $hub=new VetNet\Cpanel\AppHub($db,$config);
        if ($method==='GET') reply($hub->management($now));
        if ($now-(int)$actor['reauth_at']>VetNet\Cpanel\Center::REAUTH_WINDOW) throw new RuntimeException('Merkez oturumunu yeniden doğrulayın.',403);
        reply($hub->manage(input(40000),$now));
    }
    if (!$externalWeb && $path==='/hesap-silme' && in_array($method,['GET','POST'],true)) {
        // Mağaza kuralı: hesap silme talebi uygulama dışından da yapılabilmeli.
        $actor=$sessions->resolve($_COOKIE,$now);
        $form='';
        if (($actor['kind']??'')==='phone') {
            $hub=new VetNet\Cpanel\AppHub($db,$config);
            if ($method==='POST') {
                (new DealerLogin($db,$config['rateSecret']))->throttle('app-deletion:'.($_SERVER['REMOTE_ADDR']??''),$now);
                $password=$_POST['password']??null;
                if (!is_string($password) || ($_POST['confirm']??'')!=='yes') throw new RuntimeException('Onay gerekli.',422);
                (new IdentityApi($db))->reauth($_COOKIE,$actor,$password,$now);
                $actor=$sessions->resolve($_COOKIE,$now);
                if (!$actor) throw new RuntimeException('Oturum doğrulanamadı.',401);
                $hub->deletion($actor,$now,true);
                header('Location: /hesap-silme',true,303); exit;
            }
            $state=$hub->deletion($actor,$now,false);
            $form=$state['status']==='pending' ? '<p class="ok">Hesap silme talebiniz alındı. En geç 30 gün içinde tamamlanır ve size bildirilir.</p>'
                : ($state['status']==='done' ? '<p class="ok">Hesabınız silindi.</p>'
                : '<form method="post"><label>Şifreniz <input name="password" type="password" autocomplete="current-password" required></label><label class="c"><input type="checkbox" name="confirm" value="yes" required> Hesabımın ve giriş bilgilerimin silinmesini istiyorum.</label><button>Silme talebi gönder</button></form>');
        } elseif ($method==='POST') throw new RuntimeException('Oturum doğrulanamadı.',401);
        else $form='<p>Talep oluşturmak için <a href="/app">VetZimo hesabınızla giriş yapın</a> ve bu sayfaya dönün. Uygulamada: Ayarlar › Hesap › Hesabımı sil.</p>';
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'");
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="tr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light dark"><title>VetZimo · Hesap silme</title><style>body{font:1rem/1.6 system-ui;margin:0;background:linear-gradient(160deg,#f3efff,#e9f7ff);color:#1d1638;min-height:100vh}main{max-width:38rem;margin:0 auto;padding:3rem 1.2rem}h1{font-size:1.6rem;margin:0 0 .6rem}.card{background:#fff;border-radius:18px;padding:1.4rem;box-shadow:0 18px 40px rgba(60,30,140,.12)}label{display:grid;gap:.3rem;margin:.8rem 0}label.c{display:flex;gap:.5rem;align-items:flex-start}input,button{font:inherit}input[type=password]{padding:.7rem;border:1px solid #cfc6ef;border-radius:10px}button{background:#6a3df0;color:#fff;border:0;border-radius:12px;padding:.75rem 1.2rem;font-weight:700;cursor:pointer}.ok{background:#e6f7ee;color:#11633a;padding:.8rem;border-radius:10px}a{color:#5b2fd6}@media (prefers-color-scheme:dark){body{background:#120d24;color:#ece8ff}.card{background:#1d1638}input[type=password]{background:#120d24;color:#fff;border-color:#4b3d86}a{color:#b8a4ff}}</style><main><h1>Hesap silme talebi</h1><div class="card"><p>Talep, VetZimo giriş hesabınız için kaydedilir. Tamamlandığında giriş bilgileriniz, cihaz kayıtlarınız ve bildirimleriniz silinir. Kliniğinizin tuttuğu tıbbi kayıtlar yasal saklama yükümlülüğü nedeniyle klinikte kalır; bunlar için kliniğinize başvurabilirsiniz.</p>'.$form.'</div><p><a href="/platform/gizlilik">Gizlilik bilgilendirmesi</a></p></main></html>';
        exit;
    }
    if (!$externalWeb && preg_match('~\A/(api/)?evde-hizmet/canli(?:/([a-f0-9]{32}))?\z~D',$path,$liveRoute)) {
        // Evde hizmet canlı rota: personel konumu yalnız aktif ziyaret süresince; hasta sahibi kalan süreyi görür.
        $tracker=new VetNet\Cpanel\VisitTracker($db,new VetNet\Cpanel\HomeVisit($db,$config),$origin);
        $token=$liveRoute[2]??'';
        if ($token!=='') {
            $state=$tracker->publicState($token);
            if ($liveRoute[1]==='api/') { if(!$state) throw new RuntimeException('Takip bağlantısı süresi doldu.',404); header('Cache-Control: no-store'); reply($state); }
            header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('Referrer-Policy: no-referrer');
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'self'; connect-src 'self'; img-src 'self'; frame-ancestors 'none'");
            http_response_code($state?200:404);
            echo VetNet\Cpanel\VisitTracker::publicPage($state); exit;
        }
        if ($liveRoute[1]!=='api/') throw new RuntimeException('Sayfa bulunamadı.',404);
        $actor=$sessions->resolve($_COOKIE,$now);
        if (!$actor) throw new RuntimeException('Oturum doğrulanamadı.',401);
        $actor=(new IdentityApi($db))->actor($_COOKIE,$now);
        if ($actor['role']!=='customer') $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($actor);
        $visit=(string)($_GET['visit']??'');
        if ($method==='GET' && ($_GET['op']??'')==='all' && $actor['role']!=='customer') { requireFeature($actor,'homeVisit',false); reply($tracker->activeTracks($actor,$now)); }
        if ($method==='GET') reply($actor['role']==='customer'?$tracker->ownerState($actor,$visit):$tracker->state($tracker->staffVisit($actor,$visit),true));
        if ($method!=='POST' || $actor['role']==='customer') throw new RuntimeException('Yöntem desteklenmiyor.',405);
        if (!hash_equals($actor['membership_id'],$_SERVER['HTTP_X_VETNET_SCOPE']??'')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        requireFeature($actor,'homeVisit',true);
        $body=input(4096); $visit=(string)($body->visit??'');
        reply(match($body->action??''){
            'start'=>$tracker->start($actor,$visit,$body,$now),'update'=>$tracker->update($actor,$visit,$body,$now),
            'arrive'=>$tracker->arrive($actor,$visit,$now),'stop'=>$tracker->stop($actor,$visit,$now),'review'=>$tracker->askReview($actor,$visit,$now),
            default=>throw new RuntimeException('İşlem geçersiz.',422)});
    }
    if (!$externalWeb && $path==='/api/clinic/review-link' && in_array($method,['GET','POST'],true)) {
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor((new IdentityApi($db))->actor($_COOKIE,$now));
        if (!in_array($actor['role'],['dealer','branch'],true)) throw new RuntimeException('Bu ayarı yalnız yöneticiler değiştirebilir.',403);
        $links=new VetNet\Cpanel\ReviewLink($db);
        if ($method==='GET') reply($links->get($actor['partner_id']));
        if (!hash_equals($actor['membership_id'],$_SERVER['HTTP_X_VETNET_SCOPE']??'')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        reply($links->save($actor['partner_id'],input(4096)));
    }
    if ($path==='/api/evde-hizmet/konum'||(!$externalWeb && in_array($path,['/clinic/evde-hizmet','/hasta-sahibi/evde-hizmet','/yonetim/evde-hizmet',
        '/evde-hizmet','/evde-hizmet/takip','/api/evde-hizmet/bildirim'],true))) {
        $actor=$sessions->resolve($_COOKIE,$now);
        if ($actor && in_array($actor['role']??'',['dealer','branch','staff'],true)) {
            $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($actor);
        }
        (new VetNet\Cpanel\HomeVisitPages(new VetNet\Cpanel\HomeVisit($db,$config),$db))->handle($path,$method,$actor,$now);
    }

    if ($externalWeb || preg_match('~\A(?:/(?:web|siteler|web-tema)(?:/|$)|/web-sitem(?:/|$)|/yonetim/web-siteleri$|/api/web-builder/alerts$)~D',$path)) {
        VetNet\Cpanel\WebBuilderRoutes::handle($db,$config,$workspaces,$sessions,$path,$method,$host,$externalWeb,$now);
    }
    $appearance = new VetNet\Cpanel\Appearance($db);
    if ($path === '/api/saas/appearance' && $method === 'GET') reply($appearance->read()+['chartBlur'=>$appearance->chartBlur()]);
    if ($path === '/api/identity/appearance' && $method === 'POST') {
        $actor = $workspaces->actor($_COOKIE,$now);
        if (($_SERVER['HTTP_X_VETNET_SCOPE'] ?? '') !== $actor['membership_id']) throw new RuntimeException('Klinik oturumu değişti.',409);
        if ($appearance->read()['locked']) throw new RuntimeException('Tema merkez yönetiminden kilitli.',403);
        reply($appearance->save('account:'.$actor['account_id'],input(4096)));
    }


    if ($path === '/api/site-contact/challenge' && $method === 'GET') {
        header('Cache-Control: no-store');
        reply((new VetNet\Cpanel\SiteContact($db,(string)$config['rateSecret']))->challenge($now));
    }
    if ($path === '/api/site-contact' && $method === 'POST') {
        (new DealerLogin($db,$config['rateSecret']))->throttle('contact:'.($_SERVER['REMOTE_ADDR'] ?? ''),$now);
        reply((new VetNet\Cpanel\SiteContact($db,(string)$config['rateSecret'],(string)($config['encryptionKey'] ?? '')))->submit(input(16000),(string)($_SERVER['REMOTE_ADDR'] ?? ''),$now));
    }
    if ($path === '/api/saas/applications' && $method === 'POST') {
        (new DealerLogin($db,$config['rateSecret']))->throttle('sales:'.($_SERVER['REMOTE_ADDR'] ?? ''),$now);
        $demoAuto=new VetNet\Cpanel\DemoAuto($db,(string)$config['rateSecret']);
        $autoOn=$demoAuto->settings()['enabled'];
        $application=(new VetNet\Cpanel\Commerce($db))->submit(input(16000),$config['rateSecret'],new VetNet\Cpanel\Notifications($db,$config['encryptionKey'] ?? ''),true);
        // Yöneticiye ücretsiz SMS/WhatsApp: merkez telefon hattından (Merkez Bildirimleri); aynı başvuru ikinci kez gönderilmez.
        try {
            $contact=new VetNet\Cpanel\CenterContact($db,(string)($config['encryptionKey'] ?? ''));
            $cs=$contact->settings();
            $lead=$db->prepare('SELECT kind,name,clinic,phone FROM clinic_lead WHERE id=?');$lead->execute([$application['reference']]);
            if (($l=$lead->fetch(PDO::FETCH_ASSOC)) && $cs['phone']!=='') {
                $channels=array_values(array_filter(['sms','whatsapp'],static fn($c)=>$cs[$c]));
                if ($channels) $contact->send($cs['phone'],'VetZimo yönetim bildirimi: yeni '.($l['kind']==='contact'?'iletişim mesajı':'demo başvurusu')."\n".$l['clinic'].' - '.$l['name'].($l['phone']!==''?' - '.$l['phone']:''),'lead:'.$application['reference'],$now,$channels);
            }
        } catch (\Throwable $error) { error_log('VetZimo lead alert: '.get_class($error)); }
        // Otomatik demo: hesap + demo dönemi hemen açılır; aktivasyon bağlantısı (şifre + telefondan imzalı kabul formu)
        // e-posta ve SMS ile aynı anda gider. Uygun değilse başvuru yönetici onayına kalır.
        $application['verify']=false;
        $contactSvc=new VetNet\Cpanel\CenterContact($db,(string)($config['encryptionKey'] ?? ''));
        $leadKind=$db->prepare('SELECT kind FROM clinic_lead WHERE id=?');$leadKind->execute([$application['reference']]);
        if (in_array($leadKind->fetchColumn(),['demo','trial'],true)) {
            $application['auto']=false;
            if ($autoOn) {
                try { $application=array_merge($application,$demoAuto->startLink($application['reference'],new Center($db,$config),new VetNet\Cpanel\Commerce($db),$contactSvc,new VetNet\Cpanel\PhoneGateway($db),$origin,$now)); }
                catch (\Throwable $error) { error_log('VetZimo demo auto link: '.get_class($error).' '.$error->getMessage()); $application['auto']=false; $application['reason']='error'; }
            } else $application['reason']='off';
            // Otomatik demo açılamadıysa da başvurana aynı anda e-posta + SMS gider (kayıtlı hesap: giriş bilgisi; diğerleri: başvuru alındı).
            if (!$application['auto']) {
                try { $application=array_merge($application,$demoAuto->notifyApplicant($application['reference'],(string)($application['reason'] ?? ''),$contactSvc,new VetNet\Cpanel\PhoneGateway($db),$origin,$now)); }
                catch (\Throwable $error) { error_log('VetZimo demo applicant notice: '.get_class($error)); }
            }
            // Yönetici nedenini görsün: otomatik demo neden açılmadı, hangi kanal gitmedi.
            $why=[];
            $reasons=['existing'=>'bu telefon / e-posta ile kayıtlı bayi var (başvurana giriş bilgisi gönderildi)','off'=>'Otomatik demo kapalı (Demo İstek-Değerlendirme › Otomatik demo)','limit'=>'aynı telefondan 24 saatte 3 başvuru sınırı','error'=>'hesap açılırken hata oluştu','contact'=>'telefon veya e-posta geçersiz','done'=>'bu başvuru için demo daha önce açılmış'];
            if (!$application['auto'] && isset($reasons[$application['reason'] ?? ''])) $why[]='Otomatik demo açılmadı: '.$reasons[$application['reason']];
            if (($application['mail'] ?? '')!=='sent') $why[]='başvurana e-posta gitmedi (Yönetim › Bildirimler SMTP)';
            if (!in_array($application['sms'] ?? '',['sent','whatsapp'],true)) $why[]='başvurana SMS gitmedi (merkez SMS yolu Netgsm ya da merkez telefon hattı ayarlı değil)';
            // Başvurana bağlantı SMS ile ulaştıysa demo açılmıştır; e-posta (SMTP) eksikliği yöneticiye yalnız panelde not düşülür,
            // telefona ayrıca uyarı SMS'i gitmez. Telefon uyarısı yalnız demo açılmadığında veya başvurana hiçbir kanal ulaşmadığında, kısa metinle gider.
            $smsOk=in_array($application['sms'] ?? '',['sent','whatsapp'],true);
            if ($why) {
                $short=!$application['auto'] ? 'VetZimo - Demo basvurusu onay bekliyor: '.(['existing'=>'kayitli hesap','off'=>'otomatik demo kapali','limit'=>'gunluk basvuru siniri','error'=>'acilis hatasi','contact'=>'iletisim bilgisi gecersiz','done'=>'demo zaten acik'][$application['reason'] ?? '']??'inceleme').'. Yonetim > Basvurular'
                    : (!$smsOk ? 'VetZimo - Demo acildi ama basvurana SMS gitmedi. Yonetim > Basvurular' : '');
                try { $contactSvc->alert($application['auto']?($smsOk?'Demo açıldı · başvurana e-posta gönderilemedi (SMS ulaştı)':'Demo açıldı · başvurana bağlantı ulaşmadı'):'Demo başvurusu yönetici onayı bekliyor',implode('; ',$why).'. Başvuru: '.$application['reference'],'/yonetim?tab=basvurular','demo-link:'.$application['reference'],$now,['dealer','support'],'support',$short); } catch (\Throwable) {}
            }
        }
        reply($application);
    }
    if ($path === '/api/saas/demo-agreement' && $method === 'GET') {
        header('Cache-Control: no-cache');
        reply((new VetNet\Cpanel\DealerAgreement($db))->current());
    }
    if (in_array($path,['/api/saas/demo-verify','/api/saas/demo-resend'],true) && $method === 'POST') {
        $auto=new VetNet\Cpanel\DemoAuto($db,(string)$config['rateSecret']);
        $body=input(420000);
        (new DealerLogin($db,$config['rateSecret']))->throttle('demo-verify:'.($_SERVER['REMOTE_ADDR'] ?? '').':'.(is_string($body->reference ?? null)?substr($body->reference,0,36):''),$now);
        if ($path==='/api/saas/demo-resend') {
            $reference=is_string($body->reference ?? null) ? $body->reference : '';
            if (!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/',$reference)) throw new RuntimeException('Başvuru bulunamadı.',404);
            reply($auto->start($reference,new VetNet\Cpanel\PhoneGateway($db),$now,true));
        }
        $result=$auto->verify($body,new Center($db,$config),new VetNet\Cpanel\Commerce($db),(string)($_SERVER['REMOTE_ADDR'] ?? ''),(string)($_SERVER['HTTP_USER_AGENT'] ?? ''),$now);
        try {
            $notifications=new VetNet\Cpanel\Notifications($db,$config['encryptionKey'] ?? '');
            if ($notifications->settings()['smtpEnabled']) {
                $notifications->send('smtp',null,'Otomatik demo açıldı','Telefonu doğrulanan ve sözleşmeyi imzalayan '.$result['clinic'].' için '.$result['days'].' günlük demo açıldı.');
                $notifications->send('smtp',$result['email'],'VetZimo demonuz açıldı','VetZimo '.$result['days'].' günlük demonuz açıldı. Şifrenizi belirlemek için: '.$origin.$result['activation']);
            }
        } catch (\Throwable $error) { error_log('VetZimo demo auto mail: '.get_class($error)); }
        unset($result['email']);
        reply($result);
    }
    if ($path === '/api/saas/my-subscription' && $method === 'GET') {
        $actor = $workspaces->actor($_COOKIE,$now);
        if ($actor['role'] !== 'dealer') throw new RuntimeException('Bayi yöneticisi yetkisi gerekli.',403);
        reply((new VetNet\Cpanel\Commerce($db))->subscription($actor['partner_id']));
    }
    if ($path === '/api/identity/center/login' && $method === 'POST') {
        $result=(new Center($db,$config))->login(input(4096),$_SERVER['REMOTE_ADDR'] ?? '',$now,true);
        if(!$result) throw new RuntimeException('Giriş bilgileri doğrulanamadı.',401);
        $oldToken=$_COOKIE[SessionRepository::SESSION_COOKIE] ?? ''; $oldDevice=$_COOKIE[SessionRepository::DEVICE_COOKIE] ?? '';
        if(is_string($oldToken)&&is_string($oldDevice)) (new DealerLogin($db,$config['rateSecret']))->signOut($oldToken,$oldDevice);
        sessionCookie(SessionRepository::SESSION_COOKIE,$result['token'],$now+$result['age']);
        sessionCookie(SessionRepository::DEVICE_COOKIE,$result['device'],$now+$result['age']);
        reply(['ok'=>true,'destination'=>'/yonetim']);
    }
    if ($method==='GET' && $path==='/api/clinic/weather') {
        $visible=(object)['branches'=>$workspaces->visibleBranches($workspaces->actor($_COOKIE,$now))];
        $branchId=$_GET['branch'] ?? '';
        $branch=is_string($branchId) && $visible ? ClinicAccess::branch($visible,$branchId) : null;
        if (!$branch) throw new RuntimeException('Şube bulunamadı.',403);
        reply(VetNet\Cpanel\Weather::read($branch->city ?? '',$_GET,$config['weatherApiKey'] ?? '',$origin));
    }
    if ($path==='/api/clinic/center-publications' && $method==='GET') {
        $actor=$workspaces->actor($_COOKIE,$now);
        reply(['items'=>(new VetNet\Cpanel\CenterManagement($db,new Center($db,$config)))->published($actor['partner_id'])]);
    }
    // Kliniğin yasal metinleri: herkese açık, tek ortak şablon + kliniğin şirket bilgileri (VetZimo içinde çerçeveyle de açılır).
    if (!$externalWeb && preg_match('~\A/yasal/([a-z0-9]{12})(?:/([a-z-]{3,40}))?\z~',$path,$legalMatch) && $method==='GET') {
        $clinicLegal=new VetNet\Cpanel\ClinicLegal($db,$origin);
        if (($legalMatch[2] ?? '')==='logo') $clinicLegal->logo($legalMatch[1]);
        $legalDoc=($legalMatch[2] ?? '')!=='' ? $legalMatch[2] : null;
        $legalEmbed=($_GET['panel'] ?? '')==='1' || ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')==='iframe';
        $etag=$clinicLegal->etag($legalMatch[1],$legalDoc.($legalEmbed?':e':''));
        header('Cache-Control: public, max-age=300');
        header('ETag: '.$etag);
        if ($etag!=='' && ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')===$etag) { http_response_code(304); exit; }
        $html=$clinicLegal->page($legalMatch[1],$legalDoc,$legalEmbed);
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'none'; object-src 'none'; base-uri 'none'; frame-ancestors 'self'; form-action 'none'");
        header('Content-Type: text/html; charset=utf-8');
        echo $html;
        exit;
    }
    if ($path==='/api/clinic-legal' && in_array($method,['GET','POST'],true)) {
        // Klinik paneli · Yasal Metinler: herkes okur; şirket bilgisi, logo ve metin değişikliğini yalnız bayi yöneticisi yapar.
        $actor=$workspaces->actor($_COOKIE,$now);
        $clinicLegal=new VetNet\Cpanel\ClinicLegal($db,$origin);
        header('Cache-Control: no-store');
        if ($method==='GET') reply($clinicLegal->overview($actor));
        if (!hash_equals($actor['membership_id'] ?? '',$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $body=input(700000);
        $legalAction=$body->action ?? '';
        if ($legalAction==='profile') reply($clinicLegal->saveProfile($actor,$body,$now));
        if ($legalAction==='doc') reply($clinicLegal->saveDoc($actor,$body,$now));
        if ($legalAction==='logo') reply($clinicLegal->saveLogo($actor,$body,$now));
        throw new RuntimeException('İşlem geçersiz.',422);
    }
    if ($path==='/api/legal-link' && $method==='GET') {
        // Hasta sahibi portalı ve klinik paneli alt alanı: oturumdaki kişinin kliniğinin yasal metinler bağlantısı.
        $legalActor=$sessions->resolve($_COOKIE,$now);
        if (!$legalActor || empty($legalActor['partner_id'])) throw new RuntimeException('Oturum bulunamadı.',401);
        reply(['url'=>'/yasal/'.(new VetNet\Cpanel\ClinicLegal($db,$origin))->key((string)$legalActor['partner_id'])]);
    }
    if (!$externalWeb && preg_match('~\A/acil/([A-Za-z0-9_-]{16,64})\z~',$path,$sosMatch) && $method==='GET') {
        // Acil durum kartı (QR): salt okunur, her açılışta güncel kayıt.
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
        header('Content-Type: text/html; charset=utf-8');
        header('Vary: Accept-Language');
        echo VetNet\Cpanel\EmergencyCard::page($db,new VetNet\Cpanel\WorkspaceRepository($db),$sosMatch[1],$now,VetNet\Cpanel\UiLocale::choose($_GET['lang'] ?? null,null,'',(string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')));
        exit;
    }
    // Sıramatik: bekleme salonu TV ekranı, giriş kiosku ve hasta sahibinin sıra takip sayfası (oturumsuz, iptal edilebilir anahtarla).
    if (!$externalWeb && preg_match('~\A/sira/(ekran|kiosk|takip)/([A-Za-z0-9_-]{22,32})\z~',$path,$qsPage) && $method==='GET') {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
        header('Content-Type: text/html; charset=utf-8');
        header('Vary: Accept-Language');
        $qsMode=['ekran'=>'tv','kiosk'=>'kiosk','takip'=>'track'][$qsPage[1]];
        $qsLang=VetNet\Cpanel\UiLocale::choose($_GET['lang'] ?? null,null,'',(string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
        if ($qsMode==='tv') {
            // TV dili ekran ayarından gelir (bekleme salonundaki herkes aynı dili görür ve duyar).
            $qsScreen=(new VetNet\Cpanel\WaitQueue($db))->screen($qsPage[2],'tv',$now);
            if ($qsScreen) { $qsLang=(string)((new VetNet\Cpanel\WaitQueue($db))->display($qsScreen,0,$now)['settings']['lang'] ?? 'tr'); }
        }
        echo VetNet\Cpanel\WaitQueue::page($qsMode,$qsPage[2],$qsLang,VetNet\Cpanel\WaitQueue::PAGE_STRINGS);
        exit;
    }
    if (!$externalWeb && preg_match('~\A/api/queue-(screen|kiosk|track)/([A-Za-z0-9_-]{22,32})\z~',$path,$qsApi)) {
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        $wq=new VetNet\Cpanel\WaitQueue($db);
        if ($qsApi[1]==='track') {
            if ($method!=='GET') reply(['error'=>'İstenen işlem bulunamadı.'],405);
            $qsTrack=$wq->track($qsApi[2],$now);
            reply($qsTrack ?? ['error'=>'Sıra bilgisi bulunamadı veya süresi doldu.'],$qsTrack?200:404);
        }
        $qsScreen=$wq->screen($qsApi[2],$qsApi[1]==='screen'?'tv':'kiosk',$now);
        if (!$qsScreen) reply(['error'=>'Ekran bağlantısı geçersiz veya kaldırılmış.'],404);
        if ($qsApi[1]==='screen' && $method==='GET') reply($wq->display($qsScreen,(int)($_GET['rev'] ?? 0),$now));
        if ($qsApi[1]==='kiosk' && $method==='GET') reply($wq->kioskInfo($qsScreen,$now));
        if ($qsApi[1]==='kiosk' && $method==='POST') {
            reply($wq->kioskIssue($qsScreen,input(2_000),(string)($_SERVER['REMOTE_ADDR'] ?? ''),$now));
        }
        reply(['error'=>'İstenen işlem bulunamadı.'],405);
    }
    if (!$externalWeb && preg_match('~\A/teklif/([A-Za-z0-9_-]{20,64})\z~',$path,$quoteMatch) && in_array($method,['GET','POST'],true)) {
        // Tedavi seçenekleri / fiyat teklifi: hasta sahibi hesapsız görür, bir seçeneği adıyla onaylar veya reddeder.
        header('Cache-Control: no-store');
        header('Referrer-Policy: same-origin');
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        header('Content-Type: text/html; charset=utf-8');
        $notice='';
        if ($method==='POST') {
            try { VetNet\Cpanel\FinanceOps::decide($db,$quoteMatch[1],$_POST,$now); header('Location: /teklif/'.$quoteMatch[1].'?yanitlandi=1',true,303); exit; }
            catch (RuntimeException $e) { $notice=$e->getMessage(); }
        } elseif (isset($_GET['yanitlandi'])) $notice='ok';
        echo VetNet\Cpanel\FinanceOps::quotePage($db,$quoteMatch[1],$now,$notice);
        exit;
    }
    if (!$externalWeb && preg_match('~\A/vaka/([A-Za-z0-9_-]{20,64})\z~',$path,$caseMatch) && in_array($method,['GET','POST'],true)) {
        // Sevk / ikinci görüş: hesapsız, süreli, salt okunur vaka sayfası ve karşı hekimin yanıt formu.
        // same-origin: "no-referrer" form gönderiminde Origin'i "null" yapar ve kaynak doğrulaması reddeder.
        header('Cache-Control: no-store');
        header('Referrer-Policy: same-origin');
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        header('Content-Type: text/html; charset=utf-8');
        $notice='';
        if ($method==='POST') {
            try { VetNet\Cpanel\CareTeam::reply($db,$caseMatch[1],$_POST,$now); header('Location: /vaka/'.$caseMatch[1].'?gonderildi=1',true,303); exit; }
            catch (RuntimeException $e) { $notice=$e->getMessage(); }
        } elseif (isset($_GET['gonderildi'])) $notice='ok';
        echo VetNet\Cpanel\CareTeam::page($db,$caseMatch[1],$now,$notice);
        exit;
    }
    if (preg_match('~\A/p/([A-Za-z0-9]{10})\z~',$path,$payMatch) && $method==='GET') {
        // Hasta sahibinin hesapsız ödeme sayfası (SMS / uygulama bildirimiyle gönderilen bağlantı).
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self' https://www.paytr.com");
        header('Content-Type: text/html; charset=utf-8');
        echo VetNet\Cpanel\UiLocale::page(VetNet\Cpanel\OwnerPayment::linkPage($payMatch[1]),$config);
        exit;
    }
    if ($path==='/odeme-sonuc' && $method==='GET') {
        // Hasta sahibi kart ödemesi sonucu (TEB dönüşünden sonra). Oturum gerektirmez, kişisel veri göstermez.
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
        header('Content-Type: text/html; charset=utf-8');
        echo VetNet\Cpanel\OwnerPayment::resultPage((string)($_GET['d'] ?? ''),($_GET['k'] ?? '')==='app');
        exit;
    }
    if (preg_match('~\A/api/owner-pay/teb/go/([a-f0-9]{32}-[a-f0-9]{32})\z~',$path,$tebGo) && $method==='GET') {
        // Hasta sahibini kliniğin TEB 3D Secure ödeme sayfasına taşır (imzalı bağlantı; kart bilgisi VetZimo'ya gelmez).
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        try {
            (new DealerLogin($db,$config['rateSecret']))->throttle('owner-teb-go:'.($_SERVER['REMOTE_ADDR'] ?? ''),$now);
            $tebForm=(new VetNet\Cpanel\OwnerPayment($db,(string)($config['encryptionKey'] ?? ''),$config))->tebLaunch($tebGo[1],$origin,$now);
            $tebNonce=base64_encode(random_bytes(18));
            header("Content-Security-Policy: default-src 'none'; img-src 'self'; script-src 'nonce-".$tebNonce."'; style-src 'unsafe-inline'; form-action 'self' https:; base-uri 'none'; frame-ancestors 'none'");
            echo VetNet\Cpanel\TebPos::launchPage($tebForm,$tebNonce);
        } catch (RuntimeException $tebError) {
            http_response_code(in_array($tebError->getCode(),[404,409,410,422,429],true)?$tebError->getCode():400);
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
            echo VetNet\Cpanel\OwnerPayment::resultPage('error',false,$tebError->getMessage());
        }
        exit;
    }
    if (preg_match('~\A/api/pay-link/([A-Za-z0-9]{10})\z~',$path,$payMatch) && in_array($method,['GET','POST'],true)) {
        $pay=new VetNet\Cpanel\OwnerPayment($db,(string)($config['encryptionKey'] ?? ''),$config);
        header('Cache-Control: no-store');
        try {
            if ($method==='GET') reply($pay->linkInfo($payMatch[1],$now));
            (new DealerLogin($db,$config['rateSecret']))->throttle('pay-link:'.($_SERVER['REMOTE_ADDR'] ?? ''),$now);
            $payBody=input(2048);
            // Ödeme başlatmadan önce ödeme koşulları ve aydınlatma metni onaylanmış olmalı (kayıt: tarih, sürüm, IP).
            if (($payBody->op ?? '')!=='notify' && ($payBody->terms ?? false)!==true) throw new RuntimeException('Ödeme koşullarını ve aydınlatma metnini onaylayın.',422);
            reply($pay->linkAction($payMatch[1],$payBody,(string)($_SERVER['REMOTE_ADDR'] ?? ''),$origin,$now));
        } catch (RuntimeException $error) {
            if (in_array($error->getCode(),[404,410],true)) (new DealerLogin($db,$config['rateSecret']))->throttle('pay-link-miss:'.($_SERVER['REMOTE_ADDR'] ?? ''),$now);
            throw $error;
        }
    }
    if ($path==='/api/owner-pay/paytr' && $method==='POST') {
        // Hasta sahibi kart ödemesi: bayinin kendi PayTR mağazasının bildirimi (imza o bayinin anahtarıyla doğrulanır).
        $result=(new VetNet\Cpanel\OwnerPayment($db,(string)($config['encryptionKey'] ?? ''),$config))->callback($_POST,$now);
        header('Content-Type: text/plain; charset=utf-8');
        echo $result;
        exit;
    }
    if ($path==='/api/owner-pay' && in_array($method,['GET','POST'],true)) {
        $ownerActor=(new IdentityApi($db))->actor($_COOKIE,$now);
        $pay=new VetNet\Cpanel\OwnerPayment($db,(string)($config['encryptionKey'] ?? ''),$config);
        if ($method==='GET') reply($pay->owner($ownerActor));
        if (!hash_equals((string)($ownerActor['membership_id'] ?? ''),$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Oturum değişti. Sayfayı yenileyin.',409);
        (new DealerLogin($db,$config['rateSecret']))->throttle('owner-pay:'.$ownerActor['membership_id'],$now);
        $body=input(4096);
        if (($body->op ?? '')==='notify') reply($pay->notifyBank($ownerActor,$body));
        if (($body->terms ?? false)!==true) throw new RuntimeException('Ödeme koşullarını ve aydınlatma metnini onaylayın.',422);
        reply($pay->start($ownerActor,$body,(string)($_SERVER['REMOTE_ADDR'] ?? ''),$origin,$now));
    }
    if ($path==='/uretici' && $method==='GET') {
        // Yetiştiricinin oturumsuz paneli: belirteç adres çubuğunun # kısmında kalır, sunucu günlüklerine düşmez.
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
        header('Content-Type: text/html; charset=utf-8');
        echo VetNet\Cpanel\UiLocale::page((string)file_get_contents(__DIR__.'/uretici.html'),$config);
        exit;
    }
    if ($path==='/api/lv-panel' && in_array($method,['GET','POST'],true)) {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        $lvPanelToken=(string)($_SERVER['HTTP_X_PANEL_TOKEN'] ?? '');
        $lvPanelLogin=new DealerLogin($db,$config['rateSecret']);
        $lvPanel=new VetNet\Cpanel\LivestockHerd($db,new VetNet\Cpanel\Livestock($db));
        try {
            if ($method==='GET') reply($lvPanel->panel($lvPanelToken));
            $lvPanelLogin->throttle('lv-panel:'.($_SERVER['REMOTE_ADDR'] ?? ''),$now);
            reply($lvPanel->panelMessage($lvPanelToken,input(4096)));
        } catch (RuntimeException $error) {
            // Yanlış / süresi dolmuş belirteç denemeleri IP başına sınırlanır (tahmin saldırısına karşı).
            if (in_array($error->getCode(),[404,410],true)) $lvPanelLogin->throttle('lv-panel-miss:'.($_SERVER['REMOTE_ADDR'] ?? ''),$now);
            throw $error;
        }
    }
    if (($path==='/ciftlik' || $path==='/belge-dogrula') && $method==='GET') {
        // Çiftlik saha uygulaması (çoban, sağımcı, işletme sahibi) ve damızlık satış belgesi doğrulama: oturum belirteci / kod # kısmında kalır.
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
        header('Content-Type: text/html; charset=utf-8');
        echo VetNet\Cpanel\UiLocale::page((string)file_get_contents(__DIR__.($path==='/ciftlik'?'/ciftlik.html':'/belge-dogrula.html')),$config);
        exit;
    }
    if ($path==='/api/belge-dogrula' && $method==='GET') {
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        $certLimit=new DealerLogin($db,$config['rateSecret']);
        $certLimit->throttle('lv-cert:'.($_SERVER['REMOTE_ADDR'] ?? ''),$now);
        reply((new VetNet\Cpanel\LivestockRecords($db,new VetNet\Cpanel\Livestock($db)))->verify((string)($_GET['k'] ?? '')));
    }
    if ($path==='/api/ciftlik' && in_array($method,['GET','POST'],true)) {
        // Çiftlik ekibi: yalnız kendi işletmesi; yetki her istekte rol + üyelik durumundan okunur. Klinik paketinde büyükbaş kapalıysa giriş yok.
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        $farmLv=new VetNet\Cpanel\Livestock($db);
        $farmApp=new VetNet\Cpanel\LivestockFarm($db,$farmLv);
        $farmToken=(string)($_SERVER['HTTP_X_FARM_SESSION'] ?? '');
        $farmIp=(string)($_SERVER['REMOTE_ADDR'] ?? '');
        if ($method==='POST' && $farmToken==='') {
            $farmBody=input(4096);
            reply($farmApp->auth($farmBody,$farmIp,new DealerLogin($db,$config['rateSecret']),$now));
        }
        try { $farmMember=$farmApp->actor($farmToken); }
        catch (RuntimeException $error) { if ($error->getCode()===401) (new DealerLogin($db,$config['rateSecret']))->throttle('lv-farm-miss:'.$farmIp,$now); throw $error; }
        $farmPkg=(new VetNet\Cpanel\Commerce($db))->packageActor(['partner_id'=>$farmMember['partner_id'],'role'=>'dealer']);
        if (!VetNet\Cpanel\ClinicAccess::feature($farmPkg,'livestock')) throw new RuntimeException('Veteriner hekiminizin büyükbaş paketi şu anda kapalı. Hekiminizle görüşün.',403);
        if ($method==='GET') reply($farmApp->fieldGet($farmMember,$_GET));
        reply($farmApp->fieldPost($farmMember,input(1500000)));
    }
    if ($path==='/api/livestock' && in_array($method,['GET','POST'],true)) {
        // Büyükbaş, koyun, keçi: aynı oturum ve çalışma alanı; yalnız paketinde büyükbaş olan klinikte açılır.
        $lvActor=$workspaces->actor($_COOKIE,$now,$method==='POST');
        requireFeature($lvActor,'livestock',$method==='POST');
        if (!hash_equals((string)$lvActor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti. Sayfayı yenileyin.',409);
        header('Cache-Control: private, no-store');
        $livestock=new VetNet\Cpanel\Livestock($db);
        if ($method==='GET') reply($livestock->get($lvActor,$_GET));
        reply($livestock->post($lvActor,input(2000000)));
    }
    if ($path==='/api/drug-catalog' && $method==='GET') {
        // Bakanlık ruhsatlı veteriner ilaç kataloğu: ortak, salt okunur veri. Oturum açmış her klinik (kedi-köpek dahil) ürün kartına ilaç seçebilir.
        $dcActor=$workspaces->actor($_COOKIE,$now,false);
        if (!hash_equals((string)$dcActor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti. Sayfayı yenileyin.',409);
        header('Cache-Control: private, max-age=300');
        $catalog=new VetNet\Cpanel\VetDrugCatalog($db);
        $dcId=mb_substr((string)($_GET['id'] ?? ''),0,40);
        if ($dcId!=='') reply(['drug'=>$catalog->get($dcId)]);
        reply($catalog->search(mb_substr((string)($_GET['q'] ?? ''),0,80),(string)($_GET['species'] ?? ''),(int)($_GET['limit'] ?? 12)));
    }
    if ($path==='/api/clinic/pregnancy' && in_array($method,['GET','POST'],true)) {
        $clinicActor=$workspaces->actor($_COOKIE,$now,$method==='POST');
        $grant=ClinicAccess::modules($clinicActor)->patients ?? 'none';
        if ($clinicActor['role']!=='dealer' && !in_array($grant,$method==='POST'?['write']:['read','write'],true)) throw new RuntimeException('Hasta erişiminiz yok.',403);
        $pregnancy=new VetNet\Cpanel\Pregnancy($db);
        if ($method==='GET' && isset($_GET['photo'])) {
            header('Cache-Control: private, max-age=300');
            reply(['image'=>$pregnancy->photo($clinicActor['partner_id'],(string)($_GET['patient'] ?? ''),(string)$_GET['photo'])]);
        }
        if ($method==='GET') {
            $ids=is_string($_GET['ids'] ?? null)?array_slice(explode(',',$_GET['ids']),0,200):[];
            reply(['items'=>array_values($pregnancy->forPatients($clinicActor['partner_id'],$ids))]);
        }
        $body=input(2300000);
        if (!isset($body->action) && ($body->sex ?? '')!=='Dişi') throw new RuntimeException('Doğum takibi yalnızca dişi hastalar için eklenebilir.',422);
        reply($pregnancy->save($clinicActor['partner_id'],(string)($body->patient ?? ''),(string)($body->species ?? ''),$body,'clinic',(string)($clinicActor['name'] ?? ''),$now));
    }
    if ($path==='/api/clinic/business-report' && $method==='GET') {
        // İşletme analizi: arşiv dahil tüm kayıtlardan sunucuda hesaplanır; yalnız özet döner.
        $reportActor=$workspaces->actor($_COOKIE,$now);
        if (!hash_equals((string)$reportActor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $branchParam=isset($_GET['branch'])?(string)$_GET['branch']:null;
        if ($branchParam!==null && $branchParam!=='' && !preg_match('/\A[A-Za-z0-9_-]{1,80}\z/',$branchParam)) throw new RuntimeException('Şube geçersiz.',422);
        header('Cache-Control: private, no-store');
        reply((new VetNet\Cpanel\BusinessReport($db))->build($reportActor,(string)($_GET['from'] ?? ''),(string)($_GET['to'] ?? ''),$branchParam));
    }
    if ($path==='/api/clinic/year-review' && $method==='GET') {
        // Yıl Özeti: tüm paketlerde yalnız bayi yöneticisi görür (personel, şube yöneticisi, çiftçi ve hasta sahibi görmez).
        $reportActor=$workspaces->actor($_COOKIE,$now);
        if (($reportActor['role'] ?? '')!=='dealer') throw new RuntimeException('Yıl Özeti yalnız bayi yöneticisine açıktır.',403);
        if (!hash_equals((string)$reportActor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $branchParam=isset($_GET['branch'])?(string)$_GET['branch']:null;
        if ($branchParam!==null && $branchParam!=='' && !preg_match('/\A[A-Za-z0-9_-]{1,80}\z/',$branchParam)) throw new RuntimeException('Şube geçersiz.',422);
        header('Cache-Control: private, no-store');
        reply((new VetNet\Cpanel\BusinessReport($db))->yearSummary($reportActor,(string)($_GET['from'] ?? ''),(string)($_GET['to'] ?? ''),$branchParam));
    }
    if ($path==='/api/clinic/year-review/info' && $method==='POST') {
        // "Yenilikler hakkında bilgi almak için tıklayın": talep merkez paneline düşer ve merkeze bildirilir (aynı kullanıcı günde bir kez).
        $infoActor=$workspaces->actor($_COOKIE,$now);
        if (($infoActor['role'] ?? '')!=='dealer') throw new RuntimeException('Yıl Özeti yalnız bayi yöneticisine açıktır.',403);
        if (!hash_equals((string)$infoActor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $body=input(2000);
        reply((new VetNet\Cpanel\YearInfoRequest($db,(string)($config['encryptionKey'] ?? '')))->request($infoActor,(int)($body->year ?? 0),is_string($body->segment ?? null)?$body->segment:'pet',(string)($_SERVER['REMOTE_ADDR'] ?? ''),$now));
    }
    if ($path==='/api/clinic/business-sales' && $method==='GET') {
        // İşletme analizi · satış listesi: raporla aynı süzgeçler, sayfalı (15/50/100/Tümü).
        $reportActor=$workspaces->actor($_COOKIE,$now);
        if (!hash_equals((string)$reportActor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $branchParam=isset($_GET['branch'])?(string)$_GET['branch']:null;
        if ($branchParam!==null && $branchParam!=='' && !preg_match('/\A[A-Za-z0-9_-]{1,80}\z/',$branchParam)) throw new RuntimeException('Şube geçersiz.',422);
        header('Cache-Control: private, no-store');
        reply((new VetNet\Cpanel\BusinessReport($db))->sales($reportActor,(string)($_GET['from'] ?? ''),(string)($_GET['to'] ?? ''),$branchParam,(int)($_GET['page'] ?? 1),(int)($_GET['size'] ?? 15)));
    }
    if ($path==='/api/clinic/owner-payments' && in_array($method,['GET','POST'],true)) {
        $clinicActor=$workspaces->actor($_COOKIE,$now,$method==='POST');
        $pay=new VetNet\Cpanel\OwnerPayment($db,(string)($config['encryptionKey'] ?? ''),$config);
        if ($method==='GET') reply($pay->dealer($clinicActor)+['callback'=>$origin.'/api/owner-pay/paytr','tebReturn'=>$origin.'/api/owner-pay/teb/return']);
        if (!hash_equals((string)($clinicActor['membership_id'] ?? ''),$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $body=input(20000);
        if (($body->op ?? '')==='settings') {
            // Kart (TEB/PayTR) veya havale açılırken Ödeme, İade ve Sorumluluk Koşulları'nın onayı zorunludur (TBK m.21).
            if ((($body->card ?? false)===true || ($body->bank ?? false)===true || (is_object($body->teb ?? null) && ($body->teb->enabled ?? false)===true)) && ($body->terms ?? false)!==true) throw new RuntimeException('Ödeme, İade ve Sorumluluk Koşulları\'nı onaylayın.',422);
        }
        if (($body->op ?? '')==='settings') reply($pay->saveSettings($clinicActor,$body)+['callback'=>$origin.'/api/owner-pay/paytr','tebReturn'=>$origin.'/api/owner-pay/teb/return']);
        if (($body->op ?? '')==='request') {
            requireFeature($clinicActor,'debtReminders',true);
            (new DealerLogin($db,$config['rateSecret']))->throttle('pay-request:'.$clinicActor['account_id'],$now);
            reply($pay->request((new VetNet\Cpanel\Commerce($db))->packageActor($clinicActor),$body,$now,$origin));
        }
        if (($body->op ?? '')==='teb-refund') reply($pay->tebRefund($clinicActor,$body)+['callback'=>$origin.'/api/owner-pay/paytr','tebReturn'=>$origin.'/api/owner-pay/teb/return']);
        reply($pay->decide($clinicActor,$body,$now)+['callback'=>$origin.'/api/owner-pay/paytr','tebReturn'=>$origin.'/api/owner-pay/teb/return']);
    }
    if ($path==='/api/saas/paytr/callback' && $method==='POST') {
        // PayTR sunucu bildirimi: imza doğrulanır, ödeme başarılıysa abonelik açılır. PayTR "OK" yanıtı bekler.
        $result=(new VetNet\Cpanel\SaasPayment($db,(string)($config['encryptionKey'] ?? ''),$config))->callback($_POST,$now);
        header('Content-Type: text/plain; charset=utf-8');
        echo $result;
        exit;
    }
    if (preg_match('~\A/api/saas/teb/go/([a-f0-9]{32})\z~',$path,$tebGo) && $method==='GET') {
        // Bayiyi TEB'in 3D Secure ödeme sayfasına taşıyan tek kullanımlık sayfa (kart bilgisi VetZimo'ya gelmez).
        header('Content-Type: text/html; charset=utf-8');
        try {
            $actor=$workspaces->actor($_COOKIE,$now);
            if ($actor['role']!=='dealer') throw new RuntimeException('Bayi yöneticisi yetkisi gerekli.',403);
            $tebForm=(new VetNet\Cpanel\SaasPayment($db,(string)($config['encryptionKey'] ?? ''),$config))->tebLaunch($tebGo[1],$actor,$origin,$now);
            $tebNonce=base64_encode(random_bytes(18));
            header("Content-Security-Policy: default-src 'none'; img-src 'self'; script-src 'nonce-".$tebNonce."'; style-src 'unsafe-inline'; form-action 'self' https:; base-uri 'none'; frame-ancestors 'none'");
            echo VetNet\Cpanel\TebPos::launchPage($tebForm,$tebNonce);
        } catch (RuntimeException $tebError) {
            if ($tebError->getCode()===401 || !isset($actor)) $tebError=new RuntimeException('Oturumunuz kapalı. Giriş yapıp mağazadan ödemeyi yeniden başlatın; kartınızdan hiçbir tutar çekilmedi.',401);
            http_response_code(in_array($tebError->getCode(),[401,403,404,409,410,422],true)?$tebError->getCode():400);
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
            echo '<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Ödeme</title><style>:root{color-scheme:light dark}body{font:16px system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;margin:0;padding:16px;box-sizing:border-box}main{max-width:420px;text-align:center}a{font-weight:700}</style></head><body><main><p>'
                .htmlspecialchars($tebError->getMessage(),ENT_QUOTES,'UTF-8').'</p><p><a href="/clinic#kredi-magazasi/siparisler">Mağazaya dön</a></p></main></body></html>';
        }
        exit;
    }
    if (in_array($path,['/api/saas/store','/api/saas/store/order','/api/saas/store/reference','/api/saas/store/addon','/api/saas/store/cancel'],true)) {
        // Abonelik mağazası: demo/denemeden pakete geçiş ve yenileme (kart: PayTR, havale: yönetici onayı).
        $actor=$workspaces->actor($_COOKIE,$now);
        if ($actor['role']!=='dealer') throw new RuntimeException('Bayi yöneticisi yetkisi gerekli.',403);
        $payment=new VetNet\Cpanel\SaasPayment($db,(string)($config['encryptionKey'] ?? ''),$config);
        $methods=$payment->methods();
        if ($method==='GET' && $path==='/api/saas/store') reply([
            'scopeId'=>$actor['membership_id'],'card'=>$methods['card'],'cardGateway'=>$payment->gateway(),'bank'=>$methods['bank'],'orders'=>$payment->orders($actor['partner_id']),
            'subscription'=>(new VetNet\Cpanel\Commerce($db))->subscription($actor['partner_id']),
            'addons'=>(new VetNet\Cpanel\AddonPackages($db))->eligible($actor['partner_id'])?array_values(array_filter((new VetNet\Cpanel\AddonPackages($db))->catalog(true),static fn($r)=>$r['amount']!==null)):[],
            'addonKinds'=>array_map(static fn($k)=>$k[0],VetNet\Cpanel\AddonPackages::KINDS),
            'addonBalances'=>(new VetNet\Cpanel\AddonPackages($db))->balances($actor['partner_id']),
            'vetzimoSms'=>['available'=>(new VetNet\Cpanel\SmsProvider($db))->ready(),'active'=>(new VetNet\Cpanel\PhoneGateway($db))->smsVia($actor['partner_id'])==='netgsm'],
            'plans'=>array_map(static fn($plan)=>$plan+['score'=>VetNet\Cpanel\Commerce::featureScore($plan),'highlights'=>VetNet\Cpanel\Commerce::highlights($plan),'amounts'=>['monthly'=>VetNet\Cpanel\SaasPayment::amount($plan,'monthly'),'yearly'=>VetNet\Cpanel\SaasPayment::amount($plan,'yearly')],
                'purchasable'=>($methods['card']||$methods['bank']) && (VetNet\Cpanel\SaasPayment::amount($plan,'monthly')!==null || VetNet\Cpanel\SaasPayment::amount($plan,'yearly')!==null)],
                array_values((new VetNet\Cpanel\Commerce($db))->publishedCatalog())),
        ]);
        if ($method==='POST') {
            if (!hash_equals($actor['membership_id'],$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
            (new DealerLogin($db,$config['rateSecret']))->throttle('saas-order:'.$actor['account_id'],$now);
            $body=input(4096);
            if ($path==='/api/saas/store/order') reply($payment->order($actor,$body,(string)($_SERVER['REMOTE_ADDR'] ?? ''),$origin,$now));
            if ($path==='/api/saas/store/reference') { $payment->reference($actor,$body); reply(['ok'=>true]); }
            if ($path==='/api/saas/store/cancel') reply($payment->cancel($actor,$body,$now));
            if ($path==='/api/saas/store/addon') reply($payment->addonOrder($actor,$body,(string)($_SERVER['REMOTE_ADDR'] ?? ''),$origin,$now));
        }
        throw new RuntimeException('Mağaza işlemi desteklenmiyor.',405);
    }
    if ($method==='POST' && $path==='/api/ops/cache') {
        $actor=$workspaces->actor($_COOKIE,$now);
        if (!hash_equals($actor['membership_id'],$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        header('Clear-Site-Data: "cache"');
        reply(['ok'=>true]);
    }
    if ($path==='/api/ops/notices' && in_array($method,['GET','POST'],true)) {
        $actor=$workspaces->actor($_COOKIE,$now);
        $grant=ClinicAccess::modules($actor)->support ?? 'none';
        if (isset($actor['packageModules']) && !in_array($grant,['read','write'],true)) reply(['count'=>0,'rows'=>[]]);
        reply((new VetNet\Cpanel\Support($db))->notices($actor,$method==='POST' ? input(1024) : null));
    }
    if ($path==='/api/ops/feed' && in_array($method,['GET','POST'],true)) {
        // Eski içerik akışı merkez yayınlarına (/api/clinic/center-publications) taşındı.
        $feedActor=$workspaces->actor($_COOKIE,$now);
        // Klinik uygulaması açıkken otomatik mesajlar (hatırlatma, toplu mesaj, KVKK kampanyası, VetZimo SMS) zamanlanmış görevi
        // beklemeden ilerler; yanıt gönderildikten sonra, bayi başına dakikada en çok bir kez.
        if (in_array($feedActor['role'] ?? '',['dealer','branch','staff'],true)) VetNet\Cpanel\SmsPump::schedule($db,(string)$feedActor['partner_id'],$config,$origin);
        reply($method==='POST' ? ['ok'=>true] : ['items'=>[],'urgent'=>null]);
    }
    if ($method==='GET' && $path==='/api/ops/releases') {
        $workspaces->actor($_COOKIE,$now);
        $management=new VetNet\Cpanel\CenterManagement($db,new Center($db,$config));
        $rows=$management->rows('releases');
        // Yıl Özeti: ?year=YYYY o yılın tüm notlarını (en çok 300) tek sayfada verir; her yıl yönetici notlarıyla kendiliğinden yenilenir.
        if (isset($_GET['year'])) {
            $year=(string)(int)$_GET['year'];
            $rows=array_values(array_filter($rows,static fn($row)=>strncmp((string)$row['updated'],$year,4)===0));
            reply(['pages'=>1,'year'=>(int)$year,'items'=>array_map(static fn($row)=>['title'=>$row['title'],'body'=>$row['text'],
                'version'=>'VetZimo','kind'=>'update','updated_at'=>str_replace(' ','T',$row['updated']).'Z'],$rows)]);
        }
        $pages=max(1,(int)ceil(count($rows)/20));
        $page=min($pages,max(1,(int)($_GET['page'] ?? 1)));
        reply(['pages'=>$pages,'items'=>array_map(static fn($row)=>['title'=>$row['title'],'body'=>$row['text'],
            'version'=>'VetZimo','kind'=>'update','updated_at'=>str_replace(' ','T',$row['updated']).'Z'],
            array_slice($rows,($page-1)*20,20))]);
    }
    if ($path==='/api/ops/mail-prefs') {
        // Ayarlar › Bildirimler › E-posta ayarları: yalnız bayi yöneticisi; her bayi yalnız kendi satırını okur/yazar.
        $actor=$workspaces->actor($_COOKIE,$now);
        if ($actor['role']!=='dealer') throw new RuntimeException('Bayi yöneticisi yetkisi gerekli.',403);
        $prefs=new VetNet\Cpanel\ClinicMailPrefs($db);
        // Günlük patron raporu satırı yalnız Patron Ekranı paketinde açık bayide etkin gösterilir.
        $bossOk=['bossAvailable'=>VetNet\Cpanel\ClinicAccess::feature((new VetNet\Cpanel\Commerce($db))->packageActor($actor),'bossBoard')];
        if ($method==='GET') reply($prefs->view($actor['partner_id'])+$bossOk);
        if ($method==='POST') {
            if (!hash_equals($actor['membership_id'],$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
            reply($prefs->save($actor['partner_id'],input(8192),$now)+$bossOk);
        }
        throw new RuntimeException('İşlem yöntemi desteklenmiyor.',405);
    }
    if (in_array($path,['/api/ops/contact','/api/ops/contact/verify','/api/clinic/activity'],true)) {
        $actor=$workspaces->actor($_COOKIE,$now);
        if ($actor['role']!=='dealer') throw new RuntimeException('Bayi yöneticisi yetkisi gerekli.',403);
        $scope=$actor['membership_id'];
        if ($path==='/api/clinic/activity' && $method==='GET') {
            $q=$db->prepare("SELECT a.action,a.revision,UNIX_TIMESTAMP(a.created_at) AS stamp,
                (SELECT m.name FROM identity_membership m WHERE m.partner_id=a.partner_id AND m.account_id=a.account_id
                    ORDER BY m.id LIMIT 1) AS actor FROM clinic_audit a WHERE a.partner_id=? ORDER BY a.id DESC LIMIT 200");
            $q->execute([$actor['partner_id']]);
            reply(['items'=>$q->fetchAll()]);
        }
        $contact=new VetNet\Cpanel\ClinicContact($db,new VetNet\Cpanel\Notifications($db,$config['encryptionKey'] ?? ''),$origin);
        if ($path==='/api/ops/contact' && $method==='GET') reply($contact->read($scope));
        if ($method==='POST' && $path!=='/api/clinic/activity') {
            if (!hash_equals($scope,$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
            $body=input(4096);
            if ($path==='/api/ops/contact/verify') {
                $contact->verify($scope,$body,$now);
                reply(['ok'=>true]);
            }
            if ($now-(int)$actor['reauth_at']>300) throw new RuntimeException('Önce kimliğinizi yeniden doğrulayın.',403);
            (new DealerLogin($db,$config['rateSecret']))->throttle('clinic-contact:'.$scope,$now);
            reply($contact->request($scope,$body,$now));
        }
        throw new RuntimeException('İşlem yöntemi desteklenmiyor.',405);
    }
    if (str_starts_with($path,'/api/cpanel-center/')) {
        $action=substr($path,strlen('/api/cpanel-center/'));
        $center=new Center($db,$config);
        // Departmanlar yalnız kendi işlemlerini yapar (sunucuda zorunlu); diğer her şey merkez sahibine aittir.
        $departmentActions=[
            'dealer'=>['GET'=>['info-requests','saas-orders','paytr','tebpos','subscriptions','plans','addons','addon-partner','partners','partner','partner-hub','appearance'],'POST'=>['info-request-status','saas-orders','teb-check','teb-approve','subscription','subscription-upgrade','subscription-upgrade-end','addon-load','addon-credit','partner-note','reauth','partner-reactivate']],
            'support'=>['GET'=>['appearance','contact-messages','contact-message'],'POST'=>['reauth','contact-reply','contact-status','contact-delete']],
        ];
        $allowedDepartments=array_keys(array_filter($departmentActions,static fn(array $m): bool=>in_array($action,$m[$method] ?? [],true)));
        $actor=$center->requireCenter($_COOKIE,$now,$method==='POST' && $action!=='reauth',$allowedDepartments);
        $commerce = new VetNet\Cpanel\Commerce($db);
        $management=new VetNet\Cpanel\CenterManagement($db,$center);
        if (str_starts_with($action,'info-request')) {
            $infoRequests=new VetNet\Cpanel\YearInfoRequest($db,(string)($config['encryptionKey'] ?? ''));
            if ($method==='GET' && $action==='info-requests') reply($infoRequests->list(is_string($_GET['status'] ?? null)?$_GET['status']:'',is_string($_GET['q'] ?? null)?$_GET['q']:'',(int)($_GET['page'] ?? 1)));
            if ($method==='POST') {
                $body=input(4000);
                $infoId=filter_var($body->id ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
                if (!$infoId) throw new RuntimeException('Talep seçin.',422);
                if ($action==='info-request-status') { $infoRequests->setStatus($infoId,is_string($body->status ?? null)?$body->status:'',is_string($body->note ?? null)?$body->note:'',(string)($actor['identifier'] ?? 'merkez'),$now); $center->audit($actor['account_id'],'info-request.status',(string)$infoId); reply(['ok'=>true]); }
                if ($action==='info-request-delete') { $infoRequests->delete($infoId); $center->audit($actor['account_id'],'info-request.deleted',(string)$infoId); reply(['ok'=>true]); }
            }
            throw new RuntimeException('İşlem bulunamadı.',404);
        }
        if (str_starts_with($action,'contact-')) {
            $siteContact=new VetNet\Cpanel\SiteContact($db,(string)$config['rateSecret'],(string)($config['encryptionKey'] ?? ''));
            $contactId=(int)($method==='GET' ? ($_GET['id'] ?? 0) : 0);
            if ($method==='GET' && $action==='contact-messages') reply($siteContact->list((string)($_GET['status'] ?? ''),is_string($_GET['q'] ?? null)?$_GET['q']:'',$now));
            if ($method==='GET' && $action==='contact-message') reply($siteContact->get($contactId));
            if ($method==='POST') {
                $body=input(20000);
                $contactId=filter_var($body->id ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
                if (!$contactId) throw new RuntimeException('Mesaj seçin.',422);
                if ($action==='contact-reply') { $r=$siteContact->reply($contactId,$body,(string)($actor['identifier'] ?? 'merkez'),$now); $center->audit($actor['account_id'],'contact.replied',(string)$contactId); reply($r); }
                if ($action==='contact-status') { $siteContact->setStatus($contactId,is_string($body->status ?? null)?$body->status:''); reply(['ok'=>true]); }
                if ($action==='contact-delete') { $siteContact->delete($contactId); $center->audit($actor['account_id'],'contact.deleted',(string)$contactId); reply(['ok'=>true]); }
            }
            throw new RuntimeException('İşlem bulunamadı.',404);
        }
        if ($action==='legal' || $action==='legal-save' || $action==='legal-company' || $action==='legal-revision') {
            $legal=new VetNet\Cpanel\SiteLegal($db);
            if ($method==='GET' && $action==='legal') reply($legal->admin());
            if ($method==='GET' && $action==='legal-revision') {
                $slug=$_GET['slug'] ?? '';
                if (!VetNet\Cpanel\SiteLegal::validSlug($slug)) throw new RuntimeException('Yasal metin seçin.',422);
                reply(['revisions'=>$legal->revisions($slug,true)]);
            }
            if ($method==='POST') {
                if (!hash_equals($actor['account_id'],$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Yönetici oturumu değişti.',409);
                $body=input(300000);
                if ($action==='legal-save') reply(['doc'=>$legal->save($body,(string)($actor['identifier'] ?? $actor['name'] ?? 'Merkez yöneticisi'),$now)]);
                if ($action==='legal-company') reply(['company'=>$legal->saveCompany($body->company ?? null,$now)]);
            }
            throw new RuntimeException('İşlem yöntemi desteklenmiyor.',405);
        }
        if ($method==='GET' && $action==='market-text') {
            $page=$_GET['page'] ?? '';
            if (!is_string($page) || !preg_match('~^/platform(?:/[a-z0-9-]+)*$~D',$page)) throw new RuntimeException('Sayfa geçersiz.',422);
            $file=rtrim($config['assets'],'/').'/market-pages/'.hash('sha256',$page).'.html';
            if (!is_readable($file)) throw new RuntimeException('Sayfa bulunamadı.',404);
            $fields=[];
            $template=file_get_contents($file);
            VetNet\Cpanel\MarketText::transform($template,[],$fields);
            reply(['fields'=>VetNet\Cpanel\MarketText::editorFields($template),'title'=>$fields[array_key_first(array_filter($fields,static fn($row)=>strtolower($row['tag'])==='h1'))]['text'] ?? '',
                'record'=>$management->market($page)]);
        }
        if ($method==='GET' && isset(VetNet\Cpanel\CenterManagement::FIELDS[$action])) {
            reply(['rows'=>$management->rows($action)]);
        }
        if (in_array($action,['backup','import','external-import'],true)) {
            if (!$actor['reauth_at'] || $now-(int)$actor['reauth_at']>300) throw new RuntimeException('Güvenlik bölümünde kimliğinizi yeniden doğrulayın.',403);
            $partner=$_GET['id'] ?? '';
            if (!is_string($partner) || !preg_match('/\A[a-f0-9]{32}\z/',$partner)) throw new RuntimeException('Bayi seçin.',422);
            if ($action==='backup' && $method==='GET') {
                $branch=$_GET['branch'] ?? '';
                if (!is_string($branch)) throw new RuntimeException('Şube geçersiz.',422);
                // Büyük klinik yedeği bellekte kurulmadan doğrudan akıtılır (eski biçimdeki klinikte tam yükleme yolu).
                $center->details($partner);
                if ((new VetNet\Cpanel\WorkspaceStream($db))->backup($partner,$branch)) exit;
                reply($management->backup($partner,$branch));
            }
            if ($action==='external-import' && $method==='POST') {
                if (!hash_equals($actor['account_id'],$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Yönetici oturumu değişti.',409);
                VetNet\Cpanel\ExternalImport::headroom();
                $body=input(VetNet\Cpanel\WorkspaceRepository::WRITE_REQUEST_BYTES);
                if (!is_object($body->data ?? null) || !is_string($body->branch ?? null)
                    || ($body->data->format ?? '')!=='vetnet-kolayvet-v1' || !is_object($body->data->records ?? null)) {
                    throw new RuntimeException('VetZimo Kolayvet aktarım biçimi geçersiz.',422);
                }
                $repository=new VetNet\Cpanel\WorkspaceRepository($db);
                $current=$repository->load('partner:'.$partner);
                if (!$current['state']) throw new RuntimeException('Bayi çalışma alanı bulunamadı.',404);
                [$next,$counts]=VetNet\Cpanel\ExternalImport::merge($current['state'],$body->data->records,$body->branch);
                if (($body->preview ?? false)!==true) {
                    if (($body->revision ?? null)!==$current['revision']) throw new RuntimeException('Çalışma alanı değişti. Yeniden önizleyin.',409);
                    $db->beginTransaction();
                    if ($repository->save('partner:'.$partner,$current['revision'],$next)===null) {
                        $db->rollBack();
                        throw new RuntimeException('Çalışma alanı değişti. Yeniden önizleyin.',409);
                    }
                    $center->audit($actor['account_id'],'management.external_import',$partner);
                    $db->commit();
                }
                reply(['counts'=>$counts,'revision'=>$current['revision']]);
            }
            if ($action==='import' && $method==='POST') {
                if (!hash_equals($actor['account_id'],$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Yönetici oturumu değişti.',409);
                reply(['added'=>$management->import($partner,input(VetNet\Cpanel\WorkspaceRepository::WRITE_REQUEST_BYTES),$actor)]);
            }
        }
        if ($method==='GET' && $action==='branch-directory') {
            $q=$db->query("SELECT user_id,request_branches FROM clinic_workspace WHERE user_id LIKE 'partner:%'");
            $locations=[];
            while ($row=$q->fetch()) {
                $branches=json_decode($row['request_branches']??'[]',false,512,JSON_THROW_ON_ERROR);
                $locations[substr($row['user_id'],8)]=array_map(static fn($branch)=>array_intersect_key(
                    (array)$branch,array_flip(['id','name','status','sharedWith'])), $branches);
            }
            reply(['locations'=>$locations]);
        }
        if ($method==='GET' && $action==='partner-finance') {
            $id=$_GET['id'] ?? null;
            if (!is_string($id)) throw new RuntimeException('Bayi seçin.',422);
            reply($center->partnerFinance($id,$_GET));
        }
        if ($method==='GET' && $action==='finance') {
            $month = $_GET['month'] ?? '';
            if (!is_string($month)) throw new RuntimeException('Geçerli bir ay seçin.',422);
            reply($center->finance($month));
        }
        if ($method==='GET' && $action==='dashboard') reply((new VetNet\Cpanel\CenterDashboard($db))->get($now));
        if ($method==='GET' && $action==='analytics') reply((new VetNet\Cpanel\CenterAnalytics($db))->get(($_GET['refresh'] ?? '')==='1',$now));
        if ($method==='GET' && in_array($action,['saas-orders','paytr'],true)) {
            $saas=new VetNet\Cpanel\SaasPayment($db,(string)($config['encryptionKey'] ?? ''),$config);
            reply($action==='paytr'?$saas->settings()+['callback'=>$origin.'/api/saas/paytr/callback']:['rows'=>$saas->adminOrders(),'gateway'=>$saas->gateway()]);
        }
        if ($method==='GET' && $action==='tebpos') {
            reply((new VetNet\Cpanel\TebPos($db,(string)($config['encryptionKey'] ?? ''),$config))->settings()+['returnUrl'=>$origin.'/api/saas/teb/return']);
        }
        if ($method==='GET' && $action==='addon-partner') {
            $id=(string)($_GET['id'] ?? ''); if (!preg_match('/\A[A-Za-z0-9_-]{1,80}\z/',$id)) throw new RuntimeException('Bayi seçin.',422);
            reply((new VetNet\Cpanel\AddonPackages($db))->status($id));
        }
        if ($method==='GET' && $action==='addons') reply(['hidden'=>(new VetNet\Cpanel\AddonPackages($db))->hidden(),'packages'=>(new VetNet\Cpanel\AddonPackages($db))->catalog(),'kinds'=>array_map(static fn($k)=>$k[0],VetNet\Cpanel\AddonPackages::KINDS)]);
        if ($method==='GET' && $action==='plans') reply(['plans'=>array_values($commerce->catalog()),'termFields'=>VetNet\Cpanel\Commerce::TERMS,'featureFields'=>ClinicAccess::FEATURES,'moduleFields'=>VetNet\Cpanel\Commerce::MODULE_ROWS,
            'gift'=>$commerce->giftSettings()+['stats'=>$commerce->giftStats()],'paidOnly'=>VetNet\Cpanel\Commerce::PAID_ONLY]);
        if ($method==='GET' && $action==='subscriptions') reply(['terms'=>$db->query(
            'SELECT p.name,s.partner_id,s.plan_name,s.kind,s.starts_on,s.ends_on FROM clinic_subscription s JOIN partner_account p ON p.id=s.partner_id ORDER BY s.ends_on DESC,s.id DESC LIMIT 300'
        )->fetchAll()]);
        if ($method==='GET' && $action==='overview') reply($center->overview()+['attention'=>$center->attention($config)]);
        if ($method==='GET' && $action==='downloads') {
            $days=filter_var($_GET['days'] ?? 30,FILTER_VALIDATE_INT,['options'=>['min_range'=>7,'max_range'=>365]]) ?: 30;
            reply((new VetNet\Cpanel\AppDownloads($db,dirname(__DIR__),(string)$config['rateSecret']))->stats($days,$now)+['origin'=>$origin]);
        }
        if ($method==='GET' && $action==='chart-blur') reply((new VetNet\Cpanel\Appearance($db))->chartBlur());
        if ($method==='GET' && in_array($action,['sms-provider','sms-provider-balance','sms-provider-senders','sms-provider-report'],true)) {
            $smsProvider=new VetNet\Cpanel\SmsProvider($db);
            if ($action==='sms-provider-report') reply($smsProvider->report(array_map(static fn($v)=>is_scalar($v)?(string)$v:'',array_intersect_key($_GET,array_flip(['from','to','partner','phone','state','channel','source','page']))),$now));
            if ($action==='sms-provider') reply($smsProvider->overview()+['packages'=>array_values(array_filter((new VetNet\Cpanel\AddonPackages($db))->catalog(),static fn($r)=>($r['kind'] ?? '')===VetNet\Cpanel\AddonPackages::VSMS))]);
            if ($action==='sms-provider-balance') reply(['balance'=>$smsProvider->balance()]);
            reply(['senders'=>$smsProvider->senders()]);
        }
        if ($method==='GET' && $action==='center-contact') reply((new VetNet\Cpanel\CenterContact($db,(string)($config['encryptionKey'] ?? '')))->overview());
        if ($method==='GET' && $action==='team') reply(['team'=>$center->team(),'departments'=>Center::DEPARTMENTS]);
        if ($method==='GET' && $action==='market-status') reply(['pages'=>$management->marketStatus()]);
        if ($method==='GET' && $action==='server-errors') reply(['errors'=>VetNet\Cpanel\ServerErrors::recent($db)]);
        if ($method==='GET' && $action==='demo-seed') reply(['partners'=>VetNet\Cpanel\DemoSeed::overview($db,$now)]);
        if ($method==='GET' && $action==='market-verification') reply(['settings'=>(new VetNet\Cpanel\MarketVerification($db))->settings()]);
        if ($method==='GET' && $action==='demo-auto') reply((new VetNet\Cpanel\DemoAuto($db,(string)$config['rateSecret']))->overview()+['plans'=>array_values(array_map(static fn($p)=>['id'=>$p['id'],'name'=>$p['name']],$commerce->catalog()))]);
        $notifications=new VetNet\Cpanel\Notifications($db,$config['encryptionKey'] ?? '');
        if ($method==='GET' && $action==='notifications') reply($notifications->settings());
        if ($method==='GET' && $action==='mail-settings') reply($management->mailSettings());
        if ($method==='GET' && $action==='appearance') reply($appearance->read());
        if ($method==='GET' && $action==='crm') {
            $id=$_GET['id'] ?? null;
            if ($id===null) reply(['leads'=>$commerce->leads()]);
            if (!is_string($id) || strlen($id)!==36) throw new RuntimeException('Başvuru kimliği geçersiz.',422);
            reply($commerce->leadDetail($id));
        }
        if ($method==='GET' && $action==='subscription') {
            $partner = $_GET['id'] ?? '';
            if (!is_string($partner)) throw new RuntimeException('Bayi geçersiz.',422);
            $center->details($partner);
            reply($commerce->subscription($partner) + ['plans'=>array_values($commerce->catalog())]);
        }
        if ($method==='GET' && $action==='partners') {
            (new VetNet\Cpanel\PartnerLifecycle($db))->sweep($now,1);
            if (isset($_GET['page'])) reply($center->partnerPage($_GET['page'],$_GET['q']??'',$_GET['status']??''));
            if (isset($_GET['pick'])) reply(['partners'=>$center->pick($_GET['q']??'',$_GET['ids']??'',$_GET['phone']??'')]);
            reply(['partners'=>$center->partners($actor)]);
        }
        if($method==='GET'&&$action==='partner') {
            $id=$_GET['id'] ?? ''; if(!is_string($id))throw new RuntimeException('Bayi seçin.',422);
            reply($center->details($id)+['agreements'=>(new VetNet\Cpanel\DealerAgreement($db))->records($id),
                'retention'=>(new VetNet\Cpanel\PartnerLifecycle($db))->retention($id),'canPurge'=>(int)($actor['is_owner'] ?? 0)===1]);
        }
        // Bayi Merkezi: tek bayi sayfasında ödemeler, ödeme bildirimleri, demo geçmişi ve yönetici notları.
        if($method==='GET'&&$action==='partner-hub') {
            $partnerHub=new VetNet\Cpanel\PartnerHub($db);
            if(isset($_GET['due'])) reply(['due'=>$partnerHub->dueNotes($now)]);
            $hubId=is_string($_GET['id'] ?? null)?$_GET['id']:'';
            // Destek yazışmaları yalnız merkez sahibine; bayi departmanı ödeme, paket, finans ve notları görür.
            $canSupport=(int)($actor['is_owner'] ?? 0)===1;
            $part=(string)($_GET['part'] ?? '');
            if(in_array($part,['support','ticket'],true)&&!$canSupport) throw new RuntimeException('Destek talepleri yalnız merkez yöneticisine açıktır.',403);
            if($part==='finance') reply($partnerHub->finance($hubId,array_map(static fn($v)=>is_string($v)?$v:'',array_intersect_key($_GET,array_flip(['period','from','to','group']))),$now));
            if($part==='support') reply($partnerHub->support($hubId));
            if($part==='ticket') reply($partnerHub->ticket($hubId,$_GET['ticket'] ?? null));
            if($part==='packages') reply($partnerHub->packages($hubId,$now));
            if($part==='activity') reply($partnerHub->activity($hubId,$now));
            if($part!=='') throw new RuntimeException('Geçersiz bölüm.',422);
            reply($partnerHub->hub($hubId,$now)+['canSupport'=>$canSupport]);
        }
        if($method==='POST'&&$action==='partner-note') {
            if(!hash_equals($actor['account_id'],$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Yönetici oturumu değişti.',409);
            reply((new VetNet\Cpanel\PartnerHub($db))->note(input(8192),(string)(trim((string)($actor['name'] ?? ''))?:($actor['identifier'] ?? '')),$now));
        }
        if($method==='GET'&&$action==='partner-purge') {
            if ((int)($actor['is_owner'] ?? 0)!==1) throw new RuntimeException('Bu işlemi yalnız merkez yöneticisi yapabilir.',403);
            $id=$_GET['id'] ?? ''; if(!is_string($id)||$id==='')throw new RuntimeException('Bayi seçin.',422);
            reply((new VetNet\Cpanel\PartnerLifecycle($db))->summary($id));
        }
        if($method==='POST'&&$action==='partner-purge') {
            // Geri alınamaz: bayi adı birebir yazılır, yönetici şifresi + iki adımlı doğrulama kodu istenir.
            if(!hash_equals($actor['account_id'],$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Yönetici oturumu değişti.',409);
            $body=input(4096);
            $id=$body->partnerId ?? '';
            if(!is_string($id)||$id==='') throw new RuntimeException('Bayi seçin.',422);
            $life=new VetNet\Cpanel\PartnerLifecycle($db);
            $info=$life->summary($id);
            if (!is_string($body->confirmName ?? null) || trim($body->confirmName)!==trim((string)$info['partner']['name'])) throw new RuntimeException('Onay için bayi adını birebir yazın.',422);
            $center->confirmOwner($actor,$body,(string)($_SERVER['REMOTE_ADDR'] ?? ''),$now);
            @set_time_limit(600);
            $result=$life->purge($id);
            $center->audit($actor['account_id'],'partner.purged',$id);
            reply($result+['name'=>$info['partner']['name']]);
        }
        if($method==='GET'&&$action==='health') reply((new VetNet\Cpanel\SystemHealth($db,dirname(__DIR__)))->report($now));
        if($method==='GET'&&$action==='audit') reply(['events'=>$db->query('SELECT action,target_id,created_at FROM center_audit ORDER BY id DESC LIMIT 100')->fetchAll()]);
        if($method==='POST') {
            if(!hash_equals($actor['account_id'],$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Yönetici oturumu değişti.',409);
            $body=input(in_array($action,['announcements','ads','market','plans','addons'],true) ? 185000 : 4096);
            if (isset(VetNet\Cpanel\CenterManagement::FIELDS[$action])) {
                $management->write($action,$body,$actor);
                reply(['ok'=>true]);
            }
            if ($action==='reauth') {
                $center->reauthenticate($actor,$_COOKIE,$body,$_SERVER['REMOTE_ADDR'] ?? '',$now);
                reply(['ok'=>true]);
            }
            if ($action==='notifications') reply($notifications->save($body));
            if ($action==='notification-test') {
                (new DealerLogin($db,$config['rateSecret']))->throttle('notification-test:'.$actor['account_id'],$now);
                $notifications->send(is_string($body->channel ?? null)?$body->channel:'');
                reply(['ok'=>true]);
            }
            if ($action==='mail-settings') reply($management->saveMailSettings($body));
            if ($action==='mail-test') {
                (new DealerLogin($db,$config['rateSecret']))->throttle('mail-test:'.$actor['account_id'],$now);
                $management->testMail();
                reply(['ok'=>true]);
            }
            if ($action==='appearance') reply($appearance->save('global',$body));
            if ($action==='chart-blur') {
                $result=(new VetNet\Cpanel\Appearance($db))->saveChartBlur($body);
                $center->audit($actor['account_id'],'chart.blur.updated');
                reply($result);
            }
            if ($action==='center-contact') {
                $result=(new VetNet\Cpanel\CenterContact($db,(string)($config['encryptionKey'] ?? '')))->save($body);
                $center->audit($actor['account_id'],'center.contact.updated');
                reply($result);
            }
            if ($action==='sms-provider') {
                $result=(new VetNet\Cpanel\SmsProvider($db))->save($body);
                $center->audit($actor['account_id'],'sms.provider.updated');
                reply($result+['packages'=>array_values(array_filter((new VetNet\Cpanel\AddonPackages($db))->catalog(),static fn($r)=>($r['kind'] ?? '')===VetNet\Cpanel\AddonPackages::VSMS))]);
            }
            if ($action==='sms-provider-test') {
                // Yönetim deneme gönderimi gerçek kuyruktan geçer (kayıt ve sonuç aynı ekranda görünür); merkez hesabından kredi düşmez.
                (new DealerLogin($db,$config['rateSecret']))->throttle('sms-provider-test:'.$actor['account_id'],$now);
                $provider=new VetNet\Cpanel\SmsProvider($db);
                $channel=($body->channel ?? 'sms')==='whatsapp'?'whatsapp':'sms';
                if ($channel==='sms' && !$provider->ready()) throw new RuntimeException('Önce Netgsm\'i açın: API anahtarı ve gönderici başlığı girip kaydedin.',422);
                if ($channel==='whatsapp' && !$provider->waReady()) throw new RuntimeException('Önce WhatsApp Business ayarlarını girip açın.',422);
                $text=is_string($body->text ?? null)&&trim($body->text)!==''?trim($body->text):'VetZimo deneme mesajı';
                $id=(new VetNet\Cpanel\PhoneGateway($db))->enqueue(VetNet\Cpanel\SmsProvider::CENTER_PARTNER,$channel,is_string($body->phone ?? null)?$body->phone:'',mb_substr($text,0,600),'center','test:'.$channel.':'.$now.':'.bin2hex(random_bytes(3)),0,$now,$now+600,'Yönetim deneme');
                $provider->dispatch($now,5);
                $row=$db->prepare('SELECT status,error,units,ext_id FROM phone_outbox WHERE id=?');$row->execute([$id]);
                $center->audit($actor['account_id'],'sms.provider.test');
                reply(['result'=>$row->fetch(PDO::FETCH_ASSOC)]+$provider->overview()+['packages'=>array_values(array_filter((new VetNet\Cpanel\AddonPackages($db))->catalog(),static fn($r)=>($r['kind'] ?? '')===VetNet\Cpanel\AddonPackages::VSMS))]);
            }
            if ($action==='center-contact-test') {
                (new DealerLogin($db,$config['rateSecret']))->throttle('center-contact-test:'.$actor['account_id'],$now);
                (new VetNet\Cpanel\CenterContact($db,(string)($config['encryptionKey'] ?? '')))->alert('Deneme bildirimi','Merkez bildirim ayarları çalışıyor.','/yonetim','test:'.$now,$now,[]);
                reply(['ok'=>true]);
            }
            if ($action==='team') reply($center->teamAction($actor,$body,$now)+['departments'=>Center::DEPARTMENTS]);
            if ($action==='demo-seed') {
                $seedPartner=is_string($body->partnerId ?? null)?$body->partnerId:'';
                try { $result=VetNet\Cpanel\DemoSeed::force($db,$seedPartner,is_string($body->action ?? null)?$body->action:'',$now); }
                catch (\RuntimeException $e) { if ($e->getCode()>=400 && $e->getCode()<500) throw $e; $result=['ok'=>false,'message'=>'Eklenemedi: '.$e->getMessage()]; }
                catch (\Throwable $e) { $result=['ok'=>false,'message'=>'Eklenemedi ('.get_class($e).'): '.mb_substr($e->getMessage(),0,300)]; }
                $center->audit($actor['account_id'],'demo.seed.'.(($body->action ?? '')==='remove'?'removed':'added'),$seedPartner);
                reply($result+['partners'=>VetNet\Cpanel\DemoSeed::overview($db,$now)]);
            }
            if ($action==='market-verification') {
                $result=(new VetNet\Cpanel\MarketVerification($db))->save($body,$now);
                $center->audit($actor['account_id'],'market.verification.updated');
                reply(['settings'=>$result]);
            }
            if ($action==='demo-auto') {
                $result=(new VetNet\Cpanel\DemoAuto($db,(string)$config['rateSecret']))->saveSettings($body,$commerce);
                $center->audit($actor['account_id'],'demo.auto.updated');
                reply($result+['plans'=>array_values(array_map(static fn($p)=>['id'=>$p['id'],'name'=>$p['name']],$commerce->catalog()))]);
            }
            // Demo onayı bildirimi: e-posta + SMS (merkez yolu → demo hattı → WhatsApp). Tekli ve toplu onay aynı yolu kullanır.
            $approveNotify=function(array $result,string $leadId) use ($db,$config,$notifications,$management,$origin,$now): array {
                if (!$result['activation']) return $result;
                    $result['mail']='disabled';
                    try {
                        if ($notifications->settings()['smtpEnabled']) {
                            $signature=$management->mailSettings();
                            $footer=implode("\n",array_filter([$signature['company'],$signature['email'],$signature['phone']]));
                            $notifications->send('smtp',$result['email'],'VetZimo demo başvurunuz onaylandı',
                                Center::welcomeText((string)($result['name'] ?? 'Değerli bayimiz'),(string)($result['phone'] ?? ''),$origin.$result['activation'])."\n\n".$footer);
                            $result['mail']='accepted';
                        }
                    } catch (\Throwable $error) {
                        $result['mail']='failed';
                        error_log('VetZimo demo approval notification: '.get_class($error));
                    }
                    // Aynı bağlantı SMS ile de gider: yönetici uyarılarıyla aynı merkez yolu; yoksa demo hattı; o da yoksa WhatsApp.
                    $result['sms']='off';
                    try {
                        $smsText=VetNet\Cpanel\DemoAuto::activationSms(VetNet\Cpanel\DemoAuto::applicantName($db,$leadId),$origin.$result['activation']);
                        $cc=new VetNet\Cpanel\CenterContact($db,(string)($config['encryptionKey'] ?? ''));
                        $ref='demo-approve:'.$leadId.':'.$now;
                        if (($result['phone'] ?? '')!=='') {
                            if ($cc->send((string)$result['phone'],$smsText,$ref,$now,['sms'])) $result['sms']='sent';
                            else {
                                $line=(new VetNet\Cpanel\SmsProvider($db))->centerPartner('sms',(new VetNet\Cpanel\DemoAuto($db,(string)$config['rateSecret']))->settings()['linePartner']);
                                if ($line!=='') { (new VetNet\Cpanel\PhoneGateway($db))->enqueue($line,'sms',(string)$result['phone'],VetNet\Cpanel\SmsCompliance::clean($smsText),'center','sms:'.$ref,0,$now,$now+259200,'Demo onayı'); $result['sms']='sent'; }
                                elseif ($cc->send((string)$result['phone'],$smsText,$ref,$now,['whatsapp'])) $result['sms']='whatsapp';
                            }
                        }
                    } catch (\Throwable $error) { $result['sms']='failed'; error_log('VetZimo demo approval sms: '.get_class($error).' '.$error->getMessage()); }
                return $result;
            };
            if ($action==='crm') {
                $result=$approveNotify($commerce->review($body,$actor,$center,$now),(string)($body->id ?? ''));
                unset($result['email']);
                reply($result);
            }
            if ($action==='crm-bulk') {
                // Toplu işlem: onayla (yeni demo hesabı) / olumsuz / sil. Her başvuru kendi işleminde; biri hata verirse diğerleri sürer.
                $op=(string)($body->op ?? '');
                $ids=$commerce->leadIds($body->ids ?? null,$op==='approve'?25:200);
                if ($op==='delete') {
                    $n=$commerce->deleteLeads($ids,$now);
                    $center->audit($actor['account_id'],'lead.deleted',(string)$n);
                    reply(['ok'=>true,'deleted'=>$n]);
                }
                if (!in_array($op,['approve','reject'],true)) throw new RuntimeException('Toplu işlem geçersiz.',422);
                if ($op==='approve' && (($body->verified ?? false)!==true)) throw new RuntimeException('Başvuru sahiplerinin kimliğini doğruladığınızı onaylayın.',422);
                $done=[];$failed=[];
                foreach ($ids as $leadId) {
                    try {
                        $version=(string)($commerce->leadDetail($leadId)['history'][0]['id'] ?? '0');
                        $one=(object)['id'=>$leadId,'version'=>$version,'note'=>'Toplu işlem'];
                        if ($op==='approve') { $one->action='demo';$one->stage='won';$one->verified=true;$one->plan=$body->plan ?? '';$one->days=$body->days ?? null; }
                        else { $one->action='stage';$one->stage='lost';$commerce->assertOpen($leadId); }
                        $r=$approveNotify($commerce->review($one,$actor,$center,$now),$leadId);
                        $done[]=['id'=>$leadId,'mail'=>$r['mail'] ?? null,'sms'=>$r['sms'] ?? null,'link'=>$r['activation']?$origin.$r['activation']:null];
                    } catch (\Throwable $error) {
                        $failed[]=['id'=>$leadId,'error'=>$error instanceof RuntimeException?$error->getMessage():'İşlem tamamlanamadı.'];
                        if (!$error instanceof RuntimeException) error_log('VetZimo lead bulk: '.get_class($error).' '.$error->getMessage());
                    }
                }
                if ($done) $center->audit($actor['account_id'],'lead.bulk.'.$op,(string)count($done));
                reply(['ok'=>true,'done'=>$done,'failed'=>$failed]);
            }
            if ($action==='tebpos') {
                $tebSaved=(new VetNet\Cpanel\TebPos($db,(string)($config['encryptionKey'] ?? ''),$config))->saveSettings($body);
                $center->audit($actor['account_id'],'tebpos.saved',$tebSaved['enabled']?'on':'off');
                reply($tebSaved+['returnUrl'=>$origin.'/api/saas/teb/return']);
            }
            if (in_array($action,['teb-check','teb-approve','teb-refund'],true)) {
                $saas=new VetNet\Cpanel\SaasPayment($db,(string)($config['encryptionKey'] ?? ''),$config);
                if ($action==='teb-check') reply($saas->adminTebCheck($body,$now));
                $center->audit($actor['account_id'],'tebpos.'.substr($action,4),substr((string)($body->oid ?? ''),0,40));
                if ($action==='teb-approve') { $saas->adminTebApprove($body,$now); reply(['ok'=>true]); }
                reply($saas->adminTebRefund($body,$now));
            }
            if (in_array($action,['saas-orders','paytr'],true)) {
                $saas=new VetNet\Cpanel\SaasPayment($db,(string)($config['encryptionKey'] ?? ''),$config);
                if ($action==='paytr') reply($saas->saveSettings($body));
                $saas->review($body,$now);
                reply(['ok'=>true]);
            }
            if ($action==='addons') {
                $result=(new VetNet\Cpanel\AddonPackages($db))->saveCatalog($body);
                $center->audit($actor['account_id'],'addons.updated');
                reply(['packages'=>$result]);
            }
            if ($action==='addon-load') {
                // Merkez: havale / elden ödeme sonrası katalogdaki ek paketi bayiye yükler (istek kimliğiyle tek sefer).
                $partner=(string)($body->partnerId ?? ''); $count=$body->count ?? 1;
                if (!preg_match('/\A[A-Za-z0-9_-]{1,80}\z/',$partner) || !is_int($count)) throw new RuntimeException('Bayi ve paket seçin.',422);
                $note=(string)($body->note ?? ''); if (mb_strlen($note)>160) throw new RuntimeException('Not en çok 160 karakter olabilir.',422);
                $r=(new VetNet\Cpanel\AddonPackages($db))->load($partner,(string)($body->packageId ?? ''),$count,$note,(string)($body->requestId ?? ''),$now,(string)($actor['name'] ?? 'Merkez'));
                if (!$r['duplicate']) $center->audit($actor['account_id'],'addons.load',$partner);
                reply(['ok'=>true]+$r);
            }
            if ($action==='addon-credit') {
                // Yönetici: bayiye elle ek kredi tanımlama / düşme (ör. kampanya, iade).
                $kind=(string)($body->kind ?? ''); $delta=$body->delta ?? null; $partner=(string)($body->partnerId ?? '');
                if (!isset(VetNet\Cpanel\AddonPackages::KINDS[$kind]) || !is_int($delta) || $delta===0 || abs($delta)>10000000 || !preg_match('/\A[A-Za-z0-9_-]{1,80}\z/',$partner)) throw new RuntimeException('Bayi, tür ve adet girin.',422);
                $reason=trim((string)($body->reason ?? '')); if ($reason==='' || mb_strlen($reason)>200) throw new RuntimeException('Açıklama yazın.',422);
                (new VetNet\Cpanel\AddonPackages($db))->add($partner,$kind,$delta,'Merkez: '.$reason,'admin:'.$now.':'.bin2hex(random_bytes(3)),$now,(string)($actor['name'] ?? 'Merkez'));
                $center->audit($actor['account_id'],'addons.credit',$partner);
                reply(['ok'=>true,'balances'=>(new VetNet\Cpanel\AddonPackages($db))->balances($partner)]);
            }
            if ($action==='sms-gift') {
                $gift=$commerce->saveGiftSettings($body,(string)($actor['identifier'] ?? $actor['account_id']),$now);
                $center->audit($actor['account_id'],$gift['enabled']?'gift.enabled':'gift.disabled',$gift['kind']);
                reply(['ok'=>true,'gift'=>$gift+['stats'=>$commerce->giftStats()]]);
            }
            if ($action==='plans' && ($body->delete ?? false)===true) {
                $name=$commerce->deletePackage($body);
                $center->audit($actor['account_id'],'package.deleted',(string)$body->id);
                reply(['ok'=>true,'deleted'=>$name]);
            }
            if ($action==='plans') {
                $commerce->savePackage($body);
                $center->audit($actor['account_id'],'package.updated',$body->id);
                reply(['ok'=>true]);
            }
            if ($action==='subscription') {
                $db->beginTransaction();
                try { $commerce->assign($body, true); $db->commit(); } catch (\Throwable $e) { $db->rollBack(); throw $e; }
                $center->audit($actor['account_id'],'subscription.assigned',(string)($body->partnerId ?? ''));
                reply(['ok'=>true]);
            }
            if ($action==='subscription-upgrade') {
                $db->beginTransaction();
                try { $result=$commerce->upgradeTrial($body); $db->commit(); } catch (\Throwable $e) { $db->rollBack(); throw $e; }
                $center->audit($actor['account_id'],'subscription.upgrade_trial',(string)($body->partnerId ?? ''));
                reply(['ok'=>true]+$result);
            }
            if ($action==='subscription-upgrade-end') {
                $partnerId=is_string($body->partnerId ?? null)?$body->partnerId:'';
                $n=$commerce->endUpgrade($partnerId);
                $center->audit($actor['account_id'],'subscription.upgrade_ended',$partnerId);
                reply(['ok'=>true,'ended'=>$n]);
            }
            if ($action==='partner-reactivate') {
                // Bayi yöneticisi aktivasyonu tamamlamadıysa yeni 3 günlük bağlantı: eskiler iptal, SMS + e-posta (otomatik demo ile aynı yol).
                $reissued=$center->reissueActivation($actor,is_string($body->partnerId ?? null)?$body->partnerId:'',$now);
                $demoAuto=new VetNet\Cpanel\DemoAuto($db,(string)$config['rateSecret']);
                $person='';
                try {
                    $q=$db->prepare('SELECT l.name FROM clinic_lead_review r JOIN clinic_lead l ON l.id=r.lead_id WHERE r.trial_partner=? LIMIT 1');
                    $q->execute([$reissued['id']]);
                    $person=trim((string)($q->fetchColumn() ?: ''));
                } catch (\PDOException) {}
                $sent=$demoAuto->sendActivation($reissued,$origin,new VetNet\Cpanel\CenterContact($db,(string)($config['encryptionKey'] ?? '')),
                    new VetNet\Cpanel\PhoneGateway($db),$demoAuto->settings()['linePartner'],'reactivate:'.$reissued['id'],$now,$person ?: $reissued['name']);
                reply($sent+['phone'=>VetNet\Cpanel\DemoAuto::mask($reissued['phone']),'email'=>$reissued['email'],'url'=>$origin.$reissued['link']]);
            }
            if ($action==='permissions') {
                $center->savePermissions($actor,$body);
                reply(['ok'=>true]);
            }
            if($action==='partners') {
                // Yeni bayi: seçilirse hemen demo (deneme) dönemi başlar; böylece süre uyarısı ilk girişte görünür.
                $demoDays=filter_var($body->demoDays ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>365]]);
                if ($demoDays===false) throw new RuntimeException('Demo süresi 0–365 gün olmalıdır.',422);
                $demoPlan=is_string($body->plan ?? null)?$body->plan:'';
                if ($demoDays>0 && !isset($commerce->catalog()[$demoPlan])) throw new RuntimeException('Demo paketi seçin.',422);
                $db->beginTransaction();
                try {
                    $created=$center->create($actor,$body,$now);
                    if ($demoDays>0) {
                        $start=new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul'));
                        $commerce->assign((object)['partnerId'=>$created['id'],'plan'=>$demoPlan,'kind'=>'trial','starts_on'=>$start->format('Y-m-d'),'ends_on'=>$start->modify('+'.($demoDays-1).' days')->format('Y-m-d')]);
                    }
                    $db->commit();
                } catch (\Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
                $created['welcome']=Center::welcomeText($created['name'],$created['phone'],$origin.$created['link']);
                $created['mail']='disabled';
                try {
                    if ($notifications->settings()['smtpEnabled']) {
                        $signature=$management->mailSettings();
                        $notifications->send('smtp',$created['email'],"VetZimo'ya hoş geldiniz · hesabınızı etkinleştirin",$created['welcome']."\n\n".implode("\n",array_filter([$signature['company'],$signature['email'],$signature['phone']])));
                        $created['mail']='accepted';
                    }
                } catch (\Throwable $error) { $created['mail']='failed'; error_log('VetZimo dealer welcome mail: '.get_class($error)); }
                reply($created);
            }
            if($action==='status'){ $center->toggle($actor,$body,$now);reply(['ok'=>true]); }
        }
    }
    if (in_array($method, ['GET','POST'], true) && preg_match('~^/api/support(?:/([a-f0-9]{32})(?:/attachment/([a-f0-9]{32}))?)?$~D', $path, $route)) {
        $post = $method === 'POST';
        $owner = ((new SessionRepository($db))->resolve($_COOKIE,$now)['kind'] ?? '') === 'center';
        if ($post) $db->beginTransaction();
        $actor = $owner ? (new Center($db,$config))->requireCenter($_COOKIE,$now,$post,['support']) : $workspaces->actor($_COOKIE,$now,$post);
        $scope = $owner ? $actor['account_id'] : $actor['membership_id'];
        if (($post || isset($_SERVER['HTTP_X_VETNET_SCOPE'])) && ($_SERVER['HTTP_X_VETNET_SCOPE'] ?? '') !== $scope) {
            throw new RuntimeException('Destek oturumu değişti.',409);
        }
        $branches = [];
        if (!$owner) {
            $grant=ClinicAccess::modules($actor)->support ?? 'none';
            if (isset($actor['packageModules']) && ($post ? $grant!=='write' : !in_array($grant,['read','write'],true))) {
                throw new RuntimeException('Abonelik paketi destek erişimine izin vermiyor.',403);
            }
            $branches = $workspaces->visibleBranches($actor);
        }
        if ($post && isset($route[2])) throw new RuntimeException('Bu dosya yolu yalnızca indirme içindir.',405);
        $multipart=$post && str_starts_with(strtolower($_SERVER['CONTENT_TYPE']??''),'multipart/form-data;');
        $files=$multipart ? VetNet\Cpanel\SupportAttachments::uploaded() : [];
        $supportInput=$post ? ($multipart?(object)$_POST:input(490000)) : null;
        $native=($_GET['native']??'')==='1';
        $limit=($_GET['limit']??'')==='4'?4:($native?60:200);
        $result = (new VetNet\Cpanel\Support($db))->handle($actor,$branches,$owner,$route[1]??null,$supportInput,$limit,$files,$route[2]??null,$native);
        if ($post) $db->commit();
        if ($post && $owner && isset($route[1]) && ($supportInput->action ?? '')!=='close') {
            try {
                (new VetNet\Cpanel\ClinicContact($db,new VetNet\Cpanel\Notifications($db,$config['encryptionKey'] ?? ''),$origin))->notifyReply($route[1]);
            } catch (\Throwable $error) { error_log('VetZimo support notification: '.get_class($error)); }
        }
        reply($result);
    }
    if ($path === '/api/identity/phone/login' && $method === 'POST') {
        $body = input(4096);
        $phone = is_string($body->phone ?? null) ? $body->phone : '';
        $password = is_string($body->password ?? null) ? $body->password : '';
        $login = new DealerLogin($db, $config['rateSecret']);
        $return=VetNet\Cpanel\WebBooking::returnPath($body->returnTo??null);
        $bookingSite=null;
        if ($return!==null) {
            try {
                $bookingSite=(new VetNet\Cpanel\WebBuilder($db,$config))->publicSite(explode('/',$return)[2]);
            } catch (PDOException $error) {
                if ($error->getCode()!=='42S02') throw $error;
            }
        }
        $otp = is_string($body->otp ?? null) ? substr($body->otp,0,20) : '';
        $result = $login->signIn($phone, $password, $_SERVER['REMOTE_ADDR'] ?? '', $now,$bookingSite['partner_id']??null,
            new VetNet\Cpanel\TeamTotp($db,(string)($config['encryptionKey'] ?? '')),$otp);
        if ($result === null) throw new RuntimeException('Giriş bilgileri doğrulanamadı.', 401);
        if (!empty($result['otpRequired'])) reply(['error'=>$result['otpInvalid']?'Doğrulama kodu geçersiz veya süresi doldu.':'Doğrulama uygulamanızdaki 6 haneli kodu girin.','otpRequired'=>true],401);
        $oldToken = $_COOKIE[SessionRepository::SESSION_COOKIE] ?? '';
        $oldDevice = $_COOKIE[SessionRepository::DEVICE_COOKIE] ?? '';
        if (is_string($oldToken) && is_string($oldDevice) && $oldToken !== '' && $oldDevice !== '') {
            $login->signOut($oldToken, $oldDevice);
        }
        sessionCookie(SessionRepository::SESSION_COOKIE, $result['token'], $now + $result['age']);
        sessionCookie(SessionRepository::DEVICE_COOKIE, $result['device'], $now + $result['age']);
        $destination=$result['destination'];
        if ($destination==='/hasta-sahibi' && $bookingSite && $result['partner_id']===$bookingSite['partner_id']) {
            $destination=$return;
        }
        reply(['ok'=>true,'kind'=>'phone','destination'=>$destination]+(!empty($result['restore'])?['restore'=>$result['restore']]:[]));
    }
    // Uygulama (iOS/Android/masaüstü): çerez kaybolduysa şifre sormadan oturumu geri yükle / açık oturuma anahtar al.
    if ($path === '/api/identity/app/restore' && $method === 'POST') {
        $body = input(1024);
        $result = (new DealerLogin($db, $config['rateSecret']))->restore(is_string($body->restore ?? null) ? $body->restore : '', $_SERVER['REMOTE_ADDR'] ?? '', $now);
        if ($result === null) throw new RuntimeException('Oturum geri yüklenemedi. Lütfen yeniden giriş yapın.', 401);
        sessionCookie(SessionRepository::SESSION_COOKIE, $result['token'], $now + $result['age']);
        sessionCookie(SessionRepository::DEVICE_COOKIE, $result['device'], $now + $result['age']);
        reply(['ok'=>true,'restore'=>$result['restore'],'destination'=>$result['destination']]);
    }
    if ($path === '/api/identity/app/restore-token' && $method === 'POST') {
        $token = $_COOKIE[SessionRepository::SESSION_COOKIE] ?? ''; $device = $_COOKIE[SessionRepository::DEVICE_COOKIE] ?? '';
        if ((new SessionRepository($db))->resolve($_COOKIE, $now) === null || !is_string($token) || !is_string($device)) throw new RuntimeException('Oturum bulunamadı.', 401);
        $restore = (new DealerLogin($db, $config['rateSecret']))->issueRestore($token, $device, $now);
        if ($restore === null) throw new RuntimeException('Bu oturum için geri yükleme anahtarı verilemez.', 409);
        reply(['ok'=>true,'restore'=>$restore]);
    }
    if ($path === '/api/identity/logout' && $method === 'POST') {
        $token = $_COOKIE[SessionRepository::SESSION_COOKIE] ?? null;
        $device = $_COOKIE[SessionRepository::DEVICE_COOKIE] ?? null;
        if (is_string($token) && is_string($device)) {
            (new DealerLogin($db, $config['rateSecret']))->signOut($token, $device);
        }
        sessionCookie(SessionRepository::SESSION_COOKIE, '', $now - 3600);
        sessionCookie(SessionRepository::DEVICE_COOKIE, '', $now - 3600);
        reply(['ok'=>true]);
    }
    if ($path === '/api/identity/password/change' && $method === 'POST') {
        $body = input(4096);
        if (!is_string($body->currentPassword ?? null) || !is_string($body->password ?? null)) throw new RuntimeException('Şifre alanları geçersiz.',422);
        (new DealerLogin($db,$config['rateSecret']))->changePassword($_COOKIE,$body->currentPassword,$body->password,$_SERVER['REMOTE_ADDR'] ?? '',$now);
        sessionCookie(SessionRepository::SESSION_COOKIE,'',$now-3600);
        sessionCookie(SessionRepository::DEVICE_COOKIE,'',$now-3600);
        reply(['ok'=>true]);
    }
    if(in_array($path,['/api/identity/session','/api/identity/profile'],true)&&$method==='GET') {
        $actor=$sessions->resolve($_COOKIE,$now);
        if(($actor['kind'] ?? '')==='center') reply(['kind'=>'center','name'=>$actor['identifier'],'identifier'=>$actor['identifier'],'scopeId'=>$actor['account_id'],'members'=>[],'active'=>null,'reauthRequired'=>$now-(int)$actor['reauth_at']>VetNet\Cpanel\Center::REAUTH_WINDOW,'department'=>(int)$actor['is_owner']?'owner':(string)($actor['department'] ?? '')]);
    }
    $identity=new IdentityApi($db);
    if ($path==='/api/identity/notifications' && in_array($method,['GET','POST'],true)) {
        $actor=$identity->actor($_COOKIE,$now);
        if ($actor['role']!=='customer') throw new RuntimeException('Hasta sahibi hesabı gerekli.',403);
        if (!hash_equals($actor['membership_id'],$_SERVER['HTTP_X_VETNET_SCOPE']??'')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $state=(new VetNet\Cpanel\WorkspaceRepository($db))->ownerMembershipState('partner:'.$actor['partner_id'],(string)$actor['customer_id']);
        if (!ClinicAccess::valid($actor,$state)) throw new RuntimeException('Hasta sahibi ilişkisi doğrulanamadı.',403);
        $read=$method==='POST'?(input(4096)->id??null):null;
        if ($method==='POST'&&!is_string($read)) throw new RuntimeException('Bildirim kimliği geçersiz.',422);
        reply(['items'=>(new VetNet\Cpanel\DeliveryNotice($db))->owner($actor,$state,$read)]);
    }
    if ($path==='/api/homecare' && in_array($method,['GET','POST'],true)) {
        $actor=$identity->actor($_COOKIE,$now);
        if (!hash_equals($actor['membership_id'] ?? '',$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) {
            throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        }
        if ($actor['role']!=='customer') $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($actor);
        if ($method==='POST' && $actor['role']==='customer') {
            (new DealerLogin($db,$config['rateSecret']))->throttle('homecare:'.$actor['account_id'],$now);
        }
        requireFeature($actor,'homeCare',$method==='POST');
        $homeCare=new VetNet\Cpanel\HomeCare($db);
        $patient=$_GET['patient'] ?? '';
        $branch=$_GET['branch'] ?? '';
        try {
            if ($method==='GET' && $patient==='' && is_string($branch) && $branch!=='') reply($homeCare->queue($actor,$branch));
            if (!is_string($patient) || !preg_match('~\A[A-Za-z0-9_-]{1,80}\z~',$patient)) {
                throw new RuntimeException('Hasta bilgisi geçersiz.',422);
            }
            reply($homeCare->patient($actor,$patient,$method==='POST'?input(10000):null));
        } catch (PDOException $error) {
            if ($error->getCode()==='42S02') throw new RuntimeException('Evde bakım tabloları henüz kurulmadı.',503);
            throw $error;
        }
    }
    if (preg_match('~\A/api/clinic/devices(?:/(inbox|patient|file|upload))?(?:/([A-Za-z0-9_-]{1,80}))?\z~D',$path,$deviceRoute)) {
        // Cihaz entegrasyonu: cihaz listesi, gelen sonuçlar, eşleştirme, tetkik olarak ekleme, dosya.
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($identity->actor($_COOKIE,$now));
        if (!in_array($actor['role'],['dealer','branch','staff'],true) || !VetNet\Cpanel\ClinicAccess::allowed($actor,'labs')) throw new RuntimeException('Tetkik yetkiniz yok.',403);
        requireFeature($actor,'devices',$method==='POST');
        $hub=new VetNet\Cpanel\DeviceHub($db);
        $sub=$deviceRoute[1]??'';
        if ($method==='GET') {
            if ($sub==='inbox') reply($hub->inbox($actor,(string)($_GET['state']??'pending')));
            if ($sub==='patient') reply($hub->forPatient($actor,(string)($deviceRoute[2]??'')));
            if ($sub==='file') {
                $file=$hub->file($actor,(string)($deviceRoute[2]??''));
                header('Content-Type: '.$file['type']); header('Content-Length: '.$file['size']);
                header('Content-Disposition: inline; filename*=UTF-8\'\''.rawurlencode($file['name']));
                header('Cache-Control: private, max-age=3600'); header('X-Content-Type-Options: nosniff');
                header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
                $hub->streamFile($file['id']); exit;
            }
            reply(['devices'=>$hub->devices($actor['partner_id']),'agent'=>$hub->agentState($actor['partner_id'],$now)]+$hub->inbox($actor,'pending',1));
        }
        if (!hash_equals($actor['membership_id'],$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        if ($sub==='upload') {
            // Elle yüklenen DICOM, PDF veya görüntü 4 MB'lık parçalarla gelir (ajanla aynı depolama).
            if ((int)($_SERVER['CONTENT_LENGTH']??0)>VetNet\Cpanel\DeviceHub::CHUNK) throw new RuntimeException('Parça çok büyük.',413);
            $bytes=(string)file_get_contents('php://input',false,null,0,VetNet\Cpanel\DeviceHub::CHUNK+1);
            reply($hub->agentChunk(['partner_id'=>$actor['partner_id']],(string)($_SERVER['HTTP_X_UPLOAD_ID']??''),(int)($_SERVER['HTTP_X_CHUNK_INDEX']??-1),
                (int)($_SERVER['HTTP_X_CHUNK_TOTAL']??0),rawurldecode((string)($_SERVER['HTTP_X_FILE_NAME']??'sonuc')),(string)($_SERVER['HTTP_X_FILE_TYPE']??''),$bytes,$now));
        }
        $body=input(900000);
        $action=$body->action??'';
        if (in_array($action,['save','remove'],true) && !in_array($actor['role'],['dealer','branch'],true)) throw new RuntimeException('Cihaz ayarlarını yalnız yöneticiler değiştirebilir.',403);
        reply(match($action){
            'save'=>['devices'=>$hub->save($actor,$body,$now)],
            'remove'=>['devices'=>$hub->remove($actor,(string)($body->id??''))],
            'resolve'=>$hub->resolve($actor,$body,$now),
            'claim'=>$hub->claimMatched($actor),
            'imported'=>$hub->imported($actor,$body,$now),
            'manual'=>$hub->manualUpload($actor,$body,$now),
            default=>throw new RuntimeException('İşlem geçersiz.',422),
        });
    }
    if ($path==='/api/clinic/identity-check' && $method==='GET') {
        // Formda yazarken mükerrer denetimi: telefon / T.C. (hasta sahibi), mikroçip / pasaport (hasta); bayinin tüm şubeleri.
        header('Cache-Control: private, no-store');
        $actor=$identity->actor($_COOKIE,$now);
        if (!in_array($actor['role'],['dealer','branch','staff'],true)) throw new RuntimeException('Klinik hesabı gerekli.',403);
        $collection=(string)($_GET['c'] ?? ''); $field=(string)($_GET['f'] ?? '');
        if (!isset(VetNet\Cpanel\PatientIdentity::UNIQUE[$collection][$field])) throw new RuntimeException('Alan geçersiz.',422);
        if (!VetNet\Cpanel\ClinicAccess::allowed($actor,$collection)) throw new RuntimeException('Bu kayıtları görme yetkiniz yok.',403);
        $value=substr((string)($_GET['v'] ?? ''),0,60); $except=substr((string)($_GET['id'] ?? ''),0,80);
        $hit=(new VetNet\Cpanel\PatientIdentity($db))->lookup((string)$actor['partner_id'],$collection,$field,$value,$except);
        reply($hit===null?['taken'=>false]:['taken'=>true,'message'=>$hit['message'],'id'=>$hit['id']]);
    }
    if ($path==='/api/clinic/daily-note' && in_array($method,['GET','POST'],true)) {
        // Günlük ekip notu (gün sonu kontrol listesi): saat ve metin; düzenleme yalnız klinik yöneticisi.
        $actor=$identity->actor($_COOKIE,$now);
        if (!in_array($actor['role'],['dealer','branch','staff'],true)) throw new RuntimeException('Klinik hesabı gerekli.',403);
        $note=new VetNet\Cpanel\DailyNote($db);
        if ($method==='GET') reply($note->settings($actor['partner_id'])+['editable'=>$actor['role']==='dealer']);
        if (!hash_equals($actor['membership_id'],$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        reply($note->save($actor,input(8000),$now)+['editable'=>true]);
    }
    if ($path==='/api/clinic/alerts' && in_array($method,['GET','POST'],true)) {
        // Sağ üst bildirimler ve zil paneli: mesajlar, onaylar, sorunlu işler; tamamlananlar kişi bazında gizlenir.
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($identity->actor($_COOKIE,$now));
        if (!in_array($actor['role'],['dealer','branch','staff'],true)) throw new RuntimeException('Klinik hesabı gerekli.',403);
        $alerts=new VetNet\Cpanel\ClinicAlerts($db);
        if ($method==='GET') reply($alerts->list($actor,$now));
        if (!hash_equals($actor['membership_id'],$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $alertBody=input(20000);
        if (is_string($alertBody->call ?? null)) {
            if (!VetNet\Cpanel\ClinicAccess::allowed($actor,'patients')) throw new RuntimeException('Hasta erişiminiz yok.',403);
            (new VetNet\Cpanel\Pregnancy($db))->called($actor['partner_id'],$alertBody->call,(string)($actor['name'] ?? ''),$now);
            reply($alerts->list($actor,$now));
        }
        $alerts->ack($actor,$alertBody->keys ?? [],$now);
        reply($alerts->list($actor,$now));
    }
    if ($path==='/api/agreement' && in_array($method,['GET','POST'],true)) {
        // VetZimo Kullanım Sözleşmesi: mevcut bayiler ilk girişte imzalar; imza kayıtları bayi yöneticisine gösterilir.
        $actor=$identity->actor($_COOKIE,$now);
        if (!in_array($actor['role'],['dealer','branch','staff'],true)) throw new RuntimeException('Klinik hesabı gerekli.',403);
        $agreement=new VetNet\Cpanel\DealerAgreement($db);
        if ($method==='GET') reply(['agreement'=>$agreement->current(),'signed'=>$actor['role']==='dealer'?$agreement->signedCurrent($actor['partner_id']):$agreement->signed($actor['partner_id']),
            'renewal'=>$actor['role']==='dealer' && $agreement->renewalDue($actor['partner_id']),
            'records'=>$actor['role']==='dealer'?$agreement->records($actor['partner_id']):[]]);
        if ($actor['role']!=='dealer') throw new RuntimeException('Sözleşmeyi yalnızca bayi yöneticisi imzalayabilir.',403);
        if (!hash_equals($actor['membership_id'],$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        if ($agreement->signedCurrent($actor['partner_id'])) reply(['ok'=>true]);
        reply($agreement->sign($actor['partner_id'],$actor['account_id'],input(420000),(string)($_SERVER['REMOTE_ADDR'] ?? ''),(string)($_SERVER['HTTP_USER_AGENT'] ?? ''),$now));
    }
    if ($path === '/api/identity/phone/activation' && $method === 'GET') {
        (new DealerLogin($db,$config['rateSecret']))->throttle('activation-info:'.($_SERVER['REMOTE_ADDR'] ?? ''),$now);
        reply($identity->activationInfo(is_string($_GET['token'] ?? null)?$_GET['token']:'',$now));
    }
    if ($path === '/api/identity/phone/recover' && $method === 'POST') {
        $body=input(2048);
        $login=new DealerLogin($db,$config['rateSecret']);
        $login->throttle('recover:'.($_SERVER['REMOTE_ADDR'] ?? ''),$now);
        $login->throttle('recover-phone:'.DealerLogin::normalizePhone(is_string($body->phone ?? null)?$body->phone:''),$now);
        reply($identity->recover($body,$now,$config));
    }
    if ($path === '/api/identity/phone/redeem' && $method === 'POST') {
        (new DealerLogin($db,$config['rateSecret']))->throttle('redeem:'.($_SERVER['REMOTE_ADDR'] ?? ''),$now);
        $identity->redeem(input(420000),$now);
        reply(['ok'=>true]);
    }
    // Aile fotoğrafları (hasta sahibi ekler, klinik onaylar, izin varsa web sitesinde yayınlanır).
    if (preg_match('~^/api/family-photo/([a-f0-9]{32})$~D',$path,$famRoute) && $method==='GET') {
        $found=(new VetNet\Cpanel\FamilyPhotos($db))->image($famRoute[1],$sessions->resolve($_COOKIE,$now));
        if (!$found) reply(['error'=>'Fotoğraf bulunamadı.'],404);
        header('Content-Type: '.$found[0]);
        header('Cache-Control: '.($found[2]?'public, max-age=86400':'private, max-age=600'));
        header('X-Content-Type-Options: nosniff');
        echo $found[1]; exit;
    }
    if (preg_match('~^/api/family-photos(?:/(delete|decide))?$~D',$path,$famApi)) {
        $family=new VetNet\Cpanel\FamilyPhotos($db);
        $actor=(new IdentityApi($db))->actor($_COOKIE,$now);
        if ($method==='GET' && empty($famApi[1])) reply($family->list($actor,$_GET));
        if ($method!=='POST') reply(['error'=>'İstenen işlem bulunamadı.'],405);
        if (!hash_equals((string)$actor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $body=input(2_400_000);
        $id=is_string($body->id ?? null)?$body->id:'';
        if (($famApi[1] ?? '')==='delete') reply($family->delete($actor,$id));
        if (($famApi[1] ?? '')==='decide') reply($family->decide($actor,$id,($body->approve ?? null)===true,$now));
        (new DealerLogin($db,$config['rateSecret']))->throttle('family-photo:'.$actor['membership_id'],$now);
        reply($family->upload($actor,$body,$now));
    }
    // Ekip profilleri ve ödüller: profil, fotoğraf, web sitesi yayını (bayi yöneticisi), aylık puan ve doğum günleri.
    if (preg_match('~^/api/staff-photo/([a-f0-9]{32})$~D',$path,$spPhoto) && $method==='GET') {
        $found=(new VetNet\Cpanel\StaffProfiles($db))->image($spPhoto[1],$sessions->resolve($_COOKIE,$now));
        if (!$found) reply(['error'=>'Fotoğraf bulunamadı.'],404);
        header('Content-Type: '.$found[0]);
        header('Cache-Control: private, max-age=600');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'");
        echo $found[1]; exit;
    }
    if (preg_match('~^/api/staff-profiles(?:/(photo|remove-photo|publish|unpublish|delete|rules|cards|alias))?$~D',$path,$spApi)) {
        $staffProfiles=new VetNet\Cpanel\StaffProfiles($db);
        $actor=(new IdentityApi($db))->actor($_COOKIE,$now);
        header('Cache-Control: private, no-store');
        if ($method==='GET' && empty($spApi[1])) reply($staffProfiles->overview($actor,$now));
        if ($method==='GET' && ($spApi[1] ?? '')==='cards') reply($staffProfiles->cards($actor,$now));
        if (($spApi[1] ?? '')==='cards') reply(['error'=>'İstenen işlem bulunamadı.'],405);
        if ($method!=='POST') reply(['error'=>'İstenen işlem bulunamadı.'],405);
        if (!hash_equals((string)$actor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $spAction=$spApi[1] ?? '';
        $body=input($spAction==='photo'?4_200_000:20_000);
        if ($spAction==='photo') (new DealerLogin($db,$config['rateSecret']))->throttle('staff-photo:'.$actor['membership_id'],$now);
        if ($spAction==='photo') reply($staffProfiles->photo($actor,$body,$now));
        if ($spAction==='rules') reply($staffProfiles->saveRules($actor,$body,$now));
        if ($spAction==='alias') reply($staffProfiles->saveAlias($actor,$body,$now));
        if ($spAction!=='') reply($staffProfiles->act($actor,$spAction,$body,$now));
        reply($staffProfiles->save($actor,$body,$now));
    }
    // Sıramatik (klinik ekibi): günün sırası, bilet ver, çağır, tamamla, aktar; yöneticiler hat/oda ayarı ve ekran bağlantıları.
    if (preg_match('~^/api/queue(?:/(issue|next|call|recall|serve|done|noshow|cancel|requeue|urgent|transfer|settings|screen|screen-revoke))?$~D',$path,$wqApi)) {
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor((new IdentityApi($db))->actor($_COOKIE,$now));
        $waitQueue=new VetNet\Cpanel\WaitQueue($db);
        header('Cache-Control: private, no-store');
        if ($method==='GET' && empty($wqApi[1])) reply($waitQueue->board($actor,(string)($_GET['branch'] ?? ''),$now));
        if ($method!=='POST' || empty($wqApi[1])) reply(['error'=>'İstenen işlem bulunamadı.'],405);
        if (!hash_equals((string)$actor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        reply($waitQueue->act($actor,$wqApi[1],input(8_000),$now));
    }
    // Aşı paketleri (klinik ekibi): peşin satılan çok dozlu paketler, dozdan düşme, kalan doz, iptal/iade.
    if (preg_match('~^/api/vaccine-packs(?:/(plan|plan-toggle|sell|link-sale|use|auto|undo|extend|cancel|patient))?$~D',$path,$vpApi)) {
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor((new IdentityApi($db))->actor($_COOKIE,$now));
        $vaccinePacks=new VetNet\Cpanel\VaccinePacks($db);
        header('Cache-Control: private, no-store');
        if ($method==='GET' && empty($vpApi[1])) reply($vaccinePacks->overview($actor,$_GET,$now));
        if ($method==='GET' && ($vpApi[1] ?? '')==='patient') reply($vaccinePacks->forPatient($actor,(string)($_GET['id'] ?? ''),$now));
        if ($method!=='POST' || empty($vpApi[1]) || $vpApi[1]==='patient') reply(['error'=>'İstenen işlem bulunamadı.'],405);
        if (!hash_equals((string)$actor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        reply($vaccinePacks->act($actor,$vpApi[1],input(16_000),$now));
    }
    // Kasalar (klinik ekibi): çoklu kasa, kasalar arası aktarım, düzeltme, gün sonu sayımı ve Z raporu.
    if (preg_match('~^/api/cash-boxes(?:/(box|box-toggle|defaults|transfer|adjust|reverse|count|reopen))?$~D',$path,$cbApi)) {
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor((new IdentityApi($db))->actor($_COOKIE,$now));
        $cashBoxes=new VetNet\Cpanel\CashBoxes($db);
        header('Cache-Control: private, no-store');
        if ($method==='GET' && empty($cbApi[1])) reply($cashBoxes->overview($actor,$_GET,$now));
        if ($method!=='POST' || empty($cbApi[1])) reply(['error'=>'İstenen işlem bulunamadı.'],405);
        if (!hash_equals((string)$actor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        reply($cashBoxes->act($actor,$cbApi[1],input(8_000),$now));
    }
    // Gider defteri: personel kategorili gider girer (sunucuda tek satır eklenir); yalnız kendi son girişlerini görür.
    if (preg_match('~^/api/expense-book(?:/(entry))?$~D',$path,$ebApi)) {
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor((new IdentityApi($db))->actor($_COOKIE,$now));
        $expenseBook=new VetNet\Cpanel\ExpenseBook($db);
        header('Cache-Control: private, no-store');
        if ($method==='GET' && empty($ebApi[1])) reply($expenseBook->mine($actor,$now));
        if ($method!=='POST' || empty($ebApi[1])) reply(['error'=>'İstenen işlem bulunamadı.'],405);
        if (!hash_equals((string)$actor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        reply($expenseBook->entry($actor,(object)input(8_000),$now));
    }
    // Vade defteri: ödenecek tedarikçi faturaları ve alacaklar (senet, çek, ileri tarihli ödeme); ödeme/tahsilat kasaya tek işlemde yazılır.
    if (preg_match('~^/api/due-book(?:/(payable|receivable|pay|collect|status|update))?$~D',$path,$dbApi)) {
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor((new IdentityApi($db))->actor($_COOKIE,$now));
        $dueBook=new VetNet\Cpanel\DueBook($db);
        header('Cache-Control: private, no-store');
        if ($method==='GET' && empty($dbApi[1])) reply($dueBook->overview($actor,$_GET,$now));
        if ($method!=='POST' || empty($dbApi[1])) reply(['error'=>'İstenen işlem bulunamadı.'],405);
        if (!hash_equals((string)$actor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        reply($dueBook->act($actor,$dbApi[1],(object)input(16_000),$now));
    }
    // İnsan kaynakları: izin talebi/onayı, vardiya planı, mesai giriş-çıkış (izinler clinic_staff_plan ile ortak).
    if (preg_match('~^/api/hr(?:/(leave|decide|cancel|shift|shift-week|copy-week|template|template-delete|profile|clock-in|clock-out|clock-edit|clock-delete))?$~D',$path,$hrApi)) {
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor((new IdentityApi($db))->actor($_COOKIE,$now));
        $staffHr=new VetNet\Cpanel\StaffHr($db);
        header('Cache-Control: private, no-store');
        if ($method==='GET' && empty($hrApi[1])) reply($staffHr->overview($actor,$_GET,$now));
        if ($method!=='POST' || empty($hrApi[1])) reply(['error'=>'İstenen işlem bulunamadı.'],405);
        if (!hash_equals((string)$actor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        reply($staffHr->act($actor,$hrApi[1],input(4_000),$now));
    }
    // Patron ekranı: klinik/şube yöneticisinin günlük özeti (okuma önbellekli) ve ay hedefi.
    if (preg_match('~^/api/boss(?:/(target))?$~D',$path,$bossApi)) {
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor((new IdentityApi($db))->actor($_COOKIE,$now));
        $boss=new VetNet\Cpanel\BossBoard($db);
        header('Cache-Control: private, no-store');
        if ($method==='GET' && empty($bossApi[1])) reply($boss->overview($actor,$_GET,$now));
        if ($method!=='POST' || empty($bossApi[1])) reply(['error'=>'İstenen işlem bulunamadı.'],405);
        if (!hash_equals((string)$actor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        reply($boss->act($actor,$bossApi[1],input(2_000),$now));
    }
    // İYS ticari ileti onayları: imzalı formlardan otomatik bildirim, elle kayıt, ret takibi, bağlantı ayarları (yalnız bayi yöneticisi).
    if (preg_match('~^/api/iys(?:/(settings|test|add|retry|cancel|sync|query))?$~D',$path,$iysApi)) {
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor((new IdentityApi($db))->actor($_COOKIE,$now));
        $iys=new VetNet\Cpanel\IysConsent($db,(string)($config['encryptionKey'] ?? ''));
        header('Cache-Control: private, no-store');
        if ($method==='GET' && empty($iysApi[1])) reply($iys->overview($actor,$_GET,$now));
        if ($method!=='POST' || empty($iysApi[1])) reply(['error'=>'İstenen işlem bulunamadı.'],405);
        if (!hash_equals((string)$actor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        reply($iys->act($actor,$iysApi[1],input(4_000),$now));
    }
    // Açık API yönetimi (bayi yöneticisi): anahtar oluştur/iptal, webhook ekle/durdur/sil/test, kullanım kaydı.
    if (preg_match('~^/api/open-api(?:/(key|revoke|hook|hook-delete|hook-pause|hook-resume|hook-test))?$~D',$path,$oaApi)) {
        $actor=(new IdentityApi($db))->actor($_COOKIE,$now);
        $openApi=new VetNet\Cpanel\OpenApi($db,(string)($config['encryptionKey'] ?? ''));
        header('Cache-Control: private, no-store');
        if ($method==='GET' && empty($oaApi[1])) reply($openApi->overview($actor,$now));
        if ($method!=='POST' || empty($oaApi[1])) reply(['error'=>'İstenen işlem bulunamadı.'],405);
        if (!hash_equals((string)$actor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $body=input(8_000);
        $oaAction=$oaApi[1];
        if ($oaAction==='key' || $oaAction==='hook') (new DealerLogin($db,$config['rateSecret']))->throttle('open-api:'.$actor['membership_id'],$now);
        if ($oaAction==='key') reply($openApi->createKey($actor,$_COOKIE,$body,(string)($_SERVER['REMOTE_ADDR'] ?? ''),$now));
        if ($oaAction==='revoke') reply($openApi->revokeKey($actor,$body,$now));
        if ($oaAction==='hook') reply($openApi->createHook($actor,$_COOKIE,$body,$now));
        reply($openApi->hookAction($actor,substr($oaAction,5),$body,$now));
    }
    // Hayvan ilanları (sahiplendirme, kayıp, bulundu, çiftleştirme): klinik ekibi + hasta sahipleri; bayi içinde ortak pano.
    if (preg_match('~^/api/pet-listing-photo/([a-f0-9]{32})$~D',$path,$plPhoto) && $method==='GET') {
        $found=(new VetNet\Cpanel\PetListings($db,$config))->photo($plPhoto[1],$sessions->resolve($_COOKIE,$now),$now);
        if (!$found) reply(['error'=>'Fotoğraf bulunamadı.'],404);
        header('Content-Type: image/jpeg');
        header('Cache-Control: '.($found[1]?'public, max-age=3600':'private, max-age=600'));
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'");
        echo $found[0]; exit;
    }
    if (preg_match('~^/api/pet-listings(?:/(close|renew|hide|unhide|delete))?$~D',$path,$plApi)) {
        $listings=new VetNet\Cpanel\PetListings($db,$config);
        $actor=(new IdentityApi($db))->actor($_COOKIE,$now);
        if (in_array($actor['role'] ?? '',['dealer','branch','staff'],true)) $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($actor);
        header('Cache-Control: private, no-store');
        if ($method==='GET' && empty($plApi[1])) {
            if (random_int(1,300)===1) $listings->maintain($now);
            reply($listings->list($actor,$_GET,$now));
        }
        if ($method!=='POST') reply(['error'=>'İstenen işlem bulunamadı.'],405);
        if (!hash_equals((string)$actor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $body=input(9_000_000);
        if (!empty($plApi[1])) reply($listings->act($actor,$plApi[1],is_string($body->id ?? null)?$body->id:'',$now));
        reply($listings->save($actor,$body,$now));
    }
    // Şifremi unuttum istekleri: durum (SMS sırada/gönderildi/iletilemedi/şifre yenilendi) ve ekibin tek dokunuşla gönderimi.
    if (preg_match('~^/api/password-resets(?:/(send))?$~D',$path,$resetApi)) {
        $resets=new VetNet\Cpanel\PasswordResets($db);
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor((new IdentityApi($db))->actor($_COOKIE,$now));
        header('Cache-Control: private, no-store');
        if ($method==='GET' && empty($resetApi[1])) reply(['items'=>$resets->list($actor,$_GET,$now)]);
        if ($method!=='POST' || empty($resetApi[1])) reply(['error'=>'İstenen işlem bulunamadı.'],405);
        if (!hash_equals((string)$actor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $body=input(2048);
        (new DealerLogin($db,$config['rateSecret']))->throttle('password-reset-send:'.$actor['membership_id'],$now);
        reply($resets->send($actor,is_string($body->id ?? null)?$body->id:'',is_string($body->channel ?? null)?$body->channel:'',(string)$origin,$now));
    }
    if (preg_match('~^/api/customers/([A-Za-z0-9_-]{1,80})$~D',$path,$customerRoute) && in_array($method,['GET','POST'],true)) {
        $identity=new IdentityApi($db);
        $actor=$identity->actor($_COOKIE,$now);
        if ($method==='POST' && !hash_equals($actor['membership_id'] ?? '',$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) {
            throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        }
        if (in_array($actor['role'],['dealer','branch','staff'],true)) {
            $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($actor);
            if (isset($actor['packageModules']) && !ClinicAccess::allowed($actor,'clients',$method==='POST')) {
                throw new RuntimeException('Abonelik paketi bu işleme izin vermiyor.',403);
            }
        }
        reply($identity->customerPassword($actor,$customerRoute[1],$method==='POST'?input(4096):null,$now,$config));
    }
    if (preg_match('~^/api/lab-files/([A-Za-z0-9_-]{1,80})$~D',$path,$labRoute) && in_array($method,['GET','POST'],true)) {
        $actor=$identity->actor($_COOKIE,$now);
        if ($method==='POST' && !hash_equals($actor['membership_id'] ?? '',$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) {
            throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        }
        if (in_array($actor['role'],['dealer','branch','staff'],true)) {
            $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($actor);
            if (isset($actor['packageModules']) && !ClinicAccess::allowed($actor,'labs',$method==='POST')) {
                throw new RuntimeException('Abonelik paketi bu işleme izin vermiyor.',403);
            }
        }
        reply($identity->labPhoto($actor,$labRoute[1],$method==='POST'?input(490000):null));
    }
    if (preg_match('~^/api/exam-photos/([A-Za-z0-9_-]{1,80})$~D',$path,$examRoute)&&in_array($method,['GET','POST'],true)) {
        $actor=$identity->actor($_COOKIE,$now);
        if (!$actor || ($method==='POST'&&!hash_equals($actor['membership_id']??'',$_SERVER['HTTP_X_VETNET_SCOPE']??''))) {
            throw new RuntimeException('Çalışma alanı oturumu değişti.',403);
        }
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($actor);
        reply($identity->examPhotos($actor,$examRoute[1],$method==='POST'?input(2800000):null));
    }
    if ($path==='/api/bridge/agent/device-file' && $method==='POST') {
        // Cihaz dosyası (DICOM, PDF, görüntü) ajanından 4 MB'lık parçalar halinde gelir.
        $auth=(string)($_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'');
        if ($auth==='' && is_string($_SERVER['HTTP_X_BRIDGE_TOKEN']??null)) $auth='Bearer '.$_SERVER['HTTP_X_BRIDGE_TOKEN'];
        $agent=(new VetNet\Cpanel\MinistryBridge($db))->agentAuth($auth);
        if ((int)($_SERVER['CONTENT_LENGTH']??0)>VetNet\Cpanel\DeviceHub::CHUNK) throw new RuntimeException('Parça çok büyük.',413);
        $bytes=(string)file_get_contents('php://input',false,null,0,VetNet\Cpanel\DeviceHub::CHUNK+1);
        reply((new VetNet\Cpanel\DeviceHub($db))->agentChunk($agent,(string)($_SERVER['HTTP_X_UPLOAD_ID']??''),(int)($_SERVER['HTTP_X_CHUNK_INDEX']??-1),
            (int)($_SERVER['HTTP_X_CHUNK_TOTAL']??0),rawurldecode((string)($_SERVER['HTTP_X_FILE_NAME']??'sonuc')),(string)($_SERVER['HTTP_X_FILE_TYPE']??''),$bytes,$now));
    }
    if (str_starts_with($path,'/api/bridge/agent/') && $method==='POST') {
        // Bakanlık köprüsü ajanı: çerez değil, eşleştirmede verilen anahtarla (Bearer) konuşur.
        $bridge=new VetNet\Cpanel\MinistryBridge($db);
        $op=substr($path,strlen('/api/bridge/agent/'));
        $body=input(420000);
        try {
            if ($op==='pair') {
                (new DealerLogin($db,$config['rateSecret']))->throttle('bridge-pair:'.($_SERVER['REMOTE_ADDR']??''),$now);
                reply($bridge->agentPair((string)($body->code??''),(string)($body->name??''),(string)($body->version??''),$now));
            }
            // Bazı paylaşımlı sunucular Authorization başlığını PHP'ye iletmez; ajan aynı anahtarı X-Bridge-Token ile de yollar.
            $auth=(string)($_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'');
            if ($auth==='' && is_string($_SERVER['HTTP_X_BRIDGE_TOKEN']??null)) $auth='Bearer '.$_SERVER['HTTP_X_BRIDGE_TOKEN'];
            $agent=$bridge->agentAuth($auth);
            reply(match($op){
                'heartbeat'=>$bridge->heartbeat($agent,$body,$now),
                'claim'=>$bridge->claim($agent,$now,is_array($body->portals??null)?array_values(array_filter($body->portals,static fn($p)=>in_array($p,['ministry','gib','efatura','esmm'],true))):null),
                'progress'=>$bridge->progress($agent,$body,$now),
                'result'=>$bridge->result($agent,$body,$now),
                'recipe'=>$bridge->saveRecipe($agent,$body,$now),
                'recipes'=>$bridge->recipes($agent),
                // Aynı ajan, klinik izin verdiyse WhatsApp Web üzerinden kliniğin kendi numarasıyla mesaj gönderir.
                'devices'=>(new VetNet\Cpanel\DeviceHub($db))->agentDevices($agent,$now),
                'device-result'=>(new VetNet\Cpanel\DeviceHub($db))->agentResult($agent,$body,$now),
                'device-error'=>(new VetNet\Cpanel\DeviceHub($db))->agentError($agent,$body),
                'wa-sync'=>(new VetNet\Cpanel\PhoneGateway($db))->waSync($agent,$body,$now,new VetNet\Cpanel\OmniInbox($db,(string)($config['encryptionKey'] ?? ''),$origin)),
                default=>throw new RuntimeException('İşlem bulunamadı.',404),
            });
        } catch (PDOException $error) {
            if ($error->getCode()==='42S02') throw new RuntimeException('Köprü tabloları henüz kurulmadı; güncellemeyi tamamlayın.',503);
            throw $error;
        }
    }
    if (str_starts_with($path,'/api/phone/agent/') && $method==='POST') {
        // Android telefon ajanı (Termux): kliniğin kendi SIM kartından SMS gönderir, gelen SMS'leri iletir.
        $gateway=new VetNet\Cpanel\PhoneGateway($db);
        $op=substr($path,strlen('/api/phone/agent/'));
        $body=input(400000);
        try {
            if ($op==='pair') {
                (new DealerLogin($db,$config['rateSecret']))->throttle('phone-pair:'.($_SERVER['REMOTE_ADDR']??''),$now);
                reply($gateway->agentPair($body->code??null,$body->name??null,$body->version??null,$body->info??null,$now,$body->replaces??null));
            }
            $auth=(string)($_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'');
            if ($auth==='' && is_string($_SERVER['HTTP_X_PHONE_TOKEN']??null)) $auth='Bearer '.$_SERVER['HTTP_X_PHONE_TOKEN'];
            $device=$gateway->agentAuth($auth);
            $agentFile=dirname(__DIR__).'/phone-agent/vetzimo-telefon.py';
            if ($op==='sync') {
                // Telefon uygulaması kendini günceller: sunucudaki sürüm daha yeniyse "script" ile yeni dosyayı alır.
                preg_match('/^VERSION = "([0-9.]+)"/m',(string)@file_get_contents($agentFile),$agentVersion);
                // KVKK onay kampanyası: günlük payı kuyruğa ekler (5 dakikada bir; mesajlar cihazın aralığıyla tek tek gider).
                try { (new VetNet\Cpanel\PermitCampaign($db,$origin))->tick($device['partner_id'],$now); } catch (\Throwable) {}
                reply($gateway->sync($device,$body,$now,new VetNet\Cpanel\OmniInbox($db,(string)($config['encryptionKey'] ?? ''),$origin))+['agentVersion'=>$agentVersion[1] ?? '']);
            }
            if ($op==='script') reply(['script'=>str_replace('__VETZIMO_SERVER__',$origin,(string)file_get_contents($agentFile))]);
            throw new RuntimeException('İşlem bulunamadı.',404);
        } catch (PDOException $error) {
            if ($error->getCode()==='42S02') throw new RuntimeException('Telefon bağlantısı tabloları henüz kurulmadı; güncellemeyi tamamlayın.',503);
            throw $error;
        }
    }
    if (preg_match('~\A/k/([A-Za-z0-9]{10})\z~',$path,$shortMatch) && $method==='GET') {
        // SMS kısa bağlantısı (SmsCompliance::shortLinks: demo aktivasyonu, şifre, ödeme vb.) onam bağlantısıyla aynı /k/ yolunu
        // paylaşır. Önce kısa bağlantı tablosuna bakılır; yalnız kayıtlı kendi bağlantımıza yönlenir. Bulunamazsa aşağıdaki
        // onam formu bağlantısı denenir (o da yoksa "Bağlantı geçersiz" sayfası; tahmin denemeleri IP başına sınırlıdır).
        $target=VetNet\Cpanel\SmsCompliance::resolveLink($db,$shortMatch[1],$now);
        $own=$target!==null?parse_url($target,PHP_URL_HOST):null;
        if ($target!==null && is_string($own) && (in_array(strtolower($own),array_filter([strtolower((string)parse_url($origin,PHP_URL_HOST)),strtolower((string)($_SERVER['HTTP_HOST']??''))]),true) || preg_match('~(^|\.)vetzimo\.com\z~i',$own))) {
            header('Cache-Control: no-store');
            header('Referrer-Policy: no-referrer');
            header('X-Robots-Tag: noindex');
            header('Location: '.$target,true,302);
            exit;
        }
    }
    if (preg_match('~\A/k/([A-Za-z0-9]{10})\z~',$path,$consentMatch) && in_array($method,['GET','POST'],true)) {
        // Onam formunun hesapsız imza bağlantısı (SMS / WhatsApp / e-posta ile gönderilir; imzadan sonra geçersizleşir).
        $consentLinks=new VetNet\Cpanel\ClinicConsent($db,$origin);
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        if ($method==='POST') {
            (new DealerLogin($db,$config['rateSecret']))->throttle('consent-link:'.($_SERVER['REMOTE_ADDR']??''),$now);
            reply($consentLinks->decideLink($consentMatch[1],input(500000),$now,$_SERVER));
        }
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
        header('Content-Type: text/html; charset=utf-8');
        try {
            echo VetNet\Cpanel\UiLocale::page(VetNet\Cpanel\ClinicConsent::linkPage($consentLinks->openLink($consentMatch[1],$now)),$config);
        } catch (RuntimeException $error) {
            (new DealerLogin($db,$config['rateSecret']))->throttle('consent-miss:'.($_SERVER['REMOTE_ADDR']??''),$now);
            http_response_code($error->getCode()===410?410:404);
            echo '<!doctype html><html lang="tr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Onam formu</title><link rel="stylesheet" href="/permit-sign.css?v=6"><main class="pm"><section class="pm-card"><h1>'.($error->getCode()===410?'Form kapandı':'Bağlantı geçersiz').'</h1><p>'.htmlspecialchars($error->getMessage(),ENT_QUOTES,'UTF-8').'</p></section></main></html>';
        }
        exit;
    }
    if (preg_match('~\A/(?:onay/([A-Za-z0-9_-]{32})|o/([A-Za-z0-9]{10}))\z~',$path,$permitMatch) && in_array($method,['GET','POST'],true)) {
        $permitMatch[1]=($permitMatch[1] ?? '')!=='' ? $permitMatch[1] : $permitMatch[2];
        // Hayvan sahibinin tek kullanımlık onay bağlantısı (giriş gerekmez; bağlantı imzadan sonra geçersizleşir).
        $permits=new VetNet\Cpanel\ClientPermit($db,$origin);
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        if ($method==='POST') {
            (new DealerLogin($db,$config['rateSecret']))->throttle('permit:'.($_SERVER['REMOTE_ADDR']??''),$now);
            reply($permits->decide($permitMatch[1],input(500000),$now,$_SERVER));
        }
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
        header('Content-Type: text/html; charset=utf-8');
        try {
            $open=$permits->open($permitMatch[1],$now);
            echo VetNet\Cpanel\UiLocale::page(VetNet\Cpanel\ClientPermit::html($open['doc'],$open['hash'],'sign'),$config);
        } catch (RuntimeException $error) {
            // Kısa bağlantılar tahminle denenmesin: geçersiz denemeler IP başına sınırlanır.
            (new DealerLogin($db,$config['rateSecret']))->throttle('permit-miss:'.($_SERVER['REMOTE_ADDR']??''),$now);
            http_response_code($error->getCode()===410?410:404);
            echo '<!doctype html><html lang="tr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Onay formu</title><link rel="stylesheet" href="/permit-sign.css?v=6"><main class="pm"><section class="pm-card"><h1>'.($error->getCode()===410?'Form kapandı':'Bağlantı geçersiz').'</h1><p>'.htmlspecialchars($error->getMessage(),ENT_QUOTES,'UTF-8').'</p></section></main></html>';
        }
        exit;
    }
    if ($path==='/api/permit-setup' && $method==='POST') {
        // Hoş geldin akışı: KVKK onayından sonra aynı sayfada hasta sahibinin şifresini oluşturması.
        header('Cache-Control: no-store');
        (new DealerLogin($db,$config['rateSecret']))->throttle('permit-setup:'.($_SERVER['REMOTE_ADDR']??''),$now);
        reply((new VetNet\Cpanel\ClientPermit($db,$origin))->setupPassword(input(4096),$now));
    }
    if (preg_match('~\A/api/permit/belge/([a-f0-9]{32})\z~',$path,$docMatch) && $method==='GET') {
        // Klinik: imzalı onay formunun kayıt görünümü (yazdırılabilir delil).
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($identity->actor($_COOKIE,$now));
        $record=(new VetNet\Cpanel\ClientPermit($db,$origin))->signedDocument($actor,$docMatch[1]);
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'self'");
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo VetNet\Cpanel\ClientPermit::html($record['doc'],$record['hash'],'record',$record);
        exit;
    }
    if ($path==='/api/permit-campaign' && in_array($method,['GET','POST'],true)) {
        // Toplu SMS: KVKK ve iletişim onayı olmayan hasta sahiplerine günlük sınırlı, şablonlu onay bağlantısı.
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($identity->actor($_COOKIE,$now));
        requireFeature($actor,'permits',$method==='POST');
        $campaign=new VetNet\Cpanel\PermitCampaign($db,$origin);
        if ($method==='GET') reply($campaign->get($actor,$now));
        if (!hash_equals($actor['membership_id'] ?? '',$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        reply($campaign->handle($actor,input(8000),$now));
    }
    if ($path==='/api/permit' && in_array($method,['GET','POST'],true)) {
        // Klinik: müşteri KVKK ve iletişim izni onay formları.
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($identity->actor($_COOKIE,$now));
        requireFeature($actor,'permits',$method==='POST');
        $permits=new VetNet\Cpanel\ClientPermit($db,$origin);
        try {
            if ($method==='GET') {
                if (is_string($_GET['client']??null)) reply($permits->forClient($actor,$_GET['client'],$now));
                if (isset($_GET['notice'])) reply($permits->notice($actor['partner_id']));
                reply($permits->list($actor,is_string($_GET['status']??null)?$_GET['status']:'',$now));
            }
            if (!hash_equals($actor['membership_id'] ?? '',$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
            reply($permits->act($actor,input(80000),$now));
        } catch (PDOException $error) {
            if ($error->getCode()==='42S02') throw new RuntimeException('Onay formu tabloları henüz kurulmadı; güncellemeyi tamamlayın.',503);
            throw $error;
        }
    }
    if ($path==='/api/credit-alert' && $method==='GET') {
        // Klinik ana sayfası: SMS / WhatsApp hakkı azaldı ya da bitti uyarısı (yalnız okuma, hafif).
        $actor=$identity->actor($_COOKIE,$now);
        if (!$actor || empty($actor['partner_id'])) throw new RuntimeException('Oturum gerekli.',401);
        try { reply((new VetNet\Cpanel\PhoneGateway($db))->creditAlert($actor,$now)); }
        catch (PDOException $error) { if ($error->getCode()==='42S02') reply(['items'=>[]]); throw $error; }
    }
    if ($path==='/api/phone' && in_array($method,['GET','POST'],true)) {
        // Klinik: Telefon Bağlantısı durumu, ayarlar, cihaz eşleştirme, gönderim kuyruğu.
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($identity->actor($_COOKIE,$now));
        requireFeature($actor,'phoneGateway',$method==='POST');
        $gateway=new VetNet\Cpanel\PhoneGateway($db);
        try {
            if ($method==='GET') {
                VetNet\Cpanel\SmsPump::schedule($db,(string)$actor['partner_id'],$config,$origin);
                reply($gateway->status($actor,$now)+['server'=>$origin,'autoRun'=>VetNet\Cpanel\SmsPump::lastRun($db,(string)$actor['partner_id']),'reminderScan'=>VetNet\Cpanel\AppointmentReminders::lastScan($db,(string)$actor['partner_id'])]);
            }
            if (!hash_equals($actor['membership_id'] ?? '',$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
            $phoneBody=input(20000);
            if (($phoneBody->action ?? '')==='pair' && !(new VetNet\Cpanel\AppDownloads($db,dirname(__DIR__),(string)$config['rateSecret']))->paid((string)$actor['partner_id'])) throw new RuntimeException('Ücretli versiyona entegre edilmiştir.',403);
            reply($gateway->act($actor,$phoneBody,$now)+['server'=>$origin]);
        } catch (PDOException $error) {
            if ($error->getCode()==='42S02') throw new RuntimeException('Telefon bağlantısı tabloları henüz kurulmadı; güncellemeyi tamamlayın.',503);
            throw $error;
        }
    }
    if (in_array($path,['/telefon-ajani.sh','/telefon-ajani.py'],true) && $method==='GET') {
        // Android (Termux) telefon ajanı: yalnız ücretli bayinin klinik panelinde ürettiği geçerli eşleştirme koduyla indirilir.
        (new DealerLogin($db,$config['rateSecret']))->throttle('phone-agent:'.($_SERVER['REMOTE_ADDR'] ?? ''),$now);
        if (!(new VetNet\Cpanel\PhoneGateway($db))->pendingCode($_GET['kod'] ?? null,$now)) throw new RuntimeException('Geçerli bir eşleştirme kodu gerekli. Kodu klinik panelinde Telefon Bağlantısı bölümünden alın.',403);
        $file=dirname(__DIR__).'/phone-agent/'.($path==='/telefon-ajani.sh'?'kur.sh':'vetzimo-telefon.py');
        if (!is_file($file)) throw new RuntimeException('Dosya bulunamadı.',404);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-cache');
        header('X-Content-Type-Options: nosniff');
        echo str_replace('__VETZIMO_SERVER__',$origin,(string)file_get_contents($file));
        exit;
    }
    if ($path==='/bakanlik-koprusu-ajani.zip' && $method==='GET') {
        // Eski adres: klinik ajanı artık indirme merkezinden (yalnız ücretli bayi, sayılarak) verilir.
        header('Location: /download/agent?src=panel',true,302);
        exit;
    }
    if ($path==='/api/bridge' && in_array($method,['GET','POST'],true)) {
        // Klinik: köprü durumu, ajan eşleştirme, Bakanlığa gönderim kuyruğu ve kararlar.
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($identity->actor($_COOKIE,$now));
        if (!VetNet\Cpanel\ClinicAccess::feature($actor,'bridge') && !VetNet\Cpanel\ClinicAccess::feature($actor,'edocs')) requireFeature($actor,'bridge');
        $bridge=new VetNet\Cpanel\MinistryBridge($db);
        try {
            if ($method==='GET') reply($bridge->status($actor,$now));
            if (!hash_equals($actor['membership_id'] ?? '',$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
            $body=input(20000);
            $op=$body->action ?? '';
            if ($op==='pair' && !(new VetNet\Cpanel\AppDownloads($db,dirname(__DIR__),(string)$config['rateSecret']))->paid((string)$actor['partner_id'])) throw new RuntimeException('Ücretli versiyona entegre edilmiştir.',403);
            reply(match($op){
                'pair'=>$bridge->pair($actor,$now),
                'revoke'=>$bridge->revoke($actor,$now),
                'check-session','login'=>$bridge->command($actor,is_string($body->portal??null)&&in_array($body->portal,['gib','efatura','esmm'],true)&&$op==='login'?'login:'.$body->portal:$op),
                'enqueue'=>(function() use ($actor,$body,$now,$bridge){requireFeature($actor,in_array($body->kind ?? '',['earsiv','efatura','esmm'],true)?'edocs':'bridge',true);return $bridge->enqueue($actor,$body,$now);})(),
                'cancel','link','resend'=>$bridge->resolve($actor,$body,$now),
                default=>throw new RuntimeException('İşlem geçersiz.',422),
            });
        } catch (PDOException $error) {
            if ($error->getCode()==='42S02') throw new RuntimeException('Köprü tabloları henüz kurulmadı; güncellemeyi tamamlayın.',503);
            throw $error;
        }
    }
    if ($path==='/api/inbox' && in_array($method,['GET','POST'],true)) {
        // Klinik: çok kanallı gelen kutusu (WhatsApp, Facebook, Instagram, Telegram, SMS, e-posta, web formu).
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($identity->actor($_COOKIE,$now));
        requireFeature($actor,'inbox',$method==='POST');
        $inbox=new VetNet\Cpanel\OmniInbox($db,(string)($config['encryptionKey'] ?? ''),$origin,$config['inboxEndpoints'] ?? []);
        try {
            if ($method==='GET') {
                $op=$_GET['op'] ?? 'list';
                $str=static fn(string $k)=>is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
                reply(match($op){
                    'list'=>$inbox->list($actor,['box'=>$str('box'),'channel'=>$str('channel'),'q'=>$str('q'),'before'=>(int)$str('before')],$now),
                    'thread'=>$inbox->thread($actor,(int)$str('id'),$now),
                    'cursor'=>['cursor'=>$inbox->cursor($actor)],
                    'channels'=>$inbox->channels($actor),
                    // Genel bakış kartı ve menü rozeti: okunmamış sayısı, kanal başına açık konuşma ve son 4 konuşma
                    'summary'=>(static function() use($inbox,$actor,$now){$l=$inbox->list($actor,['box'=>'open'],$now);return ['boxes'=>$l['boxes'],'channels'=>$l['channels'],'items'=>array_slice($l['items'],0,4)];})(),
                    'team'=>$inbox->team($actor)+['me'=>(string)($actor['membership_id'] ?? ''),'settings'=>$inbox->settings($actor['partner_id'])]+$inbox->quick($actor),
                    default=>throw new RuntimeException('İşlem geçersiz.',422),
                });
            }
            if (!hash_equals($actor['membership_id'] ?? '',$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
            $body=input(40000);
            $op=$body->action ?? '';
            reply(match($op){
                'channel-save'=>$inbox->saveChannel($actor,$body,$now),
                'channel-delete'=>$inbox->deleteChannel($actor,$body),
                'channel-test'=>$inbox->testChannel($actor,$body),
                default=>$inbox->act($actor,$body,$now),
            });
        } catch (PDOException $error) {
            if ($error->getCode()==='42S02') throw new RuntimeException('Gelen kutusu tabloları henüz kurulmadı; güncellemeyi tamamlayın.',503);
            throw $error;
        }
    }
    if ($path==='/api/team-2fa' && in_array($method,['GET','POST'],true)) {
        // Ekip hesabı iki adımlı doğrulama: durum, kurulum başlat, kodla onayla, kapat.
        $actor=$identity->actor($_COOKIE,$now);
        $totp=new VetNet\Cpanel\TeamTotp($db,(string)($config['encryptionKey'] ?? ''));
        try {
            if ($method==='GET') reply($totp->status($actor));
            if (!hash_equals($actor['membership_id'] ?? '',$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
            (new DealerLogin($db,$config['rateSecret']))->throttle('team2fa:'.$actor['account_id'],$now);
            $body=input(4096);
            $op=$body->action ?? '';
            $code=is_string($body->code ?? null)?$body->code:'';
            if ($op==='start') reply($totp->start($actor,'VetZimo'));
            if ($op==='confirm') reply($totp->confirm($actor,$code,$now));
            if ($op==='disable') reply($totp->disable($actor,is_string($body->password ?? null)?$body->password:'',$code,$now));
            throw new RuntimeException('İşlem geçersiz.',422);
        } catch (PDOException $error) {
            if ($error->getCode()==='42S02') throw new RuntimeException('İki adımlı doğrulama tablosu henüz kurulmadı; güncellemeyi tamamlayın.',503);
            throw $error;
        }
    }
    if ($path==='/api/web-inbox' && in_array($method,['GET','POST'],true)) {
        // Web sitesi iletişim mesajları: liste, işlendi işareti, müşteri kartı bağlantısı.
        $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($identity->actor($_COOKIE,$now));
        requireFeature($actor,'webSite');
        $inbox=new VetNet\Cpanel\WebInbox($db);
        try {
            if ($method==='GET') reply($inbox->list($actor,is_string($_GET['durum']??null)?$_GET['durum']:'open'));
            if (!hash_equals($actor['membership_id'] ?? '',$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
            reply($inbox->update($actor,input(2048),$now));
        } catch (PDOException $error) {
            if (in_array($error->getCode(),['42S02','42S22'],true)) reply(['items'=>[],'open'=>0,'unavailable'=>true]);
            throw $error;
        }
    }
    if ($path==='/api/emergency-card' && in_array($method,['GET','POST'],true)) {
        // Hasta sahibi: kendi (veya bakım verdiği) hastasının acil QR kartını görür, oluşturur veya iptal eder.
        header('Cache-Control: private, no-store');
        $actor=$identity->actor($_COOKIE,$now);
        if (($actor['role'] ?? '')!=='customer') throw new RuntimeException('Hasta sahibi hesabı gerekli.',403);
        if ($method==='POST' && !hash_equals($actor['membership_id'] ?? '',$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $package=(new VetNet\Cpanel\Commerce($db))->packageActor($actor)['packageFeatures'] ?? [];
        if (($package['emergencyCard'] ?? true)===false) throw new RuntimeException('Acil kartı bu klinikte kapalı.',403);
        $body=$method==='POST'?input(2048):null;
        $state=(new VetNet\Cpanel\WorkspaceRepository($db))->load('partner:'.$actor['partner_id'])['state'];
        reply((new VetNet\Cpanel\EmergencyCard($db))->act($state,$actor,(string)($body->patient ?? ($_GET['patient'] ?? '')),$body,$now,(string)$origin));
    }
    if ($path==='/api/care-coach' && in_array($method,['GET','POST'],true)) {
        // Bakım koçu: hasta sahibi kronik takip planlarını görür ve günlük değer girer (sınır dışı değer kliniğe uyarı olur).
        header('Cache-Control: private, no-store');
        $actor=$identity->actor($_COOKIE,$now);
        if ($method==='POST') {
            if (!hash_equals($actor['membership_id'] ?? '',$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
            (new DealerLogin($db,$config['rateSecret']))->throttle('care-coach:'.$actor['account_id'],$now);
        }
        $package=(new VetNet\Cpanel\Commerce($db))->packageActor($actor)['packageFeatures'] ?? [];
        if (($package['chronic'] ?? true)===false) reply(['plans'=>[]]);
        reply((new VetNet\Cpanel\CarePlan($db))->owner($actor,$method==='POST'?input(8192):null,$now));
    }
    if ($path==='/api/consents' && in_array($method,['GET','POST'],true)) {
        // Dijital onam: klinik hazırlar/iptal eder/klinikte imzalatır; hasta sahibi kendi formunu imzalar veya reddeder.
        $actor=$identity->actor($_COOKIE,$now);
        if ($method==='POST' && !hash_equals($actor['membership_id'] ?? '',$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '')) {
            throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        }
        if ($actor['role']!=='customer') $actor=(new VetNet\Cpanel\Commerce($db))->packageActor($actor);
        else if ($method==='POST') (new DealerLogin($db,$config['rateSecret']))->throttle('consent:'.$actor['account_id'],$now);
        requireFeature($actor,'consents',$method==='POST');
        $consents=new VetNet\Cpanel\ClinicConsent($db,$origin,(string)($config['encryptionKey'] ?? ''));
        try {
            if ($method==='GET') {
                $id=$_GET['id'] ?? '';
                if (is_string($id) && $id!=='') reply($consents->get($actor,$id));
                if ($actor['role']==='customer') reply(['items'=>$consents->ownerList($actor)]);
                reply($consents->list($actor,array_map(static fn($v)=>is_string($v)?$v:'',array_intersect_key($_GET,array_flip(['patient','customer','record','status'])))));
            }
            $body=input(450000);
            $op=$body->action ?? '';
            $id=is_string($body->id ?? null)?$body->id:'';
            if ($actor['role']==='customer') {
                if ($op!=='decide') throw new RuntimeException('İşlem geçersiz.',422);
                reply($consents->ownerDecide($actor,$id,$body,$now,$_SERVER));
            }
            if ($op==='create') reply($consents->create($actor,$body,$now));
            if ($op==='cancel') reply($consents->cancel($actor,$id,$now));
            if ($op==='decide') reply($consents->signInClinic($actor,$id,$body,$now,$_SERVER));
            if ($op==='send') reply($consents->sendLink($actor,$id,is_string($body->method ?? null)?$body->method:'',$body,$now));
            throw new RuntimeException('İşlem geçersiz.',422);
        } catch (PDOException $error) {
            if ($error->getCode()==='42S02') throw new RuntimeException('Onam tablosu henüz kurulmadı; güncellemeyi tamamlayın.',503);
            throw $error;
        }
    }
    if (str_starts_with($path,'/api/identity/')) {
        $actor=$identity->actor($_COOKIE,$now);
        $action=substr($path,strlen('/api/identity/'));
        if ($method==='GET') {
            if($action==='profile') reply(['name'=>$actor['name'],'identifier'=>$actor['identifier'],'kind'=>'phone']);
            if($action==='session') reply($identity->session($actor,$now));
            if($action==='portal') {
                $portal=$identity->portal($actor);
                if ($portal['sections']['appointments']) {
                    $web=new VetNet\Cpanel\WebBuilder($db,$config);
                    try {
                        $site=$web->site($actor['partner_id']);
                        $site=$site?$web->publicSite($site['slug']):null;
                        if ($site && $web->query('SELECT COALESCE(NULLIF(phone_verified_at,0),verified_at) FROM identity_account WHERE id=?',[$actor['account_id']])->fetchColumn()) {
                            $bookingUrl='/web/'.$site['slug'].'/randevu';
                            $rules=VetNet\Cpanel\WebBuilder::decode($site['snapshot'])['booking']??[];
                            if (!empty($rules['enabled'])) $portal['bookingUrl']=$bookingUrl;
                            foreach ($portal['appointments'] as &$appointment) {
                                if (preg_match('/\Aweb-[a-f0-9]{32}\z/D',$appointment['id']) &&
                                    VetNet\Cpanel\WebBooking::changeable((object)$appointment)) {
                                    $appointment['manageUrl']=$bookingUrl.'?duzenle='.$appointment['id'];
                                }
                            }
                            unset($appointment);
                        }
                    } catch (PDOException $error) {
                        if ($error->getCode()!=='42S02') throw $error;
                    }
                }
                if (($portal['sections']['vaccines'] ?? false) || ($portal['sections']['appointments'] ?? false)) {
                    $portal['pregnancies']=array_values((new VetNet\Cpanel\Pregnancy($db))->forPatients($actor['partner_id'],array_column($portal['pets'],'id')));
                }
                reply($portal);
            }
            if($action==='pregnancy-photo') {
                // Hasta sahibi kendi hayvanının gebelik anı fotoğraflarını görür.
                $portal=$identity->portal($actor);
                $petId=(string)($_GET['patient'] ?? '');
                if(!in_array($petId,array_column($portal['pets'],'id'),true)) throw new RuntimeException('Hayvan bulunamadı.',404);
                header('Cache-Control: private, max-age=300');
                reply(['image'=>(new VetNet\Cpanel\Pregnancy($db))->photo($actor['partner_id'],$petId,(string)($_GET['kind'] ?? ''))]);
            }
            if($action==='directory') reply($identity->directory($actor));
            if($action==='app-usage') reply((new VetNet\Cpanel\AppUsage($db))->report($actor,$now));
            if($action==='role-presets') reply(['presets'=>$identity->rolePresets($actor)]);
        }
        if($method==='POST') {
            $body=input($action==='share'?550000:($action==='pregnancy'?2300000:18000));
            $scope=$_SERVER['HTTP_X_VETNET_SCOPE'] ?? '';
            if($action==='pregnancy') {
                // Hasta sahibi kendi kedi/köpeği için çiftleşme tarihi girer; takip ve hatırlatmalar başlar.
                if(!hash_equals((string)($actor['membership_id'] ?? ''),$scope)) throw new RuntimeException('Oturum değişti. Sayfayı yenileyin.',409);
                (new DealerLogin($db,$config['rateSecret']))->throttle('owner-pregnancy:'.$actor['membership_id'],$now);
                $portal=$identity->portal($actor);
                $pet=null;foreach($portal['pets'] as $candidate) if($candidate['id']===($body->patient ?? null)) $pet=$candidate;
                if(!$pet) throw new RuntimeException('Hayvan bulunamadı.',404);
                if(($pet['sex'] ?? '')!=='Dişi') throw new RuntimeException('Doğum takibi yalnızca dişi hastalar için eklenebilir.',422);
                $action2=(string)($body->action ?? '');
                if(!in_array($action2,['','end','expected','photo'],true)) throw new RuntimeException('İşlem geçersiz.',422);
                reply((new VetNet\Cpanel\Pregnancy($db))->save($actor['partner_id'],$pet['id'],(string)($pet['species'] ?? ''),$body,'owner',(string)$actor['name'],$now));
            }
            if($action==='select') {
                if(!is_string($body->membershipId ?? null)) throw new RuntimeException('Üyelik geçersiz.',422);
                $identity->select($_COOKIE,$actor,$body->membershipId,$now,isset($body->default)?(bool)$body->default:null); reply(['ok'=>true]);
            }
            if($action==='reauth') {
                (new DealerLogin($db,$config['rateSecret']))->throttle('reauth:'.($_SERVER['REMOTE_ADDR'] ?? ''),$now);
                if(!is_string($body->password ?? null)) throw new RuntimeException('Şifre geçersiz.',422);
                $identity->reauth($_COOKIE,$actor,$body->password,$now); reply(['ok'=>true]);
            }
            if (in_array($action,['share','unshare'],true)) {
                $identity->share($actor,$scope,$action,$body,$now);
                reply(['ok'=>true]);
            }
            if($action==='invite') reply($identity->invite($actor,$scope,$body,$now,$config));
            if($action==='resend') reply($identity->resend($actor,$scope,$body,$now,$config));
            if(in_array($action,['permissions','revoke','edit','delete','add-branch','restore','role'],true)) { $identity->manage($actor,$scope,$action,$body,$now); reply(['ok'=>true]); }
            if($action==='role-presets') reply($identity->saveRolePreset($actor,$scope,$body,$now));
            if($action==='role-presets-apply') reply(['updated'=>$identity->applyRolePreset($actor,$scope,$body,$now)]);
            if($action==='app-discount') {
                if(!hash_equals((string)($actor['membership_id'] ?? ''),$scope)) throw new RuntimeException('Oturum değişti. Sayfayı yenileyin.',409);
                reply((new VetNet\Cpanel\AppUsage($db))->saveDiscount($actor,$body,$now));
            }
        }
    }
    if ($path === '/api/clinic/app-discount' && $method === 'GET') {
        // Satış ekranı: uygulamayı kullanan hasta sahiplerine bayinin tanımladığı indirim.
        $actor=$workspaces->actor($_COOKIE,$now);
        if(!ClinicAccess::allowed($actor,'sales')) throw new RuntimeException('Bu bölüm için yetkiniz bulunmuyor.',403);
        $usage=new VetNet\Cpanel\AppUsage($db);
        $discount=$usage->discount((string)$actor['partner_id']);
        reply($discount+['clients'=>$discount['enabled']?$usage->appClients((string)$actor['partner_id']):[]]);
    }
    if ($path === '/api/clinic/esmm' && in_array($method,['GET','POST'],true)) {
        $write = $method === 'POST';
        $actor = $workspaces->actor($_COOKIE,$now);
        if ($actor['role'] !== 'dealer' && ($write || $actor['role'] !== 'branch' ||
            !in_array(ClinicAccess::modules($actor)->esmm ?? '',['read','write'],true))) {
            throw new RuntimeException('e-SMM erişiminiz yok.',403);
        }
        $grant=ClinicAccess::modules($actor)->esmm ?? 'none';
        if (isset($actor['packageModules']) && ($write ? $grant!=='write' : !in_array($grant,['read','write'],true))) {
            throw new RuntimeException('Abonelik paketi e-SMM erişimine izin vermiyor.',403);
        }
        $scope = $_SERVER['HTTP_X_VETNET_SCOPE'] ?? ($write ? '' : $actor['membership_id']);
        if ($scope !== $actor['membership_id']) throw new RuntimeException('Klinik oturumu değişti.',409);
        $data = $write ? input(4096) : (object)$_GET;
        $branches = $workspaces->visibleBranches($actor);
        $branchId = $data->branch ?? null;
        $branch = null;
        foreach ($branches as $candidate) {
            if ($candidate->id === $branchId && ($candidate->status ?? '') !== 'Pasif') $branch = $candidate;
        }
        if (!$branch) throw new RuntimeException('Bu şubeye erişiminiz yok.',403);
        $portals = [''=>'','gib'=>'https://earsivportal.efatura.gov.tr/','isnet'=>'https://nettefatura.isnet.net.tr/account/login?ReturnUrl=%2F'];
        if ($write) {
            $provider = $data->provider ?? null;
            $label = $data->label ?? '';
            if (!is_string($provider) || !isset($portals[$provider]) || !is_string($label) ||
                !preg_match('/\A.{0,100}\z/u',$label)) throw new RuntimeException('Portal ayarlarını kontrol edin.',422);
            $db->prepare('INSERT INTO clinic_esmm_portal(partner_id,branch_id,provider,label) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE provider=VALUES(provider),label=VALUES(label)')
                ->execute([$actor['partner_id'],$branchId,$provider,trim($label)]);
        }
        $query = $db->prepare('SELECT provider,label FROM clinic_esmm_portal WHERE partner_id=? AND branch_id=?');
        $query->execute([$actor['partner_id'],$branchId]);
        $portal = $query->fetch(PDO::FETCH_ASSOC) ?: ['provider'=>'','label'=>''];
        reply($portal + ['url'=>$portals[$portal['provider']] ?? '']);
    }
    if ($method === 'GET' && $path === '/api/ops/templates') {
        $actor = $workspaces->actor($_COOKIE, $now);
        $scope = $_SERVER['HTTP_X_VETNET_SCOPE'] ?? $actor['membership_id'];
        if ($scope !== $actor['membership_id']) throw new RuntimeException('Klinik oturumu değişti.', 409);
        // Yalnız açılan kayıt ve ilgili hasta/sahip satırları okunur; eski biçimdeki alanda tüm klinik yüklenir.
        $ref = [];
        foreach (['client','patient','vaccine','exam','stay','surgery','sale','purchase'] as $key) {
            if (is_string($_GET[$key] ?? null) && preg_match('/\A[A-Za-z0-9_.:-]{1,80}\z/D', $_GET[$key])) $ref[$key] = $_GET[$key];
        }
        $state = (new VetNet\Cpanel\ClinicRecords($db))->printSlice('partner:'.$actor['partner_id'], $ref)
            ?? (new VetNet\Cpanel\WorkspaceRepository($db))->load('partner:'.$actor['partner_id'])['state'];
        reply((new VetNet\Cpanel\PrintTemplates($db))->listing($actor, ClinicAccess::visible($state, $actor)));
    }
    if ($method === 'POST' && in_array($path, ['/api/ops/templates/save', '/api/ops/templates/delete'], true)) {
        $body = input(100000);
        $db->beginTransaction();
        $actor = $workspaces->actor($_COOKIE, $now, true);
        $result = (new VetNet\Cpanel\PrintTemplates($db))->change($actor, basename($path), $body, $_SERVER['HTTP_X_VETNET_SCOPE'] ?? '', $now);
        $db->commit();
        reply($result);
    }
    if ($path === '/api/staff/plan' && in_array($method,['GET','POST'],true)) {
        $actor=$workspaces->actor($_COOKIE,$now);
        if (!hash_equals($actor['membership_id'],$_SERVER['HTTP_X_VETNET_SCOPE']??'')) throw new RuntimeException('Klinik oturumu değişti.',409);
        $plan=new VetNet\Cpanel\StaffPlan($db);
        if ($method==='POST') reply($plan->change($actor,input(2048)));
        $week=$plan->week($actor,$_GET['day']??null,$_GET['after']??'');
        $branches=array_column($workspaces->visibleBranches($actor),'name','id');
        foreach (['rows','members'] as $group) foreach ($week[$group] as $i=>$item) $week[$group][$i]['branch_name']=$branches[$item['branch_id']]??'';
        reply($week);
    }
    if ($path === '/api/staff/clinic-names' && $method === 'GET') {
        $actor = $sessions->resolve($_COOKIE,$now);
        if (!in_array($actor['role'] ?? '',['dealer','branch','staff'],true)) throw new RuntimeException('Oturum doğrulanamadı.',403);
        $branch = $_GET['branch'] ?? '';
        if (!is_string($branch)) throw new RuntimeException('Şube geçersiz.',422);
        $allStaff = ($_GET['all'] ?? '')==='1';
        $branches = $workspaces->visibleBranches($actor);
        $found = false;
        foreach ($branches as $row) if ($row->id === $branch && ($row->status ?? '') !== 'Pasif') $found = true;
        if (!$found && !$allStaff) throw new RuntimeException('Şube bulunamadı.',404);
        if ($allStaff) {
            // Bayinin tüm şubelerindeki aktif personel: ad + çalıştığı şube adları (ameliyat ekibi, iş takibi, randevu etiketleri).
            $branchNames=[];
            foreach ((new VetNet\Cpanel\WorkspaceRepository($db))->branches('partner:'.$actor['partner_id']) as $row) {
                if (is_object($row) && isset($row->id)) $branchNames[(string)$row->id]=(string)($row->name ?? '');
            }
            $query = $db->prepare("SELECT name,role,branch_id FROM identity_membership WHERE partner_id=? AND status='active' AND role IN ('dealer','branch','staff') AND name<>'' ORDER BY name");
            $query->execute([$actor['partner_id']]);
            $people=[];
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $key=mb_strtolower(trim($m['name']),'UTF-8');
                $people[$key]??=['name'=>trim($m['name']),'branches'=>[],'branchIds'=>[],'manager'=>false];
                if ($m['role']==='dealer') $people[$key]['manager']=true;
                elseif (isset($branchNames[$m['branch_id']]) && !in_array($m['branch_id'],$people[$key]['branchIds'],true)) { $people[$key]['branches'][]=$branchNames[$m['branch_id']]; $people[$key]['branchIds'][]=$m['branch_id']; }
            }
            $people=array_values($people);
            // Prim raporu için: davet edilmiş (henüz giriş yapmamış) personel ve raporlarda gizlenecek (devre dışı/silinmiş) adlar.
            $roster=$actor['role']==='dealer' ? VetNet\Cpanel\StaffProfiles::hiddenNames($db,(string)$actor['partner_id']) : ['hidden'=>[],'invited'=>[]];
            reply(['names'=>array_column($people,'name'),'staff'=>$people,'invited'=>$roster['invited'],'hidden'=>$roster['hidden']]);
        } else {
            $query = $db->prepare("SELECT DISTINCT name FROM identity_membership WHERE partner_id=? AND status='active' AND (role='dealer' OR (role IN ('branch','staff') AND branch_id=?)) ORDER BY name");
            $query->execute([$actor['partner_id'],$branch]);
        }
        reply(['names'=>$query->fetchAll(PDO::FETCH_COLUMN)]);
    }
    if ($method==='GET' && in_array($path,['/api/dealer/session','/api/dealer/account'],true)) {
        $actor=$workspaces->actor($_COOKIE,$now);
        $bulk=new VetNet\Cpanel\BulkClinicMessages($db,$config);
        reply($path==='/api/dealer/session' ? $bulk->session($actor) : $bulk->account($actor));
    }
    if (in_array($path,['/api/dealer/messages/history','/api/dealer/messages/bulk-preview','/api/dealer/messages/bulk'],true)) {
        $actor=$workspaces->actor($_COOKIE,$now);
        $bulk=new VetNet\Cpanel\BulkClinicMessages($db,$config);
        if ($method==='GET' && $path==='/api/dealer/messages/history') {
            $channel=$_GET['channel']??''; $via=$_GET['via']??'';
            if (!is_string($channel) || !is_string($via)) throw new RuntimeException('Geçersiz kanal.',422);
            reply($bulk->history($actor,$channel,$via,$now));
        }
        if ($method==='POST' && $path!=='/api/dealer/messages/history') {
            if (($actor['membership_id']??'')!==($_SERVER['HTTP_X_VETNET_SCOPE']??'')) throw new RuntimeException('Gönderim oturumu değişti.',409);
            if (!ClinicAccess::feature($actor,'bulkMessages',true)) throw new RuntimeException('Toplu mesaj paketinizde kapalı.',403);
            reply($bulk->bulk($actor,input(30000),$path==='/api/dealer/messages/bulk-preview'));
        }
        throw new RuntimeException('İşlem geçersiz.',405);
    }
    if ($path==='/api/migration' && in_array($method,['GET','POST'],true)) {
        $actor=$workspaces->actor($_COOKIE,$now);
        if ($method==='POST' && ($actor['membership_id']??'')!==($_SERVER['HTTP_X_VETNET_SCOPE']??'')) {
            throw new RuntimeException('Aktarım oturumu değişti.',409);
        }
        $branch=$_GET['branch']??'';
        if (!is_string($branch)) throw new RuntimeException('Şube geçersiz.',422);
        $export=($_GET['export']??'')==='json';
        $result=(new VetNet\Cpanel\ClinicTransfer($db))->handle($actor,$method==='POST'?input(VetNet\Cpanel\WorkspaceRepository::WRITE_REQUEST_BYTES):null,$branch,$export);
        if ($export) header('Content-Disposition: attachment; filename="vetzimo-sube-yedegi.json"');
        reply($result);
    }
    if (($path === '/api/guide' || str_starts_with($path,'/api/guide/media/')) && $method === 'GET') {
        // Klinik Rehberi: yalnız ücretli aktif paketteki klinik ekibi; içerik ve medya web kökü dışında.
        $actor=$workspaces->actor($_COOKIE,$now);
        $guide=new VetNet\Cpanel\ClinicGuide($db,dirname(__DIR__).'/guide');
        if ($path === '/api/guide') { header('Cache-Control: private, no-store'); reply($guide->topics($actor)); }
        $guide->media($actor,substr($path,strlen('/api/guide/media/')));
    }
    // Süre bitimi / örnek veri silme / saklama süresi dolan hesaplar: saatte en fazla bir kez, kullanıcı isteğinden ayrı
    // (klinik paneli açıldıktan sonra arka planda gönderilen küçük istek). Panelin açılmasını hiçbir zaman bekletmez.
    if ($path === '/api/lifecycle-tick' && $method === 'POST') {
        ignore_user_abort(true);
        @set_time_limit(120);
        reply(['ran'=>VetNet\Cpanel\PartnerLifecycle::sweepIfDue($db,$now)]);
    }
    if ($path === '/api/workspace' && $method === 'GET') {
        $actor=$workspaces->actor($_COOKIE,$now);
        // Demo: örnek klinik verisi henüz eklenmemişse uygulama açılırken eklenir (cron gerekmez). Süre bitimi/silme saatlik arka plan.
        if (!empty($actor['partner_id']) && ($actor['role'] ?? '')!=='customer') {
            try { VetNet\Cpanel\DemoSeed::ensureActive($db,(string)$actor['partner_id'],$now); } catch (\Throwable $e) { error_log('VetZimo demo seed open: '.get_class($e)); }
        }
        $session=static function(?object $visible) use($actor,$db,$appearance,$config): array {
            $branches=$actor['role']==='dealer' ? ($visible->branches??[]) :
                (new VetNet\Cpanel\WorkspaceRepository($db))->branches('partner:'.$actor['partner_id']);
            $multipleBranches=count(array_filter($branches,static fn($row)=>($row->status??'')!=='Pasif'))>1;
            // Şube hakkı (bayi): paket sınırı + ek paketler; null = sınırsız. Şubeler sayfası ve "Yeni şube" kotası buna bakar.
            $branchQuota=static function(?array $l): array { $b=is_array($l)&&array_key_exists('branches',$l) ? $l['branches'] : 2; return ['branchCap'=>$b===null?null:max(1,(int)$b),'unlimitedBranches'=>$b===null]; };
            return [
            'quotas'=>$actor['role']==='dealer' ? $branchQuota($actor['packageLimits'] ?? null) : null,
            'php'=>true,'userName'=>(static function() use ($db,$actor): string { if ($actor['role']!=='dealer') return (string)($actor['name'] ?? ''); try { $q=$db->prepare('SELECT signer_name FROM dealer_agreement WHERE account_id=? ORDER BY signed_at DESC LIMIT 1'); $q->execute([$actor['account_id']]); $n=(string)$q->fetchColumn(); } catch (\Throwable) { $n=''; } return $n!=='' ? $n : (string)($actor['name'] ?? ''); })(),'workspacePatch'=>true,'recordDeletion'=>$actor['role']==='dealer','packageRestricted'=>isset($actor['packageModules']),'guide'=>(new VetNet\Cpanel\ClinicGuide($db,dirname(__DIR__).'/guide'))->allowed($actor),'renewal'=>(new VetNet\Cpanel\PartnerLifecycle($db))->renewal((string)$actor['partner_id']),'agreementRequired'=>(static function() use ($db,$actor): bool { $ag=new VetNet\Cpanel\DealerAgreement($db); return $actor['role']==='dealer' ? !$ag->signedCurrent($actor['partner_id']) : !$ag->signed($actor['partner_id']); })(),'personalPalette'=>$appearance->read('account:'.$actor['account_id'])['palette'],'role'=>$actor['role']==='dealer'?'dealer':'staff','central'=>true,'memberRole'=>$actor['role'],'member'=>['role'=>$actor['role']],'modules'=>ClinicAccess::modules($actor),'branches'=>[$actor['branch_id']],'scopeId'=>$actor['membership_id'],
            'partnerId'=>$actor['partner_id'],'partnerName'=>$actor['partner_name'],'multipleBranches'=>$multipleBranches,'name'=>$actor['name'],'author'=>$actor['name'],
            // Tarayıcı önbelleği şifre anahtarı: üyeliğe ve hesap sürümüne bağlı, yalnız oturum açıkken verilir (çıkıştan sonra önbellek okunamaz).
            'cacheKey'=>base64_encode(hash_hmac('sha256','vz-ws-cache|'.$actor['membership_id'].'|'.($actor['account_version'] ?? $actor['version'] ?? ''),(string)($config['rateSecret'] ?? $config['encryptionKey'] ?? ''),true)),
        ];
        };
        // Yavaş bağlantı: tarayıcıdaki kopyanın revizyonundan bu yana yalnız değişenler gönderilir.
        if (isset($_GET['since'],$_GET['sig'],$_GET['scope']) && hash_equals((string)$actor['membership_id'],(string)$_GET['scope'])
            && (new VetNet\Cpanel\WorkspaceStream($db))->delta($actor,$session,(int)$_GET['since'],(string)$_GET['sig'])) exit;
        // İlk açılış (yeni istemci, snap=1): klinik verisi paylaşılan, önceden sıkıştırılmış anlık görüntüden gelir.
        // Aynı revizyonu isteyen yüzlerce cihaz için veri bir kez hazırlanır; burada yalnız küçük oturum bilgisi ve
        // imzalı, kısa ömürlü paket bağlantısı döner. Hazırlanamazsa bilinen akıtma yoluna düşülür.
        if (($_GET['snap'] ?? '') === '1') {
            $snapshots=new VetNet\Cpanel\WorkspaceSnapshot($db,(string)($config['rateSecret'] ?? $config['encryptionKey'] ?? ''));
            $snap=$snapshots->ensure($actor);
            if ($snap !== null) {
                $sessionData=$session((object)['branches'=>array_map(static fn($b)=>(object)$b,$snap['branches'] ?? [])]);
                if (!empty($snap['archive'])) $sessionData['archive']=$snap['archive'];
                $sessionData['cacheSig']=VetNet\Cpanel\WorkspaceStream::signature($actor);
                header('Cache-Control: no-store');
                reply(['revision'=>(int)$snap['revision'],'snapshot'=>$snapshots->token($actor,$snap['key'],$now),'session'=>$sessionData]);
            }
        }
        // Büyük kliniklerde kayıtlar veritabanından doğrudan akıtılır (bellek kullanımı sabit).
        if ((new VetNet\Cpanel\WorkspaceStream($db))->send($actor,$session)) exit;
        $data=$workspaces->visibleFor($actor);
        reply($data + ['session'=>$session($data['state'])]);
    }
    if ($path === '/api/workspace/snapshot' && $method === 'GET') {
        $actor=$workspaces->actor($_COOKIE,$now);
        (new VetNet\Cpanel\WorkspaceSnapshot($db,(string)($config['rateSecret'] ?? $config['encryptionKey'] ?? '')))
            ->serve($actor,(string)($_GET['k'] ?? ''),(int)($_GET['e'] ?? 0),(string)($_GET['m'] ?? ''),$now);
    }
    if ($path === '/api/workspace/history' && $method === 'GET') {
        // Arşiv (soğuk kayıtlar): hasta geçmişi, tarih aralığı veya tamamı. Veri taşınmaz; yalnız istenince okunur.
        $actor=$workspaces->actor($_COOKIE,$now);
        if (!hash_equals((string)$actor['membership_id'],(string)($_SERVER['HTTP_X_VETNET_SCOPE'] ?? ''))) throw new RuntimeException('Çalışma alanı oturumu değişti.',409);
        $cold=new VetNet\Cpanel\ColdStorage($db);
        $set=$cold->setId('partner:'.$actor['partner_id']);
        $ids=$set===null?[]:$cold->coldIds($set);
        $filter=[];
        $date=static fn($v)=>is_string($v)&&preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$v)?$v:null;
        if (isset($_GET['patient'])) {
            $patient=(string)$_GET['patient'];
            if (!preg_match('/\A[A-Za-z0-9_-]{1,80}\z/',$patient)) throw new RuntimeException('Hasta geçersiz.',422);
            $q=$db->prepare("SELECT record_data FROM clinic_record WHERE set_id=? AND collection='patients' AND record_id=?");
            $q->execute([(int)$set,$patient]);
            $row=json_decode((string)$q->fetchColumn());
            if (!is_object($row)) throw new RuntimeException('Hasta bulunamadı.',404);
            $filter=['patient'=>$patient,'client'=>is_string($row->owner??null)?$row->owner:null];
        } elseif (($_GET['all'] ?? '')!=='1') {
            $filter=['from'=>$date($_GET['from'] ?? null),'to'=>$date($_GET['to'] ?? null)];
            if ($filter['from']===null && $filter['to']===null) throw new RuntimeException('Tarih aralığı seçin.',422);
        }
        $branch=null;
        if (in_array($actor['role'],['staff','branch'],true)) {
            $branches=(new VetNet\Cpanel\DealerWorkspace($db))->visibleBranches($actor);
            $branch=($branches[0]->sharedWith ?? '') ?: $branches[0]->id;
        }
        foreach (array_keys($ids) as $collection) if (!ClinicAccess::allowed($actor,$collection)) unset($ids[$collection]);
        $rows=$set===null?[]:$cold->history($set,$ids,$filter,$branch);
        reply(['collections'=>(object)$rows,'archive'=>VetNet\Cpanel\ColdStorage::summary($ids,VetNet\Cpanel\ColdStorage::cutoff())]);
    }
    if ($path === '/api/workspace/sale-discounts' && in_array($method,['GET','POST'],true)) {
        header('Cache-Control: private, no-store');
        reply($workspaces->saleDiscounts($_COOKIE, $_SERVER['HTTP_X_VETNET_SCOPE'] ?? '', $now, $method==='POST' ? input(500000) : null));
    }
    if ($path === '/api/workspace/stray-numbers' && $method === 'POST') {
        input(512);
        reply($workspaces->strayNumbers($_COOKIE, $_SERVER['HTTP_X_VETNET_SCOPE'] ?? '', $now));
    }
    if ($path === '/api/workspace/vaccine-continuations' && in_array($method,['GET','POST'],true)) {
        if ($method==='POST') input(512);
        header('Cache-Control: private, no-store');
        reply($workspaces->vaccineContinuations($_COOKIE, $_SERVER['HTTP_X_VETNET_SCOPE'] ?? '', $now, $method==='POST'));
    }
    if ($path === '/api/workspace/emergency-card' && in_array($method,['GET','POST'],true)) {
        header('Cache-Control: private, no-store');
        reply($workspaces->emergencyCard($_COOKIE, $now, $method==='POST' ? input(2048) : null, (string)($_GET['patient'] ?? ($method==='POST' ? '' : '')), (string)$origin));
    }
    if ($path === '/api/workspace/quality-net' && in_array($method,['GET','POST'],true)) {
        header('Cache-Control: private, no-store');
        reply($workspaces->qualityNet($_COOKIE, $now, $method==='POST' ? input(4096) : null));
    }
    if ($path === '/api/workspace/pos' && in_array($method,['GET','POST'],true)) {
        header('Cache-Control: private, no-store');
        reply($workspaces->pos($_COOKIE, $now, $method==='POST' ? input(4096) : null, (string)($_GET['branch'] ?? ''), (string)($_GET['day'] ?? '')));
    }
    if ($path === '/api/workspace/quote' && in_array($method,['GET','POST'],true)) {
        header('Cache-Control: private, no-store');
        reply($workspaces->quote($_COOKIE, $now, $method==='POST' ? input(65536) : null, (string)($_GET['patient'] ?? ''), (string)$origin));
    }
    if ($path === '/api/workspace/care-plan' && in_array($method,['GET','POST'],true)) {
        // Kronik hastalık takip planı: şablondan plan, klinik ölçümü, kapat/yeniden aç, sahibe talimat.
        header('Cache-Control: private, no-store');
        reply($workspaces->carePlan($_COOKIE, $now, $method==='POST' ? input(16384) : null, (string)($_GET['patient'] ?? '')));
    }
    if ($path === '/api/workspace/care' && in_array($method,['GET','POST'],true)) {
        // Bakım ekibi (ortak sahip / bakım veren / ödeme sorumlusu, süreli erişim) ve sevk / ikinci görüş paylaşımları.
        header('Cache-Control: private, no-store');
        reply($workspaces->care($_COOKIE, $now, $method==='POST' ? input(16384) : null, (string)($_GET['patient'] ?? ''), (string)$origin));
    }
    if ($path === '/api/workspace/exam-sign' && $method === 'POST') {
        // Muayene imzalama (action=sign) ve imzalı muayeneye düzeltme eki (action=addendum).
        header('Cache-Control: private, no-store');
        reply($workspaces->examSign($_COOKIE, $_SERVER['HTTP_X_VETNET_SCOPE'] ?? '', $now, input(16384)));
    }
    if ($path === '/api/workspace/drug-check' && $method === 'POST') {
        // Reçete yazılırken anlık ilaç güvenliği denetimi (kayıtta sunucu aynı denetimi zorunlu uygular).
        header('Cache-Control: private, no-store');
        reply($workspaces->drugCheck($_COOKIE, $now, input(16384)));
    }
    if ($path === '/api/workspace/patient-merge' && in_array($method,['GET','POST'],true)) {
        // Mükerrer hasta birleştirme (POST action=merge|undo) ve hastanın birleştirme geçmişi (GET ?patient=).
        header('Cache-Control: private, no-store');
        reply($workspaces->patientMerge($_COOKIE, $_SERVER['HTTP_X_VETNET_SCOPE'] ?? '', $now, $method==='POST' ? input(4096) : null, (string)($_GET['patient'] ?? '')));
    }
    if ($path === '/api/workspace/delete-record' && $method === 'POST') {
        $body = input(4096);
        reply($workspaces->deleteRecord($_COOKIE, $_SERVER['HTTP_X_VETNET_SCOPE'] ?? '', $now, $body));
    }
    if ($path === '/api/workspace' && $method === 'PUT') {
        $body = input(VetNet\Cpanel\WorkspaceRepository::WRITE_REQUEST_BYTES);
        $clinicUpdates = [];
        VetNet\Cpanel\ClinicChanges::ensure($db);
        $clinicApi = new ClinicApi($workspaces);
        $revision = $clinicApi->save($_COOKIE, $_SERVER['HTTP_X_VETNET_SCOPE'] ?? '', $now, $body, $clinicUpdates);
        reply(['revision'=>$revision, 'clinicUpdates'=>$clinicUpdates] + ($clinicApi->sync ? ['clinicSync'=>$clinicApi->sync] : []));
    }
    $unavailable=[
        '/api/migration'=>'Klinik veri aktarımı için merkez yönetimindeki Klinik Verisi İçe Aktar ekranını kullanın.',
        '/api/okc/'=>'Klinik ÖKC işlemleri için cihaz entegrasyonu etkin değil.',
        '/api/saas/demo-checkout'=>'Aboneliği etkinleştirmek için destek talebi açın.',
    ];
    foreach ($unavailable as $prefix=>$message) {
        if (str_starts_with($path,$prefix)) reply(['error'=>$message],501);
    }
    if (wantsPage()) oopsPage(404, 'Bu adreste bir sayfa yok ya da taşınmış olabilir.');
    reply(['error'=>'İstenen işlem bulunamadı.'],404);
} catch (RuntimeException $error) {
    $code = $error->getCode();
    if (is_int($code) && $code >= 400 && $code <= 599 && !$error instanceof PDOException) {
        if (wantsPage() && !headers_sent()) oopsPage($code, $error->getMessage());
        reply(['error'=>$error->getMessage()], $code);
    }
    error_log(get_class($error));
    $errorRef=VetNet\Cpanel\ServerErrors::record(isset($db) && $db instanceof PDO ? $db : null,$error,(string)($_SERVER['REQUEST_URI'] ?? ''));
    if (wantsPage() && !headers_sent()) oopsPage(500, '');
    reply(['error'=>'Sunucu isteği tamamlayamadı (hata kodu '.$errorRef.').','ref'=>$errorRef], 500);
} catch (Throwable $error) {
    error_log(get_class($error));
    $errorRef=VetNet\Cpanel\ServerErrors::record(isset($db) && $db instanceof PDO ? $db : null,$error,(string)($_SERVER['REQUEST_URI'] ?? ''));
    if (wantsPage() && !headers_sent()) oopsPage(500, '');
    reply(['error'=>'Sunucu isteği tamamlayamadı (hata kodu '.$errorRef.').','ref'=>$errorRef], 500);
}
