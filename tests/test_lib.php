<?php
// Unit tests for include/lib.php. Run through tests/run.sh (sets up an isolated root).
require PLK_PLUGIN . '/include/lib.php';
$fails = 0; $n = 0;
function eq($name, $got, $want) { global $fails, $n; $n++; if ($got !== $want) { $fails++; echo "FAIL $name\n  got:  " . var_export($got, true) . "\n  want: " . var_export($want, true) . "\n"; } }
function ok($name, $cond) { eq($name, (bool)$cond, true); }
$T = PLK_TEST_ROOT;

// helpers
eq('valid_id ok', plk_valid_id('NAS-Local_1'), true);
eq('valid_id space', plk_valid_id('a b'), false);
eq('valid_id dot', plk_valid_id('../x'), false);
eq('valid_id leading dash', plk_valid_id('-x'), false);
eq('slug', plk_slug('Windows 11 (prod)'), 'Windows-11-prod');
eq('slug accents', plk_slug('Données été'), 'Donnees-ete');
eq('slug empty', plk_slug('///'), 'x');
eq('clean_path', plk_clean_path('/mnt/user/x/'), '/mnt/user/x');
eq('clean_path root', plk_clean_path('/'), '/');
eq('clean_path rel', plk_clean_path('mnt'), '');
eq('clean_path dotdot', plk_clean_path('/mnt/../etc'), '');
eq('clean_path dots in name', plk_clean_path('/mnt/a..b'), '/mnt/a..b');

// settings
eq('default notify', plk_settings()['notify'], 'errors');
plk_save_settings(['cachedir' => '/mnt/cache/plk', 'notify' => 'bogus', 'ui_port' => 80, 'vm_shutdown_timeout' => 5, 'concurrency' => -3, 'log_retention' => 0]);
$s = plk_settings();
eq('settings cachedir', $s['cachedir'], '/mnt/cache/plk');
eq('settings notify fallback', $s['notify'], 'errors');
eq('settings port clamp', $s['ui_port'], 1024);
eq('settings vm timeout clamp', $s['vm_shutdown_timeout'], 30);
eq('settings concurrency clamp', $s['concurrency'], 0);
eq('settings log clamp', $s['log_retention'], 1);
eq('array started', plk_array_started(), true);
eq('cachedir array started', plk_cachedir(), '/mnt/cache/plk'); // not under PLK_MNT in tests
plk_save_settings(['cachedir' => PLK_MNT . '/cache/plk']);
eq('cachedir on array, started', plk_cachedir(), PLK_MNT . '/cache/plk');
file_put_contents(PLK_EMHTTP_VAR, 'mdState="STOPPED"');
eq('cachedir on array, stopped', plk_cachedir(), '/tmp/plakar-cache');
file_put_contents(PLK_EMHTTP_VAR, 'mdState="STARTED"');
plk_save_settings(['cachedir' => $T . '/cache']);
eq('cachedir outside /mnt', plk_cachedir(), $T . '/cache');

// kloset locations / options
eq('loc fs', plk_kloset_location(['type' => 'fs', 'path' => '/mnt/disks/b/']), '/mnt/disks/b');
eq('loc sftp', plk_kloset_location(['type' => 'sftp', 'sftp_user' => 'bk', 'sftp_host' => 'h.org', 'sftp_port' => 2222, 'sftp_path' => 'srv/x']), 'sftp://bk@h.org:2222/srv/x');
eq('loc sftp 22', plk_kloset_location(['type' => 'sftp', 'sftp_host' => 'h.org', 'sftp_port' => 22, 'sftp_path' => '/x']), 'sftp://h.org/x');
eq('loc s3', plk_kloset_location(['type' => 's3', 's3_endpoint' => 'https://s3.fr', 's3_bucket' => '/bk/']), 's3://s3.fr/bk');
eq('opts s3', plk_kloset_options(['type' => 's3', 's3_access_key' => 'A', 's3_secret_key' => 'S', 's3_tls' => true]), ['access_key' => 'A', 'secret_access_key' => 'S', 'use_tls' => 'true']);
eq('opts custom', plk_kloset_options(['type' => 'custom', 'options' => "# c\na = 1\nbad line\nb.c=x=y\n$=no"]), ['a' => '1', 'b.c' => 'x=y']);
$pub = plk_kloset_public(['id' => 'K', 's3_secret_key' => 'S']);
ok('public hides secret', !isset($pub['s3_secret_key']));

