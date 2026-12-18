<?php
/*
 * Plakar for Unraid - shared library (WebGUI + CLI runner)
 *
 * All persistent configuration lives on the USB flash drive:
 *   /boot/config/plugins/plakar/
 *     settings.json   general settings
 *     klosets.json    kloset definitions (Plakar stores)
 *     jobs.json       backup jobs
 *     keys/<id>.key   passphrases of encrypted klosets
 *     plakar/         Plakar -configdir (stores.yml, policies...)
 *     data/           Plakar -datadir (s3, sftp integrations...)
 *     state/<id>.json result of each job's last run
 *     plakar.cron     schedule, merged by update_cron
 *
 * Volatile state (logs, running tasks) is kept in RAM: /var/local/plakar
 */

// Paths can be predefined (tests); on Unraid these defaults always apply.
defined('PLK_NAME') || define('PLK_NAME', 'plakar');
defined('PLK_CFG') || define('PLK_CFG', '/boot/config/plugins/plakar');
defined('PLK_PLUGIN') || define('PLK_PLUGIN', '/usr/local/emhttp/plugins/plakar');
defined('PLK_BIN') || define('PLK_BIN', '/usr/local/bin/plakar');
defined('PLK_RUN') || define('PLK_RUN', '/var/local/plakar');
defined('PLK_TASKS') || define('PLK_TASKS', PLK_RUN . '/tasks');
defined('PLK_VM_STAGING') || define('PLK_VM_STAGING', '/tmp/plakar-vm');
defined('PLK_RUNNER') || define('PLK_RUNNER', PLK_PLUGIN . '/scripts/plakar-run.php');
defined('PLK_MNT') || define('PLK_MNT', '/mnt');
defined('PLK_SHARE_CFG') || define('PLK_SHARE_CFG', '/boot/config/shares');
defined('PLK_EMHTTP_VAR') || define('PLK_EMHTTP_VAR', '/var/local/emhttp/var.ini');

/* ------------------------------------------------------------------ */
/* File helpers                                                       */
/* ------------------------------------------------------------------ */

function plk_read_json(string $file, $default = [])
{
    if (!is_file($file)) return $default;
    $data = json_decode((string)@file_get_contents($file), true);
    return is_array($data) ? $data : $default;
}

function plk_write_json(string $file, $data): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $tmp = $file . '.tmp' . getmypid();
    file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    @chmod($tmp, 0600);
    rename($tmp, $file);
}

function plk_valid_id($s): bool
{
    return is_string($s) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $s) === 1;
}

function plk_slug(string $s): string
{
    if (function_exists('iconv')) $s = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s;
    $s = preg_replace('/[^A-Za-z0-9_-]+/', '-', $s);
    $s = trim($s, '-_');
    return substr($s !== '' ? $s : 'x', 0, 60);
}

function plk_new_id(string $prefix): string
{
    return $prefix . '-' . bin2hex(random_bytes(4));
}

/* ------------------------------------------------------------------ */
/* Settings                                                           */
/* ------------------------------------------------------------------ */

function plk_default_settings(): array
{
    return [
        'cachedir'            => '/mnt/user/appdata/plakar/cache',
        'notify'              => 'errors',   // errors | always | never
        'ui_port'             => 9890,
        'vm_shutdown_timeout' => 300,
        'concurrency'         => 0,          // 0 = Plakar default
        'log_retention'       => 30,         // number of logs kept
    ];
}

function plk_settings(): array
{
    return array_merge(plk_default_settings(), plk_read_json(PLK_CFG . '/settings.json', []));
}

function plk_save_settings(array $s): void
{
    $clean = plk_default_settings();
    $clean['cachedir'] = plk_clean_path($s['cachedir'] ?? '') ?: $clean['cachedir'];
    $clean['notify'] = in_array($s['notify'] ?? '', ['errors', 'always', 'never'], true) ? $s['notify'] : 'errors';
    $clean['ui_port'] = max(1024, min(65535, (int)($s['ui_port'] ?? 9890)));
    $clean['vm_shutdown_timeout'] = max(30, min(3600, (int)($s['vm_shutdown_timeout'] ?? 300)));
    $clean['concurrency'] = max(0, min(256, (int)($s['concurrency'] ?? 0)));
    $clean['log_retention'] = max(1, min(1000, (int)($s['log_retention'] ?? 30)));
    plk_write_json(PLK_CFG . '/settings.json', $clean);
}

