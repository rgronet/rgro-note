<?php
declare(strict_types=1);

/**
 * 비밀 노트북 (로컬 모드). 노트북 단위로 제목·본문을 암호화해서 저장한다. 설계: docs/설계_원격연결.md 11-2
 *
 * 열쇠 구조
 *   데이터 열쇠(노트북마다 무작위 32바이트) 로 노트를 암호화(XChaCha20-Poly1305, libsodium secretbox).
 *   데이터 열쇠는 두 번 감싸서 노트북 정보(index.json 의 notebooks[].secret)에 저장:
 *     wrap_pw : 잠금 암호에서 Argon2id 로 만든 열쇠로 감쌈
 *     wrap_rc : 복구 키(만들 때 한 번만 보여 줌)로 감쌈 → 잠금 암호를 잊었을 때
 *   열쇠는 디스크에 쓰지 않는다. 잠금을 풀면 화면(JavaScript 메모리)이 데이터 열쇠를 들고 있다가
 *   요청마다 X-Note-Keys 머리글로 보낸다(이 PC 127.0.0.1 안에서만). 10분 동안 안 쓰거나 새로고침하면 잊는다.
 *
 * 노트 파일 모양: "RGNOTE-ENC1\n" + base64(nonce + 암호문(제목\n본문))
 * index 의 제목·요약은 비우고, 목록용으로 et = 암호화한 "제목\n요약" 만 둔다.
 * 첨부 파일은 암호화하지 않는다(그림 주소로 바로 열려야 해서) — 화면에서 알린다.
 */
final class Secret
{
    public const HEAD = "RGNOTE-ENC1\n";
    private const RC_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function available(): bool
    {
        return function_exists('sodium_crypto_secretbox') && function_exists('sodium_crypto_pwhash');
    }

    /** 비밀 노트북을 쓸 수 있는지: 로컬 모드 + PHP sodium 확장 */
    public static function enabled(): bool
    {
        return Remote::enabled() && self::available();
    }

    private static function b64(string $s): string { return base64_encode($s); }
    private static function unb64(string $s): string { return (string)base64_decode($s, true); }

    private static function derive(string $secret, string $salt): string
    {
        return sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $secret, $salt,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    }

    private static function box(string $plain, string $key): string
    {
        $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return $n . sodium_crypto_secretbox($plain, $n, $key);
    }

    private static function unbox(string $blob, string $key): ?string
    {
        $nl = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if (strlen($blob) <= $nl || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) return null;
        $p = sodium_crypto_secretbox_open(substr($blob, $nl), substr($blob, 0, $nl), $key);
        return $p === false ? null : $p;
    }

    public static function normRecovery(string $s): string
    {
        return strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $s));
    }

    /** 새 비밀 설정 → [노트북에 저장할 secret 정보, 데이터 열쇠, 복구 키(보여 줄 것)] */
    public static function create(string $password): array
    {
        if (mb_strlen($password) < 4) throw new RuntimeException('잠금 암호는 4자 이상으로 하세요');
        $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $rc = '';
        for ($i = 0; $i < 24; $i++) $rc .= self::RC_CHARS[random_int(0, strlen(self::RC_CHARS) - 1)];
        $rcShow = implode('-', str_split($rc, 4));
        $sp = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $sr = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $meta = [
            'v' => 1, 'created' => time(),
            'salt_pw' => self::b64($sp), 'wrap_pw' => self::b64(self::box($key, self::derive($password, $sp))),
            'salt_rc' => self::b64($sr), 'wrap_rc' => self::b64(self::box($key, self::derive($rc, $sr))),
            'check'   => self::b64(self::box('rgro-ok', $key)),
        ];
        return [$meta, $key, $rcShow];
    }

    /** 잠금 암호(또는 복구 키)로 데이터 열쇠 꺼내기. 틀리면 null */
    public static function unlock(array $meta, string $secret): ?string
    {
        $k = self::unbox(self::unb64((string)($meta['wrap_pw'] ?? '')), self::derive($secret, self::unb64((string)$meta['salt_pw'])));
        if ($k === null) {
            $rc = self::normRecovery($secret);
            if (strlen($rc) === 24) $k = self::unbox(self::unb64((string)($meta['wrap_rc'] ?? '')), self::derive($rc, self::unb64((string)$meta['salt_rc'])));
        }
        return $k !== null && self::checkKey($meta, $k) ? $k : null;
    }

    public static function checkKey(array $meta, string $key): bool
    {
        return self::unbox(self::unb64((string)($meta['check'] ?? '')), $key) === 'rgro-ok';
    }

    /** 잠금 암호 바꾸기 (데이터 열쇠는 그대로, 복구 키도 그대로) */
    public static function rewrap(array $meta, string $key, string $newPassword): array
    {
        if (mb_strlen($newPassword) < 4) throw new RuntimeException('잠금 암호는 4자 이상으로 하세요');
        $sp = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $meta['salt_pw'] = self::b64($sp);
        $meta['wrap_pw'] = self::b64(self::box($key, self::derive($newPassword, $sp)));
        return $meta;
    }

    // ---------- 노트 내용 ----------

    public static function isSealed(string $raw): bool
    {
        return str_starts_with($raw, self::HEAD);
    }

    public static function seal(string $plain, string $key): string
    {
        return self::HEAD . self::b64(self::box($plain, $key));
    }

    public static function open(string $raw, string $key): ?string
    {
        if (!self::isSealed($raw)) return $raw;
        return self::unbox(self::unb64(trim(substr($raw, strlen(self::HEAD)))), $key);
    }

    /** 목록용 짧은 값(제목·요약) */
    public static function encSmall(string $s, string $key): string { return self::b64(self::box($s, $key)); }
    public static function decSmall(string $s, string $key): ?string { return self::unbox(self::unb64($s), $key); }

    /** 화면이 보낸 열쇠들(X-Note-Keys: base64(JSON {노트북id: base64 열쇠})) 중 맞는 것만 → [노트북id => 열쇠] */
    public static function keysFromRequest(array $idx): array
    {
        $h = (string)($_SERVER['HTTP_X_NOTE_KEYS'] ?? '');
        if ($h === '' || !self::available()) return [];
        $j = json_decode((string)base64_decode($h, true), true);
        if (!is_array($j)) return [];
        $out = [];
        foreach ($idx['notebooks'] as $nb) {
            $id = (string)$nb['id'];
            if (empty($nb['secret']) || !isset($j[$id])) continue;
            $k = self::unb64((string)$j[$id]);
            if (self::checkKey((array)$nb['secret'], $k)) $out[$id] = $k;
        }
        return $out;
    }

    public static function keyB64(string $key): string { return self::b64($key); }
}