// cron
eq('cron manual', plk_schedule_cron(['mode' => 'manual']), null);
eq('cron hourly', plk_schedule_cron(['mode' => 'hourly', 'time' => '03:15']), '15 * * * *');
eq('cron daily', plk_schedule_cron(['mode' => 'daily', 'time' => '03:05']), '5 3 * * *');
eq('cron weekly', plk_schedule_cron(['mode' => 'weekly', 'time' => '23:59', 'dow' => '6']), '59 23 * * 6');
eq('cron monthly clamp', plk_schedule_cron(['mode' => 'monthly', 'time' => '01:00', 'dom' => 31]), '0 1 28 * *');
eq('cron bad time clamp', plk_schedule_cron(['mode' => 'daily', 'time' => '99:99']), '59 23 * * *');
eq('cron custom', plk_schedule_cron(['mode' => 'custom', 'cron' => '*/15 2-4 * * 1,3']), '*/15 2-4 * * 1,3');
eq('cron custom injection', plk_schedule_cron(['mode' => 'custom', 'cron' => "0 3 * * * rm -rf /"]), null);
eq('cron custom newline', plk_schedule_cron(['mode' => 'custom', 'cron' => "0 3 * * *\n* * * * * x"]), null);
plk_save_jobs([
  ['id' => 'J1', 'enabled' => true, 'schedule' => ['mode' => 'daily', 'time' => '03:00']],
  ['id' => 'J2', 'enabled' => false, 'schedule' => ['mode' => 'daily', 'time' => '03:00']],
  ['id' => 'J3', 'enabled' => true, 'schedule' => ['mode' => 'manual']],
]);
$cron = file_get_contents(PLK_CFG . '/plakar.cron');
eq('cron file lines', count(array_filter(explode("\n", $cron))), 2);
ok('cron file J1', strpos($cron, '0 3 * * * /usr/bin/php ' . PLK_RUNNER . ' job J1 >/dev/null 2>&1') !== false);

// exec
[$c, $o] = plk_exec(['/bin/echo', 'a b', ';', '$(id)'], 5);
eq('exec no shell', [$c, $o], [0, "a b ; \$(id)\n"]);
[$c, , $e] = plk_exec(['/nonexistent/x'], 5);
ok('exec missing binary', $c !== 0);
$t0 = microtime(true); [$c, , $e] = plk_exec(['/bin/sleep', '10'], 1);
eq('exec timeout code', $c, 124); ok('exec timeout fast', microtime(true) - $t0 < 4); ok('exec timeout msg', strpos($e, 'timed out') !== false);
[$c, $o] = plk_exec(['/bin/cat'], 5, "stdin data");
eq('exec stdin', $o, 'stdin data');
// closed stdout but process still alive: must not burn CPU
$r0 = getrusage(); [$c] = plk_exec(['/bin/sh', '-c', 'exec >&- 2>&-; sleep 2'], 10); $r1 = getrusage();
$cpu = ($r1['ru_utime.tv_sec'] - $r0['ru_utime.tv_sec']) + ($r1['ru_utime.tv_usec'] - $r0['ru_utime.tv_usec']) / 1e6 + ($r1['ru_stime.tv_sec'] - $r0['ru_stime.tv_sec']) + ($r1['ru_stime.tv_usec'] - $r0['ru_stime.tv_usec']) / 1e6;
eq('exec eof code', $c, 0); ok("exec eof no busy loop (cpu {$cpu}s)", $cpu < 0.5);
$big = plk_exec(['/bin/sh', '-c', 'head -c 300000 /dev/zero | tr "\0" a; head -c 300000 /dev/zero | tr "\0" b >&2'], 10);
eq('exec large stdout', strlen($big[1]), 300000); eq('exec large stderr', strlen($big[2]), 300000);

// version cache
@unlink(PLK_RUN . '/version.json');
eq('version', plk_version(), 'v1.1.8');
$calls = count(file("$T/calls.log"));
plk_version(); plk_version();
eq('version cached', count(file("$T/calls.log")), $calls);

