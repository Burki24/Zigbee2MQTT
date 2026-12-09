"""Discover one installation and connect the maintenance service to its MQTT broker."""

import base64
from contextlib import contextmanager, nullcontext
import fcntl
from getpass import getpass
from hashlib import sha256
import json
import os
from pathlib import Path, PurePosixPath
import pwd
import re
import select
import shlex
from shutil import copyfile, rmtree
import subprocess
import sys
from tempfile import NamedTemporaryFile, mkdtemp
from urllib.parse import urlsplit

try:
    import yaml
except ImportError:
    yaml = None


BUNDLE = Path(__file__).resolve().parent
NATIVE_CONFIG = Path('/etc/symcon-z2m-maintenance/config.json')
NATIVE_SETUP_LOCK = Path('/run/symcon-z2m-native-setup')
MQTT_FIELDS = ('base_topic', 'server', 'version', 'user', 'password', 'ca', 'cert', 'key', 'server_name')
LXC_APP = Path('/opt/zigbee2mqtt')
LXC_SERVICE = 'zigbee2mqtt.service'
LXC_USER = 'symcon-z2m-zigbee2mqtt'
LXC_DROP_IN = Path('/etc/systemd/system/zigbee2mqtt.service.d/99-symcon-maintenance-user.conf')
READ_Z2M_YAML = """
const {createRequire} = require('node:module');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const [app, file] = process.argv.slice(1);
const yaml = createRequire(join(app, 'package.json'))('js-yaml');
process.stdout.write(JSON.stringify(yaml.load(readFileSync(file === '-' ? 0 : file, 'utf8')) ?? null));
""".strip()
WATCH_Z2M_START = """
const {createRequire} = require('node:module');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {server, topic, version, serverName, ...options} = JSON.parse(readFileSync(0, 'utf8'));
const mqtt = createRequire(join(process.argv[1], 'package.json'))('mqtt');
if (serverName) options.servername = serverName;
const client = mqtt.connect(server, {...options, protocolVersion: version === 5 ? 5 : 4, reconnectPeriod: 0});
client.on('error', () => process.exit(1));
client.on('close', () => process.exit(1));
client.on('connect', () => client.subscribe(topic, (error, granted) => {
    if (error || granted?.length !== 1 || granted[0].qos > 2) process.exit(1);
    process.stdout.write('ready\\n');
}));
client.on('message', (name, payload, packet) => {
    if (name !== topic || packet.retain) return;
    try {
        if (JSON.parse(payload).state === 'online') process.stdout.write('online\\n');
    } catch { /* Wait for a valid Zigbee2MQTT state. */ }
});
""".strip()
LANGUAGE = 'en'


def local(english, german):
    return german if LANGUAGE == 'de' else english


def prompt(label, default=''):
    hint = f' [{default}]' if default else ''
    return input(f'{label}{hint}: ').strip() or default


def run(*command, input_text=None, timeout=30):
    result = subprocess.run(command, input=input_text, capture_output=True, text=True, timeout=timeout, check=False)
    if result.returncode:
        # Docker inspection and systemd output can contain credentials.
        raise ValueError(f'{command[0]}: {local("could not read the installation", "Installation konnte nicht gelesen werden")}.')
    return result.stdout.strip()


def environment(values):
    return dict(item.split('=', 1) for item in values if '=' in item)


