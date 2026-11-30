<?php
declare(strict_types=1);

/** 프로그램 버전. 기기 연결 때 서로 확인한다(connect.php?a=hello) */
const APP_VERSION = '1.3.0';

function config(string $key, mixed $default = null): mixed
{
    return $GLOBALS['APP_CONFIG'][$key] ?? $default;
}

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if ((string)($_SERVER['SERVER_PORT'] ?? '') === '443') return true;
    return strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/** 로컬 모드(이 PC 에서 PHP 내장 서버로 도는 알지로노트)인지. 호스팅 서버는 false (시험용 설정 local_mode 로 바꿀 수 있음) */
function local_mode(): bool
{
    $v = config('local_mode', null);
    return $v === null ? PHP_SAPI === 'cli-server' : (bool)$v;
}

function is_local_request(): bool
{
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $dir = DATA_DIR . '/sessions';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $life = max(1, (int)config('session_days', 30)) * 86400;
    if (is_dir($dir) && is_writable($dir)) {
        ini_set('session.save_path', $dir);
        // 데비안 계열은 gc_probability=0 이라 직접 켠다(우리 폴더라 cron 청소가 없음)
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
    }
    ini_set('session.gc_maxlifetime', (string)$life);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('RGNOTE');
    session_set_cookie_params([
        'lifetime' => $life,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',   // 구글에서 돌아오는 GET 에 쿠키가 실려야 하므로 Strict 불가
    ]);
    session_start();
}

/** 허용된 구글 계정이면 사용자 폴더 이름, 아니면 null */
function uid_for_email(string $email): ?string
{
    return Auth::find('google', $email);
}

/**
 * 로그인한 사용자. 세션: uid, method(password|google|naver|kakao), ident(비교한 값들), name, email, picture, must_change
 * 설정에서 계정·방식을 빼면 기존 세션도 바로 막힌다
 */
function current_user(): ?array
{
    // 연결된 기기(다른 PC 의 알지로노트)가 토큰으로 부른 경우. 세션은 쓰지 않는다.
    $tok = bearer_token();
    if ($tok !== '') return Connect::userFromToken($tok);
    $u = $_SESSION['user'] ?? null;
    if (!is_array($u) || empty($u['uid'])) return null;
    $method = (string)($u['method'] ?? 'google');          // 예전 세션은 구글
    $ident = $u['ident'] ?? ($u['email'] ?? '');
    if (Auth::find($method, $ident) !== $u['uid']) {
        unset($_SESSION['user']);
        return null;
    }
    $u['email'] = (string)($u['email'] ?? '');
    $u['name'] = (string)($u['name'] ?? '');
    $u['picture'] = (string)($u['picture'] ?? '');
    return $u;
}

