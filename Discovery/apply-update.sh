#!/usr/bin/env bash
set -euo pipefail
umask 077
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
exec 3>&1
exec >&2

readonly root=/opt/zigbee2mqtt
readonly data=/var/lib/zigbee2mqtt
readonly service=zigbee2mqtt.service
readonly stable_url=https://api.github.com/repos/Koenkk/zigbee2mqtt/releases/latest
status=failed
stage=''
backup=''
stopped=false
started_candidate=false

rollback() {
    if [[ -d $backup/app ]]; then
        systemctl stop "$service" || return 1
        if [[ -d $root/app ]]; then
            mv -T -- "$root/app" "$stage/rejected-app" || return 1
        fi
        mv -T -- "$backup/app" "$root/app" || return 1
        if [[ $started_candidate == true ]]; then
            local restore
            restore=$(mktemp -d /var/lib/.zigbee2mqtt-restore.XXXXXXXX) || return 1
            cp -a -- "$backup/data" "$restore/data" || return 1
            mv -T -- "$data" "$restore/failed-data" || return 1
            mv -T -- "$restore/data" "$data" || return 1
            rm -rf -- "$restore/failed-data"
            rmdir -- "$restore"
        fi
        status=rolled-back
    fi
    systemctl start "$service"
}

finish() {
    if [[ $stopped == true && $status != updated ]]; then
        if ! rollback; then
            status=rollback-failed
            printf 'Rollback failed. Preserved workspace: %s; backup: %s\n' "$stage" "$backup" >&2
        fi
    fi
    if [[ -n $stage && $status != rollback-failed ]]; then
        rm -rf -- "$stage"
    fi
    printf '%s\n' "$status" >&3
}

trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
[[ $EUID -eq 0 ]]
IFS= read -r -t 5 -n 32 target
[[ $target =~ ^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}$ ]]
exec 9>/run/zigbee2mqtt-install.lock
if ! flock -n 9; then
    status=busy
    exit 0
fi

systemctl is-active --quiet "$service"
[[ $(systemctl show -p WorkingDirectory --value "$service") == "$root/app" ]]
[[ $(systemctl show -p User --value "$service") == zigbee2mqtt ]]
[[ $(systemctl show -p Type --value "$service") == notify ]]
[[ -d $root/app && ! -L $root/app && -d $data && ! -L $data ]]
current=$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["version"])' "$root/app/package.json")
[[ $current =~ ^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}$ ]]
dpkg --compare-versions "$target" gt "$current"
latest=$(curl --proto '=https' --fail --silent --show-error --max-time 12 \
    -H 'Accept: application/vnd.github+json' "$stable_url" |
    python3 -c 'import json,sys; j=json.load(sys.stdin); assert j["draft"] is False and j["prerelease"] is False; print(j["tag_name"])')
[[ $latest == "$target" ]]

stage=$(mktemp -d "$root/.symcon-stage.XXXXXXXX")
chmod 0755 "$stage"
install -d -m 0700 -o zigbee2mqtt -g zigbee2mqtt "$stage/build"
timeout -k 15s 20m runuser -u zigbee2mqtt -- env HOME="$stage/build" COREPACK_HOME="$stage/build/corepack" \
    COREPACK_DEFAULT_TO_LATEST=0 COREPACK_ENABLE_DOWNLOAD_PROMPT=0 PATH="$root/node/bin:$PATH" \
    bash -es -- "$target" <<'BUILD'
umask 022
git clone --depth 1 --branch "$1" https://github.com/Koenkk/zigbee2mqtt.git "$HOME/app"
cd -- "$HOME/app"
node -e 'if (require("./package.json").version !== process.argv[1]) process.exit(1)' "$1"
corepack pnpm install --frozen-lockfile
corepack pnpm run build
BUILD
chown -R --no-dereference root:root "$stage/build/app"
chmod -R go-w "$stage/build/app"

install -d -m 0700 "$root/symcon-backups"
backup=$(mktemp -d "$root/symcon-backups/$current.XXXXXXXX")
stopped=true
systemctl stop "$service"
cp -a -- "$data" "$backup/data"
mv -T -- "$root/app" "$backup/app"
mv -T -- "$stage/build/app" "$root/app"
started_candidate=true
systemctl start "$service"
systemctl is-active --quiet "$service"
status=updated
printf 'Updated Zigbee2MQTT from %s to %s. Backup: %s\n' "$current" "$target" "$backup" >&2
