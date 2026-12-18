#!/usr/bin/php
<?php
/*
 * Plakar for Unraid - background task runner.
 *
 *   plakar-run.php job  <jobid> [taskid]   runs a backup job
 *   plakar-run.php task <taskid>           runs a stored command
 *
 * Started by cron (job) or by the WebGUI (job / task) through setsid+nohup.
 * Cancellation is requested by creating /var/local/plakar/tasks/<taskid>.cancel:
 * the runner stops the running Plakar process, then runs its cleanup steps
 * (restarting VMs, unmounting...).
 */

require_once dirname(__DIR__) . '/include/lib.php';

if (PHP_SAPI !== 'cli') exit(1);
umask(0077);

$mode = $argv[1] ?? '';
$TID = null;
$LOG = null;

function logline(string $msg): void
{
    global $LOG;
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n";
    if ($LOG) file_put_contents($LOG, $line, FILE_APPEND);
    else fwrite(STDERR, $line);
}

function cancelled(): bool
{
    global $TID;
    return $TID !== null && file_exists(plk_task_file($TID, 'cancel'));
}

/**
 * Runs a command, sending stdout/stderr to the task log.
 * Watches for cancellation requests. Returns the exit code.
 */
function run(array $argv, array $env = [], bool $mayCancel = true): int
{
    global $LOG;
    $shown = array_map(function ($a) {
        return preg_match('/^[A-Za-z0-9_\/.:@=,+-]+$/', $a) ? $a : escapeshellarg($a);
    }, $argv);
    logline('$ ' . implode(' ', $shown));
    $desc = [0 => ['file', '/dev/null', 'r'], 1 => ['file', $LOG, 'a'], 2 => ['file', $LOG, 'a']];
    $env = array_merge(['PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'HOME' => '/root'], $env);
    $p = proc_open($argv, $desc, $pipes, '/', $env);
    if (!is_resource($p)) {
        logline('ERROR: cannot start ' . $argv[0]);
        return 127;
    }
    $killedAt = null;
    while (true) {
        $st = proc_get_status($p);
        if (!$st['running']) {
            proc_close($p);
            return $killedAt ? 130 : $st['exitcode'];
        }
        if ($mayCancel && cancelled()) {
            if ($killedAt === null) {
                logline('Cancellation requested, stopping the process...');
                proc_terminate($p, 15);
                $killedAt = time();
            } elseif (time() - $killedAt > 30) {
                proc_terminate($p, 9);
            }
        }
        sleep(1);
    }
}

/** Short command whose output we need (virsh...). */
function capture(array $argv, int $timeout = 60): array
{
    return plk_exec($argv, $timeout);
}

/* ================================================================== */
/* VM                                                                  */
/* ================================================================== */

function virsh(array $args, int $timeout = 60): array
{
    return capture(array_merge(['/usr/bin/virsh'], $args), $timeout);
}

function vm_state(string $vm): string
{
    [, $out] = virsh(['domstate', $vm], 15);
    return trim($out);
}

/** Returns the list of block devices: [type, device, target, source]. */
function vm_blockdevs(string $vm): array
{
    [$code, $out, $err] = virsh(['domblklist', $vm, '--details']);
    if ($code !== 0) throw new RuntimeException("domblklist: " . trim($err));
    $devs = [];
    foreach (explode("\n", $out) as $line) {
        $parts = preg_split('/\s+/', trim($line), 4);
        if (count($parts) < 4 || $parts[0] === 'Type' || $parts[0][0] === '-') continue;
        $devs[] = ['type' => $parts[0], 'device' => $parts[1], 'target' => $parts[2], 'source' => $parts[3]];
    }
    return $devs;
}

function unmount_tree(string $dir): void
{
    $mounts = [];
    foreach (file('/proc/self/mounts') ?: [] as $l) {
        $mp = stripcslashes(explode(' ', $l)[1] ?? '');
        if (strpos($mp, $dir . '/') === 0) $mounts[] = $mp;
    }
    rsort($mounts);
    foreach ($mounts as $mp) {
        [$c] = capture(['/bin/umount', $mp], 60);
        if ($c !== 0) capture(['/bin/umount', '-l', $mp], 30);
    }
}

function rm_tree(string $dir): void
{
    if (!is_dir($dir)) return;
    unmount_tree($dir);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/**
 * Prepares a VM backup. Creates a staging directory containing:
 *   <vm>.xml, <vm>.inactive.xml, nvram/..., disks/<target>-<file> (read-only bind mounts)
 * Fills the context needed by vm_finish().
 */
function vm_prepare(string $vm, array $job, array $settings, ?array &$ctx): void
{
    $ctx = ['vm' => $vm, 'stopped' => false, 'snapshot' => false, 'overlays' => [], 'staging' => PLK_VM_STAGING . '/' . plk_slug($vm)];
    $mode = $job['vm_mode'] ?? 'stop';

    rm_tree($ctx['staging']);
    @mkdir($ctx['staging'] . '/disks', 0700, true);
    @mkdir($ctx['staging'] . '/nvram', 0700, true);

    // XML definition (live and inactive) + NVRAM (UEFI)
    [$c, $xml] = virsh(['dumpxml', $vm]);
    if ($c !== 0) throw new RuntimeException("VM not found: $vm");
    file_put_contents($ctx['staging'] . "/$vm.xml", $xml);
    [, $ixml] = virsh(['dumpxml', '--inactive', $vm]);
    file_put_contents($ctx['staging'] . "/$vm.inactive.xml", $ixml);
    if (preg_match_all('#<nvram[^>]*>([^<]+)</nvram>#', $xml, $m)) {
        foreach ($m[1] as $nv) {
            if (is_file($nv)) copy($nv, $ctx['staging'] . '/nvram/' . basename($nv));
        }
    }

    $devs = vm_blockdevs($vm);
    $disks = array_values(array_filter($devs, fn($d) => $d['device'] === 'disk' && $d['type'] === 'file' && $d['source'] !== '-'));
    foreach ($devs as $d) {
        if ($d['device'] === 'disk' && $d['type'] !== 'file') {
            logline("  WARNING: disk {$d['target']} ({$d['type']} {$d['source']}) skipped (only file-backed disks are backed up)");
        }
    }
    $ctx['disks'] = $disks;

    $state = vm_state($vm);
    logline("  VM state: $state, mode: $mode, " . count($disks) . ' disk(s)');

    if ($state === 'running' && $mode === 'stop') {
        logline('  shutting down the VM gracefully...');
        $ctx['stopped'] = true; // from now on vm_finish() restarts it whatever happens
        virsh(['shutdown', $vm]);
        $deadline = time() + (int)$settings['vm_shutdown_timeout'];
        $ctx['deadline'] = $deadline;
        while (vm_state($vm) !== 'shut off' && time() < $deadline) {
            if (cancelled()) throw new RuntimeException('cancelled');
            sleep(5);
        }
        if (vm_state($vm) !== 'shut off') {
            if (!empty($job['vm_force'])) {
                logline('  timeout reached, forcing power off (destroy)');
                virsh(['destroy', $vm]);
                sleep(3);
            } else {
                // Try to leave it in its original state
                throw new RuntimeException('the VM did not shut down within the timeout');
            }
        }
        logline('  VM stopped');
    } elseif ($state === 'running' && $mode === 'snapshot') {
        $tag = 'plakar-' . date('YmdHis');
        $args = ['snapshot-create-as', '--domain', $vm, '--name', $tag, '--disk-only', '--atomic', '--no-metadata'];
        foreach ($devs as $d) {
            if ($d['device'] === 'disk' && $d['type'] === 'file') {
                $ov = dirname($d['source']) . '/' . pathinfo($d['source'], PATHINFO_FILENAME) . ".$tag.qcow2";
                $ctx['overlays'][$d['target']] = $ov;
                array_push($args, '--diskspec', "{$d['target']},snapshot=external,file=$ov");
            } else {
                array_push($args, '--diskspec', "{$d['target']},snapshot=no");
            }
        }
        $ok = false;
        if (!empty($job['vm_quiesce'])) {
            [$c, , $err] = virsh(array_merge($args, ['--quiesce']), 120);
            $ok = $c === 0;
            if (!$ok) logline('  quiesce failed (no guest agent?): ' . trim($err) . ' - retrying without it');
        }
        if (!$ok) {
            [$c, , $err] = virsh($args, 120);
            if ($c !== 0) {
                $ctx['overlays'] = [];
                throw new RuntimeException('external snapshot failed: ' . trim($err));
            }
        }
        $ctx['snapshot'] = true;
        logline('  external snapshot created, the original disks are now frozen');
    } elseif ($state === 'running') {
        logline('  WARNING: live backup without snapshot, disk consistency is not guaranteed');
    } elseif ($state === 'paused') {
        logline('  VM is paused: backing it up as is');
    }

    // Read-only bind mounts of the disk files into the staging directory
    foreach ($disks as $d) {
        if (!is_file($d['source'])) {
            logline("  WARNING: disk file missing: {$d['source']}");
            continue;
        }
        $dst = $ctx['staging'] . '/disks/' . $d['target'] . '-' . basename($d['source']);
        touch($dst);
        [$c, , $err] = capture(['/bin/mount', '--bind', $d['source'], $dst]);
        if ($c !== 0) throw new RuntimeException("cannot mount {$d['source']}: " . trim($err));
        capture(['/bin/mount', '-o', 'remount,bind,ro', $dst]);
    }
    file_put_contents($ctx['staging'] . '/disks.txt', implode("\n", array_map(fn($d) => "{$d['target']} {$d['source']}", $disks)) . "\n");
}

/** Puts the VM back in its original state. Returns false on a serious problem. */
function vm_finish(array $ctx): bool
{
    $ok = true;
    unmount_tree($ctx['staging']);
    if ($ctx['snapshot']) {
        foreach ($ctx['overlays'] as $target => $ov) {
            logline("  merging overlay $target (blockcommit)...");
            [$c, , $err] = virsh(['blockcommit', $ctx['vm'], $target, '--active', '--pivot', '--wait'], 6 * 3600);
            if ($c === 0) {
                @unlink($ov);
            } else {
                $ok = false;
                logline("  CRITICAL ERROR: blockcommit of $target failed: " . trim($err));
                logline("  The VM is still running on overlay $ov - manual intervention required.");
                plk_notify('Plakar: action required', "Merging the snapshot of VM {$ctx['vm']} ($target) failed. Overlay: $ov", 'alert');
            }
        }
    }
    if ($ctx['stopped']) {
        // During an ACPI shutdown libvirt still reports "running": let the requested
        // shutdown finish (up to the original deadline + 60 s) before deciding.
        $until = max($ctx['deadline'] ?? 0, time() + 60);
        $state = vm_state($ctx['vm']);
        while (in_array($state, ['running', 'in shutdown'], true) && time() < $until) {
            sleep(5);
            $state = vm_state($ctx['vm']);
        }
    }
    if ($ctx['stopped'] && in_array($state, ['running', 'in shutdown'], true)) {
        logline("  the VM kept running (the guest ignored the shutdown), no restart needed");
    } elseif ($ctx['stopped']) {
        logline('  restarting the VM (state: ' . $state . ')');
        [$c, , $err] = virsh(['start', $ctx['vm']]);
        if ($c !== 0) {
            $ok = false;
            logline('  ERROR: cannot restart: ' . trim($err));
            plk_notify('Plakar: VM not restarted', "VM {$ctx['vm']} could not be restarted after the backup.", 'alert');
        }
    }
    rm_tree($ctx['staging']);
    return $ok;
}

/* ================================================================== */
/* Backup                                                             */
/* ================================================================== */

function backup_path(array $k, array $job, array $src, string $path): int
{
    $argv = array_merge(plk_kloset_args($k), [
        'backup', '-no-progress',
        '-job', $job['id'],
        '-name', $src['name'],
        '-tag', 'unraid,' . $src['type'],
    ]);
    foreach (plk_job_ignore_lines($job) as $pat) array_push($argv, '-ignore', $pat);
    if (!empty($job['check'])) $argv[] = '-check';
    $argv[] = $path;
    return run($argv);
}

function apply_retention(array $k, array $job, array $src): void
{
    $policy = $job['retention'] ?? [];
    try {
        $snaps = plk_snapshots($k, ['job' => $job['id'], 'name' => $src['name']], 600);
    } catch (Throwable $e) {
        logline('  retention: cannot list snapshots: ' . $e->getMessage());
        return;
    }
    $del = plk_retention_select($snaps, $policy);
    logline('  retention: ' . count($snaps) . ' snapshot(s), ' . count($del) . ' to delete');
    if (!$del) return;
    foreach (array_chunk($del, 50) as $chunk) {
        run(array_merge(plk_kloset_args($k), ['rm', '-apply'], $chunk), [], false);
    }
}

function run_job(string $jobid, ?string $tid): int
{
    global $TID, $LOG;
    $job = plk_job($jobid);
    if (!$job) {
        fwrite(STDERR, "unknown job: $jobid\n");
        return 2;
    }
    if ($tid === null) {
        // Scheduled run
        if (empty($job['enabled'])) return 0;
        if ($running = plk_job_running($jobid)) {
            plk_notify('Plakar: backup skipped', "\"{$job['name']}\" is already running.", 'warning');
            return 0;
        }
        $tid = plk_task_create('job', 'Backup "' . $job['name'] . '"', ['job' => $jobid, 'trigger' => 'cron']);
    }
    $TID = $tid;
    $LOG = plk_task_file($tid, 'log');
    $start = time();
    plk_task_update($tid, ['status' => 'running', 'started' => $start, 'pid' => getmypid()]);
    $settings = plk_settings();

    $results = [];
    $fatal = null;
    $k = plk_kloset($job['kloset'] ?? '');
    try {
        if (!plk_installed()) throw new RuntimeException('Plakar binary missing (' . PLK_BIN . ')');
        if (!$k) throw new RuntimeException('kloset not found: ' . ($job['kloset'] ?? '?'));

        // The cache does not count: plk_cachedir() falls back to /tmp while the array is stopped.
        $needsArray = $k['type'] === 'fs' && strpos($k['path'] ?? '', PLK_MNT . '/') === 0;
        foreach ($job['sources'] ?? [] as $s) {
            $onArray = in_array($s['type'], ['share', 'vm'], true) || strpos($s['value'], PLK_MNT . '/') === 0;
            $needsArray = $needsArray || $onArray;
        }
        if ($needsArray && !plk_array_started()) throw new RuntimeException('the array is not started');
        @mkdir(plk_cachedir(), 0700, true);

        // Only one writer per kloset at a time.
        $lock = fopen(PLK_RUN . '/kloset-' . $k['id'] . '.lock', 'c');
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            logline("Kloset \"{$k['name']}\" is busy, waiting...");
            plk_task_update($tid, ['message' => 'waiting for the kloset']);
            while (!flock($lock, LOCK_EX | LOCK_NB)) {
                if (cancelled()) throw new RuntimeException('cancelled');
                sleep(5);
            }
        }
        plk_task_update($tid, ['message' => null]);
        logline("Starting \"{$job['name']}\" to kloset \"{$k['name']}\" ({$k['id']})");

        foreach ($job['sources'] ?? [] as $i => $src) {
            if (cancelled()) throw new RuntimeException('cancelled');
            $label = "[{$src['type']}] {$src['value']}";
            plk_task_update($tid, ['message' => 'Source ' . ($i + 1) . '/' . count($job['sources']) . ': ' . $label]);
            logline("── Source $label (name: {$src['name']})");
            $t0 = time();
            $code = 1;
            $err = '';
            try {
                switch ($src['type']) {
                    case 'share':
                        $path = plk_share_path($src['value']);
                        if (!is_dir($path)) throw new RuntimeException("share not found: $path");
                        $code = backup_path($k, $job, $src, $path);
                        break;
                    case 'path':
                    case 'system':
                        if (!file_exists($src['value'])) throw new RuntimeException("path not found: {$src['value']}");
                        $code = backup_path($k, $job, $src, $src['value']);
                        break;
                    case 'vm':
                        $vctx = null;
                        try {
                            vm_prepare($src['value'], $job, $settings, $vctx);
                            $code = backup_path($k, $job, $src, $vctx['staging']);
                        } finally {
                            if ($vctx && !vm_finish($vctx)) {
                                $err = 'VM was not fully restored to its original state';
                                $code = $code === 0 ? 3 : $code;
                            }
                        }
                        break;
                    default:
                        throw new RuntimeException('unknown source type');
                }
                if ($code !== 0 && $err === '') $err = "plakar exited with code $code";
            } catch (Throwable $e) {
                $err = $e->getMessage();
                $code = $code ?: 1;
            }
            if ($code === 0) {
                logline('   ✔ done in ' . (time() - $t0) . ' s');
                if (!empty($job['retention']) && !cancelled()) apply_retention($k, $job, $src);
            } else {
                logline("   ✘ failed: $err");
            }
            $results[] = ['source' => $label, 'name' => $src['name'], 'ok' => $code === 0, 'error' => $err, 'started' => $t0];
        }
    } catch (Throwable $e) {
        $fatal = $e->getMessage();
        logline('ERROR: ' . $fatal);
    }

    $failed = count(array_filter($results, fn($r) => !$r['ok']));
    $okCount = count($results) - $failed;
    if ($fatal !== null || ($failed > 0 && $okCount === 0)) $status = 'error';
    elseif ($failed > 0) $status = 'warning';
    else $status = 'ok';
    if (cancelled()) $status = 'cancelled';

    $duration = time() - $start;
    $summary = $fatal ?? ($okCount . ' source(s) backed up' . ($failed ? ", $failed failed" : ''));
    logline("End: $status - $summary - duration {$duration} s");

    // Per-source history: a failed run must not hide an earlier successful backup.
    $prev = plk_job_state($jobid);
    $sources = $prev['sources'] ?? [];
    if (!isset($prev['sources']) && ($prev['status'] ?? '') === 'ok') {
        foreach ($job['sources'] ?? [] as $s) $sources[$s['name']] = ['last_ok' => (int)$prev['last_run']];
    }
    foreach ($results as $r) {
        $sources[$r['name']]['last_run'] = $r['started'];
        if ($r['ok']) $sources[$r['name']]['last_ok'] = $r['started'];
    }
    plk_write_json(PLK_CFG . "/state/$jobid.json", [
        'last_run' => $start, 'duration' => $duration, 'status' => $status,
        'message' => $summary, 'results' => $results, 'task' => $tid, 'sources' => $sources,
    ]);
    @mkdir(PLK_CFG . '/logs', 0700, true);
    @copy($LOG, PLK_CFG . "/logs/$jobid.log");
    plk_task_update($tid, ['status' => $status, 'ended' => time(), 'exit' => $status === 'ok' ? 0 : 1, 'message' => $summary]);

    $notify = $settings['notify'];
    if ($notify === 'always' || ($notify === 'errors' && in_array($status, ['error', 'warning'], true))) {
        $details = $summary;
        foreach ($results as $r) if (!$r['ok']) $details .= "\n" . $r['source'] . ': ' . $r['error'];
        $importance = ['ok' => 'normal', 'warning' => 'warning', 'error' => 'alert', 'cancelled' => 'warning'][$status];
        plk_notify("Plakar: \"{$job['name']}\" - " . ['ok' => 'success', 'warning' => 'partial', 'error' => 'failed', 'cancelled' => 'cancelled'][$status], $details, $importance);
    }
    plk_tasks_cleanup((int)$settings['log_retention']);
    return $status === 'ok' ? 0 : 1;
}

/* ================================================================== */
/* Generic task (restore, check, UI...)                               */
/* ================================================================== */

function run_task(string $tid): int
{
    global $TID, $LOG;
    $t = plk_task_get($tid);
    if (!$t || empty($t['cmd'])) return 2;
    $TID = $tid;
    $LOG = plk_task_file($tid, 'log');
    plk_task_update($tid, ['status' => 'running', 'started' => time(), 'pid' => getmypid()]);

    $lock = null;
    if (!empty($t['lock'])) {
        $lock = fopen(PLK_RUN . '/kloset-' . $t['lock'] . '.lock', 'c');
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            logline('Kloset is busy, waiting...');
            while (!flock($lock, LOCK_EX | LOCK_NB)) {
                if (cancelled()) break;
                sleep(5);
            }
        }
    }
    $code = cancelled() ? 130 : run($t['cmd'], $t['env'] ?? []);
    $status = $code === 0 ? 'ok' : (cancelled() ? 'cancelled' : 'error');
    logline("Finished (code $code)");
    if ($status !== 'ok' && !empty($t['rollback_kloset'])) {
        $rid = $t['rollback_kloset'];
        $used = array_filter(plk_jobs(), fn($j) => ($j['kloset'] ?? '') === $rid);
        if ($used) {
            logline("Initialization failed: kloset \"$rid\" is kept because a job already uses it.");
        } else {
            plk_kloset_remove($rid, !empty($t['rollback_key']));
            logline("Initialization failed: kloset \"$rid\" was removed from the configuration, you can create it again.");
        }
    }
    plk_task_update($tid, ['status' => $status, 'ended' => time(), 'exit' => $code]);
    plk_tasks_cleanup((int)plk_settings()['log_retention']);
    return $code;
}

switch ($mode) {
    case 'job':
        $jobid = $argv[2] ?? '';
        if (!plk_valid_id($jobid)) exit(2);
        exit(run_job($jobid, $argv[3] ?? null));
    case 'task':
        exit(run_task($argv[2] ?? ''));
    default:
        fwrite(STDERR, "usage: plakar-run.php job <jobid> [taskid] | task <taskid>\n");
        exit(2);
}