// global args / kloset args
$g = plk_global_args();
eq('global args', array_slice($g, 0, 7), [PLK_BIN, '-configdir', PLK_CFG . '/plakar', '-datadir', PLK_CFG . '/data', '-cachedir', $T . '/cache']);
@mkdir(PLK_CFG . '/keys', 0700, true); file_put_contents(plk_key_file('K1'), 'goodpass1');
$ka = plk_kloset_args(['id' => 'K1', 'encrypted' => true]);
eq('kloset args', array_slice($ka, -4), ['-keyfile', plk_key_file('K1'), 'at', '@K1']);
eq('kloset args plain', array_slice(plk_kloset_args(['id' => 'K2']), -2), ['at', '@K2']);

// snapshots parser (real v1.1.8 format)
$snaps = plk_snapshots(['id' => 'K1', 'encrypted' => true], ['job' => 'J1']);
eq('snaps count', count($snaps), 3);
eq('snaps first path', $snaps[0]['path'], '/mnt/user/appdata');
eq('snaps first tags', $snaps[0]['tags'], ['unraid', 'share']);
eq('snaps size', $snaps[1]['size'], '123 B');
eq('snaps duration', $snaps[2]['duration'], '12m3s');
eq('snaps vm no tags', $snaps[2]['tags'], []);
eq('snaps short', strlen($snaps[0]['short']), 8);
ok('snaps sorted desc', $snaps[0]['ts'] > $snaps[1]['ts'] && $snaps[1]['ts'] > $snaps[2]['ts']);
$last = json_decode(trim(array_slice(file("$T/calls.log"), -1)[0]), true);
ok('snaps job filter passed', in_array('-job', $last) && in_array('J1', $last));
try { plk_snapshots(['id' => 'K1', 'encrypted' => false]); ok('snaps without key ok', true); } catch (Throwable $e) { ok('snaps without key', false); }
file_put_contents(plk_key_file('K1'), 'wrong');
try { plk_snapshots(['id' => 'K1', 'encrypted' => true]); ok('snaps bad key throws', false); } catch (RuntimeException $e) { eq('snaps bad key msg', $e->getMessage(), 'repository passphrase is incorrect'); }
file_put_contents(plk_key_file('K1'), 'goodpass1');
touch("$T/ctl/ls_slow");
try { plk_snapshots(['id' => 'K1'], [], 1); ok('snaps timeout throws', false); } catch (RuntimeException $e) { ok('snaps timeout msg', strpos($e->getMessage(), 'did not answer within 1 s') !== false); }
unlink("$T/ctl/ls_slow");

// snapshot ls parser
$ls = plk_snapshot_ls(['id' => 'K1'], 'abc', '/mnt/user/appdata');
eq('ls names', array_column($ls, 'name'), ['plex', 'notes with spaces.txt', 'link']);
eq('ls dir flag', array_column($ls, 'dir'), [true, false, false]);
eq('ls link flag', $ls[2]['link'], true);
eq('ls unknown user', $ls[1]['user'], '<unknown>');
eq('ls size', $ls[1]['size'], '12 KiB');
eq('ls empty dir', plk_snapshot_ls(['id' => 'K1'], 'abc', '/mnt/user/empty'), []);
eq('ls root', count(plk_snapshot_ls(['id' => 'K1'], 'abc', '/')), 3);

// retention
$mk = function ($days) { $out = []; foreach ($days as $i => $d) $out[] = ['id' => "s$i", 'ts' => strtotime("2026-12-18 03:00 -$d days")]; return $out; };
$s30 = $mk(range(0, 29));
eq('ret none', plk_retention_select($s30, []), []);
eq('ret keep_last 5', count(plk_retention_select($s30, ['keep_last' => 5])), 25);
eq('ret daily 7', count(plk_retention_select($s30, ['daily' => 7])), 23);
$del = plk_retention_select($s30, ['daily' => 7, 'weekly' => 4]);
ok('ret never deletes newest', !in_array('s0', $del));
$kept = array_diff(array_column($s30, 'id'), $del);
eq('ret daily7+weekly4 kept', count($kept), 9); // Dec 18 is a Friday: dailies span 2 ISO weeks, weeklies add 2
$two = [['id' => 'x', 'ts' => strtotime('2026-12-18 03:00')], ['id' => 'y', 'ts' => strtotime('2026-12-18 02:00')]];
eq('ret same day keeps newest', plk_retention_select($two, ['daily' => 1]), ['y']);
eq('ret empty', plk_retention_select([], ['daily' => 1]), []);