def mqtt_settings(read_text, env, parse_z2m_yaml):
    def parse(name):
        return yaml.safe_load(read_text(name)) if yaml else parse_z2m_yaml(name)

    parse_errors = (OSError, ValueError, AttributeError) + ((yaml.YAMLError,) if yaml else ())
    settings = {}
    try:
        config = parse('configuration.yaml')
        settings = (config or {}).get('mqtt') or {}
        if not isinstance(settings, dict):
            settings = {}
        settings.setdefault('base_topic', 'zigbee2mqtt')
        settings.setdefault('user', '')
        for name in MQTT_FIELDS:
            value = settings.get(name)
            if isinstance(value, str) and value.startswith('!'):
                settings.pop(name)
                filename, _, secret = value[1:].partition(' ')
                if re.fullmatch(r'[A-Za-z0-9._-]+\.ya?ml', filename) and secret:
                    try:
                        secrets = parse(filename)
                        if isinstance(secrets, dict) and secret in secrets:
                            settings[name] = secrets[secret]
                    except parse_errors:
                        pass
    except parse_errors:
        settings = {}
    for field in MQTT_FIELDS:
        override = env.get('ZIGBEE2MQTT_CONFIG_MQTT_' + field.upper())
        if override is not None:
            settings[field] = override
    return settings


def confirm_topic(settings, expected):
    topic = settings.get('base_topic') or prompt(local('MQTT base topic on this installation', 'MQTT-Basistopic dieser Installation'))
    if topic != expected:
        raise ValueError(local(f'This installation uses {topic!r}. The Bridge expects {expected!r}.',
                               f'Diese Installation verwendet {topic!r}. Die Bridge erwartet {expected!r}.'))


def private_file(path, content):
    with NamedTemporaryFile(mode='w', encoding='utf-8', dir=path.parent, delete=False) as file:
        temporary = Path(file.name)
        try:
            file.write(content)
            file.close()
            temporary.replace(path)
        finally:
            temporary.unlink(missing_ok=True)


def build_config(settings, expected, read_text, directory):
    confirm_topic(settings, expected)
    server = settings.get('server') or prompt(local('MQTT broker URL, e.g. mqtt://broker:1883', 'MQTT-Broker-Adresse, z. B. mqtt://broker:1883'))
    if not isinstance(server, str):
        raise ValueError(local('The MQTT broker URL must be text.', 'Die MQTT-Broker-Adresse muss als Text angegeben werden.'))
    url = urlsplit(server)
    if url.scheme not in ('mqtt', 'mqtts') or not url.hostname or url.username or url.password or url.path not in ('', '/') or url.query or url.fragment:
        raise ValueError(local('Enter a broker URL without credentials.', 'Bitte eine Broker-Adresse ohne Zugangsdaten eingeben.'))
    version = str(settings.get('version') or '4')
    if version not in ('3', '4', '5'):
        raise ValueError(local('Unsupported MQTT protocol version.', 'Diese MQTT-Protokollversion wird nicht unterstützt.'))
    mqtt = {'server': server, 'version': 5 if version == '5' else 3}
    user = settings.get('user')
    if user is None:
        user = prompt(local('MQTT username (empty if the broker allows anonymous access)', 'MQTT-Benutzer (leer bei anonymem Broker-Zugang)'))
    if user:
        mqtt['username'] = str(user)
        password = settings.get('password')
        mqtt['password'] = str(password) if password is not None else getpass(local('MQTT password: ', 'MQTT-Passwort: '))
    for field in ('ca', 'cert', 'key'):
        if settings.get(field):
            filename = f'mqtt-{field}.pem'
            private_file(directory / filename, read_text(str(settings[field])))
            mqtt[field] = filename
    if settings.get('server_name'):
        mqtt['serverName'] = str(settings['server_name'])
    return {'baseTopic': expected, 'mqtt': mqtt}


def confirm(summary):
    print(summary)
    if prompt(local('Install the maintenance service? [y/N]', 'Wartungsdienst installieren? [j/N]')).lower() not in ('j', 'ja', 'y', 'yes'):
        raise ValueError(local('Setup cancelled.', 'Einrichtung abgebrochen.'))


def pairing_key():
    key = (BUNDLE / 'setup-key').read_text(encoding='ascii').strip()
    if not re.fullmatch(r'[0-9a-f]{64}', key):
        raise ValueError(local('Download a fresh installer from the Bridge.', 'Lade eine neue Installationsdatei aus der Bridge herunter.'))
    return key


