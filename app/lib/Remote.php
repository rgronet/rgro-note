<?php
declare(strict_types=1);

/**
 * 원격 서버 붙이기 (PC 쪽, 로컬 모드). 이 PC 의 알지로노트가 다른 알지로노트 서버에 "기기"로 연결해서 그 노트를 같이 쓴다.
 * 서버 쪽은 Connect.php · public/connect.php. 설계: docs/설계_원격연결.md
 *
 * 저장 (data 폴더, 웹 루트 밖)
 *   data/remotes/<사용자>.json          [ {key:r1, url, label, server, user:{uid,name}, token, added} … ]  (순서 = 사이드바 순서)
 *   data/remotes/<사용자>.pending.json  진행 중인 연결 {cid: {url, req, code, key, device, created}}
 * 연결 토큰은 화면(JavaScript)에 절대 내려보내지 않는다.
 */
final class Remote
{
    public const MIN_VERSION = '1.2.0';    // 붙일 수 있는 원격 서버의 최소 버전
    public const TIMEOUT = 8;

    /** 원격 붙이기를 쓸 수 있는지: 설정 remote_client (생략: 씀 — 로컬 모드 PC 도, 호스팅 서버도) */
    public static function enabled(): bool
    {
        return (bool)config('remote_client', true);
    }

    private static function file(string $uid, string $kind = ''): string
    {
        $d = DATA_DIR . '/remotes';
        if (!is_dir($d)) mkdir($d, 0700, true);
        return $d . '/' . $uid . ($kind !== '' ? '.' . $kind : '') . '.json';
    }

    private static function read(string $f): array
    {
        return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    }

    /** 원격 목록 (토큰 포함, 서버 안에서만) */
    public static function all(string $uid): array
    {
        return array_values(array_filter(self::read(self::file($uid)), fn($r) => !empty($r['key']) && !empty($r['url'])));
    }

