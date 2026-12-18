<?php
/*
 * Plakar for Unraid - JSON API used by the WebGUI.
 *
 * POST /plugins/plakar/include/api.php
 *   action=<name>  payload=<json>  csrf_token=<Unraid token>
 *
 * Authentication and CSRF token checks are performed by the Unraid
 * WebGUI (local_prepend.php) before this file runs.
 */

require_once __DIR__ . '/lib.php';

@set_time_limit(90);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply($data): void
{
    echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $msg, int $http = 400): void
{
    http_response_code($http);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('POST required', 405);

$action = $_POST['action'] ?? '';
$in = json_decode($_POST['payload'] ?? '{}', true);
if (!is_array($in)) $in = [];

function need_kloset(array $in, string $field = 'kloset'): array
{
    $id = $in[$field] ?? '';
    if (!plk_valid_id($id)) fail('invalid kloset id');
    $k = plk_kloset($id);
    if (!$k) fail('kloset not found', 404);
    return $k;
}

function need_installed(): void
{
    if (!plk_installed()) fail('Plakar is not installed (' . PLK_BIN . ')');
}

function short_err(string $out, string $err): string
{
    $t = trim($err) !== '' ? $err : $out;
    $lines = array_filter(array_map('trim', explode("\n", $t)));
    return implode("\n", array_slice($lines, -6)) ?: 'unknown error';
}

/** Starts a Plakar command as a background task. */
function start_task(string $kind, string $label, array $cmd, array $extra = []): string
{
    $tid = plk_task_create($kind, $label, array_merge(['cmd' => $cmd], $extra));
    plk_task_spawn($tid, ['task', $tid]);
    return $tid;
}

try {
    switch ($action) {

        /* -------------------------------------------------------------- */
        case 'state':
            $jobs = [];
            $tasks = plk_tasks(200);
            foreach (plk_jobs() as $j) {
                $j['state'] = plk_job_state($j['id']);
                $j['running'] = plk_job_running($j['id'], $tasks);
                $j['cron'] = plk_schedule_cron($j['schedule'] ?? []);
                $jobs[] = $j;
            }
            reply([
                'installed' => plk_installed(),
                'version'   => plk_version(),
                'array'     => plk_array_started(),
                'settings'  => plk_settings(),
                'klosets'   => array_map('plk_kloset_public', plk_klosets()),
                'jobs'      => $jobs,
            ]);

        case 'sources':
            reply([
                'shares' => plk_shares(),
                'vms'    => plk_vms(),
                'system' => plk_system_paths(),
                'share_root' => PLK_MNT . '/user',
                'roots'  => array_values(array_filter([
                    ['path' => PLK_MNT . '/user', 'label' => 'Shares'],
                    ['path' => PLK_MNT . '/disks', 'label' => 'Unassigned devices'],
                    ['path' => PLK_MNT . '/remotes', 'label' => 'Remote shares'],
                ], fn($r) => is_dir($r['path']))),
            ]);

        case 'fs_ls':
            reply(plk_fs_ls((string)($in['path'] ?? '')));

        /* -------------------------------------------------------------- */
        /* Klosets                                                        */
        /* -------------------------------------------------------------- */
        case 'kloset_save':
            need_installed();
            $f = $in['kloset'] ?? [];
            $isNew = empty($f['id']);
            $id = $isNew ? plk_slug($f['name'] ?? '') : $f['id'];
            if (!plk_valid_id($id)) fail('invalid kloset name');
            $list = plk_klosets();
            $idx = null;
            foreach ($list as $i => $k) if ($k['id'] === $id) $idx = $i;
            if ($isNew && $idx !== null) fail("a kloset named \"$id\" already exists");
            if (!$isNew && $idx === null) fail('kloset not found', 404);
            $old = $idx !== null ? $list[$idx] : [];

            $type = in_array($f['type'] ?? '', ['fs', 'sftp', 's3', 'custom'], true) ? $f['type'] : 'fs';
            $k = [
                'id'          => $id,
                'name'        => trim($f['name'] ?? '') ?: $id,
                'type'        => $type,
                'path'        => plk_clean_path($f['path'] ?? ''),
                'sftp_user'   => trim($f['sftp_user'] ?? ''),
                'sftp_host'   => trim($f['sftp_host'] ?? ''),
                'sftp_port'   => (int)($f['sftp_port'] ?? 22),
                'sftp_path'   => trim($f['sftp_path'] ?? ''),
                's3_endpoint' => trim($f['s3_endpoint'] ?? ''),
                's3_bucket'   => trim($f['s3_bucket'] ?? ''),
                's3_access_key' => trim($f['s3_access_key'] ?? ''),
                's3_secret_key' => ($f['s3_secret_key'] ?? '') !== '' ? $f['s3_secret_key'] : ($old['s3_secret_key'] ?? ''),
                's3_tls'      => !empty($f['s3_tls']),
                'location'    => trim($f['location'] ?? ''),
                'options'     => (string)($f['options'] ?? ''),
                'encrypted'   => $isNew ? !empty($f['encrypted']) : !empty($old['encrypted']),
                'created'     => $old['created'] ?? time(),
            ];
            if ($type === 'fs' && $k['path'] === '') fail('invalid kloset path (absolute path required)');
            if ($type === 'sftp' && ($k['sftp_host'] === '' || !preg_match('/^[A-Za-z0-9.\-\[\]:]+$/', $k['sftp_host']))) fail('invalid SFTP host');
            if ($type === 's3' && ($k['s3_endpoint'] === '' || $k['s3_bucket'] === '')) fail('S3 endpoint and bucket are required');
            if ($type === 'custom' && !preg_match('#^[a-z0-9+.-]+://#i', $k['location'])) fail('invalid custom location (e.g. s3://..., sftp://...)');
            if (strpbrk(plk_kloset_location($k), "\n\r\0") !== false) fail('invalid location');

            // Passphrase. Plakar cannot change the passphrase of an existing kloset:
            // when editing, only a correction is accepted, verified before the key is overwritten.
            $pass = (string)($f['passphrase'] ?? '');
            $keyFile = plk_key_file($id);
            $verifyFile = null;
            $keyIsNew = false;
            if ($k['encrypted']) {
                if ($pass !== '') {
                    if (strlen($pass) < 8) fail('passphrase too short (8 characters minimum)');
                    if (strpbrk($pass, "\n\r") !== false) fail('the passphrase must not contain line breaks');
                    @mkdir(PLK_CFG . '/keys', 0700, true);
                    if ($isNew) {
                        // A leftover key from a removed kloset is backed up, never overwritten.
                        if (is_file($keyFile)) @rename($keyFile, $keyFile . '.bak-' . date('YmdHis'));
                        file_put_contents($keyFile, $pass);
                        @chmod($keyFile, 0600);
                        $keyIsNew = true;
                    } else {
                        $verifyFile = PLK_CFG . "/keys/.$id.verify";
                        file_put_contents($verifyFile, $pass);
                        @chmod($verifyFile, 0600);
                    }
                } elseif (!is_file($keyFile)) {
                    fail('a passphrase is required for an encrypted kloset');
                }
            }

            [$code, $out, $err] = plk_sync_store($k);
            if ($code !== 0) {
                if ($verifyFile) @unlink($verifyFile);
                if ($keyIsNew) @unlink($keyFile);
                if (!$isNew) plk_sync_store($old);
                fail("plakar store add: " . short_err($out, $err));
            }

            if ($verifyFile) {
                [$code, $out, $err] = plk_exec(array_merge(plk_global_args(), ['-keyfile', $verifyFile, 'at', '@' . $id, 'info']), 50);
                if ($code !== 0) {
                    @unlink($verifyFile);
                    plk_sync_store($old);
                    fail("The kloset rejected this passphrase, the previous key was kept.\n" . short_err($out, $err));
                }
                rename($verifyFile, $keyFile);
            }

            if ($idx === null) $list[] = $k; else $list[$idx] = $k;
            plk_save_klosets($list);

            if ($isNew && !empty($f['init'])) {
                // Initialization runs in the background: it can be slow (remote storage).
                // If it fails, the runner removes the kloset from the configuration.
                $argv = array_merge(plk_kloset_args($k), ['create']);
                if (!$k['encrypted']) $argv[] = '-plaintext';
                if (!empty($f['weak'])) $argv[] = '-weak-passphrase';
                if ($type === 'fs') @mkdir(dirname($k['path']), 0755, true);
                $tid = start_task('create', "Initializing kloset \"{$k['name']}\"", $argv,
                    ['kloset' => $id, 'lock' => $id, 'rollback_kloset' => $id, 'rollback_key' => $keyIsNew]);
                reply(['id' => $id, 'task' => $tid, 'message' => 'Initializing kloset...']);
            }
            reply(['id' => $id, 'message' => $verifyFile ? 'Kloset saved, passphrase verified.' : 'Kloset saved.']);

        case 'kloset_delete':
            $k = need_kloset($in, 'id');
            foreach (plk_jobs() as $j) {
                if (($j['kloset'] ?? '') === $k['id']) fail("the kloset is used by the job \"{$j['name']}\"");
            }
            plk_kloset_remove($k['id'], !empty($in['purge_key']));
            reply(['message' => 'Kloset removed from the configuration (the backed-up data was not deleted).']);

        case 'kloset_test':
            need_installed();
            $k = need_kloset($in, 'id');
            [$code, $out, $err] = plk_exec(array_merge(plk_kloset_args($k), ['info']), 50);
            if ($code !== 0) fail(short_err($out, $err));
            reply(['output' => trim($out)]);

        case 'kloset_action':
            need_installed();
            $k = need_kloset($in, 'id');
            $what = $in['what'] ?? '';
            $map = [
                'check'       => [['check'], 'Checking "%s"'],
                'check_fast'  => [['check', '-fast'], 'Quick check of "%s"'],
                'maintenance' => [['maintenance'], 'Maintenance of "%s"'],
            ];
            if (!isset($map[$what])) fail('unknown action');
            $tid = start_task($what, sprintf($map[$what][1], $k['name']), array_merge(plk_kloset_args($k), $map[$what][0]), ['kloset' => $k['id'], 'lock' => $k['id']]);
            reply(['task' => $tid]);

        case 'kloset_ui':
            need_installed();
            $k = need_kloset($in, 'id');
            // One UI at a time: stop the previous ones and wait until they have released
            // the port (the runner sends SIGTERM, then SIGKILL after 30 s).
            $previous = [];
            foreach (plk_tasks(200) as $t) {
                if ($t['kind'] === 'ui' && in_array($t['status'], ['running', 'pending'], true)) {
                    @touch(plk_task_file($t['id'], 'cancel'));
                    $previous[] = $t['id'];
                }
            }
            $deadline = microtime(true) + 40;
            while ($previous && microtime(true) < $deadline) {
                $previous = array_values(array_filter($previous, function ($id) {
                    $t = plk_task_get($id);
                    return $t && in_array($t['status'], ['running', 'pending'], true);
                }));
                if ($previous) usleep(300000);
            }
            if ($previous) fail("The previous UI did not stop, please try again in a moment.");
            $port = (int)plk_settings()['ui_port'];
            $token = bin2hex(random_bytes(16));
            $tid = start_task('ui', "Plakar UI for \"{$k['name']}\"",
                array_merge(plk_kloset_args($k), ['ui', '-addr', "0.0.0.0:$port", '-no-spawn']),
                ['kloset' => $k['id'], 'env' => ['PLAKAR_UI_TOKEN' => $token], 'port' => $port, 'token' => $token]);
            reply(['task' => $tid, 'port' => $port, 'token' => $token]);

        /* -------------------------------------------------------------- */
        /* Snapshots / restore                                            */
        /* -------------------------------------------------------------- */
        case 'snapshots':
            need_installed();
            $k = need_kloset($in);
            $filters = [];
            foreach (['job', 'name'] as $f) {
                if (!empty($in[$f])) {
                    if (!plk_valid_id($in[$f])) fail('invalid filter');
                    $filters[$f] = $in[$f];
                }
            }
            reply(plk_snapshots($k, $filters, 50));

        case 'snapshot_ls':
            need_installed();
            $k = need_kloset($in);
            $snap = $in['snap'] ?? '';
            $path = $in['path'] ?? '/';
            if (!preg_match('/^[0-9a-f]{4,64}$/', $snap)) fail('invalid snapshot id');
            if (!is_string($path) || $path === '' || $path[0] !== '/' || strpos($path, "\0") !== false) fail('invalid path');
            reply(plk_snapshot_ls($k, $snap, $path));

        case 'restore':
            need_installed();
            $k = need_kloset($in);
            $snap = $in['snap'] ?? '';
            $path = $in['path'] ?? '';
            $to = plk_clean_path($in['to'] ?? '');
            if (!preg_match('/^[0-9a-f]{4,64}$/', $snap)) fail('invalid snapshot id');
            if ($to === '' || $to === '/') fail('invalid destination');
            if (!is_string($path) || ($path !== '' && $path[0] !== '/')) fail('invalid path');
            if (!is_dir($to) && !@mkdir($to, 0755, true)) fail("cannot create $to");
            $target = $snap . ($path !== '' && $path !== '/' ? ':' . $path : '');
            $tid = start_task('restore', "Restore $target -> $to", array_merge(plk_kloset_args($k), ['restore', '-to', $to, $target]), ['kloset' => $k['id']]);
            reply(['task' => $tid]);

        case 'snapshot_rm':
            need_installed();
            $k = need_kloset($in);
            $ids = array_values(array_filter((array)($in['ids'] ?? []), fn($s) => is_string($s) && preg_match('/^[0-9a-f]{8,64}$/', $s)));
            if (!$ids) fail('no snapshot selected');
            $tid = start_task('rm', 'Deleting ' . count($ids) . " snapshot(s) from \"{$k['name']}\"",
                array_merge(plk_kloset_args($k), ['rm', '-apply'], $ids), ['kloset' => $k['id'], 'lock' => $k['id']]);
            reply(['task' => $tid]);

        /* -------------------------------------------------------------- */
        /* Backup jobs                                                    */
        /* -------------------------------------------------------------- */
        case 'job_save':
            $f = $in['job'] ?? [];
            $isNew = empty($f['id']);
            $id = $isNew ? plk_slug($f['name'] ?? '') : $f['id'];
            if (!plk_valid_id($id)) fail('invalid job name');
            $list = plk_jobs();
            $idx = null;
            foreach ($list as $i => $j) if ($j['id'] === $id) $idx = $i;
            if ($isNew && $idx !== null) {
                // Same name as an existing job: new id, appended (never overwrite the existing one).
                $id = $id . '-' . bin2hex(random_bytes(2));
                $idx = null;
            }
            if (!$isNew && $idx === null) fail('job not found', 404);
            if (!plk_kloset($f['kloset'] ?? '')) fail('choose a destination kloset');

            $sources = [];
            $names = [];
            foreach ((array)($f['sources'] ?? []) as $s) {
                $type = $s['type'] ?? '';
                $val = is_string($s['value'] ?? null) ? trim($s['value']) : '';
                if ($type === 'share') {
                    if (!preg_match('/^[^\/\0]+$/', $val) || $val === '.' || $val === '..') fail("invalid share: $val");
                } elseif ($type === 'vm') {
                    if ($val === '' || strpbrk($val, "\n\r\0/") !== false) fail("invalid VM: $val");
                } elseif ($type === 'path' || $type === 'system') {
                    $val = plk_clean_path($val);
                    if ($val === '' || $val === '/') fail('invalid path (must be absolute and not /)');
                    // A whole share picked in the folder tree is stored as a share.
                    if ($type === 'path' && dirname($val) === PLK_MNT . '/user') {
                        $type = 'share';
                        $val = basename($val);
                    }
                } else {
                    fail('unknown source type');
                }
                $name = plk_slug($type . '-' . ($type === 'path' || $type === 'system' ? ltrim($val, '/') : $val));
                $key = "$type:$val";
                if (isset($names[$name]) && $names[$name] === $key) continue; // duplicate
                // Different source, same name (long path cut at 60 chars, "a b" vs "a-b"): disambiguate.
                if (isset($names[$name])) $name = substr($name, 0, 51) . '-' . substr(md5($key), 0, 8);
                $names[$name] = $key;
                $sources[] = ['type' => $type, 'value' => $val, 'name' => $name];
            }
            // Drop folders already included through another selected source (no double backups).
            $roots = array_filter(array_map('plk_source_root', $sources));
            $kept = [];
            $seen = [];
            foreach ($sources as $s) {
                $r = plk_source_root($s);
                if ($r !== null) {
                    if (isset($seen[$r])) continue;
                    foreach ($roots as $other) if (strpos($r, $other . '/') === 0) continue 2;
                    $seen[$r] = true;
                }
                $kept[] = $s;
            }
            $sources = $kept;
            if (!$sources) fail('add at least one source to back up');

            $sched = (array)($f['schedule'] ?? []);
            $sched['mode'] = in_array($sched['mode'] ?? '', ['manual', 'hourly', 'daily', 'weekly', 'monthly', 'custom'], true) ? $sched['mode'] : 'manual';
            if ($sched['mode'] === 'custom' && plk_schedule_cron($sched) === null) fail('invalid cron expression');

            $ret = [];
            foreach (['keep_last', 'daily', 'weekly', 'monthly', 'yearly'] as $r) {
                $ret[$r] = max(0, min(10000, (int)($f['retention'][$r] ?? 0)));
            }

            $job = [
                'id'         => $id,
                'name'       => trim($f['name'] ?? '') ?: $id,
                'enabled'    => !empty($f['enabled']),
                'kloset'     => $f['kloset'],
                'sources'    => $sources,
                'excludes'   => (string)($f['excludes'] ?? ''),
                'check'      => !empty($f['check']),
                'vm_mode'    => in_array($f['vm_mode'] ?? '', ['stop', 'snapshot', 'live'], true) ? $f['vm_mode'] : 'stop',
                'vm_force'   => !empty($f['vm_force']),
                'vm_quiesce' => !empty($f['vm_quiesce']),
                'schedule'   => $sched,
                'retention'  => array_sum($ret) > 0 ? $ret : null,
            ];
            if ($idx === null) $list[] = $job; else $list[$idx] = $job;
            plk_save_jobs($list);
            reply(['id' => $id, 'message' => 'Job saved.']);

        case 'job_delete':
            $id = $in['id'] ?? '';
            if (!plk_valid_id($id) || !plk_job($id)) fail('job not found', 404);
            plk_save_jobs(array_filter(plk_jobs(), fn($j) => $j['id'] !== $id));
            @unlink(PLK_CFG . "/state/$id.json");
            @unlink(PLK_CFG . "/logs/$id.log");
            reply(['message' => 'Job deleted (existing snapshots are kept).']);

        case 'job_toggle':
            $id = $in['id'] ?? '';
            $list = plk_jobs();
            foreach ($list as &$j) if ($j['id'] === $id) $j['enabled'] = !empty($in['enabled']);
            unset($j);
            plk_save_jobs($list);
            reply(true);

        case 'job_run':
            need_installed();
            $id = $in['id'] ?? '';
            $job = plk_valid_id($id) ? plk_job($id) : null;
            if (!$job) fail('job not found', 404);
            if ($t = plk_job_running($id)) fail('this job is already running');
            $tid = plk_task_create('job', 'Backup "' . $job['name'] . '"', ['job' => $id, 'trigger' => 'manual']);
            plk_task_spawn($tid, ['job', $id, $tid]);
            reply(['task' => $tid]);

        case 'job_log':
            $id = $in['id'] ?? '';
            if (!plk_valid_id($id)) fail('invalid job');
            $f = PLK_CFG . "/logs/$id.log";
            reply(['log' => is_file($f) ? (string)file_get_contents($f) : '']);

        /* -------------------------------------------------------------- */
        /* Activity (background tasks)                                   */
        /* -------------------------------------------------------------- */
        case 'tasks':
            reply(plk_tasks((int)($in['limit'] ?? 30)));

        case 'task_log':
            $t = plk_task_get((string)($in['id'] ?? ''));
            if (!$t) fail('task not found', 404);
            $offset = max(0, (int)($in['offset'] ?? 0));
            $file = plk_task_file($t['id'], 'log');
            $size = is_file($file) ? filesize($file) : 0;
            if ($offset > $size) $offset = 0;
            // Return at most 512 KiB, favouring the end of the file.
            if ($size - $offset > 524288) $offset = $size - 524288;
            $chunk = $size > $offset ? (string)file_get_contents($file, false, null, $offset) : '';
            unset($t['env'], $t['cmd']);
            reply(['task' => $t, 'log' => $chunk, 'offset' => $size]);

        case 'task_cancel':
            $t = plk_task_get((string)($in['id'] ?? ''));
            if (!$t) fail('task not found', 404);
            if (in_array($t['status'], ['running', 'pending'], true)) touch(plk_task_file($t['id'], 'cancel'));
            reply(true);

        /* -------------------------------------------------------------- */
        /* Settings & integrations                                        */
        /* -------------------------------------------------------------- */
        case 'settings_save':
            plk_save_settings((array)($in['settings'] ?? []));
            reply(['message' => 'Settings saved.']);

        case 'pkg':
            need_installed();
            $what = $in['what'] ?? '';
            $name = $in['name'] ?? '';
            if ($what === 'list') {
                [$code, $out, $err] = plk_exec(array_merge(plk_global_args(), ['pkg', 'list']), 30);
                reply(['output' => trim($out . "\n" . $err)]);
            }
            if (!preg_match('/^[a-z0-9][a-z0-9_.-]{0,40}$/', $name)) fail('invalid integration name');
            if ($what === 'add') {
                $tid = start_task('pkg', "Installing integration $name", array_merge(plk_global_args(), ['pkg', 'add', $name]));
                reply(['task' => $tid]);
            }
            if ($what === 'rm') {
                [$code, $out, $err] = plk_exec(array_merge(plk_global_args(), ['pkg', 'rm', $name]), 30);
                if ($code !== 0) fail(short_err($out, $err));
                reply(['message' => "Integration $name removed."]);
            }
            fail('unknown action');

        default:
            fail('unknown action: ' . $action, 404);
    }
} catch (Throwable $e) {
    fail($e->getMessage(), 500);
}
