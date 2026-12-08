#!/usr/bin/env python3
"""Apply a validated maintenance task to one local Zigbee2MQTT systemd service."""

import fcntl
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import signal
import stat
import subprocess
import sys
import tempfile
import time
import urllib.request

from service_update import REQUEST_ID, ServiceUpdate


ROOT = Path('/etc/symcon-z2m-maintenance')
HEALTH = Path('/var/lib/symcon-z2m-maintenance/health.json')
VERSION = r'[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}'
BUILD_COMMIT = r'[a-f0-9]{7,40}'
TARGETS = {
    'apply': VERSION,
    'apply-dev': r'[a-f0-9]{40}',
    'apply-restore': VERSION + r'@[a-f0-9]{32}',
    'apply-service': r'[a-f0-9]{40}'
}
UPSTREAM = 'https://github.com/Koenkk/zigbee2mqtt.git'
RELEASE = 'https://api.github.com/repos/Koenkk/zigbee2mqtt/releases/latest'
PATH = '/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin'


def command(*args, **options):
    if not options.get('capture_output'):
        options['stdout'] = sys.stderr
    return subprocess.run(args, check=True, text=True, timeout=options.pop('timeout', 120), **options)


def read_json(path):
    return json.loads(path.read_text(encoding='utf-8'))