// tasks
$tid = plk_task_create('test', 'Label', ['job' => 'J1']);
$t = plk_task_get($tid);
eq('task status', $t['status'], 'pending');
eq('task running job', plk_job_running('J1')['id'] ?? null, $tid);
plk_task_update($tid, ['status' => 'running', 'pid' => 999999]);
eq('task dead pid', plk_task_get($tid)['status'], 'error');
eq('task dead msg', plk_task_get($tid)['message'], 'process interrupted');
eq('task no longer running', plk_job_running('J1'), null);
$old = plk_task_create('test', 'Old'); plk_task_update($old, ['created' => time() - 500]);
eq('task never started', plk_task_get($old)['status'], 'error');
eq('task bad id', plk_task_get('../../etc/passwd'), null);
for ($i = 0; $i < 5; $i++) { $x = plk_task_create('t', "n$i"); plk_task_update($x, ['status' => 'ok']); usleep(1100000 * ($i === 0)); }
$live = plk_task_create('t', 'live'); plk_task_update($live, ['status' => 'running', 'pid' => getmypid()]);
plk_tasks_cleanup(2);
ok('cleanup keeps running task', plk_task_get($live) !== null);
ok('cleanup removed old', count(glob(PLK_TASKS . '/*.json')) <= 3);

// kloset remove
plk_save_klosets([['id' => 'K1', 'name' => 'K1'], ['id' => 'K9', 'name' => 'K9']]);
file_put_contents(plk_key_file('K9'), 'x');
plk_kloset_remove('K9', true);
eq('kloset removed', array_column(plk_klosets(), 'id'), ['K1']);
ok('kloset key removed', !file_exists(plk_key_file('K9')));

// sources (non-Unraid host: must not crash)
ok('shares array', is_array(plk_shares()));
eq('vms without libvirt', plk_vms(), []);
ok('system paths filtered', is_array(plk_system_paths()));

// exclusions: reference cases from kloset's rule_test.go, expected results computed with real git
// (kloset asserts go-git == git on these cases)
$bad = [];
foreach (json_decode(file_get_contents(__DIR__ . '/ignore_cases.json'), true) as $c) {
    if (plk_ignore_excluded(plk_ignore_rules([$c['pattern']]), $c['path'], $c['isDir']) !== $c['excluded']) $bad[] = $c['pattern'] . ' ~ ' . $c['path'];
}
eq('ignore: kloset/git reference cases', $bad, []);
$r = plk_ignore_rules(['*.log', '!keep.log']);
eq('ignore last rule wins', [plk_ignore_excluded($r, '/a/x.log', false), plk_ignore_excluded($r, '/a/keep.log', false)], [true, false]);
eq('ignore CRLF + escaped hash', [plk_ignore_excluded(plk_ignore_rules(["*.tmp\r"]), '/a.tmp', false), plk_ignore_excluded(plk_ignore_rules(['\#x']), '/d/#x', false)], [true, true]);
eq('ignore comment', plk_ignore_rules(['# c', '', '   ']), []);
// Gotcha documented in the README: a pattern with a slash is anchored at /
eq('ignore relative path is anchored at /', plk_ignore_excluded(plk_ignore_rules(['appdata/plex']), '/mnt/user/appdata/plex', true), false);
eq('ignore absolute path', plk_ignore_excluded(plk_ignore_rules(['/mnt/user/appdata/plex']), '/mnt/user/appdata/plex/x', false), true);
eq('ignore dir-only name', [plk_ignore_excluded(plk_ignore_rules(['Cache/']), '/a/Cache', true), plk_ignore_excluded(plk_ignore_rules(['Cache/']), '/a/Cache', false)], [true, false]);
eq('job ignore lines = runner', plk_job_ignore_lines(['excludes' => " *.tmp \n# c\n\nCache/\r\n"]), ['*.tmp', 'Cache/']);
$r = plk_ignore_rules(['Cache/', '!Cache/keep']);
eq('skips: inside excluded dir even if re-included', plk_ignore_skips($r, '/a', '/a/Cache/keep', false), true);
eq('skips: root excluded', plk_ignore_skips(plk_ignore_rules(['/a']), '/a', '/a/x', false), true);
eq('skips: not excluded', plk_ignore_skips($r, '/a', '/a/b/c', false), false);