function plk_clean_path($p): string
{
    if (!is_string($p)) return '';
    $p = trim($p);
    if ($p === '' || $p[0] !== '/' || strpos($p, "\0") !== false) return '';
    if (preg_match('#(^|/)\.\.(/|$)#', $p)) return '';
    return rtrim($p, '/') ?: '/';
}

/* ------------------------------------------------------------------ */
/* Klosets                                                             */
/* ------------------------------------------------------------------ */

function plk_klosets(): array
{
    return plk_read_json(PLK_CFG . '/klosets.json', ['klosets' => []])['klosets'] ?? [];
}

function plk_save_klosets(array $list): void
{
    plk_write_json(PLK_CFG . '/klosets.json', ['klosets' => array_values($list)]);
}

function plk_kloset(string $id): ?array
{
    foreach (plk_klosets() as $k) if (($k['id'] ?? '') === $id) return $k;
    return null;
}

/** Removes a kloset from the configuration (Plakar store + list). Data is left untouched. */
function plk_kloset_remove(string $id, bool $deleteKey): void
{
    if (plk_installed()) plk_exec(array_merge(plk_global_args(), ['store', 'rm', $id]), 20);
    plk_save_klosets(array_filter(plk_klosets(), fn($x) => ($x['id'] ?? '') !== $id));
    if ($deleteKey) @unlink(plk_key_file($id));
}

function plk_key_file(string $id): string
{
    return PLK_CFG . '/keys/' . $id . '.key';
}

/** Builds the Plakar storage URI from the form fields. */
function plk_kloset_location(array $k): string
{
    switch ($k['type'] ?? 'fs') {
        case 'fs':
            return plk_clean_path($k['path'] ?? '');
        case 'sftp':
            $user = trim($k['sftp_user'] ?? '');
            $host = trim($k['sftp_host'] ?? '');
            $port = (int)($k['sftp_port'] ?? 0);
            $path = '/' . ltrim(trim($k['sftp_path'] ?? ''), '/');
            return 'sftp://' . ($user !== '' ? $user . '@' : '') . $host . ($port > 0 && $port !== 22 ? ':' . $port : '') . $path;
        case 's3':
            $ep = preg_replace('#^https?://#', '', trim($k['s3_endpoint'] ?? ''));
            return 's3://' . $ep . '/' . trim($k['s3_bucket'] ?? '', '/');
        default:
            return trim($k['location'] ?? '');
    }
}

/** key=value options passed to "plakar store add". */
function plk_kloset_options(array $k): array
{
    $opts = [];
    if (($k['type'] ?? '') === 's3') {
        if (($k['s3_access_key'] ?? '') !== '') $opts['access_key'] = $k['s3_access_key'];
        if (($k['s3_secret_key'] ?? '') !== '') $opts['secret_access_key'] = $k['s3_secret_key'];
        $opts['use_tls'] = !empty($k['s3_tls']) ? 'true' : 'false';
    }
    if (($k['type'] ?? '') === 'custom') {
        foreach (preg_split('/\r?\n/', (string)($k['options'] ?? '')) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
            [$kk, $vv] = explode('=', $line, 2);
            $kk = trim($kk);
            if (preg_match('/^[A-Za-z0-9_.-]+$/', $kk)) $opts[$kk] = trim($vv);
        }
    }
    return $opts;
}

/** "Public" view of a kloset, without secrets, for the WebGUI. */
function plk_kloset_public(array $k): array
{
    unset($k['s3_secret_key']);
    $k['has_secret'] = true;
    $k['has_key'] = is_file(plk_key_file($k['id']));
    return $k;
}

/* ------------------------------------------------------------------ */
/* Backup jobs                                                        */
/* ------------------------------------------------------------------ */

function plk_jobs(): array
{
    return plk_read_json(PLK_CFG . '/jobs.json', ['jobs' => []])['jobs'] ?? [];
}

function plk_save_jobs(array $list): void
{
    plk_write_json(PLK_CFG . '/jobs.json', ['jobs' => array_values($list)]);
    plk_write_cron();
}

function plk_job(string $id): ?array
{
    foreach (plk_jobs() as $j) if (($j['id'] ?? '') === $id) return $j;
    return null;
}

function plk_job_state(string $id): array
{
    return plk_read_json(PLK_CFG . "/state/$id.json", []);
}