/** $ident: 이 방식에서 계정과 비교한 값(들). 허용 계정이 아니면 예외 */
function login_user(string $method, string|array $ident, string $name, string $picture = '', string $email = '', bool $mustChange = false): void
{
    $uid = Auth::find($method, $ident);
    if ($uid === null) throw new RuntimeException('이 노트를 쓸 수 있는 계정이 아닙니다');
    session_regenerate_id(true);
    $acc = Auth::accounts()[$uid] ?? [];
    $_SESSION['user'] = ['uid' => $uid, 'method' => $method, 'ident' => $ident,
                         'name' => $name !== '' ? $name : (string)($acc['name'] ?? $uid),
                         'email' => $email, 'picture' => $picture, 'must_change' => $mustChange];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

/**
 * 기기 연결 토큰 (Authorization: Bearer …). 호스팅에 따라 Authorization 머리글이 PHP 까지 안 오는 곳이 있어
 * X-Rgronote-Token 머리글도 받는다. 없으면 ''
 */
function bearer_token(): string
{
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/^Bearer\s+(\S+)$/i', $h, $m)) return $m[1];
    return trim((string)($_SERVER['HTTP_X_RGRONOTE_TOKEN'] ?? ''));
}

/** 로그인 뒤 돌아갈 곳 기억 (기기 연결 허용 화면 등). 같은 사이트의 정해진 화면만 */
function set_after_login(string $path): void
{
    if (preg_match('/^connect\.php\?code=[A-Z0-9-]{4,12}$/', $path)) $_SESSION['after_login'] = $path;
}

/** 로그인 뒤 갈 곳 (한 번 쓰면 지움). 없으면 첫 화면 */
function take_after_login(): string
{
    $p = (string)($_SESSION['after_login'] ?? '');
    unset($_SESSION['after_login']);
    return $p !== '' ? $p : './';
}

/**
 * 바깥 HTTPS 요청(curl)의 인증서 확인 옵션.
 * 윈도우 PHP(로컬 모드)는 인증서 묶음(cacert.pem)이 없어 확인에 실패하므로, php.ini 에 curl.cainfo 가 없으면 윈도우 인증서 저장소를 쓴다.
 */
function curl_ca_opts(): array
{
    if (PHP_OS_FAMILY === 'Windows' && (string)ini_get('curl.cainfo') === '' && defined('CURLSSLOPT_NATIVE_CA')) {
        return [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA];
    }
    return [];
}

/** 노트 폴더가 클라우드 동기화 폴더(OneDrive·구글 드라이브·Dropbox 등) 안이면 그 이름, 아니면 '' (로컬 모드 경고용) */
function sync_folder_name(string $dir): string
{
    $p = strtolower(str_replace('\\', '/', (string)(realpath($dir) ?: $dir)));
    foreach (['onedrive' => 'OneDrive', 'google drive' => '구글 드라이브', 'googledrive' => '구글 드라이브', '/내 드라이브' => '구글 드라이브',
              'dropbox' => 'Dropbox', 'icloud' => 'iCloud', 'naver mybox' => '네이버 MYBOX', 'mybox' => '네이버 MYBOX'] as $k => $name) {
        if (str_contains($p, $k)) return $name;
    }
    return '';
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return (string)$_SESSION['csrf'];
}

function check_csrf(?string $token): bool
{
    return is_string($token) && $token !== '' && hash_equals(csrf_token(), $token);
}

function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function security_headers(bool $html = true): void
{
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: DENY');
    if (is_https()) header('Strict-Transport-Security: max-age=31536000');
    if ($html) {
        header("Content-Security-Policy: default-src 'self'; "
            . "script-src 'self'; "
            . "style-src 'self' 'unsafe-inline'; "
            . "img-src 'self' data: blob: https:; "
            . "connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self' https://accounts.google.com");
    }
}

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $out = (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    // 노트 목록(수천 개)은 1MB 를 넘으므로 서버가 압축해 주지 않으면 직접 gzip (모바일 데이터 절약)
    if (strlen($out) > 20000 && function_exists('gzencode') && !ini_get('zlib.output_compression')
        && str_contains((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') && !headers_sent()) {
        $gz = gzencode($out, 6);
        if ($gz !== false) {
            header('Content-Encoding: gzip');
            header('Vary: Accept-Encoding');
            $out = $gz;
        }
    }
    header('Content-Length: ' . strlen($out));
    echo $out;
    exit;
}

function json_error(string $msg, int $status = 400, array $extra = []): never
{
    json_out(['ok' => false, 'error' => $msg] + $extra, $status);
}

function redirect(string $url): never
{
    header('Location: ' . $url, true, 302);
    exit;
}

/** 임시 파일에 쓴 뒤 rename 해서 쓰는 도중 끊겨도 파일이 깨지지 않게 한다 */
function atomic_write(string $path, string $data): void
{
    $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $data) !== strlen($data)) {
        @unlink($tmp);
        throw new RuntimeException('파일 쓰기 실패: ' . basename($path));
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('파일 교체 실패: ' . basename($path));
    }
}
