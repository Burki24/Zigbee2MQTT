#!/usr/bin/env bash
set -euo pipefail
umask 077
export PATH=/usr/sbin:/usr/bin:/sbin:/bin

if [[ $EUID -ne 0 ]]; then
    echo 'Run sudo bash enable-updates.sh on the Zigbee2MQTT host.' >&2
    exit 1
fi
if [[ $(systemctl show -p FragmentPath --value zigbee2mqtt.service) != /etc/systemd/system/zigbee2mqtt.service ||
    $(systemctl show -p User --value zigbee2mqtt.service) != zigbee2mqtt ||
    $(systemctl show -p WorkingDirectory --value zigbee2mqtt.service) != /opt/zigbee2mqtt/app ||
    ! -x /opt/zigbee2mqtt/node/bin/node || ! -f /var/lib/zigbee2mqtt/configuration.yaml ]]; then
    echo 'The native Zigbee2MQTT systemd installation is required.' >&2
    exit 1
fi
exec 9>/run/zigbee2mqtt-install.lock
flock -n 9 || { echo 'An installation or update is in progress.' >&2; exit 1; }

bundle=$(cd -- "$(dirname -- "$0")" && pwd)
destination=/opt/zigbee2mqtt/symcon-maintenance
test -f "$bundle/native-update.cjs" && test -f "$bundle/apply-update.sh"
install -d -m 0755 "$destination"
install -m 0644 "$bundle/native-update.cjs" "$destination/native-update.cjs"
install -m 0755 "$bundle/apply-update.sh" "$destination/apply-update.sh"
if [[ ! -f $destination/key ]]; then
    python3 -c 'import secrets; print(secrets.token_hex(32))' >"$destination/key"
fi
chown root:zigbee2mqtt "$destination/key"
chmod 0640 "$destination/key"

cat >/etc/systemd/system/zigbee2mqtt-symcon-update.service <<'EOF'
[Unit]
Description=Symcon Zigbee2MQTT maintenance listener
Wants=network-online.target zigbee2mqtt-symcon-worker.socket
After=network-online.target zigbee2mqtt-symcon-worker.socket

[Service]
User=zigbee2mqtt
Group=zigbee2mqtt
Environment=ZIGBEE2MQTT_DATA=/var/lib/zigbee2mqtt
ExecStart=/opt/zigbee2mqtt/node/bin/node /opt/zigbee2mqtt/symcon-maintenance/native-update.cjs
Restart=on-failure
RestartSec=10s
StateDirectory=zigbee2mqtt-symcon-update
StateDirectoryMode=0700
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
UMask=0077

[Install]
WantedBy=multi-user.target
EOF
cat >/etc/systemd/system/zigbee2mqtt-symcon-worker.socket <<'EOF'
[Unit]
Description=Local socket for Symcon Zigbee2MQTT updates

[Socket]
ListenStream=/run/zigbee2mqtt-symcon-update.sock
Accept=yes
SocketUser=zigbee2mqtt
SocketMode=0600
RemoveOnStop=true
EOF
cat >/etc/systemd/system/zigbee2mqtt-symcon-worker@.service <<'EOF'
[Unit]
Description=Apply an approved Zigbee2MQTT stable update

[Service]
Type=exec
ExecStart=/opt/zigbee2mqtt/symcon-maintenance/apply-update.sh
StandardInput=socket
StandardOutput=socket
StandardError=journal
TimeoutStopSec=300
UMask=0077
EOF
chmod 0644 /etc/systemd/system/zigbee2mqtt-symcon-{update.service,worker.socket,worker@.service}
systemctl daemon-reload
systemctl enable zigbee2mqtt-symcon-update.service
systemctl restart zigbee2mqtt-symcon-update.service
printf 'Enter this maintenance key in the Symcon bridge form:\n'
cat "$destination/key"
