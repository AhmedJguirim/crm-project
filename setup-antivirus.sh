#!/usr/bin/env bash
#
# Installs and starts ClamAV (the clamd daemon) on a Debian or Ubuntu machine (FEAT-199), then checks that the app can
# use it. Called last by `composer setup`; it can be run again at any time: every step skips what is already done.
# It asks for your sudo password (apt-get, systemctl) and downloads about 200 MB of virus signatures on the first run.
# Run from anywhere: bash /path/to/crm-project/setup-antivirus.sh
#
# Steps:
#   1. no apt-get: say how to install by hand, stop (exit 0)      5. wait for the signature files from freshclam
#   2. install clamav-daemon + clamav-freshclam (if missing)      6. enable and start clamav-daemon
#   3. no systemd: say how to start by hand, stop (exit 1)         7. wait for the clamd socket
#   4. enable and start clamav-freshclam                           8. php artisan security:check-antivirus
#
# Shell variables (the defaults are the Debian/Ubuntu paths):
#   CLAMAV_DB_DIR                 where freshclam keeps the signatures (default: /var/lib/clamav)
#   CLAMAV_SOCKET                 clamd's socket (default: /var/run/clamav/clamd.ctl)
#   SYSTEMD_DIR                   exists only when systemd is running (default: /run/systemd/system)
#   CLAMAV_DB_WAIT_SECONDS        how long to wait for the signatures (default: 600)
#   CLAMAV_SOCKET_WAIT_SECONDS    how long to wait for the socket (default: 180)

set -Eeuo pipefail

cd "$(dirname "$0")"

db_dir="${CLAMAV_DB_DIR:-/var/lib/clamav}"
socket="${CLAMAV_SOCKET:-/var/run/clamav/clamd.ctl}"
systemd_dir="${SYSTEMD_DIR:-/run/systemd/system}"
db_wait="${CLAMAV_DB_WAIT_SECONDS:-600}"
socket_wait="${CLAMAV_SOCKET_WAIT_SECONDS:-180}"

signatures_ready() {
    { [ -f "$db_dir/main.cvd" ] || [ -f "$db_dir/main.cld" ]; } && { [ -f "$db_dir/daily.cvd" ] || [ -f "$db_dir/daily.cld" ]; }
}

main() {
    if ! command -v apt-get >/dev/null 2>&1; then
        echo "ClamAV was not installed: setup-antivirus.sh supports Debian and Ubuntu (apt-get) only. Install clamav-daemon and clamav-freshclam, start clamd, then run: php artisan security:check-antivirus"
        exit 0
    fi

    if ! dpkg -s clamav-daemon clamav-freshclam >/dev/null 2>&1; then
        echo "==> Installing ClamAV (clamav-daemon, clamav-freshclam)"
        sudo apt-get update
        sudo DEBIAN_FRONTEND=noninteractive apt-get install -y clamav-daemon clamav-freshclam
    fi

    if [ ! -d "$systemd_dir" ]; then
        echo "systemd is not running: start ClamAV by hand (sudo service clamav-freshclam start, wait for $db_dir/daily.cvd, then sudo service clamav-daemon start), then run: php artisan security:check-antivirus"
        exit 1
    fi

    echo "==> Starting freshclam (virus signature updates)"
    sudo systemctl enable --now clamav-freshclam

    if ! signatures_ready; then
        echo "Waiting for freshclam to download the virus signatures…"
        waited=0
        until signatures_ready; do
            if [ "$waited" -ge "$db_wait" ]; then
                echo "freshclam did not download the signatures within ${db_wait} seconds. See: sudo journalctl -u clamav-freshclam"
                exit 1
            fi
            sleep 5
            waited=$((waited + 5))
        done
    fi

    echo "==> Starting clamd"
    sudo systemctl enable --now clamav-daemon

    waited=0
    until [ -S "$socket" ]; do
        if [ "$waited" -ge "$socket_wait" ]; then
            echo "clamd did not start. See: sudo journalctl -u clamav-daemon"
            exit 1
        fi
        sleep 2
        waited=$((waited + 2))
    done

    echo "==> Checking that the app can reach clamd"
    php artisan security:check-antivirus
}

main "$@"
exit 0
