<?php
declare(strict_types=1);

/**
 * 백업 설정 · 서버 자동 백업 · 백업 알림 조건.
 *
 * 설정은 사용자마다 data/users/<uid>/settings.json 의 "backup":
 *   nag  (백업 알림, 화면 아래)  : on, days, changes, idleHours
 *   auto (서버 자동 백업 zip)    : on, days, changes, idleHours, keep, folder(로컬 모드만)
 * 조건(셋 중 하나라도 맞으면, 켠 것만 · 0 = 끔). 마지막 백업 뒤 고친 노트가 하나도 없으면 하지 않는다.
 *   days      : 마지막 백업 뒤 N일 지남
 *   changes   : 마지막 백업 뒤 고친 노트가 N개 이상
 *   idleHours : 마지막으로 고친 뒤 N시간 동안 더 안 고침 (고친 것이 쌓인 채 멈춘 경우)
 *
 * 자동 백업은 cron 없이 화면이 노트 목록을 불러올 때(state) "할 때 됐음" 을 알려 주면 화면이 backup_auto 를 따로 부른다.
 * 파일: <폴더>/note-auto-<uid>-YYYYmmdd-HHii.zip, 최근 keep 개만 남김.
 */
final class BackupAuto
{
    public const DEFAULTS = [
        'nag'  => ['on' => true, 'days' => 30, 'changes' => 100, 'idleHours' => 0],
        'auto' => ['on' => true, 'days' => 1, 'changes' => 30, 'idleHours' => 2, 'keep' => 10, 'folder' => ''],
    ];

    private static function userDir(string $uid): string
    {
        return DATA_DIR . '/users/' . $uid;
    }

    // ---------- 설정 ----------

    public static function settings(string $uid): array
    {
        $f = self::userDir($uid) . '/settings.json';
        $all = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        $b = is_array($all) && is_array($all['backup'] ?? null) ? $all['backup'] : [];
        $out = [];
        foreach (self::DEFAULTS as $k => $def) $out[$k] = self::clean(is_array($b[$k] ?? null) ? $b[$k] : [], $def);
        // 백업 알림은 로컬 모드(노트가 이 PC 에만 있음)에서만 기본으로 켬
        if (!isset($b['nag']['on'])) $out['nag']['on'] = local_mode();
        if (!local_mode()) $out['auto']['folder'] = '';
        return $out;
    }

    private static function clean(array $in, array $def): array
    {
        $o = [];
        foreach ($def as $k => $v) {
            $x = $in[$k] ?? $v;
            if (is_bool($v)) $o[$k] = (bool)$x;
            elseif (is_int($v)) $o[$k] = max(0, min($k === 'keep' ? 100 : 100000, (int)$x));
            else $o[$k] = trim((string)$x);
        }
        if (isset($o['keep']) && $o['keep'] < 1) $o['keep'] = 1;
        return $o;
    }

    public static function saveSettings(string $uid, array $backup): array
    {
        $cur = self::settings($uid);
        $new = [];
        foreach (self::DEFAULTS as $k => $def) $new[$k] = self::clean(is_array($backup[$k] ?? null) ? $backup[$k] + $cur[$k] : $cur[$k], $def);
        if (!local_mode()) $new['auto']['folder'] = '';
        if ($new['auto']['folder'] !== '') self::checkFolder($new['auto']['folder']);
        $f = self::userDir($uid) . '/settings.json';
        $all = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
        $all['backup'] = $new;
        file_put_contents($f, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        return $new;
    }

    /** 로컬 모드: 자동 백업을 둘 폴더(절대 경로). 없으면 만들고, 쓸 수 있는지 본다 */
    private static function checkFolder(string $dir): void
    {
        if (!preg_match('#^([A-Za-z]:[\\\\/]|/)#', $dir)) throw new RuntimeException('자동 백업 폴더는 전체 경로로 적어 주세요 (예: D:\\노트백업)');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) throw new RuntimeException('자동 백업 폴더를 만들 수 없습니다: ' . $dir);
        $t = rtrim($dir, '/\\') . '/.write-test';
        if (@file_put_contents($t, 'x') === false) throw new RuntimeException('자동 백업 폴더에 쓸 수 없습니다: ' . $dir);
        @unlink($t);
    }

