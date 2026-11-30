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
readonly version_pattern='[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}'
readonly restore_marker=$root/symcon-maintenance/stable-restore
status=failed
stage=''
data_stage=''
backup=''
stopped=false
was_active=false
started_candidate=false

package_version() {
    python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["version"])' "$1/package.json"
}

rollback() {
    if [[ -n $backup && -d $backup/app ]]; then
        systemctl stop "$service" || return 1
        if [[ -d $root/app ]]; then
            mv -T -- "$root/app" "$stage/rejected-app" || return 1
        fi
        mv -T -- "$backup/app" "$root/app" || return 1
        if [[ -n $data_stage && -d $data_stage/previous ]]; then
            if [[ -d $data ]]; then
                mv -T -- "$data" "$data_stage/rejected" || return 1
            fi
            mv -T -- "$data_stage/previous" "$data" || return 1
        elif [[ $started_candidate == true ]]; then
            data_stage=$(mktemp -d /var/lib/.zigbee2mqtt-restore.XXXXXXXX) || return 1
            cp -a -- "$backup/data" "$data_stage/candidate" || return 1
            mv -T -- "$data" "$data_stage/rejected" || return 1
            mv -T -- "$data_stage/candidate" "$data" || return 1
        fi
        status=rolled-back
    fi
    if [[ $was_active == true ]]; then
        systemctl start "$service" || return 1
        systemctl is-active --quiet "$service" || return 1
    fi
}

finish() {
    if [[ $stopped == true && $status != updated ]]; then
        if ! rollback; then
            status=rollback-failed
            printf 'Rollback failed. Preserved workspaces: %s %s; backup: %s\n' "$stage" "$data_stage" "$backup" >&2
        fi
    fi
    if [[ -n $stage && $status != rollback-failed ]]; then
        rm -rf -- "$stage"
    fi
    if [[ -n $data_stage && $status != rollback-failed ]]; then
        rm -rf -- "$data_stage"
    fi
    printf '%s\n' "$status" >&3
}

trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
[[ $EUID -eq 0 ]]
IFS= read -r -t 5 -n 80 command
operation=update
target=$command
if [[ $command == apply-dev:* ]]; then
    operation=dev
    target=${command#apply-dev:}
    [[ $target =~ ^[a-f0-9]{40}$ ]]
elif [[ $command == apply-restore:* ]]; then
    operation=restore
    target=${command#apply-restore:}
    [[ $target =~ ^$version_pattern@[a-f0-9]{32}$ ]]
else
    [[ $target =~ ^$version_pattern$ ]]
fi
exec 9>/run/zigbee2mqtt-install.lock
if ! flock -n 9; then
    status=busy
    exit 0
fi

if systemctl is-active --quiet "$service"; then
    was_active=true
fi
[[ $(systemctl show -p WorkingDirectory --value "$service") == "$root/app" ]]
[[ $(systemctl show -p User --value "$service") == zigbee2mqtt ]]
[[ $(systemctl show -p Type --value "$service") == notify ]]
[[ -d $root/app && ! -L $root/app && -d $data && ! -L $data ]]
current=$(package_version "$root/app")
if [[ $operation == restore ]]; then
    [[ $current =~ ^$version_pattern-dev$ && -f $restore_marker ]]
    [[ $(cat -- "$restore_marker") == "$target" ]]
    saved=$root/symcon-backups/stable.${target#*@}
    [[ -d $saved/app && -d $saved/data && -f $saved/data/configuration.yaml ]]
    [[ $(package_version "$saved/app") == "${target%@*}" ]]
else
    [[ $was_active == true && $current =~ ^$version_pattern$ ]]
fi
if [[ $operation == update ]]; then
    dpkg --compare-versions "$target" gt "$current"
    latest=$(curl --proto '=https' --fail --silent --show-error --max-time 12 \
        -H 'Accept: application/vnd.github+json' "$stable_url" |
        python3 -c 'import json,sys; j=json.load(sys.stdin); assert j["draft"] is False and j["prerelease"] is False; print(j["tag_name"])')
    [[ $latest == "$target" ]]
fi

stage=$(mktemp -d "$root/.symcon-stage.XXXXXXXX")
candidate=$stage/build/app
if [[ $operation == restore ]]; then
    mkdir -- "$stage/build"
    cp -a -- "$saved/app" "$candidate"
    data_stage=$(mktemp -d /var/lib/.zigbee2mqtt-restore.XXXXXXXX)
    cp -a -- "$saved/data" "$data_stage/candidate"
else
    chmod 0755 "$stage"
    install -d -m 0700 -o zigbee2mqtt -g zigbee2mqtt "$stage/build"
    timeout -k 15s 20m runuser -u zigbee2mqtt -- env HOME="$stage/build" COREPACK_HOME="$stage/build/corepack" \
        COREPACK_DEFAULT_TO_LATEST=0 COREPACK_ENABLE_DOWNLOAD_PROMPT=0 PATH="$root/node/bin:$PATH" \
        bash -es -- "$operation" "$target" <<'BUILD'
umask 022
operation=$1
target=$2
ref=$target
if [[ $operation == dev ]]; then
    ref=dev
fi
git clone --depth 1 --branch "$ref" https://github.com/Koenkk/zigbee2mqtt.git "$HOME/app"
cd -- "$HOME/app"
if [[ $operation == dev ]]; then
    [[ $(git rev-parse HEAD) == "$target" ]] || { echo 'Dev advanced after confirmation. Request a new offer.' >&2; exit 1; }
    node -e 'if (!/^\d{1,5}\.\d{1,5}\.\d{1,5}-dev$/.test(require("./package.json").version)) process.exit(1)'
else
    node -e 'if (require("./package.json").version !== process.argv[1]) process.exit(1)' "$target"
fi
corepack pnpm install --frozen-lockfile
corepack pnpm run build
BUILD
    chown -R --no-dereference root:root "$candidate"
    chmod -R go-w "$candidate"
fi

install -d -m 0700 "$root/symcon-backups"
if [[ $operation == dev ]]; then
    backup_id=$(python3 -c 'import secrets; print(secrets.token_hex(16))')
    backup=$root/symcon-backups/stable.$backup_id
    mkdir -- "$backup"
else
    backup=$(mktemp -d "$root/symcon-backups/$current.XXXXXXXX")
fi
stopped=true
systemctl stop "$service"
cp -a -- "$data" "$backup/data"
mv -T -- "$root/app" "$backup/app"
if [[ $operation == dev ]]; then
    printf '%s@%s\n' "$current" "$backup_id" >"$stage/stable-restore"
    chmod 0644 "$stage/stable-restore"
    mv -T -- "$stage/stable-restore" "$restore_marker"
elif [[ $operation == restore ]]; then
    mv -T -- "$data" "$data_stage/previous"
    mv -T -- "$data_stage/candidate" "$data"
fi
mv -T -- "$candidate" "$root/app"
started_candidate=true
systemctl start "$service"
systemctl is-active --quiet "$service"
status=updated
printf 'Zigbee2MQTT operation %s from %s to %s succeeded. Backup: %s\n' "$operation" "$current" "$target" "$backup" >&2
