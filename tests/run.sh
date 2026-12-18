#!/usr/bin/env bash
# Runs the plugin test suites against a fake plakar binary, in an isolated
# temporary root: nothing is written to /boot, /usr/local or /var/local.
#   tests/run.sh            all suites
#   tests/run.sh lib        only test_lib.php
#   tests/run.sh api        only test_api.php
# Needs php-cli (8.x). Not covered: VMs (virsh), Unraid notifications, the .plg install script.
set -uo pipefail
cd "$(dirname "$0")"
TESTS="$PWD"
PLUGIN="$(cd ../src/usr/local/emhttp/plugins/plakar && pwd)"

command -v php >/dev/null || { echo "php-cli is required"; exit 2; }

run_suite() {
  local suite="$1" root
  root="$(mktemp -d "${TMPDIR:-/tmp}/plakar-plugin-test.XXXXXX")"
  mkdir -p "$root"/{bin,cfg,run,ini,ctl,restore,src/data/sub,shares}
  # A fake /mnt: user shares and an Unassigned Devices disk, for the folder tree.
  mkdir -p "$root"/mnt/user/{appdata/plex/Cache,appdata/nginx,photos/2023,photos/2024,media/empty} "$root"/mnt/disks/usb1/dump
  echo x > "$root/mnt/user/appdata/plex/Preferences.xml"
  echo x > "$root/mnt/user/appdata/plex/Cache/blob"
  echo x > "$root/mnt/user/photos/2024/img.jpg"
  echo 'shareComment="Family photos"' > "$root/shares/photos.cfg"
  install -m 0755 "$TESTS/fake-plakar" "$root/bin/plakar"
  echo hello > "$root/src/data/a.txt"
  echo 'mdState="STARTED"' > "$root/var.ini"
  cat > "$root/bootstrap.php" <<EOF
<?php
define('PLK_TEST_ROOT', '$root');
define('PLK_PLUGIN', '$PLUGIN');
define('PLK_CFG', '$root/cfg');
define('PLK_BIN', '$root/bin/plakar');
define('PLK_RUN', '$root/run');
define('PLK_VM_STAGING', '$root/vm');
define('PLK_MNT', '$root/mnt');
define('PLK_SHARE_CFG', '$root/shares');
define('PLK_EMHTTP_VAR', '$root/var.ini');
EOF
  # Prepended to every PHP process, including the runners spawned in the background.
  echo "auto_prepend_file=$root/bootstrap.php" > "$root/ini/zz-plakar-test.ini"

  echo "== $suite"
  PHP_INI_SCAN_DIR=":$root/ini" php -d error_reporting=E_ALL -d display_errors=stderr "$TESTS/test_$suite.php"
  local rc=$?
  # Give cancelled background runners a moment to exit before removing their root.
  sleep 1
  rm -rf -- "${root:?}"
  return $rc
}

suites=("$@")
[ $# -eq 0 ] && suites=(lib api)
status=0
for s in "${suites[@]}"; do
  run_suite "$s" || status=1
done
exit $status