/** Converts the form's schedule into a cron expression. */
function plk_schedule_cron(array $s): ?string
{
    $mode = $s['mode'] ?? 'manual';
    [$h, $m] = array_map('intval', explode(':', ($s['time'] ?? '03:00') . ':0'));
    $h = max(0, min(23, $h));
    $m = max(0, min(59, $m));
    switch ($mode) {
        case 'hourly':
            return "$m * * * *";
        case 'daily':
            return "$m $h * * *";
        case 'weekly':
            $d = max(0, min(6, (int)($s['dow'] ?? 0)));
            return "$m $h * * $d";
        case 'monthly':
            $d = max(1, min(28, (int)($s['dom'] ?? 1)));
            return "$m $h $d * *";
        case 'custom':
            $c = trim($s['cron'] ?? '');
            return preg_match('#^([0-9*/,\-]+\s+){4}[0-9*/,\-]+$#', $c) ? $c : null;
        default:
            return null;
    }
}

function plk_write_cron(): void
{
    $lines = ["# Generated by the Plakar plugin - do not edit"];
    foreach (plk_jobs() as $j) {
        if (empty($j['enabled'])) continue;
        $expr = plk_schedule_cron($j['schedule'] ?? []);
        if ($expr === null) continue;
        $lines[] = "$expr /usr/bin/php " . PLK_RUNNER . ' job ' . $j['id'] . ' >/dev/null 2>&1';
    }
    file_put_contents(PLK_CFG . '/plakar.cron', implode("\n", $lines) . "\n");
    if (is_executable('/usr/local/sbin/update_cron')) exec('/usr/local/sbin/update_cron >/dev/null 2>&1');
}

/* ------------------------------------------------------------------ */
/* Running Plakar                                                     */
/* ------------------------------------------------------------------ */

function plk_installed(): bool
{
    return is_executable(PLK_BIN);
}

/**
 * Effective cache directory. If the configured cache is on the array and the array is
 * stopped, a temporary cache in RAM is used instead of creating directories under
 * /mnt (they would be hidden once the array starts).
 */
function plk_cachedir(): string
{
    $dir = plk_settings()['cachedir'];
    if (strpos($dir, PLK_MNT . '/') === 0 && !plk_array_started()) return '/tmp/plakar-cache';
    return $dir;
}

/** Global arguments shared by every Plakar invocation. */
function plk_global_args(): array
{
    $s = plk_settings();
    $args = [PLK_BIN, '-configdir', PLK_CFG . '/plakar', '-datadir', PLK_CFG . '/data', '-cachedir', plk_cachedir()];
    if ((int)$s['concurrency'] > 0) array_push($args, '-concurrency', (string)$s['concurrency']);
    return $args;
}

/** Arguments to operate on a kloset: plakar ... [-keyfile k] at @id */
function plk_kloset_args(array $k): array
{
    $args = plk_global_args();
    if (!empty($k['encrypted']) && is_file(plk_key_file($k['id']))) {
        array_push($args, '-keyfile', plk_key_file($k['id']));
    }
    array_push($args, 'at', '@' . $k['id']);
    return $args;
}

/**
 * Runs a command without going through a shell.
 * Returns [code, stdout, stderr].
 */