    private static function save(string $uid, array $list): void
    {
        atomic_write(self::file($uid), json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function get(string $uid, string $key): ?array
    {
        foreach (self::all($uid) as $r) if ($r['key'] === $key) return $r;
        return null;
    }

    /** 화면용 (토큰 빼고) */
    public static function publicList(string $uid): array
    {
        return array_map(fn($r) => ['key' => $r['key'], 'url' => $r['url'], 'label' => (string)($r['label'] ?? ''), 'server' => (string)($r['server'] ?? ''),
                                    'user' => (array)($r['user'] ?? []), 'added' => (int)($r['added'] ?? 0)], self::all($uid));
    }

    /** 이 PC 의 기본 기기 이름 */
    public static function deviceName(): string
    {
        if (!local_mode()) {   // 호스팅 서버: 이 서버의 도메인
            $h = preg_replace('/:\d+$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
            return $h !== '' && preg_match('/^[a-z0-9.-]+$/', $h) ? $h : '알지로노트 서버';
        }
        $h = (string)(getenv('COMPUTERNAME') ?: gethostname() ?: '');
        return $h !== '' ? $h : '내 PC';
    }

    // ---------- 주소 ----------

    /**
     * 사람이 적은 주소 → https://도메인/경로/ (끝에 /). HTTPS 만.
     * 시험용으로 이 PC(localhost·127.0.0.1)는 http 도 허용, 설정 remote_allow_http => true 면 모두 허용(사내망 시험용).
     */
    public static function normUrl(string $in): string
    {
        $s = trim($in);
        if ($s === '') throw new RuntimeException('서버 주소를 적으세요');
        if (!preg_match('~^[a-z]+://~i', $s)) $s = 'https://' . $s;
        $p = parse_url($s);
        if (!$p || empty($p['host'])) throw new RuntimeException('서버 주소가 올바르지 않습니다');
        $scheme = strtolower((string)$p['scheme']);
        $host = strtolower((string)$p['host']);
        $local = in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
        if ($scheme !== 'https' && !($scheme === 'http' && (($local && local_mode()) || config('remote_allow_http') === true))) {
            throw new RuntimeException('원격 서버는 https:// 주소만 연결할 수 있습니다');
        }
        // 호스팅 서버에서는 서버 안쪽(사설망·localhost)으로 요청을 보내지 못하게 (설정 remote_allow_private 로 풀 수 있음)
        if (!local_mode() && config('remote_allow_private') !== true) self::checkPublicHost($host);
        $path = (string)($p['path'] ?? '/');
        if (preg_match('~\.php$~i', $path)) $path = dirname($path);   // …/index.php 를 적었으면 폴더로
        $path = '/' . trim(str_replace('\\', '/', $path), '/');
        $path = rtrim($path, '/') . '/';
        return $scheme . '://' . $host . (isset($p['port']) ? ':' . (int)$p['port'] : '') . $path;
    }

    /** 공인 주소로만: 사설·예약 주소(127.x, 10.x, 192.168.x, 169.254.x, ::1 …)로 풀리는 이름은 거절 */
    private static function checkPublicHost(string $host): void
    {
        $h = trim($host, '[]');
        $ips = filter_var($h, FILTER_VALIDATE_IP) ? [$h] : [];
        if (!$ips) {
            $ips = gethostbynamel($h) ?: [];
            foreach (@dns_get_record($h, DNS_AAAA) ?: [] as $r) if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
        }
        if (!$ips) throw new RuntimeException('서버 주소를 찾을 수 없습니다: ' . $host);
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new RuntimeException('이 서버 안쪽(사설망) 주소로는 연결할 수 없습니다');
            }
        }
    }

    // ---------- 요청 ----------

    public static function curlOpts(string $url, ?array $json, ?string $token, int $timeout): array
    {
        $h = ['Accept: application/json', 'User-Agent: RgroNote/' . APP_VERSION];
        if ($token !== null) { $h[] = 'Authorization: Bearer ' . $token; $h[] = 'X-Rgronote-Token: ' . $token; }
        $o = [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
              CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false, CURLOPT_ENCODING => ''];
        if ($json !== null) {
            $h[] = 'Content-Type: application/json';
            $o[CURLOPT_POST] = true;
            $o[CURLOPT_POSTFIELDS] = json_encode($json, JSON_UNESCAPED_UNICODE);
        }
        $o[CURLOPT_HTTPHEADER] = $h;
        return $o + curl_ca_opts();
    }

    /** 결과 해석 → ['status'=>HTTP 코드(0=연결 실패), 'data'=>배열|null, 'error'=>문구] */
    public static function result(string|false $body, int $status, string $cerr): array
    {
        if ($body === false || $status === 0) {
            $why = str_contains($cerr, 'certificate') ? ' (인증서 확인 실패)' : (str_contains($cerr, 'SSL') || str_contains($cerr, 'TLS') ? ' (보안 연결 실패 — 주소가 https 가 맞는지 확인)' : '');
            return ['status' => 0, 'data' => null, 'error' => '서버에 연결할 수 없습니다' . $why . ($cerr !== '' ? ': ' . $cerr : '')];
        }
        $d = json_decode($body, true);
        if (!is_array($d)) return ['status' => $status, 'data' => null, 'error' => '알지로노트 서버가 아니거나 응답이 이상합니다 (' . $status . ')'];
        return ['status' => $status, 'data' => $d, 'error' => ($d['ok'] ?? false) ? '' : (string)($d['error'] ?? '오류 ' . $status)];
    }

    public static function http(string $url, ?array $json = null, ?string $token = null, int $timeout = self::TIMEOUT): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('PHP curl 확장이 없어 원격 서버에 연결할 수 없습니다');
        $ch = curl_init();
        curl_setopt_array($ch, self::curlOpts($url, $json, $token, $timeout));
        $body = curl_exec($ch);
        return self::result($body, (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), curl_error($ch));
    }

    /** 원격 api.php 부르기 (3단계에서 화면 요청을 넘길 때) */
    public static function api(string $uid, string $key, string $action, array $query = [], ?array $json = null): array
    {
        $r = self::get($uid, $key);
        if (!$r) throw new RuntimeException('연결되지 않은 원격 서버입니다');
        $q = http_build_query(['a' => $action] + $query);
        return self::http($r['url'] . 'api.php?' . $q, $json, (string)$r['token']);
    }

    // ---------- 연결하기 ----------

