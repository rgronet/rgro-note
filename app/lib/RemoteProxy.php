<?php
declare(strict_types=1);

/**
 * 원격 노트를 이 PC 화면에 합쳐 보이기 (로컬 모드, 3단계). 설계: docs/설계_원격연결.md
 *
 * 화면은 늘 이 PC 의 api.php 하고만 이야기한다. 원격 서버의 노트·노트북 id 앞에는 서버 표시를 붙여 구분한다.
 *   원격 r1 의 노트 20261120-abcd → 화면에서는 r1~20261120-abcd,  노트북 nb-x → r1~nb-x
 * id 에 표시가 붙은 요청은 표시를 떼고 그 원격의 api.php 로 넘기고(토큰은 이 PC 에만), 응답의 id 에 다시 표시를 붙인다.
 * 노트 본문 속 첨부 주소(file.php?n=노트id)도 같은 식으로 바꿔 주고받는다 → 첨부는 이 PC 의 file.php 가 원격에서 받아 흘려줌.
 *
 * 지킬 것: 내 PC 노트를 원격으로 보내는 길은 없다. 원격으로 가는 요청은 id·노트북이 원격 표시를 가진 것뿐이고,
 *          서로 다른 서버 사이로 옮기기(노트북 바꾸기)는 막는다(4단계에서 확인 창을 거친 한 길로만).
 */
final class RemoteProxy
{
    private const RE = '/^(r\d{1,3})~(.+)$/';

    /** 'r1~abc' → ['r1', 'abc'], 내 PC id → ['', id] */
    public static function split(string $id): array
    {
        return preg_match(self::RE, $id, $m) ? [$m[1], $m[2]] : ['', $id];
    }

    public static function pre(string $key, string $id): string
    {
        return $id === '' ? '' : $key . '~' . $id;
    }

    /** 원격 본문 → 화면: 첨부 주소에 서버 표시 붙이기 */
    private static function bodyIn(string $key, string $body): string
    {
        return (string)preg_replace('/file\.php\?n=(?!r\d{1,3}~)/', 'file.php?n=' . $key . '~', $body);
    }

    /** 화면 → 원격 본문: 그 서버 표시 떼기 */
    private static function bodyOut(string $key, string $body): string
    {
        return str_replace('file.php?n=' . $key . '~', 'file.php?n=', $body);
    }

    private static function mapNote(string $key, array $n): array
    {
        if (isset($n['id'])) $n['id'] = self::pre($key, (string)$n['id']);
        if (isset($n['notebook'])) $n['notebook'] = self::pre($key, (string)$n['notebook']);
        if (isset($n['body']) && is_string($n['body'])) $n['body'] = self::bodyIn($key, $n['body']);
        return $n;
    }

    /** 원격 응답 → 화면용 (id 에 서버 표시) */
    private static function mapOut(string $key, array $d): array
    {
        if (isset($d['note']) && is_array($d['note'])) $d['note'] = self::mapNote($key, $d['note']);
        if (isset($d['notes']) && is_array($d['notes'])) $d['notes'] = array_map(fn($n) => self::mapNote($key, (array)$n), $d['notes']);
        if (isset($d['notebook']['id'])) { $d['notebook']['id'] = self::pre($key, (string)$d['notebook']['id']); $d['notebook']['remote'] = $key; }
        if (isset($d['notebooks']) && is_array($d['notebooks'])) {
            $d['notebooks'] = array_map(fn($nb) => ['id' => self::pre($key, (string)$nb['id']), 'remote' => $key] + (array)$nb, $d['notebooks']);
        }
        if (isset($d['hits']) && is_array($d['hits'])) {
            $d['hits'] = array_map(fn($h) => ['id' => self::pre($key, (string)$h['id'])] + (array)$h, $d['hits']);
        }
        return $d;
    }

