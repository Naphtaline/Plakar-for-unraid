<?php
// End-to-end tests of include/api.php and scripts/plakar-run.php against tests/fake-plakar.
// Run through tests/run.sh (sets up an isolated root).
$T = PLK_TEST_ROOT;

/** Processes (other than ourselves) whose command line contains $needle. */
function procs(string $needle): array {
    $out = [];
    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $f) {
        $cmd = str_replace("\0", ' ', (string)@file_get_contents($f));
        if ($cmd !== '' && strpos($cmd, $needle) !== false) $out[] = basename(dirname($f)) . ' ' . $cmd;
    }
    return $out;
}
$fails = 0; $n = 0;
function eq($name, $got, $want) { global $fails, $n; $n++; if ($got !== $want) { $fails++; echo "FAIL $name\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n"; } }
function ok($name, $cond, $info = '') { global $fails, $n; $n++; if (!$cond) { $fails++; echo "FAIL $name $info\n"; } }
function api($action, $payload = []) {
    global $T;
    $out = shell_exec('php -d display_errors=stdout -d error_reporting=E_ALL ' . escapeshellarg(__DIR__ . '/call.php') . ' ' . escapeshellarg($action) . ' ' . escapeshellarg(json_encode($payload)) . ' 2>&1');
    $j = json_decode((string)$out, true);
    if (!is_array($j)) { echo "  !! non-JSON output for $action: $out\n"; return ['ok' => false, 'error' => 'NONJSON', 'raw' => $out]; }
    return $j;
}
function wait_task($tid, $max = 30) {
    $t0 = time();
    do { $r = api('task_log', ['id' => $tid]); $st = $r['data']['task']['status'] ?? '?'; if (!in_array($st, ['running', 'pending'], true)) return $r['data']; usleep(300000); } while (time() - $t0 < $max);
    return $r['data'];
}
function calls() { global $T; return array_map(fn($l) => json_decode($l, true), file("$T/calls.log", FILE_IGNORE_NEW_LINES) ?: []); }
function sub($c) { $i = array_search('at', $c); return $i === false ? ($c[array_key_first(array_filter($c, fn($x) => $x[0] !== '-' && $x[0] !== '/'))] ?? '') : $c[$i + 2]; }
function reset_calls() { global $T; @unlink("$T/calls.log"); }
$CFG = "$T/cfg";

// --- basics
putenv('METHOD=GET'); eq('GET refused', api('state')['error'] ?? null, 'POST required'); putenv('METHOD');
eq('unknown action', api('nope')['error'], 'unknown action: nope');
$s = api('state');
ok('state ok', $s['ok']); eq('state version', $s['data']['version'], 'v1.1.8'); eq('state empty klosets', $s['data']['klosets'], []);
ok('sources ok', api('sources')['ok']);
api('settings_save', ['settings' => ['cachedir' => "$T/cache"]]); // keep the host's /tmp clean

// --- kloset creation (encrypted, init)
eq('kloset no path', api('kloset_save', ['kloset' => ['name' => 'X', 'type' => 'fs', 'path' => 'rel']])['error'], 'invalid kloset path (absolute path required)');
eq('kloset short pass', api('kloset_save', ['kloset' => ['name' => 'X', 'type' => 'fs', 'path' => "$T/repo", 'encrypted' => true, 'passphrase' => 'short']])['error'], 'passphrase too short (8 characters minimum)');
eq('kloset no pass', api('kloset_save', ['kloset' => ['name' => 'X', 'type' => 'fs', 'path' => "$T/repo", 'encrypted' => true]])['error'], 'a passphrase is required for an encrypted kloset');
eq('kloset bad sftp', api('kloset_save', ['kloset' => ['name' => 'X', 'type' => 'sftp', 'sftp_host' => 'a;b']])['error'], 'invalid SFTP host');
reset_calls();
$r = api('kloset_save', ['kloset' => ['name' => 'NAS Local', 'type' => 'fs', 'path' => "$T/repo/nas", 'encrypted' => true, 'passphrase' => 'goodpass1', 'init' => true]]);
ok('kloset create ok', $r['ok'], json_encode($r)); eq('kloset id slug', $r['data']['id'] ?? null, 'NAS-Local');
$t = wait_task($r['data']['task']);
eq('create task ok', $t['task']['status'], 'ok');
eq('key file content', @file_get_contents("$CFG/keys/NAS-Local.key"), 'goodpass1');
eq('key file perms', decoct(fileperms("$CFG/keys/NAS-Local.key") & 0777), '600');
$cs = calls();
ok('store add called', (bool)array_filter($cs, fn($c) => in_array('add', $c) && in_array('NAS-Local', $c) && in_array("$T/repo/nas", $c)));
$create = array_values(array_filter($cs, fn($c) => in_array('create', $c)))[0] ?? [];
ok('create with keyfile', in_array('-keyfile', $create) && !in_array('-plaintext', $create), json_encode($create));
ok('create log has Finished', strpos($t['log'], 'Finished (code 0)') !== false);
eq('kloset duplicate', api('kloset_save', ['kloset' => ['name' => 'NAS Local', 'type' => 'fs', 'path' => "$T/repo/x", 'encrypted' => false]])['error'], 'a kloset named "NAS-Local" already exists');