def sync_directory(path):
    directory = os.open(path, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(directory)
    finally:
        os.close(directory)


def write_json(path, value):
    temporary = path.with_suffix('.tmp')
    with temporary.open('w', encoding='utf-8') as file:
        json.dump(value, file)
        file.flush()
        os.fsync(file.fileno())
    temporary.replace(path)
    sync_directory(path.parent)


def remove_staging(path):
    try:
        shutil.rmtree(path)
    except OSError as error:
        print(f'Could not remove maintenance staging directory {path}: {error}', file=sys.stderr)


def configured_path(value):
    path = Path(value)
    if not path.is_absolute() or path == path.parent or path.resolve() != path:
        raise ValueError('Use absolute, canonical installation and data paths')
    return path


def protected_parent(path):
    for parent in path.parents:
        attributes = parent.stat()
        if attributes.st_uid != 0 or attributes.st_mode & (stat.S_IWGRP | stat.S_IWOTH):
            raise ValueError(f'Host maintenance needs a root-controlled parent directory: {parent}')


def copy_tree(source, destination):
    if not source.is_dir() or source.is_symlink() or destination.exists() or destination.is_symlink():
        raise ValueError('Unexpected source or destination for the Zigbee2MQTT snapshot')
    command('cp', '-a', '--', source, destination)


def package_version(app):
    try:
        package = read_json(app / 'package.json')
        version = package['version']
        if package['name'] == 'zigbee2mqtt' and isinstance(version, str) and re.fullmatch(VERSION + r'(?:-dev)?', version):
            return version
    except (OSError, ValueError, KeyError, TypeError):
        pass
    return ''


def package_commit(app):
    try:
        with (app / 'dist' / '.hash').open(encoding='ascii') as file:
            commit = file.read(42).strip()
        if re.fullmatch(BUILD_COMMIT, commit):
            return commit
    except (OSError, UnicodeError):
        pass
    return ''


def matches_commit(reported, expected):
    return (
        isinstance(reported, str)
        and re.fullmatch(BUILD_COMMIT, reported) is not None
        and re.fullmatch(BUILD_COMMIT, expected) is not None
        and (expected.startswith(reported) or reported.startswith(expected))
    )


class Installation:
    def __init__(self, config):
        self.service = config['service']
        if not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.@-]*\.service', self.service):
            raise ValueError('Configure an explicit Zigbee2MQTT systemd service')
        self.app = configured_path(config['appDirectory'])
        self.data = configured_path(config['dataDirectory'])
        for directory in (self.app, self.data):
            for reserved in (ROOT, HEALTH.parent, Path('/opt/symcon-z2m-maintenance')):
                if directory.is_relative_to(reserved) or reserved.is_relative_to(directory):
                    raise ValueError('Keep the Zigbee2MQTT and maintenance service directories separate')
        self.relative_data = self.data.relative_to(self.app) if self.data.is_relative_to(self.app) else None
        if self.relative_data == Path('.') or self.app.is_relative_to(self.data):
            raise ValueError('The data directory cannot contain the application')
        protected_parent(self.app)
        if self.relative_data is None:
            protected_parent(self.data)
        runtime = configured_path(config.get('nodeBinDirectory', '/usr/bin'))
        if runtime.is_relative_to(self.app) or runtime.is_relative_to(self.data):
            raise ValueError('Keep the Node.js build runtime outside the directories being replaced')
        self.runtime_path = str(runtime) + ':' + PATH
        self.snapshots = self.app.parent / ('.' + self.app.name + '-symcon-maintenance')
        if self.snapshots.exists() or self.snapshots.is_symlink():
            attributes = self.snapshots.lstat()
            if not stat.S_ISDIR(attributes.st_mode) or attributes.st_uid != 0 or attributes.st_mode & 0o022:
                raise ValueError('The maintenance snapshot directory must be controlled by root')
        self.pending = self.snapshots / 'pending.json'
        self.marker = self.snapshots / 'stable.json'
        self.user = self.unit_property('User')
        if self.user in ('', 'root', '0') or not re.fullmatch(r'[a-z_][a-z0-9_-]*', self.user):
            raise ValueError('Zigbee2MQTT must run as an unprivileged user')
        if self.unit_property('WorkingDirectory') != str(self.app):
            raise ValueError('The configured appDirectory differs from the systemd WorkingDirectory')

    def unit_property(self, name):
        return command('systemctl', 'show', '-p', name, '--value', self.service, capture_output=True, timeout=2).stdout.strip()

    def is_active(self):
        return self.unit_property('ActiveState') == 'active'

    def stable_backup(self):
        try:
            target = read_json(self.marker)
            if isinstance(target, str) and re.fullmatch(TARGETS['apply-restore'], target):
                version, identifier = target.split('@')
                saved = self.snapshots / identifier
                saved_data = saved / 'data' if self.relative_data is None else saved / 'app' / self.relative_data
                if package_version(saved / 'app') == version and (saved_data / 'configuration.yaml').is_file():
                    return target
        except (OSError, ValueError):
            pass
        return ''

    def inspect(self):
        return {
            'installed': package_version(self.app),
            'commit': package_commit(self.app),
            'stableBackup': self.stable_backup(),
            'running': self.is_active()
        }

    def start(self, version, commit=''):
        since = time.time_ns() // 1_000_000
        command('systemctl', 'start', self.service)
        deadline = time.monotonic() + 60
        while time.monotonic() < deadline:
            try:
                status = read_json(HEALTH)
                info, state = status['info'], status['state']
                if (info['at'] >= since and info['version'] == version
                        and (not commit or matches_commit(info.get('commit'), commit))
                        and state['at'] >= since and state['value'] == 'online' and self.is_active()):
                    return
            except (OSError, ValueError, KeyError, TypeError):
                pass
            time.sleep(1)
        raise RuntimeError('Zigbee2MQTT did not report the expected build online after startup')

    def stage_upstream(self, job, action, target, current):
        if action == 'apply':
            request = urllib.request.Request(RELEASE, headers={'User-Agent': 'Symcon-Zigbee2MQTT-Maintenance'})
            with urllib.request.urlopen(request, timeout=10) as response:
                release = json.load(response)
            if (release.get('tag_name') != target or release.get('draft') is not False
                    or release.get('prerelease') is not False
                    or tuple(map(int, target.split('.'))) <= tuple(map(int, current.split('.')))):
                raise ValueError('The Stable target is no longer the current upgrade')

        build = job / 'build'
        build.mkdir(mode=0o700)
        shutil.chown(build, user=self.user)
        ref = 'dev' if action == 'apply-dev' else target
        command(
            'timeout', '--kill-after=15s', '18m', 'runuser', '-u', self.user, '--', 'env',
            f'HOME={build}', f'COREPACK_HOME={build / "corepack"}', f'PATH={self.runtime_path}',
            'COREPACK_ENABLE_DOWNLOAD_PROMPT=0', 'bash', '-eu', '-c',
            'git clone --depth 1 --branch "$1" "$2" "$HOME/app"; cd "$HOME/app"; '
            'if [ -n "$3" ]; then test "$(git rev-parse HEAD)" = "$3"; fi; '
            'corepack pnpm install --frozen-lockfile; corepack pnpm run build',
            'symcon-z2m-build', ref, UPSTREAM, target if action == 'apply-dev' else '',
            timeout=1110
        )
        candidate = build / 'app'
        version = package_version(candidate)
        if (action == 'apply' and version != target) or (action == 'apply-dev' and not version.endswith('-dev')):
            raise ValueError('The staged application has an unexpected version')
        return candidate, version

    def rollback(self, job, data_stage, previous):
        command('systemctl', 'stop', self.service)
        if (job / 'app').is_dir():
            if self.app.is_dir():
                self.app.rename(job / 'rejected-app')
            (job / 'app').rename(self.app)
        elif not previous['hadApp'] and self.app.is_dir():
            self.app.rename(job / 'rejected-app')
        if data_stage is not None:
            saved = data_stage / 'previous'
            if not saved.exists() and previous['attemptedStart'] and (job / 'data').is_dir():
                copy_tree(job / 'data', saved)
            if saved.exists():
                if self.data.exists():
                    self.data.rename(data_stage / 'rejected')
                saved.rename(self.data)
            elif not previous['hadData'] and self.data.is_dir():
                self.data.rename(data_stage / 'rejected')
        if previous['running']:
            self.start(previous['version'], previous.get('commit', ''))
        if previous.get('restoreStableMarker', True):
            if previous['stable']:
                write_json(self.marker, previous['stable'])
            else:
                self.marker.unlink(missing_ok=True)

    def recover(self):
        journal = read_json(self.pending)
        job = self.snapshots / journal['job']
        data_stage = self.data.parent / journal['dataStage'] if journal['dataStage'] else None
        self.rollback(job, data_stage, journal)
        self.pending.unlink()
        sync_directory(self.snapshots)
        if data_stage is not None:
            remove_staging(data_stage)
        return 'rolled-back'

    def apply(self, action, target):
        if self.pending.exists():
            try:
                return self.recover()
            except (OSError, ValueError, RuntimeError, subprocess.SubprocessError) as error:
                print(f'Could not recover interrupted maintenance: {error}', file=sys.stderr)
                return 'rollback-failed'

        installed = self.inspect()
        previous = installed['installed']
        stable = re.fullmatch(VERSION, previous) is not None
        dev = re.fullmatch(VERSION + r'-dev', previous) is not None
        if action == 'apply-restore':
            if not installed['stableBackup'] or installed['stableBackup'] != target:
                return 'failed'
        elif not installed['running'] or not (stable or (action == 'apply-dev' and dev)):
            return 'failed'
        if action == 'apply-dev' and dev and matches_commit(installed['commit'], target):
            return 'current'
        save_stable = action == 'apply-dev' and stable

        self.snapshots.mkdir(mode=0o711, exist_ok=True)
        self.snapshots.chmod(0o711)
        job = self.snapshots / secrets.token_hex(16)
        job.mkdir()
        job.chmod(0o711)
        data_stage = None
        try:
            if self.relative_data is None:
                data_stage = Path(tempfile.mkdtemp(prefix='.symcon-z2m-data-', dir=self.data.parent))
            if action == 'apply-restore':
                version, identifier = target.split('@')
                saved = self.snapshots / identifier
                candidate = job / 'candidate'
                copy_tree(saved / 'app', candidate)
                if data_stage is not None:
                    copy_tree(saved / 'data', data_stage / 'candidate')
            else:
                candidate, version = self.stage_upstream(job, action, target, previous)
                (job / 'build').chmod(0o700)
                shutil.chown(job / 'build', user='root')
                if candidate.resolve() != candidate or not candidate.is_dir():
                    raise ValueError('The staged application is not a regular directory')

            job.chmod(0o700)
            journal = {'job': job.name, 'dataStage': data_stage.name if data_stage else '',
                       'version': previous, 'running': installed['running'], 'stable': installed['stableBackup'],
                       'commit': installed['commit'] if dev else '', 'restoreStableMarker': save_stable or action == 'apply-restore',
                       'hadApp': self.app.is_dir(), 'hadData': self.data.is_dir(),
                       'attemptedStart': False}
            write_json(self.pending, journal)
            command('systemctl', 'stop', self.service)
            if data_stage is not None:
                if journal['hadData']:
                    copy_tree(self.data, job / 'data')
                if action == 'apply-restore':
                    if journal['hadData']:
                        self.data.rename(data_stage / 'previous')
                    (data_stage / 'candidate').rename(self.data)
            elif action != 'apply-restore':
                target_data = candidate / self.relative_data
                if target_data.resolve() != target_data:
                    raise ValueError('The new application contains a symlink to its data directory')
                target_data.parent.mkdir(parents=True, exist_ok=True)
                if target_data.is_dir():
                    shutil.rmtree(target_data)
                copy_tree(self.data, target_data)

            if journal['hadApp']:
                self.app.rename(job / 'app')
            candidate.rename(self.app)
            journal['attemptedStart'] = True
            write_json(self.pending, journal)
            self.start(version, target if action == 'apply-dev' else '')

            if save_stable:
                write_json(self.marker, previous + '@' + job.name)
            elif action == 'apply-restore':
                self.marker.unlink(missing_ok=True)
            self.pending.unlink()
            sync_directory(self.snapshots)
            return 'updated'
        except (OSError, ValueError, RuntimeError, subprocess.SubprocessError) as error:
            print(f'Zigbee2MQTT maintenance stopped: {error}', file=sys.stderr)
            if self.pending.exists():
                try:
                    return self.recover()
                except (OSError, ValueError, RuntimeError, subprocess.SubprocessError) as recovery_error:
                    print(f'Rollback failed: {recovery_error}', file=sys.stderr)
                    return 'rollback-failed'
            return 'failed'
        finally:
            if not self.pending.exists():
                if data_stage is not None and data_stage.exists():
                    remove_staging(data_stage)
                if not (job / 'app').exists():
                    remove_staging(job)
                elif (job / 'build').exists():
                    remove_staging(job / 'build')