function plk_exec(array $argv, int $timeout = 60, ?string $stdin = null): array
{
    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $env = ['PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'HOME' => '/root'];
    $p = @proc_open($argv, $desc, $pipes, '/', $env);
    if (!is_resource($p)) return [127, '', 'cannot start ' . $argv[0]];
    if ($stdin !== null) fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = $err = '';
    $start = time();
    while (true) {
        // Only watch pipes that are still open: once at EOF, stream_select would
        // return immediately on every iteration and the loop would burn a CPU.
        $r = array_values(array_filter([$pipes[1], $pipes[2]], fn($h) => !feof($h)));
        if ($r) {
            $w = $e = null;
            if (@stream_select($r, $w, $e, 1) !== false) {
                $out .= (string)stream_get_contents($pipes[1]);
                $err .= (string)stream_get_contents($pipes[2]);
            }
        } else {
            usleep(100000);
        }
        $st = proc_get_status($p);
        if (!$st['running']) {
            $out .= (string)stream_get_contents($pipes[1]);
            $err .= (string)stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($p);
            return [$st['exitcode'], $out, $err];
        }
        if (time() - $start > $timeout) {
            proc_terminate($p, 9);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($p);
            return [124, $out, $err . "\ntimed out ($timeout s)"];
        }
    }
}

function plk_version(): string
{
    if (!plk_installed()) return '';
    // Cached in RAM, invalidated when the binary changes (plugin update).
    $cache = PLK_RUN . '/version.json';
    $stamp = filemtime(PLK_BIN) . ':' . filesize(PLK_BIN);
    $c = plk_read_json($cache, []);
    if (($c['stamp'] ?? '') === $stamp) return (string)$c['version'];
    [$code, $out] = plk_exec([PLK_BIN, 'version'], 10);
    $v = $code === 0 ? trim(preg_replace('#^plakar[/\s]*#i', '', strtok($out, "\n"))) : '';
    if ($v !== '') plk_write_json($cache, ['stamp' => $stamp, 'version' => $v]);
    return $v;
}

/** (Re)declares the kloset in the Plakar configuration (stores.yml). */
function plk_sync_store(array $k): array
{
    $g = plk_global_args();
    plk_exec(array_merge($g, ['store', 'rm', $k['id']]), 20);
    $argv = array_merge($g, ['store', 'add', $k['id'], plk_kloset_location($k)]);
    foreach (plk_kloset_options($k) as $kk => $vv) $argv[] = "$kk=$vv";
    return plk_exec($argv, 20);
}

/* ------------------------------------------------------------------ */
/* Snapshots                                                           */
/* ------------------------------------------------------------------ */

/**
 * Lists the snapshots of a kloset. $filters: ['job'=>..,'name'=>..]
 * Output format of "plakar ls -uuid -tags":
 *   2026-12-17T03:00:00Z <uuid>   1.2 GiB       42s /mnt/user/appdata tags=a,b
 */
function plk_snapshots(array $k, array $filters = [], int $timeout = 120): array
{
    $argv = array_merge(plk_kloset_args($k), ['ls', '-uuid', '-tags']);
    foreach (['job', 'name', 'tag'] as $f) {
        if (!empty($filters[$f])) array_push($argv, "-$f", $filters[$f]);
    }
    [$code, $out, $err] = plk_exec($argv, $timeout);
    if ($code === 124) throw new RuntimeException("plakar ls did not answer within $timeout s (slow remote kloset?). Try the Plakar UI to explore this kloset.");
    if ($code !== 0) throw new RuntimeException(trim($err) ?: trim($out) ?: "plakar ls failed ($code)");
    $snaps = [];
    foreach (explode("\n", $out) as $line) {
        if (!preg_match('/^(\S+)\s+([0-9a-f]{8,})\s+([\d.]+ \S+)\s+(\S+)\s+(.*?)(?: tags=(\S*))?$/', rtrim($line), $m)) continue;
        $snaps[] = [
            'time'     => $m[1],
            'ts'       => strtotime($m[1]) ?: 0,
            'id'       => $m[2],
            'short'    => substr($m[2], 0, 8),
            'size'     => $m[3],
            'duration' => $m[4],
            'path'     => $m[5],
            'tags'     => isset($m[6]) && $m[6] !== '' ? explode(',', $m[6]) : [],
        ];
    }
    usort($snaps, fn($a, $b) => $b['ts'] <=> $a['ts']);
    return $snaps;
}

/** Contents of a directory inside a snapshot. */
function plk_snapshot_ls(array $k, string $snap, string $path, int $timeout = 50): array
{
    $argv = array_merge(plk_kloset_args($k), ['ls', $snap . ':' . $path]);
    [$code, $out, $err] = plk_exec($argv, $timeout);
    if ($code === 124) throw new RuntimeException("plakar ls did not answer within $timeout s.");
    if ($code !== 0) throw new RuntimeException(trim($err) ?: "plakar ls failed ($code)");
    $entries = [];
    foreach (explode("\n", $out) as $line) {
        if (!preg_match('/^(\S+) (\S+)\s+(\S+)\s+(\S+)\s+([\d.]+ \S+) (.*)$/', $line, $m)) continue;
        $name = preg_replace('/ -> .*$/', '', $m[6]);
        $entries[] = ['mtime' => $m[1], 'mode' => $m[2], 'user' => $m[3], 'group' => $m[4],
            'size' => $m[5], 'name' => $name, 'dir' => $m[2][0] === 'd', 'link' => $m[2][0] === 'L'];
    }
    // The first entry is the directory itself (even when it is empty).
    $self = $path === '/' ? '/' : basename(rtrim($path, '/'));
    if ($entries && $entries[0]['dir'] && in_array($entries[0]['name'], [$self, '/', '.'], true)) array_shift($entries);
    return $entries;
}

/**
 * GFS-style retention policy. Returns the IDs to delete.
 * $policy: keep_last, daily, weekly, monthly, yearly (0 = ignored)
 */
function plk_retention_select(array $snaps, array $policy): array
{
    $rules = [
        'daily'   => 'Y-m-d',
        'weekly'  => 'o-W',
        'monthly' => 'Y-m',
        'yearly'  => 'Y',
    ];
    $active = (int)($policy['keep_last'] ?? 0) > 0;
    foreach ($rules as $r => $_) $active = $active || (int)($policy[$r] ?? 0) > 0;
    if (!$active || count($snaps) === 0) return [];

    usort($snaps, fn($a, $b) => $b['ts'] <=> $a['ts']);
    $keep = [$snaps[0]['id'] => true]; // the most recent one is always kept
    foreach (array_slice($snaps, 0, (int)($policy['keep_last'] ?? 0)) as $s) $keep[$s['id']] = true;
    foreach ($rules as $rule => $fmt) {
        $n = (int)($policy[$rule] ?? 0);
        if ($n <= 0) continue;
        $seen = [];
        foreach ($snaps as $s) {
            $bucket = date($fmt, $s['ts']);
            if (isset($seen[$bucket])) continue;
            if (count($seen) >= $n) break;
            $seen[$bucket] = true;
            $keep[$s['id']] = true;
        }
    }
    $del = [];
    foreach ($snaps as $s) if (!isset($keep[$s['id']])) $del[] = $s['id'];
    return $del;
}

/* ------------------------------------------------------------------ */
/* Sources available on Unraid                                        */
/* ------------------------------------------------------------------ */

function plk_array_started(): bool
{
    $var = @parse_ini_file(PLK_EMHTTP_VAR);
    return is_array($var) && ($var['mdState'] ?? '') === 'STARTED';
}

function plk_share_path(string $share): string
{
    return PLK_MNT . '/user/' . $share;
}

function plk_shares(): array
{
    $shares = [];
    foreach (glob(PLK_SHARE_CFG . '/*.cfg') ?: [] as $f) {
        $name = basename($f, '.cfg');
        $cfg = @parse_ini_file($f) ?: [];
        $shares[$name] = ['name' => $name, 'path' => plk_share_path($name), 'comment' => $cfg['shareComment'] ?? ''];
    }
    foreach (glob(PLK_MNT . '/user/*', GLOB_ONLYDIR) ?: [] as $d) {
        $name = basename($d);
        if (!isset($shares[$name])) $shares[$name] = ['name' => $name, 'path' => $d, 'comment' => ''];
    }
    ksort($shares, SORT_NATURAL | SORT_FLAG_CASE);
    return array_values($shares);
}

function plk_vms(): array
{
    if (!is_executable('/usr/bin/virsh') || !file_exists('/var/run/libvirt/libvirt-sock')) return [];
    [$code, $out] = plk_exec(['/usr/bin/virsh', 'list', '--all', '--name'], 15);
    if ($code !== 0) return [];
    $vms = [];
    foreach (array_filter(array_map('trim', explode("\n", $out))) as $name) {
        [, $st] = plk_exec(['/usr/bin/virsh', 'domstate', $name], 10);
        $vms[] = ['name' => $name, 'state' => trim($st)];
    }
    return $vms;
}

/** "System" locations offered by default. */
function plk_system_paths(): array
{
    $paths = [
        ['label' => 'USB flash / Unraid configuration', 'path' => '/boot'],
        ['label' => 'appdata (container configuration)', 'path' => '/mnt/user/appdata'],
        ['label' => 'system (docker.img, libvirt.img)', 'path' => '/mnt/user/system'],
        ['label' => 'domains (VM disks)', 'path' => '/mnt/user/domains'],
        ['label' => 'isos', 'path' => '/mnt/user/isos'],
        ['label' => 'User scripts', 'path' => '/boot/config/plugins/user.scripts'],
    ];
    return array_values(array_filter($paths, fn($p) => file_exists($p['path'])));
}

/* ------------------------------------------------------------------ */
/* Background tasks (activity)                                       */
/* ------------------------------------------------------------------ */

function plk_task_file(string $tid, string $ext = 'json'): string
{
    return PLK_TASKS . "/$tid.$ext";
}

function plk_task_create(string $kind, string $label, array $extra = []): string
{
    if (!is_dir(PLK_TASKS)) @mkdir(PLK_TASKS, 0700, true);
    $tid = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
    plk_write_json(plk_task_file($tid), array_merge([
        'id' => $tid, 'kind' => $kind, 'label' => $label, 'status' => 'pending',
        'created' => time(), 'started' => null, 'ended' => null, 'exit' => null, 'pid' => null,
    ], $extra));
    touch(plk_task_file($tid, 'log'));
    return $tid;
}

function plk_task_get(string $tid): ?array
{
    if (!preg_match('/^[0-9A-Za-z-]+$/', $tid)) return null;
    $t = plk_read_json(plk_task_file($tid), null);
    if (!$t) return null;
    // A process that died without updating its state is marked as failed.
    if (in_array($t['status'], ['running', 'pending'], true) && $t['pid'] && !file_exists('/proc/' . (int)$t['pid'])) {
        $t['status'] = 'error';
        $t['message'] = 'process interrupted';
        plk_write_json(plk_task_file($tid), $t);
    } elseif ($t['status'] === 'pending' && !$t['pid'] && time() - (int)$t['created'] > 120) {
        $t['status'] = 'error';
        $t['message'] = 'the task did not start';
        plk_write_json(plk_task_file($tid), $t);
    }
    return $t;
}

function plk_task_update(string $tid, array $patch): void
{
    $t = plk_read_json(plk_task_file($tid), []);
    plk_write_json(plk_task_file($tid), array_merge($t, $patch));
}

function plk_tasks(int $limit = 50): array
{
    $files = glob(PLK_TASKS . '/*.json') ?: [];
    rsort($files);
    $out = [];
    foreach (array_slice($files, 0, $limit) as $f) {
        $t = plk_task_get(basename($f, '.json'));
        if ($t) $out[] = $t;
    }
    return $out;
}

function plk_task_spawn(string $tid, array $args): void
{
    $cmd = 'nohup setsid /usr/bin/php ' . escapeshellarg(PLK_RUNNER);
    foreach ($args as $a) $cmd .= ' ' . escapeshellarg($a);
    $cmd .= ' >/dev/null 2>&1 &';
    exec($cmd);
}

function plk_tasks_cleanup(int $keep): void
{
    $files = glob(PLK_TASKS . '/*.json') ?: [];
    rsort($files);
    foreach (array_slice($files, $keep) as $f) {
        $t = plk_read_json($f, []);
        if (in_array($t['status'] ?? '', ['running', 'pending'], true)) continue;
        @unlink($f);
        @unlink(preg_replace('/\.json$/', '.log', $f));
        @unlink(preg_replace('/\.json$/', '.cancel', $f));
    }
}

function plk_job_running(string $jobid, ?array $tasks = null): ?array
{
    foreach ($tasks ?? plk_tasks(200) as $t) {
        if (($t['job'] ?? '') === $jobid && in_array($t['status'], ['running', 'pending'], true)) return $t;
    }
    return null;
}

/* ------------------------------------------------------------------ */
/* Exclusions: same semantics as Plakar (kloset/exclude, which uses    */
/* go-git gitignore patterns matched against the absolute path)        */
/* ------------------------------------------------------------------ */

/** Exclusion lines of a job, exactly as the runner passes them to -ignore. */
function plk_job_ignore_lines(array $job): array
{
    $out = [];
    foreach (preg_split('/\r?\n/', (string)($job['excludes'] ?? '')) as $pat) {
        $pat = trim($pat);
        if ($pat !== '' && $pat[0] !== '#') $out[] = $pat;
    }
    return $out;
}

/** Parses exclusion lines (kloset preprocessLine + go-git ParsePattern). */
function plk_ignore_rules(array $lines): array
{
    $rules = [];
    foreach ($lines as $line) {
        $line = rtrim($line, "\r");
        $t = rtrim($line, ' ');
        if ($t !== $line && substr($t, -1) === '\\') $t = substr($t, 0, -1) . ' ';
        $line = $t;
        if ($line === '' || $line[0] === '#') continue;
        if (strncmp($line, '\\#', 2) === 0) $line = substr($line, 1);
        $r = ['inclusion' => false, 'dirOnly' => false];
        if ($line[0] === '!') {
            $r['inclusion'] = true;
            $line = substr($line, 1);
        }
        if (substr($line, -2) !== '\\ ') $line = rtrim($line, ' ');
        if (substr($line, -1) === '/') {
            $r['dirOnly'] = true;
            $line = substr($line, 0, -1);
        }
        $r['glob'] = strpos($line, '/') !== false;
        $r['pattern'] = explode('/', $line);
        $rules[] = $r;
    }
    return $rules;
}

/** go-git pattern.globMatch */
function plk_ignore_glob(array $r, array $path, bool $isDir): bool
{
    $matched = false;
    $canTraverse = false;
    $last = count($r['pattern']) - 1;
    foreach ($r['pattern'] as $i => $p) {
        if ($p === '') {
            $canTraverse = false;
            continue;
        }
        if ($p === '**') {
            if ($i === $last) break;
            $canTraverse = true;
            continue;
        }
        if (strpos($p, '**') !== false) return false;
        if (!$path) return false;
        if ($canTraverse) {
            $canTraverse = false;
            while ($path) {
                $e = array_shift($path);
                if (fnmatch($p, $e)) {
                    $matched = true;
                    break;
                } elseif (!$path) {
                    $matched = false;
                }
            }
        } else {
            if (!fnmatch($p, $path[0])) return false;
            $matched = true;
            array_shift($path);
        }
    }
    if ($matched && $r['dirOnly'] && !$isDir && !$path) $matched = false;
    return $matched;
}

/** go-git pattern.Match: null = no match, true = excluded, false = re-included (!pattern). */
function plk_ignore_rule_match(array $r, array $path, bool $isDir): ?bool
{
    if (!$path) return null;
    if ($r['glob']) {
        if (!plk_ignore_glob($r, $path, $isDir)) return null;
    } else {
        $ok = false;
        $n = count($path);
        foreach ($path as $i => $name) {
            if (!fnmatch($r['pattern'][0], $name)) continue;
            $ok = !($r['dirOnly'] && !$isDir && $i === $n - 1);
            break;
        }
        if (!$ok) return null;
    }
    return !$r['inclusion'];
}

/** kloset RuleSet.IsExcluded: the last matching rule wins. */
function plk_ignore_excluded(array $rules, string $path, bool $isDir): bool
{
    if (!$rules) return false;
    if ($path !== '' && $path[0] === '/') $path = substr($path, 1);
    $comps = explode('/', $path);
    $ignore = false;
    foreach ($rules as $r) {
        $m = plk_ignore_rule_match($r, $comps, $isDir);
        if ($m !== null) $ignore = $m;
    }
    return $ignore;
}

/**
 * Whether Plakar skips $path when backing up $root: it walks from $root down and
 * does not enter an excluded directory, so every level is checked.
 */
function plk_ignore_skips(array $rules, string $root, string $path, bool $isDir): bool
{
    if (!$rules) return false;
    $cur = $root;
    $rest = $path === $root ? [] : explode('/', substr($path, strlen($root) + 1));
    while (true) {
        $leaf = !$rest;
        if (plk_ignore_excluded($rules, $cur, $leaf ? $isDir : true)) return true;
        if ($leaf) return false;
        $cur .= '/' . array_shift($rest);
    }
}

/* ------------------------------------------------------------------ */
/* Backup coverage of files and folders                               */
/* ------------------------------------------------------------------ */

/** Path backed up by a source (null for VMs). */
function plk_source_root(array $src): ?string
{
    switch ($src['type'] ?? '') {
        case 'share':
            return plk_share_path($src['value']);
        case 'path':
        case 'system':
            return $src['value'];
        default:
            return null;
    }
}

/** Time of the last successful backup of one source of a job. */
function plk_source_last_ok(array $state, array $src): ?int
{
    if (isset($state['sources'][$src['name']]['last_ok'])) return (int)$state['sources'][$src['name']]['last_ok'];
    // States written before per-source tracking: a fully successful run covers every source.
    if (!isset($state['sources']) && ($state['status'] ?? '') === 'ok') return (int)$state['last_run'];
    return null;
}

/**
 * Adds 'cov' to each entry of directory $dir: which saved jobs back it up.
 *   cov.state: ok (backed up), changed (file modified since its last backup),
 *              planned (selected but not backed up yet), partial (folder containing
 *              backed-up items), excluded (inside a source but excluded), none
 *   cov.jobs:  [{job, name, state, last_ok}]
 * $entries: [['name' => .., 'dir' => bool, 'mtime' => int], ...]
 */
function plk_coverage(string $dir, array $entries, ?array $jobs = null): array
{
    $srcs = [];
    foreach ($jobs ?? plk_jobs() as $job) {
        $state = plk_job_state($job['id']);
        $rules = plk_ignore_rules(plk_job_ignore_lines($job));
        foreach ($job['sources'] ?? [] as $src) {
            $root = plk_source_root($src);
            if ($root === null) continue;
            $info = ['job' => $job['id'], 'name' => $job['name'] ?? $job['id'], 'last_ok' => plk_source_last_ok($state, $src)];
            if ($dir === $root || strpos($dir, $root . '/') === 0) {
                // Listing inside this source: is $dir itself reached by the walk?
                $srcs[] = $info + ['root' => $root, 'rules' => $rules, 'mode' => 'inside', 'skipped' => plk_ignore_skips($rules, $root, $dir, true)];
            } elseif (strpos($root, $dir . '/') === 0) {
                $srcs[] = $info + ['root' => $root, 'rules' => $rules, 'mode' => 'below'];
            }
        }
    }
    $rank = ['ok' => 5, 'changed' => 4, 'planned' => 3, 'partial' => 2, 'excluded' => 1, 'none' => 0];
    foreach ($entries as &$e) {
        $full = $dir . '/' . $e['name'];
        $hits = [];
        foreach ($srcs as $s) {
            $st = null;
            if ($s['mode'] === 'inside') {
                $st = $s['skipped'] || plk_ignore_excluded($s['rules'], $full, $e['dir']) ? 'excluded' : 'in';
            } elseif ($full === $s['root']) {
                $st = plk_ignore_skips($s['rules'], $s['root'], $full, $e['dir']) ? 'excluded' : 'in';
            } elseif ($e['dir'] && strpos($s['root'], $full . '/') === 0) {
                $st = 'partial';
            }
            if ($st === null) continue;
            if ($st === 'in') {
                if ($s['last_ok'] === null) $st = 'planned';
                elseif (!$e['dir'] && (int)($e['mtime'] ?? 0) > $s['last_ok']) $st = 'changed';
                else $st = 'ok';
            }
            $hits[] = ['job' => $s['job'], 'name' => $s['name'], 'state' => $st, 'last_ok' => $s['last_ok']];
        }
        $best = 'none';
        foreach ($hits as $h) if ($rank[$h['state']] > $rank[$best]) $best = $h['state'];
        $e['cov'] = ['state' => $best, 'jobs' => $hits];
    }
    unset($e);
    return $entries;
}

/* ------------------------------------------------------------------ */
/* Browsing the server's folders (choosing what to back up)            */
/* ------------------------------------------------------------------ */

/** Top-level folders that can be browsed: user shares, Unassigned Devices disks and remotes. */
function plk_browse_roots(): array
{
    return [PLK_MNT . '/user', PLK_MNT . '/disks', PLK_MNT . '/remotes'];
}

/** Lists a directory under one of plk_browse_roots(), with backup coverage. */
function plk_fs_ls(string $dir, int $limit = 2000): array
{
    $dir = plk_clean_path($dir);
    $allowed = false;
    foreach (plk_browse_roots() as $root) {
        if ($dir !== $root && strpos($dir, $root . '/') !== 0) continue;
        // No escaping the root through a symlink.
        $realRoot = realpath($root);
        $real = realpath($dir);
        $allowed = $realRoot !== false && $real !== false && ($real === $realRoot || strpos($real, $realRoot . '/') === 0);
        break;
    }
    if (!$allowed) throw new RuntimeException("path not allowed: $dir");
    if (!is_dir($dir)) throw new RuntimeException("not a directory: $dir");
    $names = @scandir($dir);
    if ($names === false) throw new RuntimeException("cannot read $dir");
    $names = array_values(array_diff($names, ['.', '..']));
    $entries = [];
    foreach ($names as $n) {
        $p = "$dir/$n";
        $st = @lstat($p);
        $link = is_link($p);
        $isDir = !$link && is_dir($p);
        $entries[] = ['name' => $n, 'dir' => $isDir, 'link' => $link,
            'size' => $isDir || !$st ? null : $st['size'], 'mtime' => $st ? $st['mtime'] : 0];
    }
    usort($entries, fn($a, $b) => ($b['dir'] <=> $a['dir']) ?: strnatcasecmp($a['name'], $b['name']));
    $total = count($entries);
    $entries = array_slice($entries, 0, $limit);
    return ['path' => $dir, 'entries' => plk_coverage($dir, $entries), 'total' => $total, 'truncated' => $total > $limit];
}

/* ------------------------------------------------------------------ */
/* Unraid notifications                                               */
/* ------------------------------------------------------------------ */

function plk_notify(string $subject, string $desc, string $importance = 'normal'): void
{
    $notify = '/usr/local/emhttp/webGui/scripts/notify';
    if (!is_executable($notify)) return;
    plk_exec([$notify, '-e', 'Plakar', '-s', $subject, '-d', $desc, '-i', $importance], 15);
}