    /** 알지로노트 서버인지·버전·연결을 받는지 확인 → hello 응답 */
    public static function hello(string $url): array
    {
        $r = self::http($url . 'connect.php?a=hello', null, null, 6);
        $d = $r['data'];
        if (!$d) {
            if ($r['status'] === 404) throw new RuntimeException('알지로노트 서버가 아니거나, 기기 연결을 모르는 옛 버전입니다(서버를 ' . self::MIN_VERSION . ' 이상으로 올려 주세요)');
            throw new RuntimeException($r['error']);
        }
        if (($d['app'] ?? '') !== 'rgro-note') throw new RuntimeException('알지로노트 서버가 아닙니다');
        if (version_compare((string)($d['version'] ?? '0'), self::MIN_VERSION, '<')) {
            throw new RuntimeException('원격 서버가 옛 버전(' . ($d['version'] ?? '?') . ')입니다. ' . self::MIN_VERSION . ' 이상으로 올려 주세요');
        }
        if (empty($d['connect'])) throw new RuntimeException('이 서버는 기기 연결을 받지 않도록 설정되어 있습니다');
        return $d;
    }

    private static function pending(string $uid): array
    {
        $p = self::read(self::file($uid, 'pending'));
        return array_filter($p, fn($x) => (int)($x['created'] ?? 0) > time() - 600);   // 10분 지난 것은 버림
    }

