#!/usr/bin/env bash
set -euo pipefail
umask 077
export PATH=/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin

if [[ $EUID -ne 0 || $# -ne 1 ]]; then
    echo 'Usage on the Zigbee2MQTT host: sudo bash install.sh /path/to/maintenance-config.json' >&2
    exit 1
fi

bundle=$(cd -- "$(dirname -- "$0")" && pwd)
configuration=$(realpath -- "$1")
settings=/etc/symcon-z2m-maintenance
program=/opt/symcon-z2m-maintenance
listener=symcon-z2m-maintenance
exec 9>/run/lock/symcon-z2m-maintenance.lock
flock -n 9 || { echo 'A maintenance operation is already running.' >&2; exit 1; }

requested_key=''
previous_key=''
if [[ $(dirname -- "$configuration") == "$bundle/setup-config" && -f $bundle/setup-config/key ]]; then
    requested_key=$(<"$bundle/setup-config/key")
    if [[ ! $requested_key =~ ^[a-f0-9]{64}$ ]]; then
        echo 'Download a fresh installer from the Bridge.' >&2
        exit 1
    fi
    if [[ -s $settings/key ]]; then
        previous_key=$(<"$settings/key")
    fi
    if [[ -n $previous_key && $previous_key != "$requested_key" ]]; then
        if [[ ${SYMCON_Z2M_SETUP_LANGUAGE:-en} == de ]]; then
            prompt='Die bisherige Kopplung wird ersetzt. Kopplung ersetzen? [j/N] '
        else
            prompt='The previous pairing will be replaced. Replace the pairing? [y/N] '
        fi
        read -r -p "$prompt" answer || exit 1
        case $answer in
            j|J|ja|y|Y|yes) ;;
            *) exit 1 ;;
        esac
    fi
fi

node -e 'if (Number(process.versions.node.split(".")[0]) < 22) process.exit(1)'
python3 - "$configuration" "$bundle" <<'PY'
import importlib.util
from pathlib import Path
import sys

source = Path(sys.argv[2]) / 'worker.py'
sys.path.insert(0, str(source.parent))
module = importlib.util.spec_from_file_location('z2m_worker', source)
sys.dont_write_bytecode = True
worker = importlib.util.module_from_spec(module)
module.loader.exec_module(worker)
host = worker.Installation(worker.read_json(Path(sys.argv[1])))
if not worker.package_version(host.app) or not (host.data / 'configuration.yaml').is_file():
    raise SystemExit('Check the existing application and data directories.')
PY

if ! id "$listener" >/dev/null 2>&1; then
    useradd --system --user-group --no-create-home --shell /usr/sbin/nologin "$listener"
fi
install -d -o root -g "$listener" -m 0750 "$settings"
install -d -o root -g root -m 0755 "$program" "$program/releases" /var/lib/symcon-z2m-service-update
if [[ $configuration != "$settings/config.json" ]]; then
    install -o root -g "$listener" -m 0640 "$configuration" "$settings/config.json"
fi
if [[ $(dirname -- "$configuration") == "$bundle/setup-config" ]]; then
    for certificate in mqtt-ca.pem mqtt-cert.pem mqtt-key.pem; do
        if [[ -f $bundle/setup-config/$certificate ]]; then
            install -o root -g "$listener" -m 0640 "$bundle/setup-config/$certificate" "$settings/$certificate"
        fi
    done
fi
chown root:"$listener" "$settings/config.json"
chmod 0640 "$settings/config.json"
release=$(mktemp -d "$program/releases/bootstrap-XXXXXXXX")
chmod 0755 "$release"
install -m 0644 "$bundle/native-update.cjs" "$bundle/worker.py" "$bundle/service_update.py" \
    "$bundle/package.json" "$bundle/package-lock.json" "$release"
