<?php
declare(strict_types=1);

/**
 * 기기 연결 (다른 알지로 노트 = 로컬 모드 PC 가 이 서버의 노트를 붙여 쓰기).
 * 설계: docs/설계_원격연결.md
 *
 * 흐름 ("기기 연결" 방식, 서버가 PC 쪽 주소로 되돌려 보내지 않음)
 *   1) PC(서버끼리)  POST connect.php?a=start {device}  → {req(비밀), code(눈으로 맞춰 보는 값), url}
 *   2) 사람이 브라우저로 url(connect.php?code=…) 을 열고 로그인 → 허용
 *   3) PC(서버끼리)  POST connect.php?a=poll {req}      → 허용되면 {token} (한 번만)
 *   4) PC 는 이후 api.php·file.php 를 Authorization: Bearer <token> 으로 부른다
 *
 * 저장
 *   data/auth/<사용자>.devices.json : 연결된 기기 [ {id, name, hash(토큰 비밀의 sha256), created, used, ip} ]
 *   data/connect/requests.json      : 진행 중인 연결 요청 (5분 유효)
 * 토큰 모양: rgn1.<사용자>.<기기id>.<비밀>  — 비밀은 서버에 해시로만 남는다.
 * 90일 동안 안 쓴 기기는 저절로 끊기고, 아이디·암호를 바꾸면 그 사용자의 기기는 모두 끊긴다(Auth::setPassword).
 */
final class Connect
{
    public const IDLE_DAYS = 90;
    public const REQ_TTL = 300;          // 연결 요청 유효 시간(초)
    private const START_LIMIT = 20;      // 같은 주소에서 10분에 만들 수 있는 요청 수
    private const CODE_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // 헷갈리는 0 O 1 I 뺌

    /** 이 서버가 기기 연결을 받는지 (설정 connect_allow => false 로 끔) */
    public static function enabled(): bool
    {
        return config('connect_allow', true) !== false;
    }

    // ---------- 연결된 기기 ----------

    private static function devFile(string $uid): string
    {
        $d = DATA_DIR . '/auth';
        if (!is_dir($d)) mkdir($d, 0700, true);
        return $d . '/' . $uid . '.devices.json';
    }

    /** 연결된 기기 목록 (오래 안 쓴 기기는 빼고) */
    public static function devices(string $uid): array
    {
        $f = self::devFile($uid);
        $list = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
        $live = array_values(array_filter($list, fn($d) => (int)($d['used'] ?? $d['created'] ?? 0) > time() - self::IDLE_DAYS * 86400));
        if (count($live) !== count($list)) self::saveDevices($uid, $live);
        return $live;
    }