// coverage + folder listing (fake /mnt from run.sh)
$U = PLK_MNT . '/user';
$t = time();
$jobs = [
    ['id' => 'A', 'name' => 'Apps', 'excludes' => "Cache/\n", 'sources' => [['type' => 'share', 'value' => 'appdata', 'name' => 'share-appdata']]],
    ['id' => 'P', 'name' => 'Photos', 'excludes' => '', 'sources' => [['type' => 'path', 'value' => "$U/photos/2024", 'name' => 'path-2024']]],
];
plk_save_jobs($jobs);
@mkdir(PLK_CFG . '/state', 0700, true);
plk_write_json(PLK_CFG . '/state/A.json', ['status' => 'warning', 'last_run' => $t, 'sources' => ['share-appdata' => ['last_ok' => $t + 100]]]);
$ls = plk_fs_ls($U);
$cov = array_column(array_map(fn($e) => ['n' => $e['name'], 's' => $e['cov']['state']], $ls['entries']), 's', 'n');
eq('fs_ls shares', array_keys($cov), ['appdata', 'media', 'photos']);
eq('cov share backed up', $cov['appdata'], 'ok');
eq('cov share containing a never-run source', $cov['photos'], 'partial');
eq('cov share not covered', $cov['media'], 'none');
eq('cov details', $ls['entries'][0]['cov']['jobs'], [['job' => 'A', 'name' => 'Apps', 'state' => 'ok', 'last_ok' => $t + 100]]);
$cov = array_column(array_map(fn($e) => ['n' => $e['name'], 's' => $e['cov']['state']], plk_fs_ls("$U/appdata/plex")['entries']), 's', 'n');
eq('cov excluded dir', $cov['Cache'], 'excluded');
eq('cov file backed up', $cov['Preferences.xml'], 'ok');
eq('cov inside excluded dir', plk_fs_ls("$U/appdata/plex/Cache")['entries'][0]['cov']['state'], 'excluded');
eq('cov planned (never run)', array_column(plk_fs_ls("$U/photos")['entries'], 'cov', 'name')['2024']['state'], 'planned');
eq('cov planned inside', plk_fs_ls("$U/photos/2024")['entries'][0]['cov']['state'], 'planned');
plk_write_json(PLK_CFG . '/state/A.json', ['status' => 'ok', 'last_run' => $t - 100]); // old state format, file is newer
eq('cov changed since backup (old state format)', array_column(plk_fs_ls("$U/appdata/plex")['entries'], 'cov', 'name')['Preferences.xml']['state'], 'changed');
eq('cov failed run is not backed up', plk_coverage($U, [['name' => 'appdata', 'dir' => true]], [['id' => 'Z', 'name' => 'Z', 'sources' => [['type' => 'share', 'value' => 'appdata', 'name' => 's']]]])[0]['cov']['state'], 'planned');
eq('fs_ls UD disk', array_column(plk_fs_ls(PLK_MNT . '/disks')['entries'], 'name'), ['usb1']);
eq('fs_ls file sizes', array_column(plk_fs_ls("$U/photos/2024")['entries'], 'size'), [2]);
eq('fs_ls empty', plk_fs_ls("$U/media/empty")['entries'], []);
foreach (['/etc', PLK_MNT, PLK_MNT . '/user/../../cfg', PLK_MNT . '/userx', 'relative'] as $p) {
    try { plk_fs_ls($p); ok("fs_ls refuses $p", false); } catch (RuntimeException $e) { ok("fs_ls refuses $p", true); }
}
symlink(PLK_CFG, "$U/media/escape");
try { plk_fs_ls("$U/media/escape"); ok('fs_ls refuses symlink escape', false); } catch (RuntimeException $e) { ok('fs_ls refuses symlink escape', strpos($e->getMessage(), 'not allowed') !== false); }
$e = array_column(plk_fs_ls("$U/media")['entries'], null, 'name')['escape'];
eq('fs_ls symlink shown as link, not dir', [$e['link'], $e['dir']], [true, false]);
unlink("$U/media/escape");
eq('shares from cfg + dirs', array_column(plk_shares(), 'comment', 'name')['photos'] ?? null, 'Family photos');

echo "\n$n tests, $fails failures\n";
exit($fails ? 1 : 0);
