<?php
declare(strict_types=1);

namespace VetNet\Cpanel;

use PDO;
use RuntimeException;

/**
 * İmzalı muayene (SOAP) kaydı: hekim imzaladığında klinik alanlar kilitlenir ve içerik özeti (SHA-256) saklanır.
 * İmzadan sonra değişiklik yalnız "düzeltme eki" ile yapılır; ekler sıralı, imzalı ve silinemez.
 */
final class ClinicalRecord
{
    public const LOCKED = ['patient', 'date', 'title', 'clinician', 'weight', 'temperature', 'pulse', 'respiratory', 'mucous', 'crt', 'hydration',
        'bcs', 'mcs', 'pain', 'symptoms', 'complaint', 'findings', 'assessment', 'problems', 'differentials', 'tests', 'plan', 'dental', 'dentalNote'];
    public const META = ['signedAt', 'signedBy', 'signHash', 'addenda'];

    public function __construct(private PDO $db) {}

    public static function digest(object $exam): string
    {
        $data = [];
        foreach (self::LOCKED as $key) $data[$key] = is_scalar($exam->$key ?? null) ? trim((string)$exam->$key) : ($exam->$key ?? '');
        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function same($a, $b): bool
    {
        $norm = static fn($v) => is_scalar($v) || $v === null ? trim((string)$v) : json_encode($v, JSON_UNESCAPED_UNICODE);
        return $norm($a) === $norm($b);
    }

    /** Kayıt doğrulaması: imzalı muayenenin kilitli alanları ve imza bilgileri normal kayıtla değiştirilemez. */
    public static function enforce(object $next, array $priorById): void
    {
        $present = []; foreach ($next->exams ?? [] as $row) $present[$row->id] = true;
        $patients = []; foreach ($next->patients ?? [] as $p) $patients[$p->id] = true;
        foreach ($priorById as $id => $prior) {
            if (!empty($prior->signedAt) && !isset($present[$id]) && isset($patients[$prior->patient ?? ''])) {
                throw new RuntimeException('İmzalı muayene silinemez; gerekirse düzeltme eki ekleyin.', 409);
            }
        }
        foreach ($next->exams ?? [] as $row) {
            $prior = $priorById[$row->id] ?? null;
            if (!$prior || empty($prior->signedAt)) {
                // İmza yalnız imza ucundan atılır; istemciden gelen imza alanları yok sayılır.
                foreach (self::META as $key) unset($row->$key);
                if ($prior) foreach (self::META as $key) if (isset($prior->$key)) $row->$key = $prior->$key;
                continue;
            }
            foreach (self::LOCKED as $key) {
                if (!self::same($row->$key ?? '', $prior->$key ?? '')) {
                    throw new RuntimeException('Bu muayene imzalandı ve kilitlendi; değişikliği “Düzeltme eki” olarak ekleyin.', 409);
                }
            }
            foreach (self::META as $key) $row->$key = $prior->$key ?? null;
        }
    }

    public static function signedIds(object $state): array
    {
        $out = [];
        foreach ($state->exams ?? [] as $e) if (!empty($e->signedAt)) $out[$e->id] = true;
        return $out;
    }

    private static function who(array $actor): string
    {
        return (string)(($actor['name'] ?? '') !== '' ? $actor['name'] : ($actor['identifier'] ?? 'Personel'));
    }

    private function locked(WorkspaceRepository $repository, array $actor, string $scope, callable $fn, string $audit): array
    {
        if (!hash_equals($actor['membership_id'], $scope)) throw new RuntimeException('Çalışma alanı oturumu değişti.', 409);
        $this->db->beginTransaction();
        try {
            $workspace = 'partner:'.$actor['partner_id'];
            $lock = $this->db->prepare('SELECT revision FROM clinic_workspace WHERE user_id=? FOR UPDATE');
            $lock->execute([$workspace]);
            $head = (int)$lock->fetchColumn();
            $current = $repository->load($workspace);
            if ($head < 1 || $current['revision'] !== $head) throw new RuntimeException('Kayıtlar güncellendi. Sayfayı yenileyip tekrar deneyin.', 409);
            $result = $fn($current['state']);
            $saved = $repository->save($workspace, $head, $current['state']);
            if ($saved === null) throw new RuntimeException('Kayıtlar güncellendi. Sayfayı yenileyip tekrar deneyin.', 409);
            $this->db->prepare('INSERT INTO clinic_audit(partner_id,account_id,action,revision) VALUES (?,?,?,?)')
                ->execute([$actor['partner_id'], $actor['account_id'] ?? '', $audit, $saved]);
            $this->db->commit();
            return $result + ['revision' => $saved, 'since' => $head];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private static function exam(object $state, array $actor, string $id): object
    {
        foreach ($state->exams ?? [] as $e) {
            if (($e->id ?? '') !== $id) continue;
            if ($actor['role'] !== 'dealer' && ($e->branch ?? '') !== ($actor['branch_id'] ?? '')) break;
            return $e;
        }
        throw new RuntimeException('Muayene bulunamadı.', 404);
    }

    private static function guard(array $actor): void
    {
        if (!ClinicAccess::allowed($actor, 'exams', true)) throw new RuntimeException('Muayene kaydı için yazma yetkiniz yok.', 403);
        if (!ClinicAccess::feature($actor, 'soap', true)) throw new RuntimeException('Gelişmiş SOAP ve imzalı muayene paketinizde kapalı.', 403);
    }

    public function act(WorkspaceRepository $repository, array $actor, string $scope, object $input, int $now): array
    {
        self::guard($actor);
        $id = $input->exam ?? null;
        if (!is_string($id) || !preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $id)) throw new RuntimeException('Muayene seçin.', 422);
        $at = (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d H:i');
        $who = self::who($actor);
        $action = $input->action ?? '';
        if ($action === 'sign') {
            if (($input->confirm ?? null) !== true) throw new RuntimeException('İmzalamayı onaylayın.', 422);
            return $this->locked($repository, $actor, $scope, function (object $state) use ($actor, $id, $at, $who) {
                $e = self::exam($state, $actor, $id);
                if (!empty($e->signedAt)) throw new RuntimeException('Bu muayene zaten imzalı.', 409);
                if (trim((string)($e->assessment ?? '')) === '' && trim((string)($e->findings ?? '')) === '') {
                    throw new RuntimeException('İmzalamadan önce muayene bulguları veya değerlendirme/tanı alanını doldurun.', 422);
                }
                $e->status = 'Tamamlandı';
                $e->signedAt = $at;
                $e->signedBy = $who;
                $e->signHash = self::digest($e);
                $e->addenda = '[]';
                return ['exam' => $id, 'signedAt' => $at, 'signedBy' => $who];
            }, 'Muayene imzalandı');
        }
        if ($action === 'addendum') {
            $text = trim((string)($input->text ?? ''));
            if (mb_strlen($text) < 3 || mb_strlen($text) > 4000) throw new RuntimeException('Düzeltme eki 3–4000 karakter olmalı.', 422);
            return $this->locked($repository, $actor, $scope, function (object $state) use ($actor, $id, $at, $who, $text) {
                $e = self::exam($state, $actor, $id);
                if (empty($e->signedAt)) throw new RuntimeException('Düzeltme eki yalnız imzalı muayeneye eklenir; imzasız muayeneyi doğrudan düzenleyin.', 422);
                $list = self::addenda($e);
                $prev = $list ? (string)(end($list)->hash ?? '') : (string)($e->signHash ?? '');
                $list[] = (object)['at' => $at, 'by' => $who, 'text' => $text, 'hash' => hash('sha256', $prev.'|'.$at.'|'.$who.'|'.$text)];
                $e->addenda = json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                return ['exam' => $id, 'count' => count($list)];
            }, 'Muayeneye düzeltme eki');
        }
        throw new RuntimeException('İşlem geçersiz.', 422);
    }

    /** Düzeltme ekleri kayıtta JSON metni olarak tutulur (tüm kayıt alanları metindir). */
    public static function addenda(object $exam): array
    {
        $list = json_decode((string)($exam->addenda ?? '[]'));
        return is_array($list) ? $list : [];
    }

    /** İmza zincirinin bütünlüğü (içerik özeti + eklerin sıralı özetleri). */
    public static function verify(object $exam): bool
    {
        if (empty($exam->signedAt)) return false;
        if (!hash_equals((string)($exam->signHash ?? ''), self::digest($exam))) return false;
        $prev = (string)$exam->signHash;
        foreach (self::addenda($exam) as $a) {
            $h = hash('sha256', $prev.'|'.($a->at ?? '').'|'.($a->by ?? '').'|'.($a->text ?? ''));
            if (!hash_equals($h, (string)($a->hash ?? ''))) return false;
            $prev = $h;
        }
        return true;
    }
}