def confirm_new_pairing(previous, proposed):
    if previous and previous != proposed:
        print(local('Connecting this Bridge replaces the previous pairing on this host.',
                    'Die Verbindung mit dieser Bridge ersetzt die bisherige Kopplung auf diesem Host.'))
        if prompt(local('Replace the pairing? [y/N]', 'Kopplung ersetzen? [j/N]')).lower() not in ('j', 'ja', 'y', 'yes'):
            raise ValueError(local('Setup cancelled.', 'Einrichtung abgebrochen.'))


def is_debian_lxc():
    try:
        return (os.freedesktop_os_release().get('ID') == 'debian'
                and run('systemd-detect-virt', '--container') == 'lxc')
    except (OSError, ValueError, subprocess.SubprocessError):
        return False


def account_exists(name):
    try:
        pwd.getpwnam(name)
        return True
    except KeyError:
        return False


def unit_property(service, name):
    return run('systemctl', 'show', '-p', name, '--value', '--', service)


def start_lxc_zigbee2mqtt(config, config_directory):
    mqtt = dict(config['mqtt'], topic=config['baseTopic'] + '/bridge/state')
    for field in ('ca', 'cert', 'key'):
        if field in mqtt:
            mqtt[field] = (config_directory / mqtt[field]).read_text(encoding='utf-8')
    account = pwd.getpwnam(LXC_USER)
    with subprocess.Popen(['node', '-e', WATCH_Z2M_START, str(LXC_APP)], user=account.pw_uid, group=account.pw_gid,
                          extra_groups=[], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, bufsize=0) as watcher:
        def wait_for(line, timeout):
            return bool(select.select([watcher.stdout], [], [], timeout)[0]) and watcher.stdout.readline() == line

        try:
            watcher.stdin.write(json.dumps(mqtt).encode('utf-8'))
            watcher.stdin.close()
            if not wait_for(b'ready\n', 15):
                raise RuntimeError(local('Could not subscribe to the Zigbee2MQTT MQTT state.', 'Der Zigbee2MQTT-MQTT-Status konnte nicht abonniert werden.'))
            run('systemctl', 'start', '--', LXC_SERVICE, timeout=90)
            invocation = unit_property(LXC_SERVICE, 'InvocationID')
            if (not invocation or not wait_for(b'online\n', 75) or unit_property(LXC_SERVICE, 'InvocationID') != invocation
                    or unit_property(LXC_SERVICE, 'ActiveState') != 'active'):
                raise RuntimeError(local('Zigbee2MQTT did not report online after the account change.', 'Zigbee2MQTT hat sich nach der Kontoumstellung nicht online gemeldet.'))
        finally:
            watcher.terminate()


