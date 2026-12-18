# Plakar for Unraid

An Unraid plugin that installs [Plakar](https://github.com/PlakarKorp/plakar) and adds a web interface
to the Unraid WebGUI (**Settings → User Utilities → Plakar**) to:

- **manage klosets**: local (array disk, share, unassigned disk), SFTP, S3 or a custom URI,
  encrypted or not; create one (`plakar create`) or attach an existing one;
  test access, check, run maintenance;
- **choose what to back up**: browse shares (and Unassigned Devices disks) as a **folder tree** and tick
  whole shares, folders or single files; each item shows whether it is **already backed up** (by which
  job, when), changed since, excluded, or not backed up yet; plus **virtual machines** and system
  directories (USB flash `/boot`, `appdata`, `system`, `domains`...), with exclusion patterns;
- **choose where**: each backup job targets one kloset;
- **schedule** jobs (hourly, daily, weekly, monthly, cron), apply a GFS-style **retention** policy and
  receive **Unraid notifications**;
- **browse snapshots and restore** a file, a folder or a whole snapshot; open Plakar's native web UI
  for deeper exploration;
- follow **activity** live (logs, cancellation).

## Diagrams

### Deployment

![Plugin deployment](docs/deployment.svg)

The package is built with `build.sh`, published on GitHub, then installed in Unraid from the
`plakar.plg` URL. The Plakar binary, verified with SHA-256, is cached on the USB flash drive along with
the configuration: Unraid reinstalls the plugin into RAM at every boot, even without internet access.

### How it works

![How the plugin works](docs/how-it-works.svg)

Both the interface and cron go through `plakar-run.php`. The runner drives `virsh` for VMs and the
`plakar` binary to write to the klosets. The API also calls Plakar directly for short operations
(listing snapshots, browsing their content, declaring a kloset).

## Installation

In Unraid: **Plugins → Install Plugin**, paste this URL and click **Install**:

```
https://raw.githubusercontent.com/Naphtaline/Plakar-for-unraid/main/plakar.plg
```

### Publishing a new version

1. Build the package:
   ```bash
   ./build.sh
   ```
   This creates `archive/plakar-<version>-x86_64-1.txz` and updates the version and MD5 in `plakar.plg`.
   Add an entry to `<CHANGES>` in `plakar.plg`.
2. Commit and push `plakar.plg` and `archive/` to the `main` branch; Unraid then offers the update.

A fork must also change the `author` and `github` entities in `plakar.plg`.

The Plakar binary (version pinned in `plakar.plg`, `plakarVersion` entity) is downloaded from the
official GitHub releases, **verified with SHA-256**, and cached on the USB flash drive: reinstalling at
boot works offline.

To change the Plakar version: update `plakarVersion`, `plakarSHA256` **and** the `VER`/`SHA` variables
of the install script in `plakar.plg` (the checksum is in the release's `plakar_<version>_checksums.txt`).

## How it is organized

| Item | Location |
|---|---|
| Interface (page, API, JS, CSS) | `/usr/local/emhttp/plugins/plakar/` |
| Backup runner | `/usr/local/emhttp/plugins/plakar/scripts/plakar-run.php` |
| Persistent configuration | `/boot/config/plugins/plakar/` (`settings.json`, `klosets.json`, `jobs.json`) |
| Passphrases | `/boot/config/plugins/plakar/keys/<kloset>.key` |
| Plakar config (stores) | `/boot/config/plugins/plakar/plakar/` (`-configdir`) |
| Plakar integrations (s3, sftp...) | `/boot/config/plugins/plakar/data/` (`-datadir`) |
| Plakar cache | configurable, default `/mnt/user/appdata/plakar/cache` (`/tmp/plakar-cache` while the array is stopped) |
| Schedule | `/boot/config/plugins/plakar/plakar.cron` (merged by `update_cron`) |
| Logs & running tasks | `/var/local/plakar/tasks/` (RAM) + last log of each job on the flash drive |

Each kloset is declared in the Plakar configuration as `@<id>`, so you can also use it from the
command line:

```bash
plakar -configdir /boot/config/plugins/plakar/plakar -keyfile /boot/config/plugins/plakar/keys/NAS-Local.key at @NAS-Local ls
```

Each **source** of a job produces **its own snapshot**, labelled:
`-job <job-id> -name <type>-<source> -tag unraid,<type>`. Retention is applied per source.

### Virtual machines

For each VM, the plugin prepares a `/tmp/plakar-vm/<vm>/` directory containing:

- `<vm>.xml` and `<vm>.inactive.xml` (libvirt definition),
- `nvram/` (UEFI/OVMF variables),
- `disks/<target>-<file>`: the disk files, **read-only bind mounts** (no copy),
- `disks.txt`: mapping from target to original path.

Three methods:

- **Shutdown** (recommended): graceful shutdown (`virsh shutdown`), backup, restart. Optional forced
  power-off after the configured timeout. The VM is restarted even on error or cancellation.
- **Live snapshot** (experimental): libvirt external `--disk-only` snapshot (with `--quiesce` when the
  guest agent is available), backup of the frozen disks, then `blockcommit --active --pivot`.
  If the merge fails, a critical notification is sent with the overlay path.
- **Live without snapshot**: copies disks while they are being written, not consistent.

Only file-backed disks (vdisk img/qcow2) are backed up; passed-through physical disks are skipped
(with a warning in the log).

Restoring a VM: restore the snapshot into a folder, copy the files from `disks/` to the paths listed
in `disks.txt` (with the VM stopped), then `virsh define <vm>.xml` if the VM no longer exists.

### Folder tree and "already backed up"

The job form lists `/mnt/user` (shares), `/mnt/disks` and `/mnt/remotes` (Unassigned Devices), loaded
folder by folder. Ticking a folder backs up everything inside it; a whole share is stored as a share
source, anything else as a path. A folder already included through a selected parent is dropped on save.

The badge of each item is computed from the saved jobs:

| Badge | Meaning |
|---|---|
| Backed up | inside a source whose last backup succeeded, not excluded |
| Changed since backup | a file modified after that last successful backup |
| Not backed up yet | selected in a job that has not succeeded yet |
| Partly included | a folder containing selected folders or files |
| Excluded | inside a source, but matched by the job's exclusion patterns |

Exclusions are evaluated with the same rules as Plakar (gitignore syntax matched against the
**absolute** path, a pattern containing `/` is anchored at `/`): `Cache/` or `*.tmp` match anywhere,
`appdata/plex` matches nothing under `/mnt/user` — write `/mnt/user/appdata/plex`. The badge reflects
the job definition and the last run, not the snapshot content: use *Snapshots & restore* to check what a
snapshot actually contains.

### Retention

Policy per source (job + name): *N last*, *N daily*, *N weekly*, *N monthly*, *N yearly*. The most
recent snapshot is never deleted. Extra snapshots are removed with `plakar rm -apply`; run a kloset
**maintenance** periodically to reclaim space.

## Security

- Pages and the API go through Unraid WebGUI authentication and its CSRF token.
- No command goes through a shell: every call to Plakar and `virsh` uses `proc_open` with an argument
  array; identifiers and paths are validated.
- Passphrases are stored **in clear text on the USB flash drive** (like the rest of the Unraid
  configuration). Anyone with access to the flash drive can read your encrypted backups: protect it, and
  **keep a copy of each passphrase elsewhere** (without it, backups are unrecoverable).
- Plakar cannot change the passphrase of an existing kloset; the edit form only lets you fix a wrong
  stored key, and the new value is verified against the kloset before it is saved.
- Plakar's native UI ("Open the UI" button) listens on the local network, protected by a random token;
  stop it from the Activity tab when you are done.

## Known limitations / ideas

- Docker containers are not stopped while `appdata` is backed up (live SQLite databases may be
  inconsistent): an option to stop/restart containers would be a good addition.
- SFTP/S3 klosets need the matching Plakar integration (`plakar pkg add s3`); depending on the version,
  this may require `plakar login`.
- No kloset-to-kloset sync (`plakar sync`) from the interface yet.
- Tested with a fake `plakar` binary (see *Tests*) and in a UI mock-up; VM backups, notifications and
  the install script still need validating on a real Unraid server before production use.

## Development

```
plakar.plg                 plugin manifest (install, binary, uninstall)
build.sh                   builds archive/plakar-<version>-x86_64-1.txz and updates the .plg
docs/                      diagrams (SVG)
tests/                     test suites, fake plakar binary, run.sh
src/usr/local/emhttp/plugins/plakar/
  Plakar.page              WebGUI page (Utilities menu)
  include/lib.php          library: config, plakar calls, retention, tasks
  include/api.php          JSON API used by the interface
  scripts/plakar-run.php   runner (cron and WebGUI): backups, VMs, retention, notifications
  js/plakar.js             interface (vanilla JS)
  css/plakar.css           styles (follow the Unraid themes)
  images/plakar.png        icon
```

## Tests

```bash
tests/run.sh          # all suites
tests/run.sh lib      # include/lib.php only
tests/run.sh api      # API + runner only
```

Requires `php-cli` 8.x. Each suite runs in its own temporary root (`$TMPDIR/plakar-plugin-test.*`,
removed afterwards) with a fake `plakar` binary (`tests/fake-plakar`) that logs its arguments and
mimics the output formats of Plakar 1.1.8; nothing is written to `/boot`, `/usr/local` or `/var/local`.

- `test_lib.php`: path and id validation, settings, cron generation, command execution (no shell,
  timeouts), `plakar ls` parsing, GFS retention, background tasks, exclusion matching (Plakar's own
  reference cases, expected results computed with `git check-ignore`, in `ignore_cases.json`), folder
  listing and backup coverage on a fake `/mnt`.
- `test_api.php`: every API action end to end, including background tasks run by the real
  `plakar-run.php` (kloset creation and rollback, passphrase fix, backup jobs, retention,
  cancellation, cron runs, Plakar UI restart).

Not covered: VM backups (`virsh`), Unraid notifications and the `.plg` install script.