(
    cd -- "$release"
    umask 022
    npm ci --omit=dev --ignore-scripts --no-audit --no-fund
    runuser -u "$listener" -- node -e "require('./native-update.cjs').readMqttConfig(require('$settings/config.json'))"
)
install -m 0644 "$bundle/service_update.py" "$program/service-boot.py"
ln -s "releases/${release##*/}" "$program/.bootstrap-current.$$"
mv -Tf -- "$program/.bootstrap-current.$$" "$program/current"

cat >/etc/systemd/system/symcon-z2m-maintenance.service <<'UNIT'
[Unit]
Description=Symcon Zigbee2MQTT maintenance listener
Wants=network-online.target symcon-z2m-worker.socket
After=network-online.target symcon-z2m-worker.socket

[Service]
User=symcon-z2m-maintenance
Group=symcon-z2m-maintenance
Environment=PATH=/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin
ExecStartPre=+/usr/bin/python3 /opt/symcon-z2m-maintenance/service-boot.py recover
ExecStart=/usr/bin/env node /opt/symcon-z2m-maintenance/current/native-update.cjs
StateDirectory=symcon-z2m-maintenance
StateDirectoryMode=0700
Restart=on-failure
RestartSec=5s
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
NoNewPrivileges=true
UMask=0077

[Install]
WantedBy=multi-user.target
UNIT

cat >/etc/systemd/system/symcon-z2m-worker.socket <<'UNIT'
[Unit]
Description=Local socket for Zigbee2MQTT host maintenance

[Socket]
ListenStream=/run/symcon-z2m-worker.sock
Accept=yes
SocketUser=symcon-z2m-maintenance
SocketMode=0600
RemoveOnStop=true
UNIT

cat >/etc/systemd/system/symcon-z2m-worker@.service <<'UNIT'
[Unit]
Description=Execute a Zigbee2MQTT host maintenance operation

[Service]
Type=exec
ExecStart=/usr/bin/python3 -B /opt/symcon-z2m-maintenance/current/worker.py
StandardInput=socket
StandardOutput=socket
StandardError=journal
RuntimeMaxSec=1700
UMask=0077
UNIT

chmod 0644 /etc/systemd/system/symcon-z2m-maintenance.service /etc/systemd/system/symcon-z2m-worker.socket /etc/systemd/system/symcon-z2m-worker@.service
systemctl daemon-reload
systemctl enable symcon-z2m-maintenance.service
if [[ -n $requested_key ]]; then
    install -o root -g "$listener" -m 0640 "$bundle/setup-config/key" "$settings/key.next"
    mv -Tf -- "$settings/key.next" "$settings/key"
elif [[ ! -s $settings/key ]]; then
    python3 -c 'import secrets; print(secrets.token_hex(32))' >"$settings/key"
fi
chown root:"$listener" "$settings/key"
chmod 0640 "$settings/key"
activate_listener() {
    if [[ ${SYMCON_Z2M_SETUP_WAIT_READY:-0} != 1 ]]; then
        systemctl restart symcon-z2m-maintenance.service
        return
    fi
    PYTHONPATH="$release" python3 -B - "${release##*/}" <<'PY'
import subprocess
import sys

from service_update import ServiceUpdate

try:
    ServiceUpdate().restart(sys.argv[1])
except (OSError, RuntimeError, subprocess.SubprocessError) as error:
    raise SystemExit(str(error)) from error
PY
}
if ! activate_listener; then
    if [[ -n $requested_key && -n $previous_key && $requested_key != "$previous_key" ]]; then
        printf '%s\n' "$previous_key" >"$settings/key"
        systemctl restart symcon-z2m-maintenance.service || true
    fi
    exit 1
fi
if [[ -z $requested_key ]]; then
    printf 'Maintenance key for the Symcon bridge configured for this host:\n'
    cat "$settings/key"
elif [[ ${SYMCON_Z2M_SETUP_LANGUAGE:-en} == de ]]; then
    printf '%s\n' 'Installation abgeschlossen. Fahre in der Symcon-Bridge mit der Verbindungsprüfung fort.'
else
    printf '%s\n' 'Installation complete. Continue in the Symcon Bridge to verify the connection.'
fi
