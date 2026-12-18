/* Plakar for Unraid - web interface */
(function () {
  'use strict';

  const API = '/plugins/plakar/include/api.php';
  const S = { state: null, sources: null, tab: 'dashboard', snapKloset: '', snapJob: '', snaps: [], timer: null, logTimer: null };

  /* ------------------------------------------------------------------ */
  /* Helpers                                                             */
  /* ------------------------------------------------------------------ */

  const $ = (sel, root) => (root || document).querySelector(sel);
  const $$ = (sel, root) => Array.from((root || document).querySelectorAll(sel));

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }

  async function api(action, payload) {
    const body = new URLSearchParams();
    body.set('action', action);
    body.set('payload', JSON.stringify(payload || {}));
    body.set('csrf_token', window.PLK_CSRF || '');
    let res;
    try {
      res = await fetch(API, { method: 'POST', body, credentials: 'same-origin' });
    } catch (e) {
      throw new Error('Server unreachable');
    }
    let json;
    try { json = await res.json(); } catch (e) { throw new Error('Invalid server response (' + res.status + ')'); }
    if (!json.ok) throw new Error(json.error || 'Error');
    return json.data;
  }

  function flash(msg, kind) {
    const box = $('#plk-alert');
    const el = document.createElement('div');
    el.className = 'plk-flash ' + (kind || 'info');
    el.innerHTML = '<span>' + esc(msg).replace(/\n/g, '<br>') + '</span><a class="plk-x">&times;</a>';
    el.querySelector('a').onclick = () => el.remove();
    box.appendChild(el);
    if (kind !== 'error') setTimeout(() => el.remove(), 6000);
  }

  async function guard(fn) {
    try { return await fn(); } catch (e) { flash(e.message, 'error'); }
  }

  function fmtDate(ts) {
    if (!ts) return '—';
    const d = typeof ts === 'number' ? new Date(ts * 1000) : new Date(ts);
    return d.toLocaleString(undefined, { dateStyle: 'short', timeStyle: 'short' });
  }

  function fmtDuration(s) {
    if (s == null) return '';
    s = Math.round(s);
    if (s < 60) return s + ' s';
    if (s < 3600) return Math.floor(s / 60) + ' min ' + (s % 60) + ' s';
    return Math.floor(s / 3600) + ' h ' + Math.floor((s % 3600) / 60) + ' min';
  }

  const STATUS = {
    ok: ['Success', 'ok', 'fa-check-circle'],
    warning: ['Partial', 'warn', 'fa-exclamation-triangle'],
    error: ['Failed', 'err', 'fa-times-circle'],
    cancelled: ['Cancelled', 'warn', 'fa-ban'],
    running: ['Running', 'run', 'fa-refresh fa-spin'],
    pending: ['Pending', 'run', 'fa-clock-o'],
  };
  function badge(status) {
    const s = STATUS[status];
    if (!s) return '<span class="plk-badge">Never run</span>';
    return '<span class="plk-badge ' + s[1] + '"><i class="fa ' + s[2] + '"></i> ' + s[0] + '</span>';
  }

  const DOW = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  function schedText(s) {
    s = s || {};
    const t = s.time || '03:00';
    switch (s.mode) {
      case 'hourly': return 'Every hour (minute ' + (parseInt(t.split(':')[1], 10) || 0) + ')';
      case 'daily': return 'Every day at ' + t;
      case 'weekly': return 'Every ' + DOW[s.dow || 0] + ' at ' + t;
      case 'monthly': return 'Day ' + (s.dom || 1) + ' of each month at ' + t;
      case 'custom': return 'Cron: ' + (s.cron || '');
      default: return 'Manual';
    }
  }

  const SRC_LABEL = { share: 'Share', vm: 'VM', system: 'System', path: 'Path' };
  const SRC_ICON = { share: 'fa-folder', vm: 'fa-desktop', system: 'fa-hdd-o', path: 'fa-folder-open' };

  function klosetName(id) {
    const k = (S.state.klosets || []).find(k => k.id === id);
    return k ? k.name : id;
  }

  function klosetLocation(k) {
    switch (k.type) {
      case 'fs': return k.path;
      case 'sftp': return 'sftp://' + (k.sftp_user ? k.sftp_user + '@' : '') + k.sftp_host + (k.sftp_port && k.sftp_port != 22 ? ':' + k.sftp_port : '') + '/' + String(k.sftp_path || '').replace(/^\//, '');
      case 's3': return 's3://' + String(k.s3_endpoint || '').replace(/^https?:\/\//, '') + '/' + k.s3_bucket;
      default: return k.location;
    }
  }

  /* ------------------------------------------------------------------ */
  /* Modal dialog                                                        */
  /* ------------------------------------------------------------------ */

  function modal(title, body, buttons, opts) {
    const m = $('#plk-modal');
    $('#plk-modal-title').textContent = title;
    $('#plk-modal-body').innerHTML = body;
    const foot = $('#plk-modal-foot');
    foot.innerHTML = '';
    (buttons || [{ label: 'Close' }]).forEach(b => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.textContent = b.label;
      if (b.cls) btn.className = b.cls;
      btn.onclick = async () => {
        if (!b.click) return closeModal();
        btn.disabled = true;
        try {
          const keep = await b.click();
          if (keep !== true) closeModal();
        } catch (e) {
          flash(e.message, 'error');
        } finally {
          btn.disabled = false;
        }
      };
      foot.appendChild(btn);
    });
    m.classList.toggle('wide', !!(opts && opts.wide));
    themeModal(m);
    m.hidden = false;
    $('#plk-modal-body').scrollTop = 0;
    if (opts && opts.onOpen) opts.onOpen($('#plk-modal-body'));
  }

  // Use the colours of the active Unraid theme (black, white, azure, gray)
  function themeModal(m) {
    const box = m.querySelector('.plk-modal-box');
    let el = document.querySelector('#plk-app');
    let bg = 'rgba(0, 0, 0, 0)';
    while (el && /rgba\(0, 0, 0, 0\)|transparent/.test(bg)) {
      bg = getComputedStyle(el).backgroundColor;
      el = el.parentElement;
    }
    if (/rgba\(0, 0, 0, 0\)|transparent/.test(bg)) bg = '#fff';
    box.style.background = bg;
    box.style.color = getComputedStyle(document.querySelector('#plk-app')).color;
  }

  function closeModal() {
    $('#plk-modal').hidden = true;
    clearInterval(S.logTimer);
    S.logTimer = null;
  }

  function confirmBox(title, text, okLabel, cls) {
    return new Promise(resolve => {
      modal(title, '<p>' + text + '</p>', [
        { label: 'Cancel', click: () => resolve(false) },
        { label: okLabel || 'Confirm', cls: cls || 'plk-primary', click: () => resolve(true) },
      ]);
    });
  }

  function formData(root) {
    const out = {};
    $$('[name]', root).forEach(el => {
      const k = el.name;
      let v;
      if (el.type === 'checkbox') v = el.checked;
      else if (el.type === 'radio') { if (!el.checked) return; v = el.value; }
      else v = el.value;
      // dotted notation: schedule.mode -> {schedule:{mode}}
      const parts = k.split('.');
      let o = out;
      parts.slice(0, -1).forEach(p => { o = o[p] = o[p] || {}; });
      o[parts[parts.length - 1]] = v;
    });
    return out;
  }

  function attachPicker(input) {
    // Unraid's native file picker, when available
    if (window.jQuery && jQuery.fn.fileTreeAttach) {
      try { jQuery(input).fileTreeAttach(); } catch (e) { /* ignore */ }
    }
  }

  /* ------------------------------------------------------------------ */
  /* Loading & navigation                                                */
  /* ------------------------------------------------------------------ */

  async function load() {
    S.state = await api('state');
    const v = $('#plk-version');
    if (!S.state.installed) v.innerHTML = '<span class="plk-red">Plakar binary not found</span>';
    else v.textContent = 'Plakar ' + (S.state.version || '?') + (S.state.array ? '' : ' · array stopped');
    render();
  }

  async function loadSources(force) {
    if (!S.sources || force) S.sources = await api('sources');
    return S.sources;
  }

  function render() {
    const fn = { dashboard: renderDashboard, jobs: renderJobs, klosets: renderKlosets, snapshots: renderSnapshots, activity: renderActivity, settings: renderSettings }[S.tab];
    if (fn) fn($('[data-pane="' + S.tab + '"]'));
  }

  function switchTab(tab) {
    S.tab = tab;
    $$('#plk-tabs a').forEach(a => a.classList.toggle('active', a.dataset.tab === tab));
    $$('.plk-pane').forEach(p => p.classList.toggle('active', p.dataset.pane === tab));
    try { localStorage.setItem('plk-tab', tab); } catch (e) { /* ignore */ }
    render();
  }

  function autoRefresh() {
    clearInterval(S.timer);
    S.timer = setInterval(async () => {
      if (document.hidden || !$('#plk-modal').hidden) return;
      if (S.tab === 'dashboard' || S.tab === 'jobs' || S.tab === 'activity') {
        try { await load(); } catch (e) { /* silent */ }
      }
    }, 5000);
  }

  /* ------------------------------------------------------------------ */
  /* Dashboard                                                           */
  /* ------------------------------------------------------------------ */

  async function renderDashboard(el) {
    const st = S.state;
    const jobs = st.jobs || [];
    const counts = { ok: 0, warning: 0, error: 0 };
    jobs.forEach(j => { const s = (j.state || {}).status; if (counts[s] !== undefined) counts[s]++; });
    let html = '';
    if (!st.installed) {
      html += '<div class="plk-flash error">The <code>/usr/local/bin/plakar</code> binary is missing. Reinstall the plugin or check that GitHub is reachable.</div>';
    }
    if (!st.klosets.length) {
      html += '<div class="plk-empty"><i class="fa fa-database"></i><h3>Welcome!</h3><p>Start by creating a <b>kloset</b>: the repository (local, SFTP or S3) that will store your backups, deduplicated and encrypted.</p><button class="plk-primary" data-act="new-kloset">Create a kloset</button></div>';
    } else if (!jobs.length) {
      html += '<div class="plk-empty"><i class="fa fa-calendar-plus-o"></i><h3>No scheduled backups</h3><p>Create a job to choose what to back up (shares, VMs, system directories) and into which kloset.</p><button class="plk-primary" data-act="new-job">New backup</button></div>';
    }
    html += '<div class="plk-cards">' +
      card('fa-database', st.klosets.length, 'kloset(s)') +
      card('fa-calendar', jobs.filter(j => j.enabled).length + ' / ' + jobs.length, 'active job(s)') +
      card('fa-check-circle plk-green', counts.ok, 'last run OK') +
      card('fa-exclamation-triangle plk-red', counts.error + counts.warning, 'failed / partial') +
      '</div>';

    if (jobs.length) {
      html += '<h3 class="plk-h">Backups</h3><table class="plk-table"><thead><tr><th>Job</th><th>Kloset</th><th>Schedule</th><th>Last run</th><th>Status</th><th></th></tr></thead><tbody>';
      jobs.forEach(j => {
        const s = j.state || {};
        const running = j.running;
        html += '<tr><td><b>' + esc(j.name) + '</b>' + (j.enabled ? '' : ' <span class="plk-muted">(disabled)</span>') + '</td>' +
          '<td>' + esc(klosetName(j.kloset)) + '</td>' +
          '<td>' + esc(schedText(j.schedule)) + '</td>' +
          '<td>' + fmtDate(s.last_run) + (s.duration != null ? ' <span class="plk-muted">(' + fmtDuration(s.duration) + ')</span>' : '') + '</td>' +
          '<td>' + (running ? badge(running.status) + (running.message ? '<div class="plk-muted plk-small">' + esc(running.message) + '</div>' : '') : badge(s.status)) + '</td>' +
          '<td class="plk-actions">' + (running
            ? '<button data-act="log" data-id="' + esc(running.id) + '"><i class="fa fa-file-text-o"></i> Follow</button>'
            : '<button data-act="run-job" data-id="' + esc(j.id) + '"><i class="fa fa-play"></i> Run</button>' +
              (s.task || s.last_run ? '<button data-act="job-log" data-id="' + esc(j.id) + '" title="Last log"><i class="fa fa-file-text-o"></i></button>' : '')) +
          '</td></tr>';
      });
      html += '</tbody></table>';
    }
    el.innerHTML = html;
  }

  function card(icon, value, label) {
    return '<div class="plk-card"><i class="fa ' + icon + '"></i><div><div class="plk-card-v">' + esc(value) + '</div><div class="plk-muted">' + esc(label) + '</div></div></div>';
  }

  /* ------------------------------------------------------------------ */
  /* Klosets                                                             */
  /* ------------------------------------------------------------------ */

  function renderKlosets(el) {
    const ks = S.state.klosets || [];
    let html = '<div class="plk-toolbar"><p class="plk-muted">A kloset is a Plakar repository: data stored in it is deduplicated, compressed and (optionally) encrypted.</p><button class="plk-primary" data-act="new-kloset"><i class="fa fa-plus"></i> New kloset</button></div>';
    if (!ks.length) {
      el.innerHTML = html + '<div class="plk-empty"><i class="fa fa-database"></i><p>No kloset configured.</p></div>';
      return;
    }
    html += '<table class="plk-table"><thead><tr><th>Name</th><th>Type</th><th>Location</th><th>Encryption</th><th>Used by</th><th></th></tr></thead><tbody>';
    ks.forEach(k => {
      const used = (S.state.jobs || []).filter(j => j.kloset === k.id).map(j => j.name);
      html += '<tr><td><b>' + esc(k.name) + '</b><div class="plk-muted plk-small">@' + esc(k.id) + '</div></td>' +
        '<td>' + esc({ fs: 'Local', sftp: 'SFTP', s3: 'S3', custom: 'Custom' }[k.type] || k.type) + '</td>' +
        '<td><code>' + esc(klosetLocation(k)) + '</code></td>' +
        '<td>' + (k.encrypted ? (k.has_key ? '<span class="plk-green"><i class="fa fa-lock"></i> Yes</span>' : '<span class="plk-red"><i class="fa fa-lock"></i> key missing</span>') : '<span class="plk-muted"><i class="fa fa-unlock"></i> No</span>') + '</td>' +
        '<td>' + (used.length ? esc(used.join(', ')) : '<span class="plk-muted">—</span>') + '</td>' +
        '<td class="plk-actions">' +
        '<button data-act="kloset-test" data-id="' + esc(k.id) + '" title="Test access"><i class="fa fa-plug"></i></button>' +
        '<button data-act="kloset-browse" data-id="' + esc(k.id) + '" title="Browse snapshots"><i class="fa fa-history"></i></button>' +
        '<button data-act="kloset-menu" data-id="' + esc(k.id) + '" title="Maintenance"><i class="fa fa-wrench"></i></button>' +
        '<button data-act="kloset-ui" data-id="' + esc(k.id) + '" title="Open the Plakar UI"><i class="fa fa-external-link"></i></button>' +
        '<button data-act="edit-kloset" data-id="' + esc(k.id) + '" title="Edit"><i class="fa fa-pencil"></i></button>' +
        '<button data-act="del-kloset" data-id="' + esc(k.id) + '" title="Remove"><i class="fa fa-trash"></i></button>' +
        '</td></tr>';
    });
    el.innerHTML = html + '</tbody></table>';
  }

  function klosetForm(k) {
    const isNew = !k;
    k = k || { type: 'fs', encrypted: true, s3_tls: true, sftp_port: 22, path: '/mnt/user/backups/plakar' };
    const sel = (v, cur) => v === cur ? ' selected' : '';
    const body =
      '<form class="plk-form" id="plk-kform" onsubmit="return false">' +
      row('Name', '<input name="name" required value="' + esc(k.name || '') + '" placeholder="e.g. NAS-Local" ' + (isNew ? '' : 'readonly') + '>' + (isNew ? '<small>Also used as the Plakar identifier (@name).</small>' : '')) +
      row('Type', '<select name="type" id="plk-ktype">' +
        '<option value="fs"' + sel('fs', k.type) + '>Local (array disk, share, unassigned disk)</option>' +
        '<option value="sftp"' + sel('sftp', k.type) + '>SFTP (remote server)</option>' +
        '<option value="s3"' + sel('s3', k.type) + '>S3 / S3-compatible (MinIO, Backblaze, Wasabi...)</option>' +
        '<option value="custom"' + sel('custom', k.type) + '>Custom (Plakar URI)</option></select>') +
      '<div data-ktype="fs">' + row('Path', '<input name="path" id="plk-kpath" data-pickroot="/mnt" data-pickfolders="true" value="' + esc(k.path || '') + '" placeholder="/mnt/user/backups/plakar">' + '<small>An empty or non-existent folder for a new kloset. Avoid backing up to the same disk as the source.</small>') + '</div>' +
      '<div data-ktype="sftp">' +
        row('Host', '<input name="sftp_host" value="' + esc(k.sftp_host || '') + '" placeholder="backup.example.org">') +
        row('Port', '<input name="sftp_port" type="number" value="' + esc(k.sftp_port || 22) + '">') +
        row('User', '<input name="sftp_user" value="' + esc(k.sftp_user || '') + '">') +
        row('Remote path', '<input name="sftp_path" value="' + esc(k.sftp_path || '') + '" placeholder="/srv/backups/unraid">' + '<small>SSH key authentication (/root/.ssh). Requires the <b>sftp</b> integration (Settings tab).</small>') +
      '</div>' +
      '<div data-ktype="s3">' +
        row('Endpoint', '<input name="s3_endpoint" value="' + esc(k.s3_endpoint || '') + '" placeholder="s3.eu-west-3.amazonaws.com">') +
        row('Bucket', '<input name="s3_bucket" value="' + esc(k.s3_bucket || '') + '">') +
        row('Access key', '<input name="s3_access_key" value="' + esc(k.s3_access_key || '') + '" autocomplete="off">') +
        row('Secret key', '<input name="s3_secret_key" type="password" autocomplete="new-password" placeholder="' + (isNew ? '' : '(unchanged)') + '">') +
        row('', '<label><input type="checkbox" name="s3_tls"' + (k.s3_tls ? ' checked' : '') + '> Use TLS (https)</label><small>Requires the <b>s3</b> integration (Settings tab).</small>') +
      '</div>' +
      '<div data-ktype="custom">' +
        row('Location', '<input name="location" value="' + esc(k.location || '') + '" placeholder="sftp://... or s3://...">') +
        row('Options', '<textarea name="options" rows="3" placeholder="key=value (one per line)">' + esc(k.options || '') + '</textarea>') +
      '</div>' +
      '<fieldset><legend>Encryption</legend>' +
      (isNew
        ? row('', '<label><input type="checkbox" name="encrypted" id="plk-kenc"' + (k.encrypted ? ' checked' : '') + '> Encrypt the kloset (recommended)</label>')
        : row('', k.encrypted ? '<span class="plk-green"><i class="fa fa-lock"></i> Encrypted kloset</span>' : '<span class="plk-muted">Unencrypted kloset</span>')) +
      '<div id="plk-kpass">' +
      row(isNew ? 'Passphrase' : 'Fix stored key', '<input name="passphrase" type="password" autocomplete="new-password" placeholder="' + (isNew ? '' : 'leave empty to keep') + '">' +
        (isNew ? '' : '<small>Only if the stored key is wrong: enter the kloset\'s <b>current</b> passphrase, it is verified before being saved. Plakar cannot change the passphrase of an existing kloset.</small>')) +
      row('Confirm', '<input name="passphrase2" type="password" autocomplete="new-password">') +
      row('', '<small class="plk-warnbox"><i class="fa fa-exclamation-triangle"></i> Without this passphrase your backups are <b>unrecoverable</b>. Keep a copy somewhere other than the server. It is stored on the USB flash drive in <code>/boot/config/plugins/plakar/keys/</code>.</small>') +
      '</div></fieldset>' +
      (isNew ? '<fieldset><legend>Initialization</legend>' + row('', '<label><input type="checkbox" name="init" checked> Create the kloset now (<code>plakar create</code>)</label><small>Uncheck to attach an existing kloset.</small>') + '</fieldset>' : '') +
      '</form>';

    modal(isNew ? 'New kloset' : 'Edit "' + k.name + '"', body, [
      { label: 'Cancel' },
      {
        label: 'Save', cls: 'plk-primary', click: async () => {
          const f = formData($('#plk-kform'));
          if (f.passphrase !== f.passphrase2) throw new Error('The passphrases do not match');
          delete f.passphrase2;
          if (!isNew) { f.id = k.id; }
          const r = await api('kloset_save', { kloset: f });
          await load();
          if (r.task) {
            showLog(r.task);
            return true;
          }
          flash(r.message, 'ok');
        }
      }
    ], {
      onOpen: body => {
        const upd = () => {
          const t = $('#plk-ktype', body).value;
          $$('[data-ktype]', body).forEach(d => { d.hidden = d.dataset.ktype !== t; });
          const enc = $('#plk-kenc', body);
          $('#plk-kpass', body).hidden = enc ? !enc.checked : !k.encrypted;
        };
        $('#plk-ktype', body).onchange = upd;
        if ($('#plk-kenc', body)) $('#plk-kenc', body).onchange = upd;
        upd();
        attachPicker($('#plk-kpath', body));
      }
    });
  }

  function row(label, input) {
    return '<div class="plk-row"><label class="plk-label">' + esc(label) + '</label><div class="plk-field">' + input + '</div></div>';
  }

  async function klosetMenu(id) {
    const k = S.state.klosets.find(x => x.id === id);
    modal('Maintenance of "' + k.name + '"',
      '<p>These operations run in the background; follow them in the <b>Activity</b> tab.</p>' +
      '<ul class="plk-list">' +
      '<li><b>Quick check</b>: checks the structure without reading all the data.</li>' +
      '<li><b>Full check</b>: reads back all the data and verifies its integrity (slow).</li>' +
      '<li><b>Maintenance</b>: frees the space used by data no longer referenced after snapshots were deleted.</li></ul>',
      [
        { label: 'Close' },
        { label: 'Quick check', click: () => klosetAction(id, 'check_fast') },
        { label: 'Full check', click: () => klosetAction(id, 'check') },
        { label: 'Maintenance', cls: 'plk-primary', click: () => klosetAction(id, 'maintenance') },
      ]);
  }

  async function klosetAction(id, what) {
    const r = await api('kloset_action', { id, what });
    showLog(r.task);
    return true;
  }

  async function klosetUi(id) {
    const r = await api('kloset_ui', { id });
    const url = location.protocol + '//' + location.hostname + ':' + r.port + '/?plakar_token=' + r.token;
    modal('Plakar UI', '<p>Plakar\'s native web interface is starting on port <b>' + esc(r.port) + '</b>. Use it to explore snapshots in detail.</p>' +
      '<p><a class="plk-btnlink" target="_blank" rel="noopener" href="' + esc(url) + '"><i class="fa fa-external-link"></i> Open the UI</a></p>' +
      '<p class="plk-muted plk-small">The link contains an access token for this session. Stop the UI from the Activity tab when you are done.</p>');
  }

  /* ------------------------------------------------------------------ */
  /* Backup jobs                                                         */
  /* ------------------------------------------------------------------ */

  function renderJobs(el) {
    const jobs = S.state.jobs || [];
    let html = '<div class="plk-toolbar"><p class="plk-muted">A job backs up a selection of shares, VMs and directories to a kloset, on a schedule.</p><button class="plk-primary" data-act="new-job"' + (S.state.klosets.length ? '' : ' disabled title="Create a kloset first"') + '><i class="fa fa-plus"></i> New backup</button></div>';
    if (!jobs.length) {
      el.innerHTML = html + '<div class="plk-empty"><i class="fa fa-calendar"></i><p>No backup job.</p></div>';
      return;
    }
    html += '<div class="plk-jobs">';
    jobs.forEach(j => {
      const s = j.state || {};
      const ret = j.retention ? Object.entries({ keep_last: 'last', daily: 'daily', weekly: 'weekly', monthly: 'monthly', yearly: 'yearly' }).filter(([k]) => j.retention[k] > 0).map(([k, l]) => j.retention[k] + ' ' + l).join(', ') : 'keep everything';
      html += '<div class="plk-job' + (j.enabled ? '' : ' disabled') + '">' +
        '<div class="plk-job-head"><div><label class="plk-switch" title="Enable the schedule"><input type="checkbox" data-act="toggle-job" data-id="' + esc(j.id) + '"' + (j.enabled ? ' checked' : '') + '><span></span></label> <b>' + esc(j.name) + '</b> <i class="fa fa-long-arrow-right plk-muted"></i> <i class="fa fa-database"></i> ' + esc(klosetName(j.kloset)) + '</div>' +
        '<div>' + (j.running ? badge(j.running.status) : badge(s.status)) + '</div></div>' +
        '<div class="plk-chips">' + j.sources.map(src => '<span class="plk-chip"><i class="fa ' + SRC_ICON[src.type] + '"></i> ' + esc(src.value) + '</span>').join('') + '</div>' +
        '<div class="plk-job-meta"><span><i class="fa fa-clock-o"></i> ' + esc(schedText(j.schedule)) + '</span><span><i class="fa fa-filter"></i> Retention: ' + esc(ret || 'keep everything') + '</span>' +
        (j.sources.some(x => x.type === 'vm') ? '<span><i class="fa fa-desktop"></i> VM: ' + esc({ stop: 'stopped during backup', snapshot: 'live snapshot', live: 'live without snapshot' }[j.vm_mode]) + '</span>' : '') +
        '<span><i class="fa fa-history"></i> Last: ' + fmtDate(s.last_run) + (s.message ? ' — ' + esc(s.message) : '') + '</span></div>' +
        '<div class="plk-actions">' +
        (j.running
          ? '<button data-act="log" data-id="' + esc(j.running.id) + '"><i class="fa fa-file-text-o"></i> Follow</button><button data-act="cancel" data-id="' + esc(j.running.id) + '"><i class="fa fa-stop"></i> Cancel</button>'
          : '<button data-act="run-job" data-id="' + esc(j.id) + '"><i class="fa fa-play"></i> Run now</button>') +
        '<button data-act="job-log" data-id="' + esc(j.id) + '"><i class="fa fa-file-text-o"></i> Last log</button>' +
        '<button data-act="job-snaps" data-id="' + esc(j.id) + '"><i class="fa fa-history"></i> Snapshots</button>' +
        '<button data-act="edit-job" data-id="' + esc(j.id) + '"><i class="fa fa-pencil"></i> Edit</button>' +
        '<button data-act="del-job" data-id="' + esc(j.id) + '"><i class="fa fa-trash"></i></button>' +
        '</div></div>';
    });
    el.innerHTML = html + '</div>';
  }

  /* ------------------------------------------------------------------ */
  /* Folder tree: what to back up, and what is already backed up         */
  /* ------------------------------------------------------------------ */

  const COV = {
    ok: ['fa-check-circle', 'Backed up'],
    changed: ['fa-pencil-square-o', 'Changed since backup'],
    planned: ['fa-clock-o', 'Not backed up yet'],
    partial: ['fa-adjust', 'Partly included'],
    excluded: ['fa-ban', 'Excluded'],
  };
  const COV_JOB = {
    ok: 'backed up', changed: 'modified since its last backup', planned: 'selected, not backed up yet',
    partial: 'contains folders or files it backs up', excluded: 'excluded by an exclusion pattern',
  };

  function fmtSize(n) {
    const u = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
    let i = 0;
    while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
    return (i ? n.toFixed(1) : n) + ' ' + u[i];
  }

  function covBadge(cov) {
    if (!cov || cov.state === 'none') return '';
    const c = COV[cov.state];
    const tip = cov.jobs.map(j => j.name + ': ' + COV_JOB[j.state] +
      (j.last_ok && (j.state === 'ok' || j.state === 'changed') ? ' (' + fmtDate(j.last_ok) + ')' : '')).join('\n');
    return '<span class="plk-cov plk-cov-' + cov.state + '" title="' + esc(tip) + '"><i class="fa ' + c[0] + '"></i> ' + c[1] + '</span>';
  }

  /**
   * Lazy-loaded tree of shares (and Unassigned Devices) with checkboxes.
   * Checking a folder selects it with everything inside; badges show what saved jobs
   * already back up. Returns {html, mount(body), selected()}.
   */
  function makeTree(src, initial) {
    const sel = new Set(initial);
    const roots = src.roots || [];
    const comments = {};
    src.shares.forEach(s => { comments[src.share_root + '/' + s.name] = s.comment; });
    const under = (p, a) => p.startsWith(a + '/');
    const ancestorSelected = p => [...sel].some(a => under(p, a));
    const descendantSelected = p => [...sel].some(d => under(d, p));
    const inRoots = p => roots.some(r => under(p, r.path));
    const label = p => under(p, src.share_root) ? p.slice(src.share_root.length + 1) : p;
    const pad = depth => 'padding-left:' + (depth * 18 + 4) + 'px';
    let box = null;

    const legend = '<div class="plk-tree-legend">' +
      Object.keys(COV).map(k => '<span class="plk-cov plk-cov-' + k + '"><i class="fa ' + COV[k][0] + '"></i> ' + COV[k][1] + '</span>').join('') +
      '<span class="plk-muted plk-small">No badge: not backed up by any job. Hover a badge for details.</span></div>';
    const groups = roots.length
      ? roots.map(r => '<div class="plk-tree-group"><div class="plk-tree-title"><i class="fa fa-hdd-o"></i> ' + esc(r.label) + ' <code>' + esc(r.path) + '</code></div>' +
          '<div class="plk-children" data-root="' + esc(r.path) + '"></div></div>').join('')
      : '<p class="plk-muted">No share to browse (array stopped?).</p>';
    const html = '<div id="plk-tree" class="plk-tree-wrap">' + legend + '<div class="plk-tree">' + groups + '</div><div class="plk-tree-sel"></div></div>';

    function nodeHtml(e, parent, depth) {
      const path = parent + '/' + e.name;
      return '<div class="plk-node" data-path="' + esc(path) + '" data-depth="' + depth + '">' +
        '<div class="plk-node-row" style="' + pad(depth) + '">' +
        (e.dir ? '<a class="plk-tw" title="Expand"><i class="fa fa-caret-right"></i></a>' : '<span class="plk-tw"></span>') +
        '<input type="checkbox" class="plk-sel">' +
        '<span class="plk-node-name' + (e.dir ? ' plk-dir' : '') + '"><i class="fa ' + (e.dir ? 'fa-folder' : e.link ? 'fa-link' : 'fa-file-o') + '"></i> ' + esc(e.name) +
        (comments[path] ? ' <span class="plk-muted">— ' + esc(comments[path]) + '</span>' : '') +
        (!e.dir && e.size != null ? ' <span class="plk-muted plk-small">' + fmtSize(e.size) + '</span>' : '') + '</span>' +
        covBadge(e.cov) + '</div>' +
        (e.dir ? '<div class="plk-children" hidden></div>' : '') + '</div>';
    }

    async function loadInto(container, path, depth) {
      const msg = (cls, text) => '<div class="plk-small ' + cls + '" style="padding-left:' + (depth * 18 + 26) + 'px">' + text + '</div>';
      container.innerHTML = msg('plk-muted', '<i class="fa fa-spinner fa-spin"></i> Loading...');
      try {
        const r = await api('fs_ls', { path });
        container.innerHTML = (r.entries.length ? r.entries.map(e => nodeHtml(e, path, depth)).join('') : msg('plk-muted', 'Empty folder')) +
          (r.truncated ? msg('plk-muted', 'Showing the first ' + r.entries.length + ' of ' + r.total + ' items.') : '');
        container.dataset.loaded = '1';
      } catch (e) {
        container.innerHTML = msg('plk-red', esc(e.message));
      }
      refresh();
    }

    function refresh() {
      if (!box) return;
      $$('.plk-node', box).forEach(n => {
        const p = n.dataset.path;
        const cb = n.querySelector(':scope > .plk-node-row .plk-sel');
        const anc = ancestorSelected(p);
        cb.checked = anc || sel.has(p);
        cb.disabled = anc;
        cb.indeterminate = !cb.checked && descendantSelected(p);
        n.classList.toggle('selected', cb.checked);
      });
      const list = [...sel].sort();
      $('.plk-tree-sel', box).innerHTML = list.length
        ? '<b>Selected:</b> ' + list.map(p => '<span class="plk-chip' + (inRoots(p) ? '' : ' plk-red') + '" title="' + esc(inRoots(p) ? p : p + ' (outside the browsable folders, kept as is)') + '">' +
            '<i class="fa fa-folder"></i> ' + esc(label(p)) + ' <a class="plk-x" data-unsel="' + esc(p) + '" title="Remove">&times;</a></span>').join('')
        : '<span class="plk-muted">Nothing selected: tick shares, folders or files above.</span>';
    }

    function toggle(node) {
      const ch = node.querySelector(':scope > .plk-children');
      if (!ch) return;
      ch.hidden = !ch.hidden;
      node.querySelector(':scope > .plk-node-row .plk-tw i').className = 'fa ' + (ch.hidden ? 'fa-caret-right' : 'fa-caret-down');
      if (!ch.hidden && !ch.dataset.loaded) loadInto(ch, node.dataset.path, +node.dataset.depth + 1);
    }

    function mount(body) {
      box = $('#plk-tree', body);
      box.addEventListener('click', e => {
        const un = e.target.closest('[data-unsel]');
        if (un) { sel.delete(un.dataset.unsel); refresh(); return; }
        if (e.target.closest('.plk-tw, .plk-node-name.plk-dir')) toggle(e.target.closest('.plk-node'));
      });
      box.addEventListener('change', e => {
        if (!e.target.classList.contains('plk-sel')) return;
        const p = e.target.closest('.plk-node').dataset.path;
        if (e.target.checked) {
          [...sel].forEach(d => { if (under(d, p)) sel.delete(d); });
          sel.add(p);
        } else {
          sel.delete(p);
        }
        refresh();
      });
      $$('[data-root]', box).forEach(c => loadInto(c, c.dataset.root, 0));
      refresh();
    }

    return { html, mount, selected: () => [...sel] };
  }

  async function jobForm(job) {
    const src = await loadSources(true);
    const isNew = !job;
    job = job || {
      enabled: true, kloset: (S.state.klosets[0] || {}).id, sources: [], excludes: '', check: false,
      vm_mode: 'stop', vm_force: false, vm_quiesce: true,
      schedule: { mode: 'daily', time: '03:00', dow: 0, dom: 1, cron: '' },
      retention: { keep_last: 0, daily: 7, weekly: 4, monthly: 6, yearly: 0 },
    };
    const has = (type, value) => job.sources.some(s => s.type === type && s.value === value);
    const sch = job.schedule || {};
    const ret = job.retention || {};
    const sel = (v, cur) => String(v) === String(cur) ? ' selected' : '';

    const vms = src.vms.length
      ? src.vms.map(v => '<label class="plk-check"><input type="checkbox" data-src="vm" value="' + esc(v.name) + '"' + (has('vm', v.name) ? ' checked' : '') + '> <i class="fa fa-desktop"></i> ' + esc(v.name) + ' <span class="plk-muted">(' + esc(v.state) + ')</span></label>').join('')
      : '<p class="plk-muted">No VM found (VM service stopped?).</p>';
    const sys = src.system.map(p => '<label class="plk-check"><input type="checkbox" data-src="system" value="' + esc(p.path) + '"' + (has('system', p.path) ? ' checked' : '') + '> <i class="fa fa-hdd-o"></i> ' + esc(p.label) + ' <code>' + esc(p.path) + '</code></label>').join('');
    // Orphaned VM / system sources (no longer present) stay visible
    const known = new Set([].concat(src.vms.map(v => 'vm:' + v.name), src.system.map(p => 'system:' + p.path)));
    const orphans = job.sources.filter(s => (s.type === 'vm' || s.type === 'system') && !known.has(s.type + ':' + s.value));
    // Shares and folders picked in the tree
    const tree = makeTree(src, job.sources.filter(s => s.type === 'share' || s.type === 'path').map(s => s.type === 'share' ? src.share_root + '/' + s.value : s.value));

    const body =
      '<form class="plk-form" id="plk-jform" onsubmit="return false">' +
      '<div class="plk-grid2">' +
      row('Name', '<input name="name" required value="' + esc(job.name || '') + '" placeholder="e.g. Nightly">') +
      row('Kloset', '<select name="kloset">' + S.state.klosets.map(k => '<option value="' + esc(k.id) + '"' + sel(k.id, job.kloset) + '>' + esc(k.name) + '</option>').join('') + '</select>') +
      '</div>' +
      '<fieldset><legend><i class="fa fa-folder"></i> Shares &amp; folders</legend>' + tree.html + '</fieldset>' +
      '<fieldset><legend><i class="fa fa-desktop"></i> Virtual machines</legend><div class="plk-checks">' + vms + '</div>' +
      '<div class="plk-vmopts"><label>Method <select name="vm_mode">' +
        '<option value="stop"' + sel('stop', job.vm_mode) + '>Stop the VM during the backup (recommended)</option>' +
        '<option value="snapshot"' + sel('snapshot', job.vm_mode) + '>Live libvirt snapshot (experimental)</option>' +
        '<option value="live"' + sel('live', job.vm_mode) + '>Live without snapshot (not consistent)</option></select></label>' +
      '<label><input type="checkbox" name="vm_force"' + (job.vm_force ? ' checked' : '') + '> Force power off if the VM does not shut down</label>' +
      '<label><input type="checkbox" name="vm_quiesce"' + (job.vm_quiesce ? ' checked' : '') + '> Freeze guest filesystems (qemu-guest-agent, snapshot mode)</label>' +
      '</div><small>Each VM\'s XML definition, NVRAM (UEFI) and disks are backed up together. A VM stopped by the backup is started again afterwards.</small></fieldset>' +
      '<fieldset><legend><i class="fa fa-hdd-o"></i> System</legend><div class="plk-checks">' + sys + '</div></fieldset>' +
      (orphans.length ? '<fieldset><legend><i class="fa fa-exclamation-triangle"></i> Missing sources</legend><div class="plk-checks">' + orphans.map(s => '<label class="plk-check plk-red"><input type="checkbox" data-src="' + esc(s.type) + '" value="' + esc(s.value) + '" checked> ' + esc(SRC_LABEL[s.type]) + ' not found: ' + esc(s.value) + '</label>').join('') + '</div></fieldset>' : '') +
      '<fieldset><legend><i class="fa fa-ban"></i> Exclusions</legend><textarea name="excludes" rows="3" placeholder="gitignore patterns, one per line. e.g. *.tmp\n/mnt/user/appdata/plex/Library/Application Support/Plex Media Server/Cache">' + esc(job.excludes || '') + '</textarea></fieldset>' +
      '<fieldset><legend><i class="fa fa-clock-o"></i> Schedule</legend><div class="plk-grid2">' +
      row('Frequency', '<select name="schedule.mode" id="plk-smode">' +
        [['manual', 'Manual only'], ['hourly', 'Hourly'], ['daily', 'Daily'], ['weekly', 'Weekly'], ['monthly', 'Monthly'], ['custom', 'Custom (cron)']].map(o => '<option value="' + o[0] + '"' + sel(o[0], sch.mode) + '>' + o[1] + '</option>').join('') + '</select>') +
      '<div data-sm="hourly daily weekly monthly">' + row('Time', '<input type="time" name="schedule.time" value="' + esc(sch.time || '03:00') + '">') + '</div>' +
      '<div data-sm="weekly">' + row('Day', '<select name="schedule.dow">' + DOW.map((d, i) => '<option value="' + i + '"' + sel(i, sch.dow) + '>' + d + '</option>').join('') + '</select>') + '</div>' +
      '<div data-sm="monthly">' + row('Day of month', '<input type="number" min="1" max="28" name="schedule.dom" value="' + esc(sch.dom || 1) + '">') + '</div>' +
      '<div data-sm="custom">' + row('Expression', '<input name="schedule.cron" value="' + esc(sch.cron || '') + '" placeholder="0 3 * * 1-5">') + '</div>' +
      '</div>' + row('', '<label><input type="checkbox" name="enabled"' + (job.enabled ? ' checked' : '') + '> Schedule enabled</label>') + '</fieldset>' +
      '<fieldset><legend><i class="fa fa-filter"></i> Retention (per source)</legend><div class="plk-ret">' +
      [['keep_last', 'Last'], ['daily', 'Daily'], ['weekly', 'Weekly'], ['monthly', 'Monthly'], ['yearly', 'Yearly']].map(r => '<label>' + r[1] + '<input type="number" min="0" name="retention.' + r[0] + '" value="' + esc(ret[r[0]] || 0) + '"></label>').join('') +
      '</div><small>0 everywhere = keep everything. The most recent snapshot is never deleted. Run a kloset <b>maintenance</b> from time to time to reclaim space.</small></fieldset>' +
      '<fieldset><legend><i class="fa fa-check-square-o"></i> Options</legend>' + row('', '<label><input type="checkbox" name="check"' + (job.check ? ' checked' : '') + '> Check each snapshot after it is created</label>') + '</fieldset>' +
      '</form>';

    modal(isNew ? 'New backup' : 'Edit "' + job.name + '"', body, [
      { label: 'Cancel' },
      {
        label: 'Save', cls: 'plk-primary', click: async () => {
          const form = $('#plk-jform');
          const f = formData(form);
          f.sources = $$('[data-src]', form).filter(c => c.checked).map(c => ({ type: c.dataset.src, value: c.value }));
          tree.selected().forEach(p => f.sources.push({ type: 'path', value: p }));
          if (!isNew) f.id = job.id;
          const r = await api('job_save', { job: f });
          flash(r.message, 'ok');
          await load();
        }
      }
    ], {
      wide: true,
      onOpen: body => {
        tree.mount(body);
        const upd = () => {
          const m = $('#plk-smode', body).value;
          $$('[data-sm]', body).forEach(d => { d.hidden = !d.dataset.sm.split(' ').includes(m); });
        };
        $('#plk-smode', body).onchange = upd;
        upd();
      }
    });
  }

  /* ------------------------------------------------------------------ */
  /* Snapshots & restore                                                 */
  /* ------------------------------------------------------------------ */

  function renderSnapshots(el) {
    const ks = S.state.klosets || [];
    if (!ks.length) { el.innerHTML = '<div class="plk-empty"><i class="fa fa-history"></i><p>No kloset configured.</p></div>'; return; }
    if (!S.snapKloset || !ks.find(k => k.id === S.snapKloset)) S.snapKloset = ks[0].id;
    const jobs = (S.state.jobs || []).filter(j => j.kloset === S.snapKloset);
    el.innerHTML =
      '<div class="plk-toolbar"><div class="plk-inline">' +
      '<label>Kloset <select id="plk-snapk">' + ks.map(k => '<option value="' + esc(k.id) + '"' + (k.id === S.snapKloset ? ' selected' : '') + '>' + esc(k.name) + '</option>').join('') + '</select></label>' +
      '<label>Job <select id="plk-snapj"><option value="">All</option>' + jobs.map(j => '<option value="' + esc(j.id) + '"' + (j.id === S.snapJob ? ' selected' : '') + '>' + esc(j.name) + '</option>').join('') + '</select></label>' +
      '<input id="plk-snapq" placeholder="Filter (path, tag...)">' +
      '<button id="plk-snapr"><i class="fa fa-refresh"></i> Refresh</button></div>' +
      '<button id="plk-snapdel" disabled><i class="fa fa-trash"></i> Delete selected</button></div>' +
      '<div id="plk-snaplist"><div class="plk-loading"><i class="fa fa-spinner fa-spin"></i> Loading snapshots...</div></div>';
    $('#plk-snapk').onchange = e => { S.snapKloset = e.target.value; S.snapJob = ''; renderSnapshots(el); };
    $('#plk-snapj').onchange = e => { S.snapJob = e.target.value; loadSnaps(); };
    $('#plk-snapr').onclick = loadSnaps;
    $('#plk-snapq').oninput = drawSnaps;
    $('#plk-snapdel').onclick = deleteSnaps;
    loadSnaps();
  }

  async function loadSnaps() {
    const box = $('#plk-snaplist');
    if (!box) return;
    box.innerHTML = '<div class="plk-loading"><i class="fa fa-spinner fa-spin"></i> Loading snapshots...</div>';
    try {
      S.snaps = await api('snapshots', { kloset: S.snapKloset, job: S.snapJob });
      drawSnaps();
    } catch (e) {
      box.innerHTML = '<div class="plk-flash error">' + esc(e.message) + '</div>';
    }
  }

  function drawSnaps() {
    const box = $('#plk-snaplist');
    const q = ($('#plk-snapq') || {}).value || '';
    const list = S.snaps.filter(s => !q || (s.path + ' ' + s.tags.join(' ') + ' ' + s.id).toLowerCase().includes(q.toLowerCase()));
    if (!list.length) { box.innerHTML = '<div class="plk-empty"><p>No snapshots.</p></div>'; return; }
    box.innerHTML = '<table class="plk-table"><thead><tr><th><input type="checkbox" id="plk-snapall"></th><th>Date</th><th>ID</th><th>Source</th><th>Size</th><th>Duration</th><th>Tags</th><th></th></tr></thead><tbody>' +
      list.map(s => '<tr><td><input type="checkbox" class="plk-snapc" value="' + esc(s.id) + '"></td><td>' + fmtDate(s.time) + '</td><td><code title="' + esc(s.id) + '">' + esc(s.short) + '</code></td>' +
        '<td>' + esc(s.path.replace(/^\/tmp\/plakar-vm\//, 'VM: ')) + '</td><td>' + esc(s.size) + '</td><td>' + esc(s.duration) + '</td><td>' + s.tags.map(t => '<span class="plk-tag">' + esc(t) + '</span>').join('') + '</td>' +
        '<td class="plk-actions"><button data-act="browse" data-id="' + esc(s.id) + '"><i class="fa fa-folder-open"></i> Browse</button><button data-act="restore" data-id="' + esc(s.id) + '"><i class="fa fa-undo"></i> Restore</button></td></tr>').join('') +
      '</tbody></table><p class="plk-muted plk-small">' + list.length + ' snapshot(s)</p>';
    const upd = () => { $('#plk-snapdel').disabled = !$$('.plk-snapc').some(c => c.checked); };
    $('#plk-snapall').onchange = e => { $$('.plk-snapc').forEach(c => { c.checked = e.target.checked; }); upd(); };
    $$('.plk-snapc').forEach(c => { c.onchange = upd; });
  }

  async function deleteSnaps() {
    const ids = $$('.plk-snapc').filter(c => c.checked).map(c => c.value);
    if (!ids.length) return;
    if (!await confirmBox('Delete snapshots', 'Permanently delete <b>' + ids.length + '</b> snapshot(s)? The space is reclaimed at the next kloset maintenance.', 'Delete', 'plk-danger')) return;
    await guard(async () => {
      const r = await api('snapshot_rm', { kloset: S.snapKloset, ids });
      showLog(r.task, loadSnaps);
    });
  }

  function snapById(id) { return S.snaps.find(s => s.id === id) || { id, short: id.slice(0, 8), path: '/' }; }

  async function browse(id, path) {
    const snap = snapById(id);
    path = path || snap.path || '/';
    const parts = path.split('/').filter(Boolean);
    let crumbs = '<a data-p="/">/</a>';
    parts.forEach((p, i) => { crumbs += '<a data-p="/' + esc(parts.slice(0, i + 1).join('/')) + '">' + esc(p) + '</a>/'; });
    modal('Snapshot ' + snap.short + ' — ' + fmtDate(snap.time), '<div class="plk-crumbs">' + crumbs + '</div><div id="plk-browse"><div class="plk-loading"><i class="fa fa-spinner fa-spin"></i> Reading...</div></div>', [
      { label: 'Close' },
      { label: 'Restore this folder', cls: 'plk-primary', click: () => { restoreForm(id, path); return true; } },
    ], { wide: true });
    $$('.plk-crumbs a').forEach(a => { a.onclick = () => browse(id, a.dataset.p); });
    try {
      const entries = await api('snapshot_ls', { kloset: S.snapKloset, snap: id, path });
      const box = $('#plk-browse');
      if (!box) return;
      if (!entries.length) { box.innerHTML = '<p class="plk-muted">Empty folder.</p>'; return; }
      entries.sort((a, b) => (b.dir - a.dir) || a.name.localeCompare(b.name));
      box.innerHTML = '<table class="plk-table plk-compact"><thead><tr><th>Name</th><th>Size</th><th>Modified</th><th>Permissions</th><th></th></tr></thead><tbody>' +
        entries.map(e => {
          const full = (path === '/' ? '' : path) + '/' + e.name;
          return '<tr><td>' + (e.dir ? '<a class="plk-dir" data-p="' + esc(full) + '"><i class="fa fa-folder"></i> ' + esc(e.name) + '</a>' : '<i class="fa fa-file-o"></i> ' + esc(e.name)) + '</td>' +
            '<td>' + (e.dir ? '' : esc(e.size)) + '</td><td>' + fmtDate(e.mtime) + '</td><td><code>' + esc(e.mode) + '</code> ' + esc(e.user) + ':' + esc(e.group) + '</td>' +
            '<td class="plk-actions"><button data-r="' + esc(full) + '" title="Restore"><i class="fa fa-undo"></i></button></td></tr>';
        }).join('') + '</tbody></table>';
      $$('a.plk-dir', box).forEach(a => { a.onclick = () => browse(id, a.dataset.p); });
      $$('button[data-r]', box).forEach(b => { b.onclick = () => restoreForm(id, b.dataset.r); });
    } catch (e) {
      const box = $('#plk-browse');
      if (box) box.innerHTML = '<div class="plk-flash error">' + esc(e.message) + '</div>';
    }
  }

  function restoreForm(id, path) {
    const snap = snapById(id);
    const def = '/mnt/user/restore/' + snap.short;
    modal('Restore from ' + snap.short,
      '<form class="plk-form" id="plk-rform" onsubmit="return false">' +
      row('Item', '<code>' + esc(path && path !== '/' ? path : '(whole snapshot)') + '</code>') +
      row('Destination', '<input name="to" id="plk-rto" value="' + esc(def) + '" data-pickroot="/mnt" data-pickfolders="true"><small>Content is restored under this folder. Restoring straight to the original location overwrites existing files: prefer a dedicated folder, then move the files.</small>') +
      (snap.path && snap.path.indexOf('/tmp/plakar-vm/') === 0 ? row('', '<small class="plk-warnbox"><i class="fa fa-desktop"></i> VM snapshot: you will get the XML (<code>virsh define</code>), the NVRAM and the disk files in <code>disks/</code>. Copy the disks back to their original location (see <code>disks.txt</code>) while the VM is stopped.</small>') : '') +
      '</form>',
      [{ label: 'Cancel' }, {
        label: 'Restore', cls: 'plk-primary', click: async () => {
          const f = formData($('#plk-rform'));
          const r = await api('restore', { kloset: S.snapKloset, snap: id, path: path && path !== '/' ? path : '', to: f.to });
          showLog(r.task);
          return true;
        }
      }], { onOpen: b => attachPicker($('#plk-rto', b)) });
  }

  /* ------------------------------------------------------------------ */
  /* Activity & logs                                                     */
  /* ------------------------------------------------------------------ */

  async function renderActivity(el) {
    let tasks;
    try { tasks = await api('tasks', { limit: 50 }); } catch (e) { el.innerHTML = '<div class="plk-flash error">' + esc(e.message) + '</div>'; return; }
    if (S.tab !== 'activity') return;
    if (!tasks.length) { el.innerHTML = '<div class="plk-empty"><i class="fa fa-list-alt"></i><p>No recent activity.</p><p class="plk-muted plk-small">The detailed history is kept in memory until the server reboots; the last log of each job is kept on the USB flash drive.</p></div>'; return; }
    el.innerHTML = '<table class="plk-table"><thead><tr><th>Started</th><th>Operation</th><th>Trigger</th><th>Status</th><th>Duration</th><th></th></tr></thead><tbody>' +
      tasks.map(t => {
        const live = t.status === 'running' || t.status === 'pending';
        const dur = t.started ? ((t.ended || Date.now() / 1000) - t.started) : null;
        return '<tr><td>' + fmtDate(t.started || t.created) + '</td><td>' + esc(t.label) + (t.message ? '<div class="plk-muted plk-small">' + esc(t.message) + '</div>' : '') + '</td>' +
          '<td>' + esc(t.trigger || (t.kind === 'job' ? '' : 'manual')) + '</td><td>' + badge(t.status) + '</td><td>' + fmtDuration(dur) + '</td>' +
          '<td class="plk-actions"><button data-act="log" data-id="' + esc(t.id) + '"><i class="fa fa-file-text-o"></i> Log</button>' +
          (live ? '<button data-act="cancel" data-id="' + esc(t.id) + '"><i class="fa fa-stop"></i> ' + (t.kind === 'ui' ? 'Stop' : 'Cancel') + '</button>' : '') + '</td></tr>';
      }).join('') + '</tbody></table>';
  }

  function showLog(tid, onDone) {
    let offset = 0;
    let done = false;
    modal('Log', '<div class="plk-logstate" id="plk-logstate"></div><pre class="plk-log" id="plk-log"></pre>', [
      { label: 'Cancel task', cls: 'plk-danger', click: async () => { await api('task_cancel', { id: tid }); flash('Cancellation requested', 'info'); return true; } },
      { label: 'Close' },
    ], { wide: true });
    const tick = async () => {
      try {
        const r = await api('task_log', { id: tid, offset });
        const pre = $('#plk-log');
        if (!pre) return;
        const atBottom = pre.scrollTop + pre.clientHeight >= pre.scrollHeight - 20;
        if (r.offset < offset) pre.textContent = '';
        pre.textContent += r.log;
        offset = r.offset;
        if (atBottom) pre.scrollTop = pre.scrollHeight;
        $('#plk-logstate').innerHTML = esc(r.task.label) + ' ' + badge(r.task.status) + (r.task.message ? ' <span class="plk-muted">' + esc(r.task.message) + '</span>' : '');
        const live = r.task.status === 'running' || r.task.status === 'pending';
        $$('#plk-modal-foot .plk-danger').forEach(b => { b.hidden = !live; });
        if (!live && !done) {
          done = true;
          clearInterval(S.logTimer);
          S.logTimer = null;
          if (onDone) onDone();
          load().catch(() => {});
        }
      } catch (e) {
        clearInterval(S.logTimer);
        S.logTimer = null;
      }
    };
    tick();
    clearInterval(S.logTimer);
    S.logTimer = setInterval(tick, 2000);
  }

  async function showJobLog(id) {
    const r = await api('job_log', { id });
    const job = S.state.jobs.find(j => j.id === id) || { name: id };
    modal('Last log — ' + job.name, '<pre class="plk-log">' + esc(r.log || 'No log.') + '</pre>', null, { wide: true });
    const pre = $('#plk-modal-body pre');
    pre.scrollTop = pre.scrollHeight;
  }

  /* ------------------------------------------------------------------ */
  /* Settings                                                            */
  /* ------------------------------------------------------------------ */

  function renderSettings(el) {
    const s = S.state.settings;
    const sel = (v, cur) => v === cur ? ' selected' : '';
    el.innerHTML =
      '<form class="plk-form plk-settings" id="plk-sform" onsubmit="return false">' +
      '<fieldset><legend>General</legend>' +
      row('Cache directory', '<input name="cachedir" id="plk-scache" value="' + esc(s.cachedir) + '" data-pickroot="/mnt" data-pickfolders="true"><small>Plakar\'s local cache (speeds up incremental backups). Put it on an SSD pool, not in RAM.</small>') +
      row('Notifications', '<select name="notify"><option value="errors"' + sel('errors', s.notify) + '>Errors and warnings</option><option value="always"' + sel('always', s.notify) + '>Always</option><option value="never"' + sel('never', s.notify) + '>Never</option></select><small>Uses the Unraid notification system (email, Discord, Telegram... depending on your setup).</small>') +
      row('VM shutdown (s)', '<input type="number" name="vm_shutdown_timeout" min="30" max="3600" value="' + esc(s.vm_shutdown_timeout) + '"><small>Maximum time to wait for a VM to shut down gracefully.</small>') +
      row('Concurrency', '<input type="number" name="concurrency" min="0" max="256" value="' + esc(s.concurrency) + '"><small>Number of parallel Plakar operations (0 = automatic).</small>') +
      row('Plakar UI port', '<input type="number" name="ui_port" min="1024" max="65535" value="' + esc(s.ui_port) + '">') +
      row('History', '<input type="number" name="log_retention" min="1" max="1000" value="' + esc(s.log_retention) + '"><small>Number of entries kept in the Activity tab.</small>') +
      row('', '<button class="plk-primary" id="plk-ssave">Save</button>') +
      '</fieldset></form>' +
      '<fieldset class="plk-form"><legend>Plakar integrations</legend>' +
      '<p class="plk-muted">SFTP and S3 klosets need the matching integration. Depending on the Plakar version, installing one may require logging in (<code>plakar login</code>) from a terminal.</p>' +
      '<div class="plk-inline"><button data-pkg="s3"><i class="fa fa-download"></i> Install s3</button><button data-pkg="sftp"><i class="fa fa-download"></i> Install sftp</button>' +
      '<input id="plk-pkgname" placeholder="other integration"><button id="plk-pkgadd">Install</button><button id="plk-pkglist"><i class="fa fa-list"></i> List</button></div>' +
      '<pre class="plk-log plk-short" id="plk-pkgout" hidden></pre></fieldset>' +
      '<fieldset class="plk-form"><legend>About</legend><p>Plakar ' + esc(S.state.version || '?') + ' — <a href="https://plakar.io/docs" target="_blank" rel="noopener">documentation</a> · <a href="https://github.com/PlakarKorp/plakar" target="_blank" rel="noopener">GitHub</a></p>' +
      '<p class="plk-muted plk-small">Configuration: <code>/boot/config/plugins/plakar/</code> · binary: <code>/usr/local/bin/plakar</code>. From the command line: <code>plakar -configdir /boot/config/plugins/plakar/plakar at @&lt;kloset&gt; ls</code></p></fieldset>';
    attachPicker($('#plk-scache'));
    $('#plk-ssave').onclick = () => guard(async () => {
      const r = await api('settings_save', { settings: formData($('#plk-sform')) });
      flash(r.message, 'ok');
      await load();
    });
    const pkgAdd = name => guard(async () => { const r = await api('pkg', { what: 'add', name }); showLog(r.task); });
    $$('[data-pkg]', el).forEach(b => { b.onclick = () => pkgAdd(b.dataset.pkg); });
    $('#plk-pkgadd').onclick = () => { const n = $('#plk-pkgname').value.trim(); if (n) pkgAdd(n); };
    $('#plk-pkglist').onclick = () => guard(async () => {
      const r = await api('pkg', { what: 'list' });
      const o = $('#plk-pkgout');
      o.hidden = false;
      o.textContent = r.output || '(no integration installed)';
    });
  }

  /* ------------------------------------------------------------------ */
  /* Actions (event delegation)                                          */
  /* ------------------------------------------------------------------ */

  const ACTIONS = {
    'new-kloset': () => klosetForm(null),
    'edit-kloset': id => klosetForm(S.state.klosets.find(k => k.id === id)),
    'del-kloset': async id => {
      const k = S.state.klosets.find(x => x.id === id);
      if (!await confirmBox('Remove "' + k.name + '"', 'The kloset will be removed from the plugin configuration. <b>The backed-up data is not deleted.</b>' + (k.encrypted ? '<br><br>The passphrase stored on the USB flash drive is kept; you can attach this kloset again later.' : ''), 'Remove', 'plk-danger')) return;
      const r = await api('kloset_delete', { id });
      flash(r.message, 'ok');
      await load();
    },
    'kloset-test': async id => {
      flash('Testing kloset access...', 'info');
      const r = await api('kloset_test', { id });
      modal('Kloset reachable', '<pre class="plk-log plk-short">' + esc(r.output) + '</pre>');
    },
    'kloset-browse': id => { S.snapKloset = id; S.snapJob = ''; switchTab('snapshots'); },
    'kloset-menu': id => klosetMenu(id),
    'kloset-ui': id => klosetUi(id),
    'new-job': () => jobForm(null),
    'edit-job': id => jobForm(JSON.parse(JSON.stringify(S.state.jobs.find(j => j.id === id)))),
    'del-job': async id => {
      const j = S.state.jobs.find(x => x.id === id);
      if (!await confirmBox('Delete "' + j.name + '"', 'The job and its schedule will be deleted. Snapshots already created stay in the kloset.', 'Delete', 'plk-danger')) return;
      const r = await api('job_delete', { id });
      flash(r.message, 'ok');
      await load();
    },
    'toggle-job': async (id, el) => { await api('job_toggle', { id, enabled: el.checked }); await load(); },
    'run-job': async id => { const r = await api('job_run', { id }); await load(); showLog(r.task); },
    'job-log': id => showJobLog(id),
    'job-snaps': id => { const j = S.state.jobs.find(x => x.id === id); S.snapKloset = j.kloset; S.snapJob = id; switchTab('snapshots'); },
    'log': id => showLog(id),
    'cancel': async id => { await api('task_cancel', { id }); flash('Cancellation requested', 'info'); setTimeout(() => load().then(render), 1500); },
    'browse': id => browse(id),
    'restore': id => restoreForm(id, ''),
  };

  document.addEventListener('click', e => {
    const tab = e.target.closest('#plk-tabs a');
    if (tab) { switchTab(tab.dataset.tab); return; }
    if (e.target.closest('[data-close]')) { closeModal(); return; }
    const el = e.target.closest('[data-act]');
    if (!el || !el.closest('.plk, .plk-modal')) return;
    const fn = ACTIONS[el.dataset.act];
    if (fn && el.type !== 'checkbox') guard(() => fn(el.dataset.id, el));
  });
  document.addEventListener('change', e => {
    const el = e.target.closest('input[type=checkbox][data-act]');
    if (el && ACTIONS[el.dataset.act]) guard(() => ACTIONS[el.dataset.act](el.dataset.id, el));
  });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && !$('#plk-modal').hidden) closeModal(); });

  /* Startup */
  let initial = 'dashboard';
  try { initial = localStorage.getItem('plk-tab') || initial; } catch (e) { /* ignore */ }
  S.tab = initial;
  $$('#plk-tabs a').forEach(a => a.classList.toggle('active', a.dataset.tab === initial));
  $$('.plk-pane').forEach(p => p.classList.toggle('active', p.dataset.pane === initial));
  guard(load);
  autoRefresh();
})();
