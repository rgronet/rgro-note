<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_DIR . '/lib/EnexImport.php';

security_headers(false);
$user = current_user();
$byDevice = $user && ($user['method'] ?? '') === 'device';   // 연결된 기기(다른 PC)가 토큰으로 부름
if (!$user) {
    if (bearer_token() !== '') {
        // 틀린 토큰을 계속 넣어 보는 것 막기 (주소별 5번 → 10분)
        $k = ['tok:' . ($_SERVER['REMOTE_ADDR'] ?? '')];
        if (Auth::throttleWait($k) > 0) json_error('잠시 막혔습니다. 10분 뒤 다시 하세요.', 429);
        Auth::throttleFail($k);
        json_error('연결이 끊겼습니다. 다시 로그인하세요.', 401, ['code' => 'token_invalid']);
    }
    json_error('로그인이 필요합니다', 401);
}
if (!empty($user['must_change'])) json_error('먼저 암호를 바꾸세요 (화면을 새로고침)', 403);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // 세션 잠금을 풀어 동시 요청이 막히지 않게 (이후 세션 변경 없음)

$action = (string)($_GET['a'] ?? '');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
// 토큰으로 온 요청은 쿠키를 안 쓰므로 CSRF 위험이 없어 확인하지 않는다
if ($isPost && !$byDevice && !check_csrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
    json_error('보안 토큰이 맞지 않습니다. 페이지를 새로고침하세요.', 403);
}
// 연결된 기기에서는 하지 못하는 일: 기기 연결 관리, 백업 설정·자동 백업 파일
// 통째로 복원은 설정 device_restore(생략: 허용)가 false 면 막음 (붙여 쓰는 PC 의 "원격 서버 복원")
$deviceDeny = ['devices', 'device_revoke', 'device_revoke_all', 'backup_settings', 'backup_settings_save', 'backup_auto', 'backup_file', 'backup_file_delete', 'backup_file_restore'];
if (config('device_restore', true) === false) array_push($deviceDeny, 'restore_chunk', 'restore_finish');
if ($byDevice && in_array($action, $deviceDeny, true)) {
    json_error('연결된 기기에서는 할 수 없습니다. 서버 화면에서 하세요.', 403);
}

$in = [];
if ($isPost) {
    $ct = (string)($_SERVER['CONTENT_TYPE'] ?? '');
    if (str_contains($ct, 'application/json')) {
        $in = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($in)) json_error('요청 형식 오류');
    } else {
        $in = $_POST;
    }
}

$POST_ONLY = ['save', 'trash', 'restore', 'purge', 'empty_trash', 'nb_create', 'nb_rename', 'nb_delete', 'upload',
              'restore_chunk', 'restore_finish', 'enex_finish', 'file_delete', 'note_view', 'macros', 'device_revoke', 'device_revoke_all',
              'remote_connect_start', 'remote_connect_poll', 'remote_rename', 'remote_remove', 'remote_order',
              'secret_create', 'secret_unlock', 'secret_change', 'secret_remove', 'import_note', 'move_cross',
              'backup_settings_save', 'backup_auto', 'backup_file_delete', 'backup_file_restore'];
// 비밀 노트북은 이 PC(로컬 모드)의 사람만, 서버 사이 옮기기는 원격을 붙일 수 있는 곳의 사람만 (연결된 기기 토큰으로는 안 됨)
if (str_starts_with($action, 'secret_') && (!local_mode() || $byDevice)) json_error('로컬 모드에서만 쓸 수 있습니다', 403);
if ($action === 'move_cross' && (!Remote::enabled() || $byDevice)) json_error('이 설치에서는 다른 서버로 옮길 수 없습니다', 403);
if (str_starts_with($action, 'secret_') && !Secret::available()) json_error('비밀 노트북을 쓰려면 PHP sodium 확장이 필요합니다(로컬 모드 배포의 php.ini 에 extension = sodium)', 400);
// 원격 붙이기는 이 화면에서 로그인한 사람만 (연결된 기기 토큰으로는 안 됨 — 서버를 거쳐 또 다른 서버로 이어지지 않게)
if (str_starts_with($action, 'remote_') && (!Remote::enabled() || $byDevice)) json_error('이 설치에서는 원격 서버를 붙일 수 없습니다 (설정 remote_client)', 403);
if (in_array($action, $POST_ONLY, true) && !$isPost) json_error('POST 로 요청하세요', 405);