// --- plaintext kloset, failing init -> rollback
touch("$T/ctl/create_fail");
$r = api('kloset_save', ['kloset' => ['name' => 'Broken', 'type' => 'fs', 'path' => "$T/repo/broken", 'encrypted' => true, 'passphrase' => 'whatever1', 'init' => true]]);
$t = wait_task($r['data']['task']);
eq('failed create status', $t['task']['status'], 'error');
ok('failed create rollback log', strpos($t['log'], 'was removed from the configuration') !== false, $t['log']);
eq('failed create removed', array_column(api('state')['data']['klosets'], 'id'), ['NAS-Local']);
ok('failed create key removed', !file_exists("$CFG/keys/Broken.key"));
unlink("$T/ctl/create_fail");
$r = api('kloset_save', ['kloset' => ['name' => 'Broken', 'type' => 'fs', 'path' => "$T/repo/broken", 'encrypted' => false, 'init' => true]]);
ok('recreate after rollback', $r['ok'], json_encode($r)); $t = wait_task($r['data']['task']);
$create = array_values(array_filter(calls(), fn($c) => in_array('create', $c) && in_array('@Broken', $c)));
ok('plaintext flag', in_array('-plaintext', end($create)));

// --- edit: wrong passphrase keeps key, right one is accepted
$r = api('kloset_save', ['kloset' => ['id' => 'NAS-Local', 'name' => 'NAS-Local', 'type' => 'fs', 'path' => "$T/repo/nas", 'passphrase' => 'badpass99']]);
ok('edit wrong pass rejected', !$r['ok'] && strpos($r['error'], 'previous key was kept') !== false, json_encode($r));
eq('edit wrong pass key kept', file_get_contents("$CFG/keys/NAS-Local.key"), 'goodpass1');
ok('edit wrong pass no verify file', !glob("$CFG/keys/.*verify"));
file_put_contents("$CFG/keys/NAS-Local.key", 'corrupted');
$r = api('kloset_save', ['kloset' => ['id' => 'NAS-Local', 'name' => 'NAS-Local', 'type' => 'fs', 'path' => "$T/repo/nas", 'passphrase' => 'goodpass1']]);
eq('edit fix key', $r['data']['message'] ?? $r['error'], 'Kloset saved, passphrase verified.');
eq('edit fix key file', file_get_contents("$CFG/keys/NAS-Local.key"), 'goodpass1');
$r = api('kloset_save', ['kloset' => ['id' => 'NAS-Local', 'name' => 'NAS-Local', 'type' => 'fs', 'path' => "$T/repo/nas"]]);
eq('edit no pass', $r['data']['message'] ?? $r['error'], 'Kloset saved.');

// --- kloset ops
$r = api('kloset_test', ['id' => 'NAS-Local']); ok('kloset_test', $r['ok'] && strpos($r['data']['output'], 'Snapshots') !== false, json_encode($r));
$r = api('kloset_action', ['id' => 'NAS-Local', 'what' => 'check_fast']); $t = wait_task($r['data']['task']);
eq('check task', $t['task']['status'], 'ok');
eq('bad action', api('kloset_action', ['id' => 'NAS-Local', 'what' => 'rm'])['error'], 'unknown action');
eq('bad kloset id', api('kloset_test', ['id' => '../x'])['error'], 'invalid kloset id');
$r = api('snapshots', ['kloset' => 'NAS-Local']); eq('snapshots', count($r['data'] ?? []), 3);
eq('snapshots bad filter', api('snapshots', ['kloset' => 'NAS-Local', 'job' => 'a b'])['error'], 'invalid filter');
$r = api('snapshot_ls', ['kloset' => 'NAS-Local', 'snap' => 'ffff1234', 'path' => '/mnt/user/appdata']); eq('snapshot_ls', count($r['data'] ?? []), 3);
eq('snapshot_ls bad snap', api('snapshot_ls', ['kloset' => 'NAS-Local', 'snap' => 'xyz', 'path' => '/'])['error'], 'invalid snapshot id');
$r = api('restore', ['kloset' => 'NAS-Local', 'snap' => 'ffff1234', 'path' => '/mnt/user/appdata/plex', 'to' => "$T/restore/r1"]);
$t = wait_task($r['data']['task']); eq('restore task', $t['task']['status'], 'ok');
$rc = array_values(array_filter(calls(), fn($c) => in_array('restore', $c)));
eq('restore args', array_slice(end($rc), -3), ['-to', "$T/restore/r1", 'ffff1234:/mnt/user/appdata/plex']);
eq('restore to /', api('restore', ['kloset' => 'NAS-Local', 'snap' => 'ffff1234', 'to' => '/'])['error'], 'invalid destination');
$r = api('snapshot_rm', ['kloset' => 'NAS-Local', 'ids' => ['ffff12345678', 'bad', '; rm']]); $t = wait_task($r['data']['task']);
$rm = array_values(array_filter(calls(), fn($c) => in_array('-apply', $c)));
eq('rm filtered ids', array_slice(end($rm), -1), ['ffff12345678']);