@contextmanager
def lxc_service_account(config, config_directory):
    if (LXC_DROP_IN.exists() or LXC_DROP_IN.is_symlink() or account_exists(LXC_USER)
            or unit_property(LXC_SERVICE, 'ActiveState') != 'active'):
        raise ValueError(local('Start the original Zigbee2MQTT service and check for a previous account migration.',
                               'Starte den ursprünglichen Zigbee2MQTT-Dienst und prüfe, ob bereits eine Kontoumstellung vorliegt.'))
    for path in LXC_APP.parents:
        attributes = path.stat()
        if attributes.st_uid != 0 or attributes.st_mode & 0o022:
            raise ValueError(local('The Zigbee2MQTT parent directories must be controlled by root.', 'Die übergeordneten Zigbee2MQTT-Verzeichnisse müssen root gehören und vor fremdem Schreibzugriff geschützt sein.'))

    print(local('Zigbee2MQTT will restart once under its own service account. If setup fails, its original service and data will be restored.',
                'Zigbee2MQTT wird einmal unter einem eigenen Dienstkonto neu gestartet. Schlägt die Einrichtung fehl, werden der bisherige Dienst und die Daten wiederhergestellt.'))
    if prompt(local('Change the service account? [y/N]', 'Dienstkonto umstellen? [j/N]')).lower() not in ('j', 'ja', 'y', 'yes'):
        raise ValueError(local('Setup cancelled.', 'Einrichtung abgebrochen.'))

    backup = Path(mkdtemp(prefix='.symcon-z2m-lxc-', dir=LXC_APP.parent))
    candidate, original = backup / 'candidate', backup / 'original'
    account_created = stop_attempted = drop_in_created = False
    try:
        run('useradd', '--system', '--user-group', '--no-create-home', '--home-dir', str(LXC_APP / 'data'),
            '--shell', '/usr/sbin/nologin', LXC_USER)
        account_created = True
        stop_attempted = True
        run('systemctl', 'stop', '--', LXC_SERVICE, timeout=90)
        run('cp', '-a', '--reflink=auto', '--', str(LXC_APP), str(candidate), timeout=600)
        run('chown', '-hR', '--', f'{LXC_USER}:{LXC_USER}', str(candidate / 'data'), timeout=120)
        LXC_APP.rename(original)
        candidate.rename(LXC_APP)
        LXC_DROP_IN.parent.mkdir(exist_ok=True)
        with LXC_DROP_IN.open('x', encoding='utf-8') as file:
            drop_in_created = True
            file.write(f'[Service]\nUser={LXC_USER}\nGroup={LXC_USER}\nSupplementaryGroups=dialout\n')
        run('systemctl', 'daemon-reload')
        if unit_property(LXC_SERVICE, 'User') != LXC_USER or unit_property(LXC_SERVICE, 'Group') != LXC_USER:
            raise RuntimeError(local('The systemd settings override the new service account.', 'Die systemd-Einstellungen überschreiben das neue Dienstkonto.'))
        print(local('Waiting for Zigbee2MQTT to report online via MQTT.', 'Warte auf die MQTT-Online-Meldung von Zigbee2MQTT.'))
        start_lxc_zigbee2mqtt(config, config_directory)
        yield
    except (OSError, ValueError, RuntimeError, subprocess.SubprocessError, KeyboardInterrupt):
        try:
            if original.exists():
                run('systemctl', 'stop', '--', LXC_SERVICE, timeout=90)
                if LXC_APP.exists():
                    LXC_APP.rename(candidate)
                original.rename(LXC_APP)
            if drop_in_created:
                LXC_DROP_IN.unlink()
                run('systemctl', 'daemon-reload')
            if stop_attempted:
                subprocess.run(['systemctl', 'reset-failed', '--', LXC_SERVICE], capture_output=True, timeout=15, check=False)
                run('systemctl', 'start', '--', LXC_SERVICE, timeout=90)
                if unit_property(LXC_SERVICE, 'ActiveState') != 'active':
                    raise RuntimeError('The restored Zigbee2MQTT service is not active')
                print(local('The original Zigbee2MQTT service was restored.', 'Der bisherige Zigbee2MQTT-Dienst wurde wiederhergestellt.'))
            if account_created:
                run('userdel', '--', LXC_USER)
        except (OSError, ValueError, RuntimeError, subprocess.SubprocessError) as error:
            raise RuntimeError(local(f'Automatic restoration failed. Check the service and the preserved work directory {backup}.',
                                     f'Die automatische Wiederherstellung ist fehlgeschlagen. Prüfe den Dienst und das erhaltene Arbeitsverzeichnis {backup}.')) from error
        rmtree(backup)
        raise
    else:
        rmtree(backup)


