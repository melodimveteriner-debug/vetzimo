<?php
declare(strict_types=1);
namespace VetNet\Cpanel;

require_once __DIR__.'/PhoneGateway.php';
use PDO;
use RuntimeException;
final class Center
{
    /** Merkez oturumu: giriş (2FA) sonrası 2 saat işlem yapılabilir, 2 saat hareketsizlikte oturum kapanır. */
    public const REAUTH_WINDOW = 86400; // merkez oturumu ve doğrulama kodu 24 saat geçerli
    public function __construct(private readonly PDO $db,private readonly array $config) {}
    public function login(object $input,string $ip,int $now,bool $explainOtp=false): ?array
    {
        $email=is_string($input->email ?? null)?strtolower(trim($input->email)):'';
        $password=$input->password ?? ''; $otp=$input->otp ?? '';
        (new DealerLogin($this->db,$this->config['rateSecret']))->throttle('center-ip:'.$ip,$now);
        (new DealerLogin($this->db,$this->config['rateSecret']))->throttle('center-account:'.$email,$now);
        if(!is_string($password)||strlen($password)>512||!is_string($otp)) return null;
        $this->db->beginTransaction();
        try {
            $q=$this->db->prepare("SELECT a.* FROM identity_account a JOIN identity_center c ON c.account_id=a.id WHERE a.kind='center' AND a.identifier=? AND a.blocked=0 FOR UPDATE");
            $q->execute([$email]);$account=$q->fetch();
            if (!$account || !password_verify($password,(string)$account['password_hash'])) {
                $this->db->rollBack();
                error_log('VetZimo center login: account or password rejected');
                return null;
            }
            $secret=Totp::decrypt($account['totp_seed'],$this->config['encryptionKey'] ?? '');
            $step=Totp::verify($secret,trim($otp),$now,(int)$account['totp_step']);
            if ($step===null) {
                $this->db->rollBack();
                $reason=Totp::verify($secret,trim($otp),$now)!==null?'code already used':'code or clock mismatch';
                error_log('VetZimo center login: '.$reason);
                if ($explainOtp) throw new RuntimeException($reason==='code already used'
                    ? 'Bu kod daha önce kullanılmış. Doğrulama uygulamasındaki bir sonraki kodu girin.'
                    : 'Doğrulama kodu eşleşmedi. VetZimo kaydını ve telefonunuzun otomatik tarih ve saat ayarını kontrol edin.',422);
                return null;
            }
            $token=bin2hex(random_bytes(32));$device=bin2hex(random_bytes(32));
            $this->db->prepare('UPDATE identity_account SET totp_step=? WHERE id=?')->execute([$step,$account['id']]);
            $this->db->prepare('INSERT INTO identity_session(token_hash,device_hash,account_id,account_version,membership_id,created,touched,expires,reauth_at) VALUES (?,?,?,?,NULL,?,?,?,?)')
                ->execute([base64_encode(hash('sha256',$token,true)),base64_encode(hash('sha256',$device,true)),$account['id'],$account['version'],$now,$now,$now+self::REAUTH_WINDOW,$now]);
            $this->audit($account['id'],'center.login');
            $limiter=new DealerLogin($this->db,$this->config['rateSecret']);
            $limiter->release('center-ip:'.$ip,$now); $limiter->release('center-account:'.$email,$now);
            $this->db->commit();return ['token'=>$token,'device'=>$device,'age'=>self::REAUTH_WINDOW,'destination'=>'/yonetim'];
        } catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    /** Merkez departmanları: owner (tam yetki), support (yalnız destek), dealer (bayi departmanı: havale onayı, abonelik geçişi). */
    public const DEPARTMENTS=['support'=>'Destek departmanı','dealer'=>'Bayi departmanı'];

    /** Merkez hesabı (sahip veya departman). $departments boşsa yalnız sahip. Departman boş ve sahip değilse reddedilir. */
    public function requireCenter(array $cookies,int $now,bool $write=false,array $departments=[]): array
    {
        $actor=(new SessionRepository($this->db))->resolve($cookies,$now);
        if(!$actor||$actor['kind']!=='center') throw new RuntimeException('Merkez yöneticisi yetkisi gerekli.',403);
        $dep=(int)$actor['is_owner']?'owner':(string)($actor['department'] ?? '');
        if($dep!=='owner'&&!in_array($dep,$departments,true)) throw new RuntimeException('Bu bölüm departmanınızın yetkisi dışında.',403);
        if($write&&$now-(int)$actor['reauth_at']>self::REAUTH_WINDOW) throw new RuntimeException('Bu işlem için yeni doğrulama koduyla tekrar giriş yapın.',403);
        return $actor+['department'=>$dep];
    }

    /** Merkez ekibi (yalnız sahip yönetir): departman hesapları, kendi şifresi ve doğrulama uygulamasıyla girer. */
    public function team(): array
    {
        return $this->db->query("SELECT a.id,a.identifier,a.blocked,c.department,c.is_owner,(SELECT MAX(created_at) FROM center_audit WHERE account_id=a.id AND action='center.login') last_login
            FROM identity_account a JOIN identity_center c ON c.account_id=a.id WHERE a.kind='center' ORDER BY c.is_owner DESC,a.identifier")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function teamAction(array $actor,object $b,int $now): array
    {
        $op=(string)($b->op ?? '');
        if($op==='create'){
            $email=is_string($b->email ?? null)?strtolower(trim($b->email)):'';
            $dep=(string)($b->department ?? '');
            if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254) throw new RuntimeException('Geçerli bir e-posta girin.',422);
            if(!isset(self::DEPARTMENTS[$dep])) throw new RuntimeException('Departman seçin.',422);
            $q=$this->db->prepare("SELECT 1 FROM identity_account WHERE kind='center' AND identifier=?");$q->execute([$email]);
            if($q->fetchColumn()) throw new RuntimeException('Bu e-posta ile bir merkez hesabı zaten var.',409);
            $password=rtrim(strtr(base64_encode(random_bytes(12)),'+/','Kx'),'=');
            $secret=Totp::secret();
            $id=bin2hex(random_bytes(16));
            $this->db->beginTransaction();
            try{
                $this->db->prepare("INSERT INTO identity_account(id,kind,identifier,password_hash,verified_at,totp_seed,totp_step) VALUES (?,'center',?,?,?,?,0)")
                    ->execute([$id,$email,password_hash($password,PASSWORD_ARGON2ID),$now,Totp::encrypt($secret,$this->config['encryptionKey'] ?? '')]);
                $ws=$this->db->query('SELECT workspace_id FROM identity_center WHERE is_owner=1 LIMIT 1')->fetchColumn() ?: 'center';
                $this->db->prepare('INSERT INTO identity_center(account_id,workspace_id,is_owner,department) VALUES (?,?,0,?)')->execute([$id,$ws,$dep]);
                $this->audit($actor['account_id'],'center.team.created',$id);
                $this->db->commit();
            }catch(\Throwable $e){$this->db->rollBack();throw $e;}
            // Şifre ve doğrulama anahtarı yalnız bu yanıtta bir kez gösterilir.
            return ['created'=>['email'=>$email,'department'=>$dep,'password'=>$password,'secret'=>$secret,'uri'=>'otpauth://totp/VetZimo%20Merkez:'.rawurlencode($email).'?secret='.$secret.'&issuer=VetZimo%20Merkez'],'team'=>$this->team()];
        }
        $id=(string)($b->id ?? '');
        $q=$this->db->prepare("SELECT c.is_owner FROM identity_center c JOIN identity_account a ON a.id=c.account_id WHERE a.id=? AND a.kind='center'");$q->execute([$id]);
        $owner=$q->fetchColumn();
        if($owner===false) throw new RuntimeException('Hesap bulunamadı.',404);
        if((int)$owner) throw new RuntimeException('Sahip hesabı buradan değiştirilemez.',422);
        if($op==='block'||$op==='unblock'){
            $this->db->prepare('UPDATE identity_account SET blocked=?,version=version+1 WHERE id=?')->execute([$op==='block'?1:0,$id]);
            if($op==='block') $this->db->prepare('DELETE FROM identity_session WHERE account_id=?')->execute([$id]);
        } elseif($op==='department'){
            $dep=(string)($b->department ?? '');
            if(!isset(self::DEPARTMENTS[$dep])) throw new RuntimeException('Departman seçin.',422);
            $this->db->prepare('UPDATE identity_center SET department=? WHERE account_id=?')->execute([$dep,$id]);
            $this->db->prepare('DELETE FROM identity_session WHERE account_id=?')->execute([$id]);
        } else throw new RuntimeException('İşlem geçersiz.',422);
        $this->audit($actor['account_id'],'center.team.'.$op,$id);
        return ['team'=>$this->team()];
    }

    public function requireOwner(array $cookies,int $now,bool $write=false): array
    {
        $actor=(new SessionRepository($this->db))->resolve($cookies,$now);
        if(!$actor||$actor['kind']!=='center'||!(int)$actor['is_owner']) throw new RuntimeException('Merkez yöneticisi yetkisi gerekli.',403);
        if($write&&$now-(int)$actor['reauth_at']>self::REAUTH_WINDOW) throw new RuntimeException('Bu işlem için yeni doğrulama koduyla tekrar giriş yapın.',403);
        return $actor;
    }
    public function partners(array $actor): array
    {
        return $this->partnerDirectory();
    }
    public function partnerPage(mixed $requested,mixed $search,mixed $status): array
    {
        if (!is_string($requested)||!preg_match('/\A[1-9][0-9]{0,8}\z/D',$requested)||
            !is_string($search)||!preg_match('/\A.{0,120}\z/us',$search)||
            !in_array($status,['','active','closed'],true)) throw new RuntimeException('Bayi listesi filtresi geçersiz.',422);
        $where=' WHERE 1=1';
        $params=[];
        if ($status!=='') {
            $where.=' AND p.active=?';
            $params[]=$status==='active'?1:0;
        }
        if (trim($search)!=='') {
            $where.=" AND CONCAT_WS(' ',p.name,p.code,p.email,p.phone) COLLATE utf8mb4_turkish_ci LIKE ? ESCAPE '!'";
            $params[]='%'.strtr(trim($search),['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        }
        $count=$this->db->prepare('SELECT COUNT(*) FROM partner_account p'.$where);
        $count->execute($params);
        $total=(int)$count->fetchColumn();
        $pages=max(1,(int)ceil($total/25));
        $page=min((int)$requested,$pages);
        return ['partners'=>$this->partnerDirectory($where,$params,($page-1)*25),'page'=>$page,'pages'=>$pages,'total'=>$total];
    }
    /**
     * Bayi seçici: tam liste yerine sunucuda arama (ad, kod, e-posta, telefon, şube adı). Bayi sayısından bağımsız
     * olarak en fazla 50 satır döner. ids ile belirli bayilerin adları, phone ile telefonun son 10 hanesi eşleşenler gelir.
     * @return list<array{id:string,code:string,name:string,phone:string,active:int}>
     */
    public function pick(mixed $search, mixed $ids, mixed $phone): array
    {
        $select='SELECT p.id,p.code,p.name,p.phone,p.active FROM partner_account p';
        if (is_string($ids) && $ids!=='') {
            $list=array_values(array_unique(array_filter(explode(',',$ids),static fn($id)=>preg_match('/\A[a-f0-9]{32}\z/',$id)===1)));
            if (!$list || count($list)>200) throw new RuntimeException('Bayi listesi geçersiz.',422);
            $q=$this->db->prepare($select.' WHERE p.id IN ('.implode(',',array_fill(0,count($list),'?')).')');
            $q->execute($list);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        }
        if (is_string($phone) && preg_match('/\A[0-9]{10}\z/',$phone)) {
            $q=$this->db->prepare($select." WHERE RIGHT(REGEXP_REPLACE(p.phone,'[^0-9]',''),10)=? ORDER BY p.name LIMIT 50");
            $q->execute([$phone]);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        }
        if (!is_string($search) || !preg_match('/\A.{0,120}\z/us',$search)) throw new RuntimeException('Arama geçersiz.',422);
        $search=trim($search);
        if ($search==='') {
            $q=$this->db->query($select.' WHERE p.active=1 ORDER BY p.created_at DESC,p.id LIMIT 50');
            return $q->fetchAll(PDO::FETCH_ASSOC);
        }
        $like='%'.strtr($search,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        $q=$this->db->prepare($select." LEFT JOIN clinic_workspace w ON w.user_id=CONCAT('partner:',p.id)
            WHERE CONCAT_WS(' ',p.name,p.code,p.email,p.phone) COLLATE utf8mb4_turkish_ci LIKE ? ESCAPE '!'
               OR CONVERT(JSON_EXTRACT(w.payload,'$.branches[*].name') USING utf8mb4) COLLATE utf8mb4_turkish_ci LIKE ? ESCAPE '!'
            ORDER BY (p.name COLLATE utf8mb4_turkish_ci LIKE ? ESCAPE '!') DESC, p.name LIMIT 50");
        $q->execute([$like,$like,strtr($search,['!'=>'!!','%'=>'!%','_'=>'!_']).'%']);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function partnerDirectory(string $where='',array $params=[],?int $offset=null): array
    {
        $source=$offset===null?'partner_account p':"(SELECT id,code,name,email,phone,active,created_at
            FROM partner_account p".$where." ORDER BY p.name,p.id LIMIT 25 OFFSET ".$offset.") p";
        $query=$this->db->prepare("SELECT p.id,p.code,p.name,p.email,p.phone,p.active,p.created_at,
            COALESCE(w.branch_count,0) AS branches,COALESCE(s.client_count,w.client_count,0) AS clients,COALESCE(s.patient_count,w.patient_count,0) AS patients,
            (SELECT COUNT(DISTINCT m.account_id) FROM identity_membership m WHERE m.partner_id=p.id AND m.status='active') AS users
            FROM ".$source." LEFT JOIN clinic_workspace w ON w.user_id=CONCAT('partner:',p.id) LEFT JOIN clinic_record_set s ON s.workspace_id=w.user_id ORDER BY p.name,p.id");
        $query->execute($params);
        $rows=$query->fetchAll();
        foreach ($rows as &$row) foreach (['branches','clients','patients','users'] as $key) $row[$key]=(int)$row[$key];
        unset($row);
        return $rows;
    }
    public function details(string $id): array
    {
        $q=$this->db->prepare('SELECT id,name,code,email,phone,active FROM partner_account WHERE id=?');$q->execute([$id]);$partner=$q->fetch();
        if(!$partner) throw new RuntimeException('Bayi bulunamadı.',404);
        $branches=(new WorkspaceRepository($this->db))->branches('partner:'.$id);
        $q=$this->db->prepare('SELECT m.id,m.name,m.role,m.branch_id,m.status,m.modules,a.identifier AS phone FROM identity_membership m JOIN identity_account a ON a.id=m.account_id WHERE m.partner_id=? ORDER BY m.name');$q->execute([$id]);
        return ['partner'=>$partner,'branches'=>$branches,'members'=>$q->fetchAll()];
    }
    /** Geri alınamaz işlemler için anlık onay: merkez yöneticisinin şifresi + yeni bir iki adımlı doğrulama kodu (kod bir kez kullanılır). */
    public function confirmOwner(array $actor, object $body, string $ip, int $now): void
    {
        if ((int)($actor['is_owner'] ?? 0) !== 1) throw new RuntimeException('Bu işlemi yalnız merkez yöneticisi (sahip hesap) yapabilir.',403);
        $limiter = new DealerLogin($this->db,$this->config['rateSecret']);
        $limiter->throttle('center-confirm-ip:'.$ip,$now);
        $limiter->throttle('center-confirm-account:'.$actor['account_id'],$now);
        $password = $body->password ?? null;
        $otp = $body->otp ?? null;
        if (!is_string($password) || $password==='' || strlen($password)>512 || !is_string($otp) || !preg_match('/\A\d{6}\z/',trim($otp))) {
            throw new RuntimeException('Yönetici şifresi ve altı haneli doğrulama kodu gerekli.',422);
        }
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT password_hash,totp_seed,totp_step FROM identity_account WHERE id=? AND blocked=0 FOR UPDATE');
            $q->execute([$actor['account_id']]);
            $account = $q->fetch();
            if (!$account || !password_verify($password,(string)$account['password_hash'])) throw new RuntimeException('Yönetici şifresi doğrulanamadı.',422);
            $step = Totp::verify(Totp::decrypt($account['totp_seed'],$this->config['encryptionKey']),trim($otp),$now,(int)$account['totp_step']);
            if ($step === null) throw new RuntimeException('Doğrulama kodu geçersiz, süresi geçmiş veya kullanılmış. Uygulamada bir sonraki kodu bekleyin.',422);
            $this->db->prepare('UPDATE identity_account SET totp_step=? WHERE id=?')->execute([$step,$actor['account_id']]);
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }
    public function reauthenticate(array $actor, array $cookies, object $body, string $ip, int $now): void
    {
        $limiter = new DealerLogin($this->db,$this->config['rateSecret']);
        $limiter->throttle('center-reauth-ip:'.$ip,$now);
        $limiter->throttle('center-reauth-account:'.$actor['account_id'],$now);
        $password = $body->password ?? null;
        $otp = $body->otp ?? null;
        if (!is_string($password) || strlen($password)>512 || !is_string($otp)) {
            throw new RuntimeException('Şifre ve altı haneli doğrulama kodu gerekli.',422);
        }
        $this->db->beginTransaction();
        try {
            $query = $this->db->prepare("SELECT password_hash,totp_seed,totp_step FROM identity_account WHERE id=? AND blocked=0 FOR UPDATE");
            $query->execute([$actor['account_id']]);
            $account = $query->fetch();
            if (!$account || !password_verify($password,$account['password_hash'])) {
                throw new RuntimeException('Mevcut yönetici şifresi doğrulanamadı.',422);
            }
            $step = Totp::verify(Totp::decrypt($account['totp_seed'],$this->config['encryptionKey']),$otp,$now,(int)$account['totp_step']);
            if ($step === null) {
                throw new RuntimeException('Kod geçersiz, süresi geçmiş veya kullanılmış. Uygulamada bir sonraki altı haneli kodu bekleyin.',422);
            }
            $session = (new SessionRepository($this->db))->resolve($cookies,$now,true);
            if (!$session || $session['account_id'] !== $actor['account_id']) {
                throw new RuntimeException('Yönetici oturumu sona erdi. Yeniden giriş yapın.',401);
            }
            $this->db->prepare('UPDATE identity_account SET totp_step=? WHERE id=?')->execute([$step,$actor['account_id']]);
            $token = base64_encode(hash('sha256',$cookies[SessionRepository::SESSION_COOKIE],true));
            $this->db->prepare('UPDATE identity_session SET reauth_at=? WHERE token_hash=? AND account_id=?')->execute([$now,$token,$actor['account_id']]);
            $this->audit($actor['account_id'],'center.reauth');
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    public function finance(string $month): array
    {
        if (!preg_match('/\A20[0-9]{2}-(?:0[1-9]|1[0-2])\z/',$month)) {
            throw new RuntimeException('Geçerli bir ay seçin.',422);
        }
        $start = new \DateTimeImmutable($month.'-01');
        $dates = [$start->format('Y-m-d'),$start->modify('+1 month')->format('Y-m-d')];
        $query = $this->db->prepare('SELECT source_type,COUNT(*) AS quantity,SUM(amount_cents) AS cents FROM finance_entry WHERE entry_date>=? AND entry_date<? GROUP BY source_type');
        $query->execute($dates);
        $totals = $query->fetchAll();
        $query = $this->db->prepare('SELECT f.entry_date,f.source_type,f.amount_cents,p.name FROM finance_entry f JOIN partner_account p ON p.id=f.partner_id WHERE f.entry_date>=? AND f.entry_date<? ORDER BY f.entry_date DESC,f.id DESC LIMIT 300');
        $query->execute($dates);
        return ['totals'=>$totals,'entries'=>$query->fetchAll()];
    }

    public function partnerFinance(string $partner, array $filters): array
    {
        $this->details($partner);
        $today=new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul'));
        $period=$filters['period'] ?? 'month';
        $range=match($period) {
            'day'=>[$today,$today],
            'week'=>[$today->modify('monday this week'),$today],
            'month'=>[$today->modify('first day of this month'),$today],
            'all'=>null,
            'custom'=>[$this->financeDate($filters['from'] ?? null),$this->financeDate($filters['to'] ?? null)],
            default=>throw new RuntimeException('Geçerli dönem seçin.',422)
        };
        if ($range && $range[0]>$range[1]) throw new RuntimeException('Başlangıç bitişten sonra olamaz.',422);
        $where='f.partner_id=?';
        $args=[$partner];
        if ($range) {
            $where.=' AND f.entry_date BETWEEN ? AND ?';
            $args[]=$range[0]->format('Y-m-d');
            $args[]=$range[1]->format('Y-m-d');
        }
        $q=$this->db->prepare("SELECT COALESCE(SUM(CASE WHEN (amount_cents>0 AND source_type NOT IN ('purchases','payments_void','cash_adjust_expense')) OR source_type IN ('sales_void','collections_void','cash_adjust_income') THEN amount_cents ELSE 0 END),0) AS income,
            COALESCE(SUM(CASE WHEN (amount_cents<0 AND source_type NOT IN ('sales_void','collections_void','cash_adjust_income')) OR source_type IN ('payments_void','cash_adjust_expense') THEN -amount_cents ELSE 0 END),0) AS expense FROM finance_entry f WHERE $where");
        $q->execute($args);
        $totals=$q->fetch();
        $q=$this->db->prepare("SELECT entry_date,source_type,amount_cents,branch_id FROM finance_entry f WHERE $where ORDER BY entry_date DESC,id DESC LIMIT 300");
        $q->execute($args);
        return ['totals'=>$totals,'entries'=>$q->fetchAll()];
    }

    private function financeDate(mixed $value): \DateTimeImmutable
    {
        $date=is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d',$value) : false;
        if (!$date || $date->format('Y-m-d')!==$value) throw new RuntimeException('Geçerli tarih aralığı girin.',422);
        return $date;
    }

    /**
     * Yöneticinin müdahalesini bekleyen işler ve eksik kurulumlar (Genel Bakış › Dikkat gerektirenler).
     * Her satır: anahtar, önem (urgent|warn|setup|ok), başlık, açıklama, sayı ve gidilecek sekme.
     */
    public function attention(array $config): array
    {
        $out = [];
        $one = function (string $sql, array $args = []): int {
            try { $q = $this->db->prepare($sql); $q->execute($args); return (int)$q->fetchColumn(); } catch (\PDOException) { return 0; }
        };
        $tz = new \DateTimeZone('Europe/Istanbul');
        $today = (new \DateTimeImmutable('today', $tz))->format('Y-m-d');
        $soon = (new \DateTimeImmutable('today', $tz))->modify('+30 days')->format('Y-m-d');
        $add = static function (array &$out, string $key, string $tone, string $title, string $detail, int $count, string $tab) { $out[] = compact('key', 'tone', 'title', 'detail', 'count', 'tab'); };
        $n = $one("SELECT COUNT(*) FROM saas_order WHERE method='bank' AND status='review'");
        if ($n) $add($out, 'bank-review', 'urgent', 'Havale bildirimi onay bekliyor', 'Bayi havale yaptığını bildirdi; tutarı bankada doğrulayıp onaylayın (abonelik veya ek paket açılır).', $n, 'odeme-kanallari');
        $n = $one("SELECT COUNT(*) FROM saas_order WHERE method='bank' AND status='pending' AND created_at<?", [time() - 3 * 86400]);
        if ($n) $add($out, 'bank-pending', 'warn', 'Ödenmemiş havale siparişi (3+ gün)', 'Sipariş verilmiş ama ödeme bildirimi gelmemiş; bayiyle iletişime geçin.', $n, 'odeme-kanallari');
        $n = $one("SELECT COUNT(*) FROM clinic_lead WHERE stage='new'");
        if ($n) $add($out, 'leads', 'urgent', 'Yeni demo başvurusu', 'Değerlendirilmeyi bekleyen başvurular.', $n, 'basvurular');
        $n = $one("SELECT COUNT(*) FROM clinic_web_site WHERE custom_host IS NOT NULL AND host_live=0 AND domain_request_at>0");
        if ($n) $add($out, 'web-domain', 'urgent', 'Alan adı kurulum talebi', 'Bayi alan adını web sitesine bağlamak istiyor; cPanel adımları talepler sayfasında.', $n, 'web-siteleri');
        $n = (new YearInfoRequest($this->db))->openCount();
        if ($n) $add($out, 'year-info', 'urgent', 'Yenilikler için bilgi talebi', 'Yıl Özeti\'nden bilgi isteyen bayi kullanıcıları; arayıp "Arandı" olarak işaretleyin.', $n, 'bilgi-talepleri');
        $n = $one("SELECT COUNT(*) FROM clinic_support WHERE status='Açık'");
        if ($n) $add($out, 'support', 'urgent', 'Açık destek talebi', 'Yanıt bekleyen bayi talepleri.', $n, 'destek');
        $n = $one("SELECT COUNT(DISTINCT s.partner_id) FROM clinic_subscription s JOIN partner_account p ON p.id=s.partner_id AND p.active=1
            WHERE s.kind NOT IN ('trial','upgrade') AND s.ends_on BETWEEN ? AND ? AND NOT EXISTS (SELECT 1 FROM clinic_subscription x WHERE x.partner_id=s.partner_id AND x.starts_on>s.ends_on)", [$today, $soon]);
        if ($n) $add($out, 'renewals', 'warn', 'Aboneliği 30 gün içinde bitecek bayi', 'Yenileme planlanmamış; hatırlatma otomatik gider, isterseniz arayın.', $n, 'abonelikler');
        $n = $one("SELECT COUNT(DISTINCT s.partner_id) FROM clinic_subscription s JOIN partner_account p ON p.id=s.partner_id AND p.active=1
            WHERE s.kind='trial' AND s.ends_on BETWEEN ? AND ?", [$today, (new \DateTimeImmutable('today', $tz))->modify('+7 days')->format('Y-m-d')]);
        if ($n) $add($out, 'trials', 'warn', 'Demosu 7 gün içinde bitecek bayi', 'Satışa dönüştürmek için görüşme planlayın.', $n, 'abonelikler');
        $n = $one("SELECT COUNT(*) FROM partner_account p WHERE p.active=1 AND NOT EXISTS (SELECT 1 FROM clinic_subscription s WHERE s.partner_id=p.id AND s.starts_on<=? AND s.ends_on>=?)", [$today, $today]);
        if ($n) $add($out, 'no-term', 'warn', 'Aktif aboneliği olmayan bayi', 'Süresi dolmuş veya hiç dönem tanımlanmamış bayiler.', $n, 'abonelikler');
        $n = $one("SELECT COUNT(*) FROM identity_membership m JOIN partner_account p ON p.id=m.partner_id WHERE m.role='dealer' AND m.status='pending'");
        if ($n) $add($out, 'dealer-pending', 'warn', 'Aktivasyonu tamamlanmamış bayi yöneticisi', 'Davet bağlantısını açmamış bayi hesapları.', $n, 'bayiler');
        // Kurulum eksikleri
        $pay = (new SaasPayment($this->db, (string)($config['encryptionKey'] ?? ''), $config))->methods();
        if (!$pay['card']) $add($out, 'paytr', 'setup', 'Kartla ödeme (TEB Sanal POS) kapalı', 'Bayiler paket ve ek paketi kartla satın alamaz. Ödeme Kanalları’ndan TEB bilgilerini girin.', 0, 'odeme-kanallari');
        if (!$pay['bank']) $add($out, 'bank', 'setup', 'Havale ile satış kapalı', 'Mağaza havale bilgilerini (IBAN) girin.', 0, 'magaza-banka');
        try { $smtp = (new Notifications($this->db, (string)($config['encryptionKey'] ?? '')))->settings()['smtpEnabled'] ?? false; } catch (\Throwable) { $smtp = false; }
        if (!$smtp) $add($out, 'smtp', 'setup', 'E-posta (SMTP) ayarı yok', 'Aktivasyon, şifre ve bildirim e-postaları gitmez.', 0, 'bildirimler');
        try { $cc = (new CenterContact($this->db, (string)($config['encryptionKey'] ?? '')))->settings(); } catch (\Throwable) { $cc = []; }
        $smsCenter = (new SmsProvider($this->db))->centerVia('sms') === 'netgsm';
        if (($cc['linePartner'] ?? '') === '' && !$smsCenter) $add($out, 'center-line', 'setup', 'Merkez SMS/WhatsApp hattı seçilmedi', 'Demo doğrulama kodu ve merkez uyarıları SMS ile gitmez. Telefon hattı seçin veya SMS ve WhatsApp Business sayfasından Netgsm\'i açın.', 0, 'merkez-iletisim');
        try { $sp = (new SmsProvider($this->db))->overview()['settings']; } catch (\Throwable) { $sp = []; }
        if (($sp['enabled'] ?? false) && ($sp['lastError'] ?? '') !== '' && time() - (int)($sp['lastErrorAt'] ?? 0) < 86400) $add($out, 'netgsm-error', 'setup', 'Netgsm SMS hatası', $sp['lastError'], 0, 'sms-whatsapp');
        try { $push = (new AppPush($this->db, $config))->status(); } catch (\Throwable) { $push = ['fcm' => false, 'apns' => false]; }
        if (!$push['fcm'] || !$push['apns']) $add($out, 'push', 'setup', 'Mobil bildirim anahtarları eksik', (!$push['fcm'] ? 'Android (FCM) ' : '').(!$push['apns'] ? 'iOS (APNs) ' : '').'ayarlanmadı; web bildirimi çalışır.', 0, 'uygulamalar');
        $noPrice = count(array_filter((new AddonPackages($this->db))->catalog(true), static fn($r) => $r['amount'] === null));
        if ($noPrice) $add($out, 'addon-price', 'setup', 'Fiyatı girilmemiş ek paket', 'Fiyatsız paketler bayi mağazasında görünmez.', $noPrice, 'ek-paketler');
        $order = ['urgent' => 0, 'warn' => 1, 'setup' => 2];
        usort($out, static fn($a, $b) => $order[$a['tone']] <=> $order[$b['tone']]);
        return $out;
    }

    public function overview(): array
    {
        $metrics = $this->db->query("SELECT
            (SELECT COUNT(*) FROM partner_account) AS partners,
            (SELECT COUNT(*) FROM partner_account WHERE active=1) AS active,
            (SELECT COUNT(*) FROM identity_membership WHERE status='active' AND role<>'customer') AS team,
            (SELECT COUNT(*) FROM clinic_lead WHERE stage='new') AS applications,
            (SELECT COUNT(*) FROM clinic_support WHERE status='Açık') AS support")->fetch();
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Istanbul'));
        $query = $this->db->prepare('SELECT COUNT(DISTINCT partner_id) FROM clinic_subscription WHERE starts_on<=? AND ends_on>=?');
        $query->execute([$today->format('Y-m-d'),$today->format('Y-m-d')]);
        $metrics['subscriptions'] = (int)$query->fetchColumn();
        $query = $this->db->prepare("SELECT COALESCE(SUM(amount_cents),0) FROM finance_entry WHERE entry_date=? AND source_type IN ('sales','collections','sales_void','collections_void')");
        $query->execute([$today->format('Y-m-d')]);
        $metrics['receipts'] = (int)$query->fetchColumn();
        $daily = $this->db->prepare("SELECT DATE(created_at) AS day,COUNT(*) AS total FROM clinic_lead WHERE created_at>=? GROUP BY DATE(created_at)");
        $daily->execute([$today->modify('-29 days')->format('Y-m-d')]);
        $stages = $this->db->query('SELECT stage, COUNT(*) AS total FROM clinic_lead GROUP BY stage')->fetchAll();
        return ['metrics'=>$metrics,'day'=>$today->format('Y-m-d'),'daily'=>$daily->fetchAll(),'stages'=>$stages];
    }

    public function savePermissions(array $actor, object $input): void
    {
        $partner = $input->partnerId ?? null;
        $member = $input->membershipId ?? null;
        if (!is_string($partner) || !is_string($member) || !is_object($input->modules ?? null)) {
            throw new RuntimeException('Bayi, üyelik ve izinleri kontrol edin.',422);
        }
        $this->db->beginTransaction();
        try {
            $query = $this->db->prepare('SELECT id FROM partner_account WHERE id=? FOR UPDATE');
            $query->execute([$partner]);
            if (!$query->fetchColumn()) throw new RuntimeException('Bayi bulunamadı.',404);
            $query = $this->db->prepare("SELECT role FROM identity_membership WHERE id=? AND partner_id=?
                AND role IN ('branch','staff','customer') AND status IN ('active','pending') FOR UPDATE");
            $query->execute([$member,$partner]);
            $role = $query->fetchColumn();
            if (!$role) throw new RuntimeException('Düzenlenebilir üyelik bulunamadı.',404);
            $modules = IdentityApi::grants($role,$input->modules);
            $this->db->prepare('UPDATE identity_membership SET modules=? WHERE id=? AND partner_id=?')->execute([$modules,$member,$partner]);
            $this->db->prepare('DELETE FROM identity_session WHERE membership_id=?')->execute([$member]);
            $this->audit($actor['account_id'],'membership.permissions',$member);
            $this->db->commit();
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    public function create(array $actor,object $input,int $now,bool $audit=true): array
    {
        $name=$input->name ?? ''; $phone=is_string($input->phone ?? null)?DealerLogin::normalizePhone($input->phone):'';
        $email=is_string($input->email ?? null)?strtolower(trim($input->email)):'';
        if(!is_string($name)||trim($name)===''||strlen($name)>160||!$phone||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254) throw new RuntimeException('Bayi adı, telefon ve e-posta gerekli.',422);
        $state=json_decode(file_get_contents(dirname(__DIR__).'/initial-workspace.json'));
        $state->preferences->clinic=$name;$state->branches[0]->name='Merkez';$state->branches[0]->city='';
        $ownsTransaction=!$this->db->inTransaction();
        if ($ownsTransaction) $this->db->beginTransaction();
        try {
            $partner=bin2hex(random_bytes(16));$stamp=gmdate('c',$now);
            $this->db->prepare('INSERT INTO partner_account(id,code,name,email,phone,active,created_at,updated_at) VALUES (?,?,?,?,?,1,?,?)')->execute([$partner,strtoupper(substr($partner,0,12)),$name,$email,$phone,$stamp,$stamp]);
            // Yeni bayi SMS'i VetZimo SMS ile gönderir; kredi bitince telefon hattına kendiliğinden geçmez.
            // Telefon hattını isteyen bayi Telefon Bağlantısı › Ayarlar'dan kendisi seçer (eski bayilere dokunulmaz).
            $this->db->prepare('INSERT IGNORE INTO phone_gateway(partner_id,settings,updated_at) VALUES (?,?,?)')->execute([$partner,json_encode(['smsVia'=>'vetzimo','smsVzOnly'=>true]),$now]);
            // Önce ekle, sonra oku: olmayan satırı FOR UPDATE ile aramak boşluk kilidi alır ve eşzamanlı farklı telefonlarda kilitlenme yaratır.
            $this->db->prepare("INSERT IGNORE INTO identity_account(id,kind,identifier) VALUES (?,'phone',?)")->execute([bin2hex(random_bytes(16)),$phone]);
            $q=$this->db->prepare("SELECT id FROM identity_account WHERE kind='phone' AND identifier=? FOR UPDATE");$q->execute([$phone]);$account=$q->fetchColumn();
            $member=bin2hex(random_bytes(16));
            $this->db->prepare("INSERT INTO identity_membership(id,account_id,partner_id,role,name,modules,status) VALUES (?,?,?,'dealer',?,'{}','pending')")->execute([$member,$account,$partner,$name]);
            (new WorkspaceRepository($this->db))->save('partner:'.$partner, 0, $state);
            $token=bin2hex(random_bytes(32));
            $this->db->prepare('INSERT INTO identity_activation(token_hash,membership_id,expires) VALUES (?,?,?)')->execute([hash('sha256',$token),$member,$now+259200]);
            if ($audit) $this->audit($actor['account_id'],'partner.created',$partner);
            else $this->db->prepare('INSERT INTO clinic_audit(partner_id,account_id,action) VALUES (?,?,?)')->execute([$partner,$account,'partner.auto-demo']);
            if ($ownsTransaction) $this->db->commit();
            return ['id'=>$partner,'link'=>'/app#aktivasyon/'.$token,'name'=>$name,'phone'=>$phone,'email'=>$email];
        } catch(\Throwable $e){if ($ownsTransaction) $this->db->rollBack();throw $e;}
    }
    /**
     * Bayi yöneticisi hesabını henüz etkinleştirmediyse yeni aktivasyon bağlantısı (3 gün). Önceki bağlantılar geçersiz olur;
     * etkinleştirilmiş hesapta bağlantı üretilmez (giriş için "Şifremi unuttum" kullanılır). Gönderimi çağıran yapar.
     * @return array{id:string,link:string,name:string,phone:string,email:string}
     */
    public function reissueActivation(array $actor,string $partnerId,int $now): array
    {
        if(!preg_match('/\A[a-f0-9]{32}\z/',$partnerId)) throw new RuntimeException('Bayi seçin.',422);
        $own=!$this->db->inTransaction();
        if($own) $this->db->beginTransaction();
        try {
            $q=$this->db->prepare('SELECT id,name,email,phone,active FROM partner_account WHERE id=? FOR UPDATE');$q->execute([$partnerId]);$p=$q->fetch();
            if(!$p) throw new RuntimeException('Bayi bulunamadı.',404);
            if(!(int)$p['active']) throw new RuntimeException('Bayi pasif; önce bayiyi etkinleştirin.',409);
            $q=$this->db->prepare("SELECT m.id,m.status,a.identifier AS phone FROM identity_membership m JOIN identity_account a ON a.id=m.account_id WHERE m.partner_id=? AND m.role='dealer' ORDER BY m.status='pending' DESC LIMIT 1 FOR UPDATE");
            $q->execute([$partnerId]);$m=$q->fetch();
            if(!$m) throw new RuntimeException('Bayi yöneticisi üyeliği bulunamadı.',404);
            if($m['status']!=='pending') throw new RuntimeException('Bayi yöneticisi hesabını zaten etkinleştirmiş. Giriş yapamıyorsa giriş ekranındaki "Şifremi unuttum" ile telefonundan yeni şifre alabilir.',409);
            // Kötüye kullanım sınırı: aynı bayiye 10 dakikada en çok 3 yeni bağlantı.
            $c=$this->db->prepare("SELECT COUNT(*) FROM center_audit WHERE action='partner.activation.resent' AND target_id=? AND created_at>FROM_UNIXTIME(?)");
            $c->execute([$partnerId,$now-600]);
            if((int)$c->fetchColumn()>=3) throw new RuntimeException('Bu bayiye kısa sürede çok fazla bağlantı gönderildi; birkaç dakika sonra tekrar deneyin.',429);
            $this->db->prepare('UPDATE identity_activation SET used=1 WHERE membership_id=?')->execute([$m['id']]);
            $token=bin2hex(random_bytes(32));
            $this->db->prepare('INSERT INTO identity_activation(token_hash,membership_id,expires) VALUES (?,?,?)')->execute([hash('sha256',$token),$m['id'],$now+259200]);
            $this->audit($actor['account_id'],'partner.activation.resent',$partnerId);
            if($own) $this->db->commit();
            return ['id'=>$partnerId,'link'=>'/app#aktivasyon/'.$token,'name'=>(string)$p['name'],'phone'=>(string)($p['phone']?:$m['phone']),'email'=>(string)$p['email']];
        } catch(\Throwable $e){ if($own&&$this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }
    public function toggle(array $actor,object $input,int $now): void
    {
        if(!is_string($input->partnerId ?? null)||!is_bool($input->active ?? null)) throw new RuntimeException('Bayi durumu geçersiz.',422);
        $this->db->beginTransaction();
        try {
            $q=$this->db->prepare('SELECT id FROM partner_account WHERE id=? FOR UPDATE');$q->execute([$input->partnerId]);if(!$q->fetch())throw new RuntimeException('Bayi bulunamadı.',404);
            $this->db->prepare('UPDATE partner_account SET active=?,updated_at=? WHERE id=?')->execute([(int)$input->active,gmdate('c',$now),$input->partnerId]);
            if(!$input->active) $this->db->prepare('DELETE s FROM identity_session s JOIN identity_membership m ON m.id=s.membership_id WHERE m.partner_id=?')->execute([$input->partnerId]);
            $this->audit($actor['account_id'],$input->active?'partner.enabled':'partner.disabled',$input->partnerId);$this->db->commit();
        } catch(\Throwable $e){$this->db->rollBack();throw $e;}
    }
    public function audit(string $account,string $action,string $target=''): void
    {
        $this->db->prepare('INSERT INTO center_audit(account_id,action,target_id) VALUES (?,?,?)')->execute([$account,$action,$target]);
    }

    /** Bayi hoş geldin mesajı: kullanıcı adı (telefon), tek kullanımlık bağlantı (şifre belirleme + sözleşme imzası). */
    public static function welcomeText(string $name, string $phone, string $url): string
    {
        $local='0'.substr(preg_replace('/\D/','',$phone),-10);
        return "VetZimo'ya hoş geldiniz, ".$name."!\n\nKullanıcı adınız: ".$local." (cep telefonunuz)\n".
            "Hesabınızı açmak için bağlantıya dokunun; şifrenizi belirleyip VetZimo Kullanım Sözleşmesini okuyup imzalayın. Sözleşme imzalanmadan hesap (deneme dahil) açılmaz.\n".
            $url."\n\nBağlantı tek kullanımlıktır ve 72 saat geçerlidir. Kimseyle paylaşmayın.";
    }
}