// --- jobs
eq('job no kloset', api('job_save', ['job' => ['name' => 'J']])['error'], 'choose a destination kloset');
eq('job no source', api('job_save', ['job' => ['name' => 'J', 'kloset' => 'NAS-Local']])['error'], 'add at least one source to back up');
eq('job bad share', api('job_save', ['job' => ['name' => 'J', 'kloset' => 'NAS-Local', 'sources' => [['type' => 'share', 'value' => '../etc']]]])['error'], 'invalid share: ../etc');
eq('job path /', api('job_save', ['job' => ['name' => 'J', 'kloset' => 'NAS-Local', 'sources' => [['type' => 'path', 'value' => '/']]]])['error'], 'invalid path (must be absolute and not /)');
eq('job bad cron', api('job_save', ['job' => ['name' => 'J', 'kloset' => 'NAS-Local', 'sources' => [['type' => 'path', 'value' => "$T/src/data"]], 'schedule' => ['mode' => 'custom', 'cron' => 'x']]])['error'], 'invalid cron expression');
$r = api('job_save', ['job' => ['name' => 'Nightly', 'kloset' => 'NAS-Local', 'enabled' => true, 'excludes' => "*.tmp\n# comment\n\ncache/",
  'check' => true, 'sources' => [['type' => 'path', 'value' => "$T/src/data/"], ['type' => 'path', 'value' => "$T/src/data"], ['type' => 'path', 'value' => "$T/src/missing"]],
  'schedule' => ['mode' => 'daily', 'time' => '02:30'], 'retention' => ['keep_last' => 1]]]);
eq('job save', $r['data']['id'] ?? $r['error'], 'Nightly');
$job = api('state')['data']['jobs'][0];
eq('job dedup sources', count($job['sources']), 2);
eq('job cron', $job['cron'], '30 2 * * *');
ok('cron file has job', strpos(file_get_contents("$CFG/plakar.cron"), "30 2 * * * /usr/bin/php") !== false);
$r2 = api('job_save', ['job' => ['name' => 'Nightly', 'kloset' => 'NAS-Local', 'sources' => [['type' => 'path', 'value' => "$T/src/data"]]]]);
ok('job same name gets suffix', preg_match('/^Nightly-[0-9a-f]{4}$/', $r2['data']['id'] ?? '') === 1);
api('job_delete', ['id' => $r2['data']['id']]);
eq('kloset delete in use', api('kloset_delete', ['id' => 'NAS-Local'])['error'], 'the kloset is used by the job "Nightly"');