// 원격 서버를 붙여 쓰는 곳(로컬 모드 PC 또는 호스팅 서버): id·노트북에 원격 표시(r1~)가 있으면 그 원격으로 넘긴다 (app/lib/RemoteProxy.php)
$remoteOn = Remote::enabled() && !$byDevice;
if ($remoteOn) {
    $rk = RemoteProxy::routeKey($action, $in, $_GET);
    if ($rk !== '') RemoteProxy::forward($user['uid'], $rk, $action, $in, $_GET);
}

$id = (string)($in['id'] ?? $_GET['id'] ?? '');
if ($id !== '' && !Store::validId($id)) json_error('잘못된 노트 ID');

try {
    $store = new Store($user['uid']);
    if (Secret::enabled() && !$byDevice) $store->keys = Secret::keysFromRequest($store->index());   // 비밀 노트북 열쇠(화면이 보냄)

    switch ($action) {
        case 'state':
            $store->welcomeIfNew();         // 처음 쓰는 사용자면 README 를 안내 노트로 하나 넣음
            $store->reconcileSometimes();   // 파일 수정 시각 확인은 5분에 한 번만(빠르게)
            $idx = $store->index();
            $notes = [];
            $att = $store->fileCounts();   // 첨부 있는 노트 표시용 [이미지 수, 다른 파일 수]
            $secNb = [];
            foreach ($idx['notebooks'] as $nb) if (!empty($nb['secret'])) $secNb[$nb['id']] = true;
            foreach ($idx['notes'] as $nid => $m) {
                if (!empty($m['missing'])) continue;   // 파일이 아직 안 올라왔거나 지워진 노트
                if (isset($secNb[$m['notebook']])) {
                    // 비밀 노트: 열쇠가 있으면 제목·요약을 풀고, 없으면 잠김으로
                    $key = $store->keys[$m['notebook']] ?? null;
                    $ts = $key !== null && !empty($m['et']) ? Secret::decSmall((string)$m['et'], $key) : null;
                    if ($ts !== null) { [$m['title'], $m['snippet']] = array_pad(explode("\n", $ts, 2), 2, ''); }
                    else { $m['title'] = ''; $m['snippet'] = ''; $m['locked'] = true; }
                }
                unset($m['hash'], $m['mtime'], $m['src'], $m['et']);   // 화면에 필요 없는 값은 빼서 전송량 줄임
                if (isset($att[(string)$nid])) $m['att'] = $att[(string)$nid];
                $notes[] = ['id' => (string)$nid] + $m;
            }
            $out = [
                'ok'        => true,
                'user'      => ['email' => $user['email'], 'name' => $user['name'], 'picture' => $user['picture'],
                                'method' => $byDevice ? '연결된 기기' : (Auth::METHODS[$user['method'] ?? 'google'] ?? ''), 'uid' => $user['uid']],
                'notebooks' => array_map(fn($nb) => empty($nb['secret']) ? $nb
                                   : ['secret' => true, 'unlocked' => isset($store->keys[$nb['id']])] + array_diff_key($nb, ['secret' => 1]), $idx['notebooks']),
                'notes'     => $notes,
                'uploadMax' => (int)config('upload_max_mb', 20) * 1024 * 1024,
                'macros'    => $store->macros(),
                'version'   => APP_VERSION,
                // 정보창의 "연결된 기기" 칸: 서버에서만 (로컬 모드 PC 는 바깥에서 연결할 수 없으므로 안 보임)
                'features'  => ['connect' => Connect::enabled() && !$byDevice && !local_mode(),
                                'remote' => $remoteOn,     // 원격 서버 붙이기 (로컬 모드 PC · 호스팅 서버)
                                'secret' => Secret::enabled() && !$byDevice,   // 비밀 노트북 (로컬 모드 + sodium)
                                'local'  => local_mode() && !$byDevice],       // 이 노트가 PC 에 있음(🔒 내 PC). 아니면 🏠 이 서버
                // 로컬 모드: 마지막 백업 시각(백업 알림), 노트 폴더가 클라우드 동기화 폴더 안인지(경고)
                'lastBackup' => local_mode() ? (int)@filemtime(DATA_DIR . '/users/' . $user['uid'] . '/.lastbackup') : null,
                // 백업 알림 조건 · 자동 백업 할 때 됐는지 (app/lib/BackupAuto.php). 연결된 기기에는 안 줌
                'backup'     => $byDevice ? null : (function () use ($user, $store) {
                    $cfg = BackupAuto::settings($user['uid']);
                    return ['nag' => $cfg['nag'], 'auto' => ['on' => $cfg['auto']['on'], 'external' => $cfg['auto']['folder'] !== ''],
                            'info' => BackupAuto::info($user['uid'], $store, $cfg)];
                })(),
                'syncFolder' => local_mode() ? sync_folder_name(DATA_DIR) : '',
            ];
            // 원격 서버를 붙였으면 그 노트북·노트를 합치고 묶음 정보(remotes)를 붙임 (서버마다 동시에, 안 되는 서버는 빼고)
            json_out($remoteOn ? RemoteProxy::mergeState($user['uid'], $out) : $out);

        case 'note':
            $idx = $store->index();
            if (!isset($idx['notes'][$id])) json_error('노트가 없습니다', 404);
            $n = $store->readNote($id, $idx);
            $meta = $idx['notes'][$id];
            unset($meta['title'], $meta['snippet'], $meta['et'], $meta['hash'], $meta['mtime'], $meta['src']);
            json_out(['ok' => true, 'note' => ['id' => $id] + $n + $meta, 'files' => $store->listFiles($id)]);

        case 'save':
            $data = array_intersect_key($in, array_flip(['id', 'title', 'body', 'notebook', 'tags', 'pinned', 'fixed', 'rev']));
            if (($data['id'] ?? '') === '') unset($data['id'], $data['rev']);
            $r = $store->saveNote($data);
            if ($r['conflict']) json_out(['ok' => false, 'conflict' => true, 'note' => ['id' => $r['id']] + $r['note']], 409);
            json_out(['ok' => true, 'note' => ['id' => $r['id']] + $r['note']]);

        case 'trash':
        case 'restore':
            $m = $store->setTrashed($id, $action === 'trash');
            json_out(['ok' => true, 'note' => ['id' => $id] + $m]);

        case 'purge':
            $ids = (array)($in['ids'] ?? [$id]);
            $rc = 0;
            if ($remoteOn) $ids = RemoteProxy::purgeRemote($user['uid'], $ids, $rc);   // 원격 몫은 그 서버로, 남은 것이 내 PC 몫
            $ids = array_values(array_filter($ids, fn($x) => is_string($x) && Store::validId($x)));
            json_out(['ok' => true, 'count' => $store->purge($ids) + $rc]);

        case 'empty_trash':
            json_out(['ok' => true, 'count' => $store->emptyTrash() + ($remoteOn ? RemoteProxy::emptyTrashRemote($user['uid']) : 0)]);

        case 'nb_create':
            json_out(['ok' => true, 'notebook' => $store->createNotebook((string)($in['name'] ?? ''))]);

        case 'nb_rename':
            $store->renameNotebook((string)($in['nb'] ?? ''), (string)($in['name'] ?? ''));
            json_out(['ok' => true]);

        case 'nb_delete':
            $store->deleteNotebook((string)($in['nb'] ?? ''));
            json_out(['ok' => true]);

        case 'search':
            $q = (string)($_GET['q'] ?? '');
            // 범위: all(기본) · local(이 PC 만 — 검색어를 서버로 보내지 않음) · r1 등(그 서버만)
            $scope = (string)($_GET['scope'] ?? 'all');
            $hits = preg_match('/^r\d{1,3}$/', $scope) ? [] : $store->search($q, !empty($_GET['trash']));
            if ($remoteOn && $scope !== 'local') $hits = RemoteProxy::search($user['uid'], $hits, $_GET, $scope === 'all' ? null : [$scope]);
            json_out(['ok' => true, 'hits' => $hits]);

        case 'note_view':   // 노트를 마지막으로 본 방식 기억 (소스·마크다운·위지윅)
            $store->setView($id, (string)($in['view'] ?? ''));
            json_out(['ok' => true]);

        case 'macros':   // 빠른 입력 목록 저장
            json_out(['ok' => true, 'macros' => $store->saveMacros($in['macros'] ?? [])]);

        case 'devices':   // 이 계정에 연결된 기기 (정보창)
            json_out(['ok' => true, 'devices' => Connect::deviceList($user['uid']), 'idleDays' => Connect::IDLE_DAYS]);

        case 'device_revoke':
            if (!Connect::revoke($user['uid'], (string)($in['device'] ?? ''))) json_error('이미 끊긴 기기입니다', 404);
            json_out(['ok' => true, 'devices' => Connect::deviceList($user['uid'])]);

        case 'device_revoke_all':
            json_out(['ok' => true, 'revoked' => Connect::revokeAll($user['uid']), 'devices' => []]);

        // ---------- 원격 서버 붙이기 (로컬 모드) ----------
        case 'remote_list':   // ?check=1 이면 연결 상태도 (서버마다 최대 5초, 동시에)
            json_out(['ok' => true, 'remotes' => Remote::publicList($user['uid']), 'device' => Remote::deviceName(),
                      'status' => !empty($_GET['check']) ? Remote::status($user['uid']) : null]);

        case 'remote_connect_start':   // {url, device, key?(다시 로그인)}
            json_out(['ok' => true] + Remote::connectStart($user['uid'], (string)($in['url'] ?? ''), (string)($in['device'] ?? ''), (string)($in['key'] ?? '')));

        case 'remote_connect_poll':    // {cid}
            json_out(['ok' => true] + Remote::connectPoll($user['uid'], (string)($in['cid'] ?? '')));

        case 'remote_rename':          // {key, name}
            Remote::rename($user['uid'], (string)($in['key'] ?? ''), (string)($in['name'] ?? ''));
            json_out(['ok' => true, 'remotes' => Remote::publicList($user['uid'])]);

        case 'remote_order':           // {keys:[]}
            Remote::reorder($user['uid'], array_map('strval', (array)($in['keys'] ?? [])));
            json_out(['ok' => true, 'remotes' => Remote::publicList($user['uid'])]);

        case 'remote_remove':          // {key}
            $revoked = Remote::remove($user['uid'], (string)($in['key'] ?? ''));
            json_out(['ok' => true, 'revoked' => $revoked, 'remotes' => Remote::publicList($user['uid'])]);

        // ---------- 비밀 노트북 (로컬 모드) ----------
        case 'secret_create':   // {nb, password} → 노트북의 노트를 모두 암호화. 열쇠와 복구 키(한 번만)를 돌려줌
            $nb = (string)($in['nb'] ?? '');
            [$meta, $key, $rc] = Secret::create((string)($in['password'] ?? ''));
            $n = $store->makeSecret($nb, $meta, $key);
            json_out(['ok' => true, 'key' => Secret::keyB64($key), 'recovery' => $rc, 'count' => $n]);

        case 'secret_unlock':   // {nb, password(또는 복구 키)} → 열쇠
            $nb = (string)($in['nb'] ?? '');
            $sec = Store::nbSecret($store->index(), $nb);
            if ($sec === null) json_error('비밀 노트북이 아닙니다');
            $tk = ['secret:' . $user['uid'] . ':' . $nb];
            if (Auth::throttleWait($tk) > 0) json_error('여러 번 틀려서 잠시 막았습니다. 10분 뒤 다시 하세요.', 429);
            $key = Secret::unlock($sec, (string)($in['password'] ?? ''));
            if ($key === null) { Auth::throttleFail($tk); json_error('잠금 암호가 맞지 않습니다'); }
            json_out(['ok' => true, 'key' => Secret::keyB64($key)]);

        case 'secret_change':   // {nb, password(새 잠금 암호)} — 잠금이 풀려 있어야 함
            $nb = (string)($in['nb'] ?? '');
            $sec = Store::nbSecret($store->index(), $nb);
            if ($sec === null || !isset($store->keys[$nb])) json_error('먼저 잠금을 푸세요', 423, ['code' => 'locked']);
            $store->setSecretMeta($nb, Secret::rewrap($sec, $store->keys[$nb], (string)($in['password'] ?? '')));
            json_out(['ok' => true]);

        case 'secret_remove':   // {nb} — 암호화를 풀어 보통 노트북으로 (잠금이 풀려 있어야 함)
            json_out(['ok' => true, 'count' => $store->removeSecret((string)($in['nb'] ?? ''))]);

        // ---------- 다른 저장 위치에서 옮겨 온 노트 만들기 (서버끼리도 씀) ----------
        case 'import_note':   // 폼: meta(JSON: title, body(__NEWID__), notebook, tags, created, updated, pinned, fixed, view) + files[]
            $meta = json_decode((string)($_POST['meta'] ?? ''), true);
            if (!is_array($meta)) json_error('요청 형식 오류');
            $files = [];
            $up = $_FILES['files'] ?? null;
            if (is_array($up) && is_array($up['tmp_name'] ?? null)) {
                foreach ($up['tmp_name'] as $i => $tmp) {
                    if (($up['error'][$i] ?? 1) !== UPLOAD_ERR_OK) json_error('첨부 전송 실패: ' . (string)($up['name'][$i] ?? ''));
                    $files[] = [(string)$tmp, (string)$up['name'][$i]];
                }
            }
            json_out(['ok' => true, 'note' => $store->importNew($meta, $files)]);

        case 'move_cross':   // {ids:[], notebook} 내 PC ↔ 서버, 서버 ↔ 서버 옮기기 (첨부·날짜 포함 복사 후 원래 노트는 휴지통)
            json_out(['ok' => true] + RemoteProxy::moveCross($user['uid'], $store, array_map('strval', (array)($in['ids'] ?? [])), (string)($in['notebook'] ?? '')));

        case 'usage':
            json_out(['ok' => true, 'usage' => $store->usage()]);

        case 'file_delete':   // 첨부 하나 지우기 (본문의 링크·그림은 화면에서 같이 지움)
            if (!isset($store->index()['notes'][$id])) json_error('노트가 없습니다', 404);
            if (!$store->deleteFile($id, (string)($in['name'] ?? ''))) json_error('첨부가 없습니다', 404);
            json_out(['ok' => true, 'files' => $store->listFiles($id)]);

        case 'upload':
            if (!isset($store->index()['notes'][$id])) json_error('노트가 없습니다', 404);
            $f = $_FILES['file'] ?? null;
            if (!is_array($f) || !isset($f['error'])) json_error('파일이 너무 크거나 전송되지 않았습니다(서버 post_max_size 확인)');
            if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) json_error('파일이 서버 제한보다 큽니다');
            if ($f['error'] !== UPLOAD_ERR_OK) json_error('업로드 실패 (코드 ' . (int)$f['error'] . ')');
            if ($f['size'] > (int)config('upload_max_mb', 20) * 1024 * 1024) json_error('파일이 너무 큽니다');
            $name = $store->addFile($id, (string)$f['tmp_name'], (string)$f['name'], true);
            json_out(['ok' => true, 'name' => $name, 'image' => (bool)preg_match('/\.(png|jpe?g|gif|webp|bmp)$/i', $name)]);

        // ---------- 백업 / 복원 ----------
        case 'backup':   // 노트 전체를 zip 으로 내려받기
            @set_time_limit(300);
            $zipPath = Backup::make($user['uid']);
            @touch(DATA_DIR . '/users/' . $user['uid'] . '/.lastbackup');   // 백업 알림용
            header('Content-Type: application/zip');
            header('Content-Length: ' . filesize($zipPath));
            header('Content-Disposition: attachment; filename="note-backup-' . $user['uid'] . '-' . date('Ymd-Hi') . '.zip"');
            header('Cache-Control: no-store');
            readfile($zipPath);
            @unlink($zipPath);
            exit;

        // ---------- 백업 설정 · 서버 자동 백업 (app/lib/BackupAuto.php) ----------
        case 'backup_settings':
            $cfg = BackupAuto::settings($user['uid']);
            json_out(['ok' => true, 'backup' => $cfg, 'info' => BackupAuto::info($user['uid'], $store, $cfg),
                      'files' => BackupAuto::files($user['uid'], $cfg), 'local' => local_mode(), 'zip' => Backup::available()]);

        case 'backup_settings_save':
            $cfg = BackupAuto::saveSettings($user['uid'], is_array($in['backup'] ?? null) ? $in['backup'] : []);
            json_out(['ok' => true, 'backup' => $cfg, 'info' => BackupAuto::info($user['uid'], $store, $cfg), 'files' => BackupAuto::files($user['uid'], $cfg)]);

        case 'backup_auto':   // 자동 백업: 화면이 "할 때 됨" 을 받으면 부름. force = 지금 백업 버튼
            @set_time_limit(300);
            $cfg = BackupAuto::settings($user['uid']);
            if (empty($in['force']) && !BackupAuto::info($user['uid'], $store, $cfg)['autoDue']) json_out(['ok' => true, 'skipped' => true]);
            $r = BackupAuto::run($user['uid']);
            json_out(['ok' => true, 'made' => $r, 'files' => BackupAuto::files($user['uid']), 'info' => BackupAuto::info($user['uid'], $store)]);

        case 'backup_file':   // 자동 백업 zip 내려받기
            $name = (string)($_GET['name'] ?? '');
            $p = BackupAuto::path($user['uid'], $name);
            header('Content-Type: application/zip');
            header('Content-Length: ' . filesize($p));
            header('Content-Disposition: attachment; filename="' . $name . '"');
            header('Cache-Control: no-store');
            readfile($p);
            exit;

        case 'backup_file_delete':
            @unlink(BackupAuto::path($user['uid'], (string)($in['name'] ?? '')));
            json_out(['ok' => true, 'files' => BackupAuto::files($user['uid'])]);

        case 'backup_file_restore':   // 자동 백업 zip 으로 통째로 복원 (지금 데이터는 .before-restore 로 보관)
            @set_time_limit(600);
            $src = BackupAuto::path($user['uid'], (string)($in['name'] ?? ''));
            $part = Backup::tmpDir() . '/restore-' . $user['uid'] . '-auto-' . bin2hex(random_bytes(6)) . '.part';
            if (!@copy($src, $part)) json_error('백업 파일을 읽을 수 없습니다', 500);
            try { $r = Backup::restore($user['uid'], $part); } finally { @unlink($part); }
            (new Store($user['uid']))->reconcile();
            json_out(['ok' => true] + $r);

        case 'remote_backup':   // 붙인 원격 서버의 백업 zip 을 그 서버에서 받아 그대로 내려줌
            RemoteProxy::streamBackup($user['uid'], (string)($_GET['remote'] ?? ''));

        case 'restore_chunk':   // 복원 zip 을 나눠서 받기 (호스팅 업로드 크기 제한 회피)
            $up = (string)($_POST['upload'] ?? '');
            if (!preg_match('/^[a-f0-9]{16,32}$/', $up)) json_error('잘못된 업로드 ID');
            $kind = ($_POST['kind'] ?? '') === 'enex' ? 'enex' : 'restore';   // 에버노트 가져오기도 같은 방식으로 받음
            $part = Backup::tmpDir() . '/' . $kind . '-' . $user['uid'] . '-' . $up . '.part';
            $offset = (int)($_POST['offset'] ?? -1);
            $have = is_file($part) ? (int)filesize($part) : 0;
            if ($offset === 0 && $have > 0) { @unlink($part); $have = 0; }
            if ($offset !== $have) json_error('업로드 순서가 맞지 않습니다. 처음부터 다시 하세요.', 409, ['have' => $have]);
            $f = $_FILES['chunk'] ?? null;
            if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) json_error('조각 업로드 실패 (서버 post_max_size 확인)');
            if ($have + (int)$f['size'] > 4 * 1024 * 1024 * 1024) json_error('파일이 너무 큽니다');
            $src = fopen((string)$f['tmp_name'], 'rb');
            $dst = fopen($part, 'ab');
            if (!$src || !$dst) json_error('임시 파일을 쓸 수 없습니다(data/tmp 쓰기 권한 확인)', 500);
            stream_copy_to_stream($src, $dst);
            fclose($src); fclose($dst);
            clearstatcache(true, $part);
            json_out(['ok' => true, 'have' => (int)filesize($part)]);

        case 'restore_finish':   // 다 받은 zip 으로 복원
            @set_time_limit(600);
            $up = (string)($in['upload'] ?? '');
            if (!preg_match('/^[a-f0-9]{16,32}$/', $up)) json_error('잘못된 업로드 ID');
            $part = Backup::tmpDir() . '/restore-' . $user['uid'] . '-' . $up . '.part';
            clearstatcache(true, $part);
            if (!is_file($part) || (int)filesize($part) !== (int)($in['size'] ?? -1)) {
                @unlink($part);
                json_error('업로드가 끝까지 되지 않았습니다. 다시 하세요.');
            }
            try {
                $r = Backup::restore($user['uid'], $part);
            } finally {
                @unlink($part);
            }
            (new Store($user['uid']))->reconcile();   // 파일과 index 맞추기
            json_out(['ok' => true] + $r);

        case 'enex_finish':   // 다 받은 .enex 를 노트북 하나로 가져오기 (지금 노트는 그대로, 더하기만)
            @set_time_limit(0);
            @ini_set('memory_limit', '1024M');
            $up = (string)($in['upload'] ?? '');
            if (!preg_match('/^[a-f0-9]{16,32}$/', $up)) json_error('잘못된 업로드 ID');
            $part = Backup::tmpDir() . '/enex-' . $user['uid'] . '-' . $up . '.part';
            clearstatcache(true, $part);
            if (!is_file($part) || (int)filesize($part) !== (int)($in['size'] ?? -1)) {
                @unlink($part);
                json_error('업로드가 끝까지 되지 않았습니다. 다시 하세요.');
            }
            if (!EnexImport::looksLikeEnex($part)) { @unlink($part); json_error('에버노트 내보내기(.enex) 파일이 아닙니다'); }
            try {
                $nbName = trim((string)($in['notebook'] ?? ''));
                $nbName = $nbName !== '' ? mb_substr(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $nbName) ?? '', 0, 100)
                                         : EnexImport::notebookName((string)($in['name'] ?? ''));
                $t = EnexImport::run($store, $part, $nbName, !empty($in['refresh']), null, $errs);
            } finally {
                @unlink($part);
            }
            json_out(['ok' => true, 'notebook' => $nbName, 'errorList' => $errs] + $t);

        default:
            json_error('알 수 없는 요청', 404);
    }
} catch (RuntimeException $e) {
    json_error($e->getMessage(), $e->getCode() === 423 ? 423 : 400, $e->getCode() === 423 ? ['code' => 'locked'] : []);
} catch (Throwable $e) {
    error_log('[note api] ' . $e);
    json_error('서버 오류가 났습니다', 500);
}