def install_native(expected):
    def properties(service):
        return environment(run('systemctl', 'show', '-p', 'LoadState', '-p', 'User', '-p', 'WorkingDirectory', '-p', 'Environment', '-p', 'EnvironmentFiles', '--', service).splitlines())

    service = 'zigbee2mqtt.service'
    unit = properties(service)
    if unit.get('LoadState') != 'loaded':
        service = prompt(local('Name of the Zigbee2MQTT systemd service', 'Name des Zigbee2MQTT-systemd-Dienstes'))
        if not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.@-]*\.service', service):
            raise ValueError(local('Enter the systemd service name ending in .service.', 'Bitte den systemd-Dienstnamen mit .service eingeben.'))
        unit = properties(service)
    if unit.get('LoadState') != 'loaded' or not unit.get('WorkingDirectory'):
        raise ValueError(local('The Zigbee2MQTT service or working directory was not found.', 'Der Zigbee2MQTT-Dienst oder sein Arbeitsverzeichnis wurde nicht gefunden.'))
    user = unit.get('User', '')
    try:
        unprivileged = bool(re.fullmatch(r'[a-z_][a-z0-9_-]*', user)) and pwd.getpwnam(user).pw_uid > 0
    except KeyError:
        unprivileged = False
    app = Path(unit['WorkingDirectory']).resolve()
    env = environment(shlex.split(unit.get('Environment', '')))
    data = Path(env.get('ZIGBEE2MQTT_DATA') or app / 'data')
    if not data.is_absolute():
        data = app / data
    if unit.get('EnvironmentFiles') or not (data / 'configuration.yaml').is_file():
        data = Path(prompt(local('Zigbee2MQTT data directory', 'Zigbee2MQTT-Datenordner'), str(data)))
    data = data.resolve()
    if not (data / 'configuration.yaml').is_file():
        raise ValueError(local('No configuration.yaml in the selected directory.', 'Keine configuration.yaml im gewählten Verzeichnis gefunden.'))
    debian_lxc = is_debian_lxc()
    migrate_lxc = (debian_lxc and user in ('', 'root', '0') and service == LXC_SERVICE and unit['WorkingDirectory'] == str(LXC_APP)
                   and app == LXC_APP and data == LXC_APP / 'data' and not unit.get('EnvironmentFiles'))
    if not unprivileged and not migrate_lxc:
        raise ValueError(local('Zigbee2MQTT must run under an unprivileged service account.', 'Zigbee2MQTT muss unter einem Dienstkonto ohne Root-Rechte laufen.'))
    if NATIVE_CONFIG.is_file():
        existing = json.loads(NATIVE_CONFIG.read_text(encoding='utf-8'))
        if (existing.get('baseTopic'), existing.get('service'), existing.get('appDirectory'), existing.get('dataDirectory')) != (expected, service, str(app), str(data)):
            raise ValueError(local('This host already has a native maintenance service for another installation.', 'Auf diesem Host ist bereits ein nativer Wartungsdienst für eine andere Installation eingerichtet.'))

    def read_text(name):
        return (data / name).read_text(encoding='utf-8')

    def parse_yaml(name):
        if migrate_lxc:
            return json.loads(run('runuser', '-u', 'nobody', '--', 'node', '-e', READ_Z2M_YAML, str(app), '-', input_text=read_text(name)))
        return json.loads(run('runuser', '-u', user, '--', 'node', '-e', READ_Z2M_YAML, str(app), str(data / name)))

    directory = BUNDLE / 'setup-config'
    directory.mkdir()
    config = build_config(mqtt_settings(read_text, env, parse_yaml), expected, read_text, directory)
    config.update(service=service, appDirectory=str(app), dataDirectory=str(data))
    executable = env.get('PATH', os.defpath).split(':')
    for folder in executable + ['/usr/local/bin', '/usr/bin']:
        candidate = Path(folder)
        if candidate.is_absolute() and (candidate / 'node').is_file() and (candidate / 'corepack').is_file():
            config['nodeBinDirectory'] = str(candidate.resolve())
            break
    filename = directory / 'config.json'
    private_file(filename, json.dumps(config))
    private_file(directory / 'key', pairing_key() + '\n')
    confirm(f'{service} · {data} · {expected}')
    install_env = {**os.environ, 'SYMCON_Z2M_SETUP_LANGUAGE': LANGUAGE, 'SYMCON_Z2M_SETUP_WAIT_READY': '1' if debian_lxc else '0'}
    with deployment_lock(NATIVE_SETUP_LOCK):
        with lxc_service_account(config, directory) if migrate_lxc else nullcontext():
            subprocess.run(['bash', str(BUNDLE / 'install.sh'), str(filename)], env=install_env, check=True)


