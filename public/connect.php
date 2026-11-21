<?php
declare(strict_types=1);
/**
 * 기기 연결 — 다른 PC 의 알지로 노트(로컬 모드)가 이 서버의 노트를 붙여 쓰게 허용한다. (app/lib/Connect.php, docs/설계_원격연결.md)
 *
 * 서버끼리 (세션 없음, JSON)
 *   GET  connect.php?a=hello              → {app, version, connect, name}
 *   POST connect.php?a=start   {device}   → {req, code, url, expires_in, interval}
 *   POST connect.php?a=poll    {req}      → {status: pending|approved|denied|expired, token?, user?}
 *   POST connect.php?a=me      (Bearer)   → 토큰이 살아 있는지 + 사용자
 *   POST connect.php?a=revoke  (Bearer)   → 이 토큰(기기) 끊기
 * 사람 (브라우저, 로그인 필요)
 *   GET  connect.php?code=XXXX-XXXX       → 허용 화면
 *   POST connect.php (code, act=allow|deny, logout, csrf)
 */
$A = (string)($_GET['a'] ?? '');
if ($A !== '') define('NO_SESSION', true);
require dirname(__DIR__) . '/app/bootstrap.php';

/** 요청 본문 (JSON 또는 폼) */
function connect_input(): array
{
    $ct = (string)($_SERVER['CONTENT_TYPE'] ?? '');
    if (str_contains($ct, 'application/json')) {
        $j = json_decode((string)file_get_contents('php://input'), true);
        return is_array($j) ? $j : [];
    }
    return $_POST;
}

/** 이 서버의 주소 (허용 화면 주소를 만들 때) */
function connect_base(): string
{
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/connect.php'))), '/');
    return (is_https() ? 'https' : 'http') . '://' . $host . $dir . '/';
}

if ($A !== '') {
    header('X-Content-Type-Options: nosniff');
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    try {
        if ($A === 'hello') {
            json_out(['ok' => true, 'app' => 'rgro-note', 'version' => APP_VERSION, 'connect' => Connect::enabled() ? 1 : 0,
                      'name' => (string)config('app_name', '알지로 노트')]);
        }
        if (!Connect::enabled()) json_error('이 서버는 기기 연결을 받지 않습니다', 403, ['code' => 'disabled']);
        if (!$isPost) json_error('POST 로 요청하세요', 405);
        $in = connect_input();
        switch ($A) {
            case 'start':
                $r = Connect::start((string)($in['device'] ?? ''), $ip);
                json_out(['ok' => true, 'req' => $r['req'], 'code' => $r['code'],
                          'url' => connect_base() . 'connect.php?code=' . rawurlencode($r['code']),
                          'expires_in' => Connect::REQ_TTL, 'interval' => 2]);
            case 'poll':
                $req = (string)($in['req'] ?? '');
                if (!preg_match('/^[0-9a-f]{48}$/', $req)) json_error('잘못된 요청', 400);
                $r = Connect::poll($req);
                if ($r['status'] !== 'approved') json_out(['ok' => true, 'status' => $r['status']]);
                $acc = Auth::accounts()[$r['uid']] ?? [];
                json_out(['ok' => true, 'status' => 'approved', 'token' => $r['token'],
                          'user' => ['uid' => $r['uid'], 'name' => (string)($acc['name'] ?? $r['uid'])],
                          'server' => ['name' => (string)config('app_name', '알지로 노트'), 'version' => APP_VERSION]]);
            case 'me':   // 토큰이 아직 살아 있는지 (PC 가 연결 상태를 볼 때)
                $u = current_user();
                if (!$u || ($u['method'] ?? '') !== 'device') json_error('연결이 끊겼습니다. 다시 로그인하세요.', 401, ['code' => 'token_invalid']);
                json_out(['ok' => true, 'user' => ['uid' => $u['uid'], 'name' => $u['name']], 'device' => $u['device'],
                          'server' => ['name' => (string)config('app_name', '알지로 노트'), 'version' => APP_VERSION]]);
            case 'revoke':
                $u = current_user();
                if (!$u || ($u['method'] ?? '') !== 'device') json_error('연결 토큰이 없습니다', 401, ['code' => 'token_invalid']);
                Connect::revoke($u['uid'], (string)$u['ident']);
                json_out(['ok' => true]);
        }
        json_error('알 수 없는 요청', 400);
    } catch (Throwable $e) {
        json_error($e->getMessage(), 429);
    }
}