def main():
    if os.geteuid() != 0:
        raise PermissionError('The maintenance worker requires its systemd socket service')
    os.environ['PATH'] = PATH
    signal.alarm(5)
    request = json.loads(sys.stdin.readline(256))
    signal.alarm(0)
    action, target = request['action'], request['target']
    if not isinstance(action, str) or not isinstance(target, str):
        raise ValueError('Invalid host operation')
    if action == 'inspect-service' and target == '':
        return ServiceUpdate().check()
    if action == 'service-ready' and target == '':
        return {'release': Path(__file__).resolve().parent.name}
    if action == 'inspect' and target == '':
        return Installation(read_json(ROOT / 'config.json')).inspect()
    if action not in TARGETS or not re.fullmatch(TARGETS[action], target):
        raise ValueError('Invalid host operation or target')
    service = ServiceUpdate() if action == 'apply-service' else None
    request_id = request.get('id')
    if service is not None and (not isinstance(request_id, str) or not re.fullmatch(REQUEST_ID, request_id)):
        raise ValueError('Invalid maintenance service request ID')
    host = None if service is not None else Installation(read_json(ROOT / 'config.json'))
    with Path('/run/lock/symcon-z2m-maintenance.lock').open('w', encoding='utf-8') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return {'status': 'busy', 'installed': service.version() if service is not None else package_version(host.app)}
        if service is not None:
            return service.apply(target, request_id)
        status = host.apply(action, target)
    return {'status': status, 'installed': package_version(host.app)}


if __name__ == '__main__':
    try:
        result = main()
    except (OSError, ValueError, KeyError, TypeError, subprocess.SubprocessError) as error:
        print(f'Zigbee2MQTT maintenance worker: {error}', file=sys.stderr)
        result = {'status': 'failed', 'installed': ''}
    try:
        print(json.dumps(result), flush=True)
    except BrokenPipeError:
        # A self-update restarts the listener which opened this socket.
        pass