def compose_candidates(expected):
    ids = run('docker', 'ps', '--filter', 'label=com.docker.compose.service', '--quiet').splitlines()
    if not ids:
        return []
    result = []
    for container in json.loads(run('docker', 'inspect', *ids)):
        config = container['Config']
        labels = config.get('Labels') or {}
        project = labels.get('com.docker.compose.project')
        service = labels.get('com.docker.compose.service')
        image = config.get('Image', '')
        if not project or not service:
            continue
        if not re.match(r'^(?:ghcr\.io/|docker\.io/)?koenkk/zigbee2mqtt(?=[:@]|$)', image) and service != 'zigbee2mqtt':
            continue
        env = environment(config.get('Env') or [])
        app = config.get('WorkingDir') or '/app'
        data = PurePosixPath(env.get('ZIGBEE2MQTT_DATA') or '/app/data')
        if not data.is_absolute():
            data = PurePosixPath(app) / data

        def read_text(name, container_id=container['Id'], directory=data):
            return run('docker', 'exec', container_id, 'cat', '--', str(directory / name))

        def parse_yaml(name):
            return json.loads(run('docker', 'exec', container['Id'], 'node', '-e', READ_Z2M_YAML, app, str(data / name)))

        try:
            read_text('configuration.yaml')
        except ValueError:
            continue
        settings = mqtt_settings(read_text, env, parse_yaml)
        if settings.get('base_topic') in (None, '', expected):
            result.append((project, service, container, settings, read_text))
    return result


