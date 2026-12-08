#!/usr/bin/env bash
set -euo pipefail
umask 077

if ! command -v python3 >/dev/null 2>&1; then
    printf '%s\n' 'Install Python 3 on the Zigbee2MQTT host and rerun this installer.' >&2
    exit 1
fi

mode='__SETUP_MODE__'
if [[ $mode == native && $EUID -ne 0 ]]; then
    exec sudo -- bash "$0"
fi

work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
python3 -B - "$work" <<'PY'
import base64
import json
from pathlib import Path
import sys

directory = Path(sys.argv[1])
payload = json.loads(base64.b64decode('__SETUP_PAYLOAD__', validate=True))
for name in ('setup.py', 'install.sh', 'worker.py', 'service_update.py', 'native-update.cjs', 'package.json', 'package-lock.json', 'setup-key'):
    (directory / name).write_bytes(base64.b64decode(payload[name], validate=True))
PY

python3 -B "$work/setup.py" "$mode" '__SETUP_TOPIC__' '__SETUP_LANGUAGE__'
