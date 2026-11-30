#!/usr/bin/env bash
set -euo pipefail
umask 077
export PATH=/usr/sbin:/usr/bin:/sbin:/bin

readonly zigbee2mqtt_version=2.14.3
readonly zigbee2mqtt_revision=3c841fdfd66c92239921ef84fde8f039c64e1662
readonly node_version=24.22.3
readonly service_user=zigbee2mqtt
readonly install_dir=/opt/zigbee2mqtt
readonly data_dir=/var/lib/zigbee2mqtt
readonly unit=/etc/systemd/system/zigbee2mqtt.service
readonly usb_device='@USB_DEVICE@'

fail() {
    printf '%s\n' "$*" >&2
    exit 1
}

[[ $EUID -eq 0 ]] || fail 'Run this installer with sudo bash install.sh.'
source /etc/os-release
[[ $ID == debian || $ID == ubuntu ]] || fail 'This installer supports Debian and Ubuntu.'
case "$(dpkg --print-architecture)" in
    amd64) node_arch=x64; node_checksum=4f2b175a6d53a5c617a80dba2676238a0688cef28c6da4eba35c7d844e66fcfb ;;
    arm64) node_arch=arm64; node_checksum=6e51a2ada00f0011cc266f65d98922b403d7ad88f809ca2aa615a5fe1ce6e86c ;;
    *) fail 'This installer supports amd64 and arm64.' ;;
esac
if [[ ! -d /run/systemd/system ]] || ! systemctl show --property=Version >/dev/null; then
    fail 'systemd must be running on this host.'
fi
if [[ -n $usb_device && ! -c $usb_device ]]; then
    fail "USB coordinator not found at $usb_device. Connect the coordinator and retry."
fi

bundle_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
[[ -f $bundle_dir/data/configuration.yaml ]] || fail 'Extract the complete setup ZIP before running the installer.'
exec 9>/run/zigbee2mqtt-install.lock
flock -n 9 || fail 'A Zigbee2MQTT installation is already in progress.'
for target in "$install_dir" "$data_dir" "$unit"; do
    [[ ! -e $target && ! -L $target ]] || fail "Existing Zigbee2MQTT installation found at $target."
done
if [[ $(systemctl show --property=LoadState --value zigbee2mqtt.service) != not-found ]]; then
    fail 'A zigbee2mqtt.service unit already exists.'
fi

printf 'Installing Zigbee2MQTT %s and Node.js %s...\n' "$zigbee2mqtt_version" "$node_version"
apt-get update
DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
    ca-certificates curl git g++ make python3 libsystemd-dev xz-utils

if ! id "$service_user" >/dev/null 2>&1; then
    useradd --system --user-group --home-dir "$data_dir" --shell /usr/sbin/nologin "$service_user"
fi
account=$(getent passwd "$service_user")
if [[ $account != *":$data_dir:/usr/sbin/nologin" || $(id -Gn "$service_user") != "$service_user" ]]; then
    fail "The existing $service_user account is not suitable for this installation."
fi

stage=$(mktemp -d /opt/.zigbee2mqtt-install.XXXXXXXX)
created_install=false
created_data=false
created_unit=false
committed=false
cleanup() {
    local status=$?
    if [[ $committed == false ]]; then
        if [[ $created_unit == true ]]; then
            systemctl disable zigbee2mqtt.service >/dev/null 2>&1 || true
            rm -f -- "$unit"
            systemctl daemon-reload || true
        fi
        if [[ $created_data == true ]]; then
            rm -f -- "$data_dir/configuration.yaml" "$data_dir/secret.yaml"
            rmdir -- "$data_dir" || true
        fi
        if [[ $created_install == true ]]; then
            mv -T -- "$install_dir" "$stage/aborted-install" || true
        fi
    fi
    rm -rf -- "$stage"
    return "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
chmod 0755 "$stage"
# uutils install applies the umask to implicit parent directories.
install -d -m 0755 "$stage/install" "$stage/install/node"
install -d -o "$service_user" -g "$service_user" -m 0700 "$stage/build"

node_archive="node-v$node_version-linux-$node_arch.tar.xz"
curl --proto '=https' --tlsv1.2 --fail --silent --show-error --location --retry 3 \
    --output "$stage/$node_archive" "https://nodejs.org/dist/v$node_version/$node_archive"
printf '%s  %s\n' "$node_checksum" "$stage/$node_archive" | sha256sum --check --status ||
    fail 'The Node.js download failed checksum verification.'
tar -xJf "$stage/$node_archive" --strip-components=1 --no-same-owner -C "$stage/install/node"

# Dependency installation and builds run as the service user.
runuser -u "$service_user" -- env HOME="$stage/build" COREPACK_HOME="$stage/build/corepack" \
    COREPACK_DEFAULT_TO_LATEST=0 COREPACK_ENABLE_DOWNLOAD_PROMPT=0 PATH="$stage/install/node/bin:$PATH" \
    bash -es -- "$zigbee2mqtt_version" "$zigbee2mqtt_revision" <<'BUILD'
umask 022
git clone --depth 1 --branch "$1" https://github.com/Koenkk/zigbee2mqtt.git "$HOME/app"
cd -- "$HOME/app"
[[ $(git rev-parse HEAD) == "$2" ]] || { echo "The Zigbee2MQTT release revision does not match." >&2; exit 1; }
corepack pnpm install --frozen-lockfile
corepack pnpm run build
BUILD
chown -R --no-dereference root:root "$stage/build/app"
chmod -R go-w "$stage/build/app"
mv -- "$stage/build/app" "$stage/install/app"

serial_group=''
if [[ -n $usb_device ]]; then
    serial_group='SupplementaryGroups=dialout'
fi
cat >"$stage/zigbee2mqtt.service" <<EOF
[Unit]
Description=Zigbee2MQTT
Wants=network-online.target
After=network-online.target

[Service]
Type=notify
TimeoutStartSec=120
User=$service_user
Group=$service_user
$serial_group
WorkingDirectory=$install_dir/app
Environment=NODE_ENV=production
Environment=ZIGBEE2MQTT_DATA=$data_dir
Environment=GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0=$install_dir/app
ExecStart=$install_dir/node/bin/node $install_dir/app/index.js
Restart=on-failure
RestartSec=10s
UMask=0077
StateDirectory=zigbee2mqtt
StateDirectoryMode=0750
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true

[Install]
WantedBy=multi-user.target
EOF

mv -T -- "$stage/install" "$install_dir"
created_install=true
mkdir -m 0750 -- "$data_dir"
created_data=true
chown "$service_user:$service_user" "$data_dir"
install -o "$service_user" -g "$service_user" -m 0600 "$bundle_dir/data/configuration.yaml" "$data_dir/configuration.yaml"
if [[ -f $bundle_dir/data/secret.yaml ]]; then
    install -o "$service_user" -g "$service_user" -m 0600 "$bundle_dir/data/secret.yaml" "$data_dir/secret.yaml"
fi
created_unit=true
install -m 0644 "$stage/zigbee2mqtt.service" "$unit"
systemctl daemon-reload
systemctl enable zigbee2mqtt.service
committed=true
if ! systemctl start zigbee2mqtt.service; then
    fail 'Zigbee2MQTT was installed, but did not start. See journalctl -u zigbee2mqtt.service -n 50.'
fi
printf 'Zigbee2MQTT %s is running. Frontend: http://127.0.0.1:8080\n' "$zigbee2mqtt_version"