@contextmanager
def deployment_lock(directory):
    directory.mkdir(parents=True, exist_ok=True)
    with (directory / 'setup.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield


def install_compose(expected):
    run('docker', 'compose', 'version')
    endpoint = os.environ.get('DOCKER_HOST') if not os.environ.get('DOCKER_CONTEXT') else ''
    endpoint = endpoint or run('docker', 'context', 'inspect', '--format', '{{.Endpoints.docker.Host}}')
    if not endpoint.startswith('unix://'):
        raise ValueError(local('Run the installer on the Docker host with its local Docker context.', 'Starte die Installationsdatei auf dem Docker-Host mit seinem lokalen Docker-Kontext.'))
    candidates = compose_candidates(expected)
    if not candidates:
        raise ValueError(local('No running Zigbee2MQTT Compose installation matches the Bridge. Start Zigbee2MQTT and check the base topic.',
                               'Keine laufende Zigbee2MQTT-Compose-Installation passt zur Bridge. Starte Zigbee2MQTT und prüfe das Basistopic.'))
    choice = 1
    if len(candidates) > 1:
        for index, (project, service, *_) in enumerate(candidates, 1):
            print(f'{index}. {project} / {service}')
        choice = int(prompt(local('Installation number', 'Nummer der Installation')))
        if not 1 <= choice <= len(candidates):
            raise ValueError(local('Select a listed installation.', 'Bitte eine Installation aus der Liste auswählen.'))
    project, service, container, settings, read_text = candidates[choice - 1]
    suffix = sha256(json.dumps([project, service, expected]).encode()).hexdigest()[:16]
    name = 'symcon-z2m-maintenance-' + suffix
    directory = Path.home() / '.local/share/symcon-z2m-maintenance' / name
    mount_dir = directory / 'config'
    state_dir = directory / 'state'
    host_network = container['HostConfig']['NetworkMode'] == 'host'
    networks = list(container['NetworkSettings']['Networks'])
    if not host_network and not networks:
        raise ValueError(local('The Compose network could not be determined.', 'Das Compose-Netzwerk konnte nicht ermittelt werden.'))

    # Compose JSON is also valid YAML. Join the existing application networks without publishing ports.
    security = json.loads(run('docker', 'info', '--format', '{{json .SecurityOptions}}')) or []
    container_user = '0:0' if 'name=rootless' in security else f'{os.getuid()}:{os.getgid()}'
    helper = {
        'build': '.', 'restart': 'unless-stopped', 'init': True,
        'user': container_user, 'environment': {'STATE_DIRECTORY': '/state'},
        'read_only': True, 'cap_drop': ['ALL'], 'security_opt': ['no-new-privileges:true'],
        'volumes': ['./config:/config:ro', './state:/state'],
        'command': ['node', 'native-update.cjs', '/config']
    }
    compose = {'services': {'maintenance': helper}}
    if host_network:
        helper['network_mode'] = 'host'
    else:
        compose['networks'] = {f'broker{i}': {'external': True, 'name': net} for i, net in enumerate(networks)}
        helper['networks'] = list(compose['networks'])

    config_dir = BUNDLE / 'setup-config'
    config_dir.mkdir()
    config = build_config(settings, expected, read_text, config_dir)
    config['mode'] = 'compose'
    key = pairing_key()
    confirm(f'{project} / {service} · {expected}')
    with deployment_lock(directory):
        mount_dir.mkdir(exist_ok=True)
        state_dir.mkdir(exist_ok=True)
        key_file = mount_dir / 'key'
        previous = key_file.read_text(encoding='ascii').strip() if key_file.exists() else ''
        confirm_new_pairing(previous, key)
        for certificate in config_dir.iterdir():
            private_file(mount_dir / certificate.name, certificate.read_text(encoding='utf-8'))
        private_file(mount_dir / 'config.json', json.dumps(config))
        for filename in ('native-update.cjs', 'package.json', 'package-lock.json'):
            copyfile(BUNDLE / filename, directory / filename)
        private_file(directory / 'Dockerfile', '\n'.join([
            'FROM node:22-bookworm-slim', 'WORKDIR /app', 'COPY package.json package-lock.json ./',
            'RUN npm ci --omit=dev --ignore-scripts --no-audit --no-fund', 'COPY native-update.cjs ./', ''
        ]))
        private_file(directory / '.dockerignore', '*\n!Dockerfile\n!package.json\n!package-lock.json\n!native-update.cjs\n')
        private_file(directory / 'compose.json', json.dumps(compose))
        if previous != key:
            private_file(key_file, key + '\n')
        try:
            subprocess.run(['docker', 'compose', '--project-name', name, '-f', 'compose.json', 'up', '--build', '--detach', '--force-recreate', 'maintenance'],
                           cwd=directory, check=True)
        except (OSError, subprocess.SubprocessError):
            if previous and previous != key:
                private_file(key_file, previous + '\n')
            raise
        print(local('Installation complete. Continue in the Symcon Bridge to verify the connection.',
                    'Installation abgeschlossen. Fahre in der Symcon-Bridge mit der Verbindungsprüfung fort.'))


def main():
    global LANGUAGE
    os.umask(0o077)
    mode, encoded_topic, LANGUAGE = sys.argv[1:]
    topic = base64.b64decode(encoded_topic, validate=True).decode('utf-8')
    try:
        if mode == 'native':
            install_native(topic)
        elif mode == 'compose':
            install_compose(topic)
        else:
            raise ValueError(local('Unsupported installation type.', 'Unbekannte Installationsart.'))
    except (OSError, subprocess.SubprocessError, RuntimeError, ValueError, EOFError, KeyboardInterrupt) as error:
        print(local('Setup could not be completed.', 'Die Einrichtung konnte nicht abgeschlossen werden.'), str(error), file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