// --- run job: one source ok, one missing -> warning
reset_calls();
$r = api('job_run', ['id' => 'Nightly']); ok('job_run', $r['ok'], json_encode($r));
$t = wait_task($r['data']['task'], 60);
eq('job status partial', $t['task']['status'], 'warning');
eq('job summary', $t['task']['message'], '1 source(s) backed up, 1 failed');
$bk = array_values(array_filter(calls(), fn($c) => in_array('backup', $c)));
eq('one backup call', count($bk), 1);
$b = $bk[0] ?? [];
foreach (['-no-progress', '-check'] as $flag) ok("backup has $flag", in_array($flag, $b));
$i = array_search('-job', $b); eq('backup -job', $b[$i + 1] ?? null, 'Nightly');
$i = array_search('-tag', $b); eq('backup -tag', $b[$i + 1] ?? null, 'unraid,path');
eq('backup ignores', array_values(array_map(fn($k) => $b[$k + 1], array_keys($b, '-ignore'))), ['*.tmp', 'cache/']);
eq('backup path last', end($b), "$T/src/data");
ok('retention ran', (bool)array_filter(calls(), fn($c) => in_array('-apply', $c)));
ok('log mentions missing path', strpos($t['log'], "path not found: $T/src/missing") !== false, $t['log']);
$st = json_decode(file_get_contents("$CFG/state/Nightly.json"), true);
eq('state file status', $st['status'], 'warning');
ok('job_log persisted', strpos(api('job_log', ['id' => 'Nightly'])['data']['log'], 'End: warning') !== false);
ok('task_log offset', api('task_log', ['id' => $r['data']['task'], 'offset' => 10])['data']['offset'] === filesize("$T/run/tasks/{$r['data']['task']}.log"));
ok('task_log hides cmd/env', !isset(api('task_log', ['id' => $r['data']['task']])['data']['task']['cmd']));

// --- cancel a running job + no double run
api('job_save', ['job' => ['id' => 'Nightly', 'name' => 'Nightly', 'kloset' => 'NAS-Local', 'enabled' => true, 'sources' => [['type' => 'path', 'value' => "$T/src/data"]], 'schedule' => ['mode' => 'manual']]]);
touch("$T/ctl/backup_slow");
$r = api('job_run', ['id' => 'Nightly']); $tid = $r['data']['task'];
sleep(2);
eq('double run refused', api('job_run', ['id' => 'Nightly'])['error'], 'this job is already running');
eq('state shows running', api('state')['data']['jobs'][0]['running']['id'] ?? null, $tid);
api('task_cancel', ['id' => $tid]);
$t0 = time(); $t = wait_task($tid, 40);
eq('cancelled status', $t['task']['status'], 'cancelled');
ok('cancel was quick (' . (time() - $t0) . 's)', time() - $t0 < 10);
$orph = array_filter(procs("$T/bin/plakar"), fn($p) => strpos($p, ' backup ') !== false); ok('no orphan fake plakar', !$orph, implode("\n", $orph));
unlink("$T/ctl/backup_slow");

// --- cron-triggered run (no task id), and lock between job and kloset task
$out = shell_exec('php ' . escapeshellarg(PLK_PLUGIN . '/scripts/plakar-run.php') . ' job Nightly 2>&1; echo "exit=$?"');
ok('cron run exit 0', strpos($out, 'exit=0') !== false, $out);
$cronTask = api('tasks', ['limit' => 1])['data'][0];
eq('cron trigger', $cronTask['trigger'] ?? null, 'cron');
eq('cron task ok', $cronTask['status'], 'ok');

// --- Plakar UI: second launch replaces the first
$u1 = api('kloset_ui', ['id' => 'NAS-Local']); ok('ui start', $u1['ok'], json_encode($u1));
sleep(1);
$t0 = time(); $u2 = api('kloset_ui', ['id' => 'NAS-Local']); ok('ui restart', $u2['ok'], json_encode($u2));
ok('ui restart waited < 10s', time() - $t0 < 10);
eq('first ui stopped', api('task_log', ['id' => $u1['data']['task']])['data']['task']['status'], 'cancelled');
$uiCall = array_values(array_filter(calls(), fn($c) => in_array('ui', $c)));
ok('ui args', in_array('-no-spawn', end($uiCall)) && in_array('0.0.0.0:9890', end($uiCall)));
ok('ui token in env not argv', !in_array($u2['data']['token'], end($uiCall)));
api('task_cancel', ['id' => $u2['data']['task']]); wait_task($u2['data']['task'], 40);

// --- misc
eq('job_toggle', api('job_toggle', ['id' => 'Nightly', 'enabled' => false])['ok'], true);
eq('job disabled', api('state')['data']['jobs'][0]['enabled'], false);
ok('cron file without job', strpos(file_get_contents("$CFG/plakar.cron"), 'Nightly') === false);
eq('settings', api('settings_save', ['settings' => ['ui_port' => 9999, 'cachedir' => "$T/cache"]])['data']['message'], 'Settings saved.');
eq('settings port', api('state')['data']['settings']['ui_port'], 9999);
ok('pkg list', strpos(api('pkg', ['what' => 'list'])['data']['output'], 's3') !== false);
eq('pkg bad name', api('pkg', ['what' => 'add', 'name' => '../x'])['error'], 'invalid integration name');
eq('task not found', api('task_log', ['id' => 'nope'])['error'], 'task not found');
eq('job_delete', api('job_delete', ['id' => 'Nightly'])['ok'], true);
ok('job state removed', !file_exists("$CFG/state/Nightly.json"));
eq('kloset_delete', api('kloset_delete', ['id' => 'Broken'])['ok'], true);
eq('klosets left', array_column(api('state')['data']['klosets'], 'id'), ['NAS-Local']);
$pub = api('state')['data']['klosets'][0];
ok('state hides secrets', !array_key_exists('s3_secret_key', $pub) && $pub['has_key'] === true);
$leftover = procs("$T/bin/plakar");
ok('no leftover processes', !$leftover, implode("\n", $leftover));