    private static function saveDevices(string $uid, array $list): void
    {
        atomic_write(self::devFile($uid), json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /** 새 기기 토큰 발급 → 토큰 문자열 (이때 한 번만 알 수 있음) */
    public static function issue(string $uid, string $name, string $ip): string
    {
        $id = bin2hex(random_bytes(6));
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $list = self::devices($uid);
        $list[] = ['id' => $id, 'name' => $name, 'hash' => hash('sha256', $secret), 'created' => time(), 'used' => time(), 'ip' => $ip];
        self::saveDevices($uid, $list);
        return "rgn1.$uid.$id.$secret";
    }

    /** 토큰이 맞으면 current_user() 모양의 사용자, 아니면 null */
    public static function userFromToken(string $token): ?array
    {
        if (!self::enabled()) return null;
        if (!preg_match('/^rgn1\.([a-z0-9_-]{1,40})\.([0-9a-f]{12})\.([A-Za-z0-9_-]{43})$/', $token, $m)) return null;
        [, $uid, $id, $secret] = $m;
        $acc = Auth::accounts()[$uid] ?? null;
        if ($acc === null) return null;                     // 설정에서 계정을 빼면 바로 막힘
        $list = self::devices($uid);
        foreach ($list as $i => $d) {
            if (($d['id'] ?? '') !== $id) continue;
            if (!hash_equals((string)($d['hash'] ?? ''), hash('sha256', $secret))) return null;
            // 마지막 사용 시각은 10분에 한 번만 적는다(요청마다 파일 쓰기 방지)
            $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            if ((int)($d['used'] ?? 0) < time() - 600 || ($d['ip'] ?? '') !== $ip) {
                $list[$i]['used'] = time();
                $list[$i]['ip'] = $ip;
                try { self::saveDevices($uid, $list); } catch (Throwable) {}
            }
            return ['uid' => $uid, 'method' => 'device', 'ident' => $id, 'device' => (string)($d['name'] ?? ''),
                    'name' => (string)($acc['name'] ?? $uid), 'email' => '', 'picture' => '', 'must_change' => false];
        }
        return null;
    }

    public static function revoke(string $uid, string $id): bool
    {
        $list = self::devices($uid);
        $left = array_values(array_filter($list, fn($d) => ($d['id'] ?? '') !== $id));
        if (count($left) === count($list)) return false;
        self::saveDevices($uid, $left);
        return true;
    }

    /** 모두 끊기 → 끊은 개수 */
    public static function revokeAll(string $uid): int
    {
        $f = self::devFile($uid);
        if (!is_file($f)) return 0;
        $n = count(self::devices($uid));
        self::saveDevices($uid, []);
        return $n;
    }

    /** 화면용 목록 (해시 빼고) */
    public static function deviceList(string $uid): array
    {
        return array_map(fn($d) => ['id' => (string)$d['id'], 'name' => (string)($d['name'] ?? ''), 'created' => (int)($d['created'] ?? 0),
                                    'used' => (int)($d['used'] ?? 0), 'ip' => (string)($d['ip'] ?? '')], self::devices($uid));
    }

    // ---------- 연결 요청 ----------

    /** requests.json 을 잠그고 고친다. $fn(array &$r) 의 반환값을 돌려줌 */
    private static function requests(callable $fn): mixed
    {
        $d = DATA_DIR . '/connect';
        if (!is_dir($d)) mkdir($d, 0700, true);
        $fp = fopen($d . '/requests.json', 'c+');
        if (!$fp) throw new RuntimeException('연결 요청 파일을 열 수 없습니다');
        try {
            flock($fp, LOCK_EX);
            $r = json_decode((string)stream_get_contents($fp), true) ?: [];
            $r += ['req' => [], 'ip' => []];
            // 오래된 것 정리: 요청은 유효 시간 + 5분(허용됐지만 아직 안 가져간 것 포함), 주소별 횟수는 10분
            $r['req'] = array_filter($r['req'], fn($q) => (int)$q['created'] > time() - self::REQ_TTL - 300);
            foreach ($r['ip'] as $k => $t) {
                $r['ip'][$k] = array_values(array_filter((array)$t, fn($x) => $x > time() - 600));
                if (!$r['ip'][$k]) unset($r['ip'][$k]);
            }
            $out = $fn($r);
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string)json_encode($r, JSON_UNESCAPED_UNICODE));
            fflush($fp);
            return $out;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    public static function cleanName(string $s): string
    {
        $s = trim((string)preg_replace('/[\x00-\x1F\x7F<>]+/u', ' ', $s));
        return mb_substr($s !== '' ? $s : '이름 없는 기기', 0, 40);
    }

    /** 요청 만들기 (서버끼리) → [req, code] */
    public static function start(string $device, string $ip): array
    {
        return self::requests(function (array &$r) use ($device, $ip) {
            if (count($r['ip'][$ip] ?? []) >= self::START_LIMIT) throw new RuntimeException('연결 요청이 너무 많습니다. 잠시 뒤 다시 하세요.');
            $r['ip'][$ip][] = time();
            $req = bin2hex(random_bytes(24));
            do {
                $c = '';
                for ($i = 0; $i < 8; $i++) $c .= self::CODE_CHARS[random_int(0, strlen(self::CODE_CHARS) - 1)];
                $code = substr($c, 0, 4) . '-' . substr($c, 4);
            } while (array_filter($r['req'], fn($q) => $q['code'] === $code));
            $r['req'][hash('sha256', $req)] = ['code' => $code, 'device' => self::cleanName($device), 'ip' => $ip,
                                               'created' => time(), 'status' => 'pending'];
            return ['req' => $req, 'code' => $code];
        });
    }

    public static function normCode(string $code): string
    {
        $c = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $code));
        return strlen($c) === 8 ? substr($c, 0, 4) . '-' . substr($c, 4) : '';
    }

    /** 확인 코드로 찾기 (허용 화면) → 요청 정보 또는 null (만료·처리됨 포함) */
    public static function find(string $code): ?array
    {
        $code = self::normCode($code);
        if ($code === '') return null;
        return self::requests(function (array &$r) use ($code) {
            foreach ($r['req'] as $q) {
                if ($q['code'] === $code) return $q + ['expired' => (int)$q['created'] < time() - self::REQ_TTL];
            }
            return null;
        });
    }

    /** 허용·거절 (허용 화면에서, 로그인한 사용자) → 결과 상태 */
    public static function decide(string $code, string $uid, bool $allow): string
    {
        $code = self::normCode($code);
        return self::requests(function (array &$r) use ($code, $uid, $allow) {
            foreach ($r['req'] as $k => $q) {
                if ($q['code'] !== $code) continue;
                if ($q['status'] !== 'pending') return $q['status'];
                if ((int)$q['created'] < time() - self::REQ_TTL) return 'expired';
                if (!$allow) { $r['req'][$k]['status'] = 'denied'; return 'denied'; }
                $r['req'][$k]['status'] = 'approved';
                $r['req'][$k]['uid'] = $uid;   // 토큰은 PC 가 가져갈 때(poll) 만든다 → 파일에 평문 토큰이 남지 않음
                return 'approved';
            }
            return 'expired';
        });
    }

    /** 기다리기 (서버끼리) → ['status'=>pending|approved|denied|expired, 'token'?, 'uid'?] 토큰은 한 번만 */
    public static function poll(string $req): array
    {
        $key = hash('sha256', $req);
        return self::requests(function (array &$r) use ($key) {
            $q = $r['req'][$key] ?? null;
            if ($q === null) return ['status' => 'expired'];
            if ($q['status'] === 'approved') {
                unset($r['req'][$key]);
                $uid = (string)$q['uid'];
                if (!isset(Auth::accounts()[$uid])) return ['status' => 'denied'];
                return ['status' => 'approved', 'uid' => $uid, 'token' => self::issue($uid, (string)$q['device'], (string)$q['ip'])];
            }
            if ($q['status'] === 'denied') { unset($r['req'][$key]); return ['status' => 'denied']; }
            if ((int)$q['created'] < time() - self::REQ_TTL) { unset($r['req'][$key]); return ['status' => 'expired']; }
            return ['status' => 'pending'];
        });
    }
}