// ---------- 허용 화면 (사람) ----------
security_headers();
header('Cache-Control: no-store');
$app = (string)config('app_name', '알지로 노트');
$code = Connect::normCode((string)($_POST['code'] ?? $_GET['code'] ?? ''));
$msg = ''; $state = 'ask'; $req = null;

if (!Connect::enabled()) { $state = 'off'; }
elseif ($code === '') { $state = 'none'; }
else {
    $user = current_user();
    if (!$user) {
        set_after_login('connect.php?code=' . $code);   // 로그인(구글 등 포함) 뒤 이 화면으로 돌아옴
        redirect('./');
    }
    if (!empty($user['must_change'])) { set_after_login('connect.php?code=' . $code); redirect('password.php'); }
    $req = Connect::find($code);
    if ($req === null || !empty($req['expired']) || $req['status'] !== 'pending') {
        $state = $req && $req['status'] === 'approved' ? 'done' : 'none';
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!check_csrf($_POST['csrf'] ?? null)) { $msg = '화면이 오래되었습니다. 다시 하세요.'; }
        else {
            $allow = ($_POST['act'] ?? '') === 'allow';
            $r = Connect::decide($code, (string)$user['uid'], $allow);
            $state = $r === 'approved' ? 'done' : ($r === 'denied' ? 'denied' : 'none');
            // 허용 뒤 이 창(브라우저)의 로그인은 끊는다 → 이 브라우저에 서버 로그인이 남지 않게 (기기 연결은 그대로)
            if ($state === 'done' && !empty($_POST['logout'])) {
                $_SESSION = [];
                $p = session_get_cookie_params();
                setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
                session_destroy();
            }
        }
    }
}
$sameIp = $req && ($req['ip'] ?? '') === ($_SERVER['REMOTE_ADDR'] ?? '');
$css = 'assets/app.css?v=' . @filemtime(__DIR__ . '/assets/app.css');
?><!doctype html>
<html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light dark">
<title>기기 연결 - <?= e($app) ?></title>
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<link rel="stylesheet" href="<?= e($css) ?>"></head>
<body class="login-page"><div class="login-box connect-box">
  <img src="assets/icon.svg" alt="" width="48" height="48">
  <h1>기기 연결</h1>
<?php if ($state === 'off'): ?>
  <p>이 서버는 기기 연결을 받지 않도록 설정되어 있습니다.</p>
<?php elseif ($state === 'none'): ?>
  <p>연결 요청이 없거나 시간(5분)이 지났습니다.<br>알지로 노트에서 <b>원격 추가</b>를 다시 시작하세요.</p>
<?php elseif ($state === 'denied'): ?>
  <p>연결을 거절했습니다. 이 창을 닫으세요.</p>
<?php elseif ($state === 'done'): ?>
  <p><b>연결했습니다.</b><br>이 창을 닫고 알지로 노트로 돌아가세요.<br><span class="muted">잠시 뒤 노트 목록에 이 서버의 노트북이 나타납니다.</span></p>
<?php else: ?>
  <p><b><?= e((string)$req['device']) ?></b> 의 알지로 노트가<br><b><?= e((string)($user['name'] ?? '')) ?></b> 님의 노트에 연결하려 합니다.</p>
  <div class="connect-code"><?= e($code) ?></div>
  <p class="muted">알지로 노트 화면에 보이는 확인 코드와 <b>같을 때만</b> 허용하세요.</p>
<?php if (!$sameIp): ?>
  <p class="login-err">이 요청은 지금 이 브라우저와 다른 곳(<?= e((string)$req['ip']) ?>)에서 시작되었습니다.<br>직접 시작한 연결이 아니면 <b>거절</b>하세요.</p>
<?php endif; ?>
  <?php if ($msg !== ''): ?><p class="login-err" role="alert"><?= e($msg) ?></p><?php endif; ?>
  <form method="post" class="login-form">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="code" value="<?= e($code) ?>">
    <label class="connect-opt"><input type="checkbox" name="logout" value="1" checked> 허용한 뒤 이 브라우저에서 로그아웃</label>
    <button class="btn primary big" name="act" value="allow">허용</button>
    <button class="btn big" name="act" value="deny">거절</button>
  </form>
  <p class="muted">허용하면 그 PC 에서 이 계정의 노트를 읽고 쓸 수 있습니다.<br>내 정보 → 연결된 기기에서 언제든 끊을 수 있습니다.</p>
<?php endif; ?>
</div></body></html>