// --- folder tree: source normalization, per-source history, fs_ls
$U = PLK_MNT . '/user';
$src = api('sources')['data'];
eq('sources share_root', $src['share_root'], $U);
eq('sources roots', array_column($src['roots'], 'label'), ['Shares', 'Unassigned devices']);
$r = api('job_save', ['job' => ['name' => 'Tree', 'kloset' => 'NAS-Local', 'sources' => [
    ['type' => 'path', 'value' => "$U/photos"],             // whole share picked in the tree -> share
    ['type' => 'path', 'value' => "$U/photos/2024"],        // inside photos -> dropped
    ['type' => 'path', 'value' => "$U/appdata/plex/Preferences.xml"],
    ['type' => 'system', 'value' => "$U/photos"],           // same folder as the share -> dropped
    ['type' => 'path', 'value' => PLK_MNT . '/disks/usb1/dump'],
]]]);
ok('tree job saved', $r['ok'], json_encode($r));
$tree = array_values(array_filter(api('state')['data']['jobs'], fn($j) => $j['id'] === 'Tree'))[0] ?? ['sources' => []];
eq('tree job sources', array_map(fn($s) => [$s['type'], $s['value']], $tree['sources']),
   [['share', 'photos'], ['path', "$U/appdata/plex/Preferences.xml"], ['path', PLK_MNT . '/disks/usb1/dump']]);
$r = api('fs_ls', ['path' => $U]);
eq('fs_ls api', array_column($r['data']['entries'] ?? [], 'cov', 'name')['photos']['state'] ?? null, 'planned');
eq('fs_ls api refuses', api('fs_ls', ['path' => '/etc'])['error'], 'path not allowed: /etc');
// Run it: per-source success recorded; a later failure keeps the earlier success date
$t = wait_task(api('job_run', ['id' => 'Tree'])['data']['task'], 60);
eq('tree job ran', $t['task']['status'], 'ok');
$st = json_decode(file_get_contents("$CFG/state/Tree.json"), true);
eq('per-source history', count(array_filter($st['sources'], fn($s) => isset($s['last_ok']))), 3);
$okAt = $st['sources']['share-photos']['last_ok'];
eq('fs_ls after run', api('fs_ls', ['path' => $U])['data']['entries'][2]['cov']['state'] ?? null, 'ok');
sleep(1);
touch("$T/ctl/backup_fail");
$t = wait_task(api('job_run', ['id' => 'Tree'])['data']['task'], 60);
unlink("$T/ctl/backup_fail");
eq('tree job failed run', $t['task']['status'], 'error');
$st = json_decode(file_get_contents("$CFG/state/Tree.json"), true);
eq('failure keeps last_ok', $st['sources']['share-photos']['last_ok'], $okAt);
ok('failure updates last_run', $st['sources']['share-photos']['last_run'] > $okAt);
eq('still shown as backed up', api('fs_ls', ['path' => $U])['data']['entries'][2]['cov']['state'] ?? null, 'ok');
api('job_delete', ['id' => 'Tree']);
// Two long paths sharing their first 60 characters keep distinct snapshot names
$long = PLK_MNT . '/disks/usb1/' . str_repeat('very-long-folder-name/', 4);
$r = api('job_save', ['job' => ['name' => 'Long', 'kloset' => 'NAS-Local', 'sources' => [
    ['type' => 'path', 'value' => $long . 'one'], ['type' => 'path', 'value' => $long . 'two'], ['type' => 'path', 'value' => $long . 'one']]]]);
$lj = array_values(array_filter(api('state')['data']['jobs'], fn($j) => $j['id'] === 'Long'))[0] ?? ['sources' => []];
eq('long paths both kept', array_map(fn($s) => basename($s['value']), $lj['sources']), ['one', 'two']);
ok('long paths distinct names', count(array_unique(array_column($lj['sources'], 'name'))) === 2);
api('job_delete', ['id' => 'Long']);

echo "\n$n tests, $fails failures\n";
exit($fails ? 1 : 0);