    /** 원격 실패를 화면이 알아듣는 오류로 (401 은 화면이 "내 PC 로그인 풀림"으로 알고 새로고침하므로 쓰지 않음) */
    private static function fail(array $r, string $label): never
    {
        $code = $r['data']['code'] ?? '';
        if ($code === 'token_invalid') json_error("원격 서버 \"$label\" 연결이 끊겼습니다. 사용자 정보 → 연결한 원격 서버에서 다시 로그인하세요.", 403, ['code' => 'remote_login']);
        if ($r['data'] === null) json_error("원격 서버 \"$label\" 에 연결할 수 없습니다. " . $r['error'], 502, ['code' => 'remote_offline']);
        json_error($r['error'] !== '' ? $r['error'] : '원격 서버 오류', $r['status'] >= 400 ? $r['status'] : 400, ['code' => (string)$code]);
    }

    // ---------- 여러 서버에 동시에 ----------

    /**
     * 연결한 원격 모두에 같은 api 요청을 동시에 → [key => result(Remote::result 모양)]
     * $timeout: 서버마다 최대 시간(초). 느린 서버만 실패로 빠진다.
     */
    public static function multi(string $uid, string $action, array $query = [], ?array $json = null, int $timeout = 10, ?array $only = null): array
    {
        $list = Remote::all($uid);
        if ($only !== null) $list = array_filter($list, fn($r) => in_array($r['key'], $only, true));
        if (!$list) return [];
        $mh = curl_multi_init();
        $hs = [];
        foreach ($list as $r) {
            $ch = curl_init();
            $url = $r['url'] . 'api.php?' . http_build_query(['a' => $action] + $query);
            curl_setopt_array($ch, Remote::curlOpts($url, $json, (string)$r['token'], $timeout));
            curl_multi_add_handle($mh, $ch);
            $hs[$r['key']] = $ch;
        }
        do {
            $st = curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 0.5);
        } while ($running && $st === CURLM_OK);
        $out = [];
        foreach ($hs as $key => $ch) {
            $out[$key] = Remote::result(curl_multi_getcontent($ch), (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), curl_error($ch));
            curl_multi_remove_handle($mh, $ch);
        }
        curl_multi_close($mh);
        return $out;
    }

    /** 원격 상태 한 줄 (화면 사이드바용) */
    private static function stateOf(array $r): array
    {
        if ($r['status'] === 0) return ['state' => 'offline', 'msg' => $r['error']];
        if (($r['data']['code'] ?? '') === 'token_invalid') return ['state' => 'login', 'msg' => '연결이 끊겼습니다. 다시 로그인하세요.'];
        if (!empty($r['data']['ok'])) return ['state' => 'ok', 'msg' => ''];
        if ($r['data'] === null || $r['status'] === 404) return ['state' => 'old', 'msg' => '원격 서버를 ' . Remote::MIN_VERSION . ' 이상으로 올려 주세요'];
        return ['state' => 'offline', 'msg' => $r['error']];
    }

    /**
     * state 합치기: 내 PC state 응답($local)에 원격들의 노트북·노트를 더하고, remotes(묶음 정보·상태)를 붙인다.
     * 순서: 내 PC 노트북 → 원격(사용자가 정한 순서)
     */
    public static function mergeState(string $uid, array $local): array
    {
        $list = Remote::publicList($uid);
        $local['remotes'] = [];
        if (!$list) return $local;
        $res = self::multi($uid, 'state', [], null, 15);
        foreach ($list as $r) {
            $key = $r['key'];
            $x = $res[$key] ?? ['status' => 0, 'data' => null, 'error' => ''];
            $st = self::stateOf($x);
            $local['remotes'][] = ['key' => $key, 'label' => $r['label'] !== '' ? $r['label'] : $r['url'], 'url' => $r['url'],
                                   'user' => $r['user']] + $st;
            if ($st['state'] !== 'ok') {
                // 5단계: 연결이 안 되면 마지막으로 받아 둔 목록을 읽기 전용으로 보여 줌
                $c = self::readCache($uid, $key, 'state');
                if ($c) {
                    $local['remotes'][count($local['remotes']) - 1]['cached'] = (int)($c['time'] ?? 0);
                    foreach ((array)$c['notebooks'] as $nb) $local['notebooks'][] = ['ro' => true] + $nb;
                    foreach ((array)$c['notes'] as $n) $local['notes'][] = ['ro' => true] + $n;
                }
                continue;
            }
            $d = self::mapOut($key, $x['data']);
            self::writeCache($uid, $key, 'state', ['time' => time(), 'notebooks' => $d['notebooks'] ?? [], 'notes' => $d['notes'] ?? []]);
            foreach ((array)($d['notebooks'] ?? []) as $nb) $local['notebooks'][] = $nb;
            foreach ((array)($d['notes'] ?? []) as $n) $local['notes'][] = $n;
        }
        return $local;
    }

    // ---------- 요청 넘기기 ----------

    /**
     * 이 요청이 원격으로 갈 것이면 원격 key, 아니면 '' (내 PC 에서 처리)
     * 서로 다른 서버를 섞은 요청(다른 서버 노트북으로 옮기기 등)은 막는다.
     */
    public static function routeKey(string $action, array $in, array $get): string
    {
        $id = (string)($in['id'] ?? $get['id'] ?? '');
        [$kId] = self::split($id);
        switch ($action) {
            case 'save':
                $nb = (string)($in['notebook'] ?? '');
                [$kNb] = self::split($nb);
                if ($id !== '' && $nb !== '' && $kId !== $kNb) json_error('다른 저장 위치(내 PC ↔ 서버)의 노트북으로는 아직 옮길 수 없습니다', 400, ['code' => 'cross_move']);
                return $id !== '' ? $kId : $kNb;
            case 'note': case 'trash': case 'restore': case 'note_view': case 'file_delete': case 'upload':
                return $kId;
            case 'nb_rename': case 'nb_delete':
                return self::split((string)($in['nb'] ?? ''))[0];
            case 'nb_create':
            case 'restore_chunk': case 'restore_finish':   // 원격 서버를 그 서버의 백업 zip 으로 복원
                $k = (string)($in['remote'] ?? '');
                return preg_match('/^r\d{1,3}$/', $k) ? $k : '';
        }
        return '';
    }

    /** 원격 하나로 넘기고 응답을 그대로(아이디 표시만 붙여) 돌려준다 */
    public static function forward(string $uid, string $key, string $action, array $in, array $get): never
    {
        $r = Remote::get($uid, $key);
        if (!$r) json_error('연결되지 않은 원격 서버입니다 (사용자 정보에서 확인)', 400, ['code' => 'remote_unknown']);
        $label = (string)($r['label'] ?: $r['url']);
        // 서버 표시 떼기
        $q = $get;
        unset($q['a']);
        foreach (['id', 'nb'] as $k) if (isset($q[$k])) $q[$k] = self::split((string)$q[$k])[1];
        foreach (['id', 'notebook', 'nb'] as $k) if (isset($in[$k]) && is_string($in[$k])) $in[$k] = self::split($in[$k])[1];
        if (isset($in['ids']) && is_array($in['ids'])) $in['ids'] = array_map(fn($x) => self::split((string)$x)[1], $in['ids']);
        if (isset($in['body']) && is_string($in['body'])) $in['body'] = self::bodyOut($key, $in['body']);
        unset($in['remote']);

        $url = $r['url'] . 'api.php?' . http_build_query(['a' => $action] + $q);
        if ($action === 'restore_chunk') {
            $f = $_FILES['chunk'] ?? null;
            if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) json_error('조각 업로드 실패 (서버 post_max_size 확인)');
            $ch = curl_init();
            $o = Remote::curlOpts($url, null, (string)$r['token'], 300);
            $o[CURLOPT_POST] = true;
            $o[CURLOPT_POSTFIELDS] = ['upload' => (string)($in['upload'] ?? ''), 'offset' => (string)($in['offset'] ?? ''), 'kind' => 'restore',
                                      'chunk' => new CURLFile((string)$f['tmp_name'], 'application/octet-stream', 'chunk')];
            curl_setopt_array($ch, $o);
            $res = Remote::result(curl_exec($ch), (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), curl_error($ch));
        } elseif ($action === 'restore_finish') {
            @set_time_limit(700);
            $res = Remote::http($url, $in, (string)$r['token'], 600);
            if (($res['data']['ok'] ?? false) === true) self::dropCache($uid, $key);
        } elseif ($action === 'upload') {
            $f = $_FILES['file'] ?? null;
            if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) json_error('파일이 너무 크거나 전송되지 않았습니다');
            $ch = curl_init();
            $o = Remote::curlOpts($url, null, (string)$r['token'], 120);
            $o[CURLOPT_POST] = true;
            $o[CURLOPT_POSTFIELDS] = ['id' => (string)$in['id'], 'file' => new CURLFile((string)$f['tmp_name'], (string)($f['type'] ?: 'application/octet-stream'), (string)$f['name'])];
            curl_setopt_array($ch, $o);
            $res = Remote::result(curl_exec($ch), (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), curl_error($ch));
        } else {
            $isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
            $res = Remote::http($url, $isPost ? $in : null, (string)$r['token'], 20);
        }
        $d = $res['data'];
        if ($d === null || ($d['code'] ?? '') === 'token_invalid') {
            // 5단계: 연결이 안 될 때 전에 열어 본 노트면 사본을 읽기 전용으로
            if ($action === 'note' && ($c = self::readCache($uid, $key, 'note-' . (string)($q['id'] ?? $in['id'] ?? '')))) {
                $c['note']['ro'] = true;
                json_out(['ok' => true, 'cached' => (int)($c['time'] ?? 0)] + $c);
            }
            self::fail($res, $label);
        }
        $out = self::mapOut($key, $d);
        if ($action === 'note' && !empty($out['ok'])) self::writeCache($uid, $key, 'note-' . (string)($q['id'] ?? ''), ['time' => time(), 'note' => $out['note'], 'files' => $out['files'] ?? []]);
        // 저장 충돌(409)은 화면이 처리하므로 그대로 넘긴다
        json_out($out, $res['status'] >= 200 ? $res['status'] : 200);
    }

    /** 검색: 내 PC 결과($hits)에 원격 결과를 더함 (안 되는 서버는 빼고) */
    public static function search(string $uid, array $hits, array $get, ?array $only = null): array
    {
        $q = ['q' => (string)($get['q'] ?? '')];
        if (!empty($get['trash'])) $q['trash'] = '1';
        foreach (self::multi($uid, 'search', $q, null, 10, $only) as $key => $r) {
            if (empty($r['data']['ok'])) continue;
            foreach (self::mapOut($key, $r['data'])['hits'] ?? [] as $h) $hits[] = $h;
        }
        return $hits;
    }

    /** 영구 삭제: 서버별로 나눠서. 내 PC 몫의 id 들을 돌려주고, 원격에서 지운 개수는 $count 에 더한다 */
    public static function purgeRemote(string $uid, array $ids, int &$count = 0): array
    {
        $by = [];
        $local = [];
        foreach ($ids as $id) {
            [$k, $raw] = self::split((string)$id);
            if ($k === '') $local[] = $raw; else $by[$k][] = $raw;
        }
        foreach ($by as $k => $raws) {
            if (!Remote::get($uid, $k)) continue;
            $res = self::multi($uid, 'purge', [], ['ids' => $raws], 20, [$k]);
            if (empty($res[$k]['data']['ok'])) self::fail($res[$k] ?? ['status' => 0, 'data' => null, 'error' => ''], (string)(Remote::get($uid, $k)['label'] ?? $k));
            $count += (int)($res[$k]['data']['count'] ?? 0);
        }
        return $local;
    }

    /** 휴지통 비우기: 연결된 원격 모두 → 지운 개수 합 */
    public static function emptyTrashRemote(string $uid): int
    {
        $n = 0;
        foreach (self::multi($uid, 'empty_trash', [], [], 20) as $r) $n += (int)($r['data']['count'] ?? 0);
        return $n;
    }

    // ---------- 5단계: 원격 사본 (오프라인일 때 읽기 전용) ----------

    public static function cacheDir(string $uid, string $key): string
    {
        return DATA_DIR . '/remotes/cache/' . $uid . '/' . $key;
    }

    private static function cacheFile(string $uid, string $key, string $name): string
    {
        return self::cacheDir($uid, $key) . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $name) . '.json';
    }

    private static function writeCache(string $uid, string $key, string $name, array $data): void
    {
        try {
            $d = self::cacheDir($uid, $key);
            if (!is_dir($d)) mkdir($d, 0700, true);
            atomic_write(self::cacheFile($uid, $key, $name), (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (Throwable) { /* 사본은 못 써도 그만 */ }
    }

    private static function readCache(string $uid, string $key, string $name): ?array
    {
        $f = self::cacheFile($uid, $key, $name);
        $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        return is_array($d) ? $d : null;
    }

    /** 원격 연결을 끊을 때 사본도 지움 */
    public static function dropCache(string $uid, string $key): void
    {
        $rm = function (string $dir) use (&$rm): void {
            if (!is_dir($dir)) return;
            foreach (scandir($dir) ?: [] as $f) {
                if ($f === '.' || $f === '..') continue;
                is_dir("$dir/$f") ? $rm("$dir/$f") : @unlink("$dir/$f");
            }
            @rmdir($dir);
        };
        $rm(self::cacheDir($uid, $key));
    }

    // ---------- 4단계: 다른 저장 위치로 옮기기 ----------

    /**
     * 내 PC ↔ 서버, 서버 ↔ 서버 옮기기. 대상에 첨부·날짜·태그째 새로 만들고, 원래 노트는 휴지통으로 보낸다.
     * 비밀 노트북의 노트는 옮기지 않는다. → ['moved' => [[from, note(화면용)]], 'failed' => [[id, error]]]
     */
    public static function moveCross(string $uid, Store $store, array $ids, string $target): array
    {
        [$tk, $tnb] = self::split($target);
        if ($tk !== '' && !Remote::get($uid, $tk)) json_error('연결되지 않은 원격 서버입니다', 400);
        if ($tk === '' && !$store->notebookExists($store->index(), $tnb)) json_error('노트북이 없습니다', 400);
        $tmp = Backup::tmpDir() . '/move-' . bin2hex(random_bytes(6));
        @mkdir($tmp, 0700, true);
        $moved = []; $failed = [];
        try {
            foreach (array_slice($ids, 0, 500) as $id) {
                [$sk, $raw] = self::split($id);
                try {
                    if ($sk === $tk) throw new RuntimeException('같은 저장 위치입니다');
                    $src = self::fetchSource($uid, $store, $sk, $raw, $tmp);
                    $n = $src['note'];
                    $meta = ['title' => (string)($n['title'] ?? ''), 'notebook' => $tnb, 'tags' => $n['tags'] ?? [],
                             'body' => str_replace('file.php?n=' . rawurlencode($raw) . '&', 'file.php?n=__NEWID__&', (string)($n['body'] ?? '')),
                             'created' => $n['created'] ?? null, 'updated' => $n['updated'] ?? null,
                             'pinned' => !empty($n['pinned']), 'fixed' => !empty($n['fixed']), 'view' => $n['view'] ?? ''];
                    $new = $tk === '' ? $store->importNew($meta, $src['files']) : self::importRemote($uid, $tk, $meta, $src['files']);
                    // 원래 노트는 휴지통으로 (새 노트가 생긴 뒤에만)
                    if ($sk === '') $store->setTrashed($raw, true);
                    else {
                        $r = Remote::api($uid, $sk, 'trash', [], ['id' => $raw]);
                        if (empty($r['data']['ok'])) throw new RuntimeException('옮긴 뒤 원래 노트를 휴지통으로 보내지 못했습니다(두 곳에 있음): ' . $r['error']);
                    }
                    $moved[] = ['from' => $id, 'note' => $tk === '' ? $new : self::mapNote($tk, $new)];
                } catch (Throwable $e) {
                    $failed[] = ['id' => $id, 'error' => $e->getMessage()];
                }
                foreach (glob($tmp . '/*') ?: [] as $f) @unlink($f);
            }
        } finally {
            foreach (glob($tmp . '/*') ?: [] as $f) @unlink($f);
            @rmdir($tmp);
        }
        return ['moved' => $moved, 'failed' => $failed];
    }

    /** 옮길 노트 읽기 → ['note' => 메타+제목+본문, 'files' => [[임시 경로, 이름]]] */
    private static function fetchSource(string $uid, Store $store, string $sk, string $raw, string $tmp): array
    {
        if ($sk === '') {
            $idx = $store->index();
            $m = $idx['notes'][$raw] ?? null;
            if (!$m) throw new RuntimeException('노트가 없습니다');
            if (Store::nbSecret($idx, (string)$m['notebook']) !== null) throw new RuntimeException('비밀 노트북의 노트는 다른 저장 위치로 옮길 수 없습니다');
            if (!empty($m['trashed'])) throw new RuntimeException('휴지통 노트는 옮길 수 없습니다');
            $p = $store->readNote($raw, $idx);
            $files = [];
            foreach ($store->listFiles($raw) as $f) $files[] = [$store->filesDir($raw) . '/' . $f['name'], $f['name']];
            return ['note' => $p + $m, 'files' => $files];
        }
        $r = Remote::api($uid, $sk, 'note', ['id' => $raw]);
        if (empty($r['data']['ok'])) throw new RuntimeException('원격 노트를 읽지 못했습니다: ' . $r['error']);
        $n = (array)$r['data']['note'];
        if (!empty($n['trashed'])) throw new RuntimeException('휴지통 노트는 옮길 수 없습니다');
        $rm = Remote::get($uid, $sk);
        $files = [];
        foreach ((array)($r['data']['files'] ?? []) as $i => $f) {
            $name = (string)$f['name'];
            $dest = $tmp . '/' . $i . '.bin';
            $fp = fopen($dest, 'wb');
            $ch = curl_init();
            $o = Remote::curlOpts($rm['url'] . 'file.php?' . http_build_query(['n' => $raw, 'f' => $name, 'dl' => 1]), null, (string)$rm['token'], 300);
            unset($o[CURLOPT_RETURNTRANSFER]);
            $o[CURLOPT_FILE] = $fp;
            $o[CURLOPT_ENCODING] = 'identity';
            curl_setopt_array($ch, $o);
            $ok = curl_exec($ch) !== false && (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
            fclose($fp);
            if (!$ok) throw new RuntimeException('첨부를 받지 못했습니다: ' . $name);
            $files[] = [$dest, $name];
        }
        return ['note' => $n, 'files' => $files];
    }

    /** 원격 서버에 옮겨 온 노트 만들기 (import_note, 첨부까지 한 번에) → 원격 메타(표시 없음) */
    private static function importRemote(string $uid, string $tk, array $meta, array $files): array
    {
        $r = Remote::get($uid, $tk);
        $ch = curl_init();
        $o = Remote::curlOpts($r['url'] . 'api.php?a=import_note', null, (string)$r['token'], 300);
        $f = ['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE)];
        foreach ($files as $i => [$path, $name]) $f["files[$i]"] = new CURLFile($path, 'application/octet-stream', $name);
        $o[CURLOPT_POST] = true;
        $o[CURLOPT_POSTFIELDS] = $f;
        curl_setopt_array($ch, $o);
        $res = Remote::result(curl_exec($ch), (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), curl_error($ch));
        if (empty($res['data']['ok']) || empty($res['data']['note']['id'])) {
            throw new RuntimeException('서버에 만들지 못했습니다: ' . ($res['error'] ?: '서버가 옮기기를 모르는 옛 버전일 수 있습니다'));
        }
        return (array)$res['data']['note'];
    }

    // ---------- 원격 서버 백업 zip 받기 중계 ----------

    /** api.php?a=remote_backup&remote=r1 → 그 서버의 api.php?a=backup 을 받아 그대로 흘려준다 */
    public static function streamBackup(string $uid, string $key): never
    {
        $r = preg_match('/^r\d{1,3}$/', $key) ? Remote::get($uid, $key) : null;
        if (!$r) json_error('연결되지 않은 원격 서버입니다', 404);
        @set_time_limit(0);
        $ch = curl_init();
        $o = Remote::curlOpts($r['url'] . 'api.php?a=backup', null, (string)$r['token'], 1800);
        unset($o[CURLOPT_RETURNTRANSFER]);
        $o[CURLOPT_ENCODING] = 'identity';
        $status = 0;
        $o[CURLOPT_HEADERFUNCTION] = function ($ch, $line) use (&$status) {
            if (preg_match('/^HTTP\/\S+\s+(\d+)/', $line, $m)) $status = (int)$m[1];
            elseif ($status === 200 && ($p = strpos($line, ':')) !== false && in_array(strtolower(trim(substr($line, 0, $p))), ['content-type', 'content-length'], true)) header(trim($line), true);
            return strlen($line);
        };
        $name = 'note-backup-' . preg_replace('/[^\w.-]+/u', '_', (string)($r['label'] ?: $key)) . '-' . date('Ymd-Hi') . '.zip';
        $o[CURLOPT_WRITEFUNCTION] = function ($ch, $data) use (&$status, $name) {
            if ($status !== 200) return strlen($data);   // 오류 응답은 버리고 아래에서 알림
            if (!headers_sent()) {
                header('Content-Disposition: attachment; filename="' . rawurlencode($name) . '"; filename*=UTF-8\'\'' . rawurlencode($name));
                header('Cache-Control: no-store');
            }
            echo $data;
            return strlen($data);
        };
        curl_setopt_array($ch, $o);
        $ok = curl_exec($ch);
        if (!headers_sent()) {
            if ($ok === false) json_error('원격 서버에 연결할 수 없습니다: ' . curl_error($ch), 502);
            json_error('원격 서버에서 백업을 받지 못했습니다 (응답 ' . $status . ')', 502);
        }
        exit;
    }

    // ---------- 첨부 내려받기 중계 (file.php) ----------

    /** file.php?n=r1~노트id&f=이름 → 원격 file.php 에서 받아 그대로 흘려준다 */
    public static function streamFile(string $uid, string $key, string $rawId, string $name, bool $dl): never
    {
        $r = Remote::get($uid, $key);
        if (!$r) { http_response_code(404); exit; }
        $url = $r['url'] . 'file.php?' . http_build_query(['n' => $rawId, 'f' => $name] + ($dl ? ['dl' => 1] : []));
        $ch = curl_init();
        $o = Remote::curlOpts($url, null, (string)$r['token'], 300);
        unset($o[CURLOPT_RETURNTRANSFER]);
        $o[CURLOPT_ENCODING] = 'identity';   // 압축 풀지 않고 원본 그대로(길이 머리글이 맞게)
        $pass = ['content-type', 'content-length', 'content-disposition', 'etag', 'cache-control', 'last-modified'];
        $o[CURLOPT_HEADERFUNCTION] = function ($ch, $line) use ($pass) {
            if (preg_match('/^HTTP\/\S+\s+(\d+)/', $line, $m)) http_response_code((int)$m[1]);
            elseif (($p = strpos($line, ':')) !== false && in_array(strtolower(trim(substr($line, 0, $p))), $pass, true)) header(trim($line), true);
            return strlen($line);
        };
        $o[CURLOPT_WRITEFUNCTION] = function ($ch, $data) { echo $data; return strlen($data); };
        curl_setopt_array($ch, $o);
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox");
        if (curl_exec($ch) === false && !headers_sent()) http_response_code(502);
        exit;
    }
}