    private static function savePending(string $uid, array $p): void
    {
        atomic_write(self::file($uid, 'pending'), json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** 연결 시작 → ['cid', 'code', 'url'(허용 화면), 'server'(이름)]. $key 가 있으면 그 원격의 "다시 로그인" */
    public static function connectStart(string $uid, string $urlIn, string $device, string $key = ''): array
    {
        if ($key !== '') {
            $old = self::get($uid, $key);
            if (!$old) throw new RuntimeException('연결 목록에 없는 서버입니다');
            $urlIn = $old['url'];
        }
        $url = self::normUrl($urlIn);
        $h = self::hello($url);
        $device = Connect::cleanName($device !== '' ? $device : self::deviceName());
        $r = self::http($url . 'connect.php?a=start', ['device' => $device]);
        $d = $r['data'];
        if (!$d || empty($d['req']) || empty($d['code'])) throw new RuntimeException($r['error'] ?: '연결 요청을 만들지 못했습니다');
        // 허용 화면 주소: 원격이 알려 준 주소가 같은 서버일 때만 쓰고, 아니면 직접 만든다(프록시 뒤 서버 등)
        $verify = (string)($d['url'] ?? '');
        if (parse_url($verify, PHP_URL_HOST) !== parse_url($url, PHP_URL_HOST) || !str_starts_with($verify, 'http')) {
            $verify = $url . 'connect.php?code=' . rawurlencode((string)$d['code']);
        }
        $cid = bin2hex(random_bytes(8));
        $p = self::pending($uid);
        $p[$cid] = ['url' => $url, 'req' => (string)$d['req'], 'code' => (string)$d['code'], 'key' => $key,
                    'device' => $device, 'server' => (string)($h['name'] ?? ''), 'created' => time()];
        self::savePending($uid, $p);
        return ['cid' => $cid, 'code' => (string)$d['code'], 'url' => $verify, 'server' => (string)($h['name'] ?? ''),
                'expires_in' => (int)($d['expires_in'] ?? 300)];
    }

    /** 허용됐는지 확인 → ['status'=>pending|approved|denied|expired, 'remote'?(화면용)] */
    public static function connectPoll(string $uid, string $cid): array
    {
        $p = self::pending($uid);
        $x = $p[$cid] ?? null;
        if (!$x) return ['status' => 'expired'];
        $r = self::http($x['url'] . 'connect.php?a=poll', ['req' => $x['req']]);
        $d = $r['data'];
        if (!$d) return ['status' => 'pending', 'note' => $r['error']];   // 잠깐 끊긴 것일 수 있으니 계속 기다림
        $st = (string)($d['status'] ?? 'expired');
        if ($st === 'pending') return ['status' => 'pending'];
        unset($p[$cid]);
        self::savePending($uid, $p);
        if ($st !== 'approved' || empty($d['token'])) return ['status' => $st === 'denied' ? 'denied' : 'expired'];

        // 저장: 같은 서버·같은 계정이면 토큰만 바꿈(다시 로그인), 아니면 새로 더함
        $user = ['uid' => (string)($d['user']['uid'] ?? ''), 'name' => (string)($d['user']['name'] ?? '')];
        $server = (string)($d['server']['name'] ?? $x['server']);
        $list = self::all($uid);
        $found = null;
        foreach ($list as $i => $r0) {
            if (($x['key'] !== '' && $r0['key'] === $x['key']) || ($r0['url'] === $x['url'] && ($r0['user']['uid'] ?? '') === $user['uid'])) { $found = $i; break; }
        }
        if ($found !== null) {
            $list[$found] = ['url' => $x['url'], 'token' => (string)$d['token'], 'user' => $user, 'server' => $server] + $list[$found];
        } else {
            $n = 0;
            foreach ($list as $r0) $n = max($n, (int)substr((string)$r0['key'], 1));
            $host = (string)parse_url($x['url'], PHP_URL_HOST);
            $list[] = ['key' => 'r' . ($n + 1), 'url' => $x['url'], 'label' => $server !== '' ? $server : $host, 'server' => $server,
                       'user' => $user, 'token' => (string)$d['token'], 'added' => time()];
            $found = count($list) - 1;
        }
        self::save($uid, $list);
        $pub = self::publicList($uid);
        return ['status' => 'approved', 'remote' => $pub[$found] ?? null];
    }

    // ---------- 관리 ----------

    public static function rename(string $uid, string $key, string $label): void
    {
        $label = Connect::cleanName($label);
        $list = self::all($uid);
        foreach ($list as &$r) if ($r['key'] === $key) $r['label'] = $label;
        unset($r);
        self::save($uid, $list);
    }

    /** 사이드바 순서 바꾸기 (key 순서대로) */
    public static function reorder(string $uid, array $keys): void
    {
        $list = self::all($uid);
        $pos = fn($k) => ($i = array_search($k, $keys, true)) === false ? 999 : $i;
        usort($list, fn($a, $b) => $pos($a['key']) <=> $pos($b['key']));
        self::save($uid, $list);
    }

    /** 연결 끊기: 원격에 폐기를 부탁하고(실패해도) 이 PC 목록에서 지움 → 원격에서도 끊겼는지 */
    public static function remove(string $uid, string $key): bool
    {
        $r = self::get($uid, $key);
        if (!$r) return true;
        $revoked = false;
        try {
            $x = self::http($r['url'] . 'connect.php?a=revoke', [], (string)$r['token'], 5);
            $revoked = ($x['data']['ok'] ?? false) === true || ($x['data']['code'] ?? '') === 'token_invalid';   // 이미 끊긴 것도 끊긴 것
        } catch (Throwable) {}
        self::save($uid, array_filter(self::all($uid), fn($x) => $x['key'] !== $key));
        RemoteProxy::dropCache($uid, $key);   // 읽기 전용 사본도 지움
        return $revoked;
    }

    /**
     * 연결 상태 (여러 서버를 동시에, 서버마다 시간 제한) → [key => ['state'=>ok|login|offline|old, 'msg'=>…]]
     *   ok: 연결됨 / login: 다시 로그인 필요(토큰 끊김) / offline: 연결 안 됨 / old: 원격이 옛 버전
     */
    public static function status(string $uid, int $timeout = 5): array
    {
        $list = self::all($uid);
        if (!$list) return [];
        $mh = curl_multi_init();
        $hs = [];
        foreach ($list as $r) {
            $ch = curl_init();
            curl_setopt_array($ch, self::curlOpts($r['url'] . 'connect.php?a=me', [], (string)$r['token'], $timeout));
            curl_multi_add_handle($mh, $ch);
            $hs[$r['key']] = $ch;
        }
        do {
            $st = curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 0.5);
        } while ($running && $st === CURLM_OK);
        $out = [];
        foreach ($hs as $key => $ch) {
            $res = self::result(curl_multi_getcontent($ch), (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), curl_error($ch));
            curl_multi_remove_handle($mh, $ch);
            $d = $res['data'];
            if ($res['status'] === 0) $out[$key] = ['state' => 'offline', 'msg' => $res['error']];
            elseif (($d['code'] ?? '') === 'token_invalid') $out[$key] = ['state' => 'login', 'msg' => '연결이 끊겼습니다. 다시 로그인하세요.'];
            elseif (!$d || $res['status'] === 404) $out[$key] = ['state' => 'old', 'msg' => '원격 서버를 ' . self::MIN_VERSION . ' 이상으로 올려 주세요'];
            elseif (!empty($d['ok'])) $out[$key] = ['state' => 'ok', 'msg' => '', 'user' => $d['user'] ?? null, 'server' => $d['server'] ?? null];
            else $out[$key] = ['state' => 'offline', 'msg' => $res['error']];
        }
        curl_multi_close($mh);
        return $out;
    }
}