    /** 자동 백업 zip 을 두는 폴더 */
    public static function dir(string $uid, ?array $cfg = null): string
    {
        $cfg ??= self::settings($uid);
        $f = $cfg['auto']['folder'] ?? '';
        $d = $f !== '' && local_mode() ? rtrim($f, '/\\') : DATA_DIR . '/backups/' . $uid;
        if (!is_dir($d)) @mkdir($d, 0700, true);
        return $d;
    }

    // ---------- 자동 백업 파일 ----------

    public static function validName(string $uid, string $name): bool
    {
        return (bool)preg_match('/^note-auto-' . preg_quote($uid, '/') . '-\d{8}-\d{4,6}\.zip$/', $name);
    }

    /** @return list<array{name:string, size:int, time:int}> 새 것부터 */
    public static function files(string $uid, ?array $cfg = null): array
    {
        $d = self::dir($uid, $cfg);
        $out = [];
        foreach (glob($d . '/note-auto-' . $uid . '-*.zip') ?: [] as $p) {
            $n = basename($p);
            if (self::validName($uid, $n)) $out[] = ['name' => $n, 'size' => (int)filesize($p), 'time' => (int)filemtime($p)];
        }
        usort($out, fn($a, $b) => $b['time'] <=> $a['time']);
        return $out;
    }

    public static function path(string $uid, string $name): string
    {
        if (!self::validName($uid, $name)) throw new RuntimeException('잘못된 백업 파일 이름');
        $p = self::dir($uid) . '/' . $name;
        if (!is_file($p)) throw new RuntimeException('백업 파일이 없습니다');
        return $p;
    }

    /** 지금 자동 백업 zip 하나 만들기. 오래된 것은 keep 개만 남기고 지움 */
    public static function run(string $uid): array
    {
        $cfg = self::settings($uid);
        $d = self::dir($uid, $cfg);
        $lock = fopen(DATA_DIR . '/users/' . $uid . '/.autobackup.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('이미 백업하는 중입니다');
        try {
            $tmp = Backup::make($uid);
            $name = 'note-auto-' . $uid . '-' . date('Ymd-His') . '.zip';
            if (!@rename($tmp, $d . '/' . $name)) {
                if (!@copy($tmp, $d . '/' . $name)) { @unlink($tmp); throw new RuntimeException('자동 백업 파일을 저장할 수 없습니다: ' . $d); }
                @unlink($tmp);
            }
            $files = self::files($uid, $cfg);
            foreach (array_slice($files, max(1, (int)$cfg['auto']['keep'])) as $old) @unlink($d . '/' . $old['name']);
            return ['name' => $name, 'size' => (int)filesize($d . '/' . $name)];
        } finally {
            flock($lock, LOCK_UN); fclose($lock);
        }
    }

    // ---------- 조건 ----------

    /** 마지막 백업(받기 · 자동) 시각과, 그 뒤 고친 노트 수 등 */
    public static function info(string $uid, Store $store, ?array $cfg = null): array
    {
        $cfg ??= self::settings($uid);
        $manual = (int)@filemtime(self::userDir($uid) . '/.lastbackup');
        $files = self::files($uid, $cfg);
        $auto = $files ? $files[0]['time'] : 0;
        $notes = $store->index()['notes'] ?? [];
        $lastEdit = 0;
        foreach ($notes as $m) $lastEdit = max($lastEdit, (int)($m['updated'] ?? 0));
        $count = fn(int $since) => count(array_filter($notes, fn($m) => (int)($m['updated'] ?? 0) > $since));
        return [
            'lastManual' => $manual,
            'lastAuto'   => $auto,
            'lastEdit'   => $lastEdit,
            'notes'      => count($notes),
            'changedSinceManual' => $count($manual),
            'changedSinceAuto'   => $count($auto),
            'autoDue'    => $cfg['auto']['on'] && self::due($cfg['auto'], $auto, $count($auto), $lastEdit),
            'autoDir'    => local_mode() ? self::dir($uid, $cfg) : '',
        ];
    }

    /** 조건 검사. $last: 마지막 백업 시각(0 = 없음), $changed: 그 뒤 고친 노트 수 */
    public static function due(array $c, int $last, int $changed, int $lastEdit): bool
    {
        if ($changed <= 0) return false;
        $now = time();
        if ($last === 0) return true;
        if ($c['days'] > 0 && $now - $last >= $c['days'] * 86400) return true;
        if ($c['changes'] > 0 && $changed >= $c['changes']) return true;
        if ($c['idleHours'] > 0 && $now - $lastEdit >= $c['idleHours'] * 3600) return true;
        return false;
    }
}
