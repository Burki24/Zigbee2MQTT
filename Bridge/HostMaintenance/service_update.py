"""Install and activate an approved maintenance service build."""

import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.request


PROGRAM = Path('/opt/symcon-z2m-maintenance')
JOBS = Path('/var/lib/symcon-z2m-service-update')
READY = Path('/var/lib/symcon-z2m-maintenance/service-ready.json')
UNIT = 'symcon-z2m-maintenance.service'
LISTENER_USER = 'symcon-z2m-maintenance'
REPOSITORY = 'Burki24/Zigbee2MQTT'
BRANCH = 'Symcon-9.1_MQTT5'
API = f'https://api.github.com/repos/{REPOSITORY}'
PACKAGE = 'Bridge/HostMaintenance'
BUNDLE_FILES = ('native-update.cjs', 'worker.py', 'service_update.py', 'package.json', 'package-lock.json')
COMMIT = r'[a-f0-9]{40}'
RELEASE = r'(?:bootstrap|release)-[A-Za-z0-9_-]+'
REQUEST_ID = r'[a-f0-9]{32}'


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def fetch(url, limit=1_048_576):
    request = urllib.request.Request(url, headers={'User-Agent': 'Symcon-Zigbee2MQTT-Maintenance'})
    with urllib.request.build_opener(NoRedirect()).open(request, timeout=5) as response:
        content = response.read(limit + 1)
    if len(content) > limit:
        raise ValueError('The maintenance package response exceeded its size limit')
    return content


def git_blob(data):
    header = f'blob {len(data)}\0'.encode('ascii')
    return hashlib.sha1(header + data, usedforsecurity=False).hexdigest()


def official_package():
    branch = json.loads(fetch(f'{API}/branches/{BRANCH}'))
    commit = branch['commit']['sha']
    if branch['name'] != BRANCH or not re.fullmatch(COMMIT, commit):
        raise ValueError('Invalid maintenance branch response')
    entries = json.loads(fetch(f'{API}/contents/{PACKAGE}?ref={commit}'))
    files = {entry['name']: entry['sha'] for entry in entries if entry['type'] == 'file'}
    if not all(re.fullmatch(COMMIT, files.get(name, '')) for name in BUNDLE_FILES):
        raise ValueError('The official maintenance package is incomplete')
    return commit, {name: files[name] for name in BUNDLE_FILES}


def read_json(path):
    return json.loads(path.read_text(encoding='utf-8'))


def write_json(path, value, mode=0o600):
    temporary = path.with_suffix('.tmp')
    with temporary.open('w', encoding='utf-8') as file:
        os.fchmod(file.fileno(), mode)
        json.dump(value, file)
        file.flush()
        os.fsync(file.fileno())
    temporary.replace(path)
    sync_directory(path.parent)


def sync_directory(path):
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def boot_id():
    return Path('/proc/sys/kernel/random/boot_id').read_text(encoding='ascii').strip()


def process_start(pid):
    fields = Path(f'/proc/{pid}/stat').read_text(encoding='ascii').rsplit(')', 1)[1].split()
    return fields[19]


def run(*args, timeout=120, capture=False, cwd=None):
    return subprocess.run(args, check=True, text=True, timeout=timeout, cwd=cwd,
                          stdout=subprocess.PIPE if capture else sys.stderr)


class ServiceUpdate:
    def __init__(self, program=PROGRAM, jobs=JOBS, ready=READY):
        self.program = program
        self.releases = program / 'releases'
        self.current = program / 'current'
        self.pending = jobs / 'pending.json'
        self.result = jobs / 'result.json'
        self.ready = ready

    def release(self, name):
        if not isinstance(name, str) or not re.fullmatch(RELEASE, name):
            raise ValueError('Invalid maintenance release directory')
        release = self.releases / name
        if release.is_symlink() or not release.is_dir():
            raise ValueError('Missing maintenance release directory')
        return release

    def installed_release(self):
        current = self.current.readlink()
        candidate = self.release(current.name)
        if current != Path('releases') / candidate.name:
            raise ValueError('Invalid current maintenance release link')
        return candidate

    def version(self):
        version = read_json(self.installed_release() / 'package.json')['version']
        if not isinstance(version, str) or not re.fullmatch(r'\d{1,5}\.\d{1,5}\.\d{1,5}', version):
            raise ValueError('Invalid maintenance service version')
        return version

    def is_current(self, manifest):
        installed = self.installed_release()
        return all(git_blob((installed / name).read_bytes()) == digest for name, digest in manifest.items())

    def check(self):
        commit, manifest = official_package()
        return {'status': 'current' if self.is_current(manifest) else 'available',
                'installed': self.version(), 'target': commit}

    def stage(self, directory, commit, manifest):
        for name, digest in manifest.items():
            data = fetch(f'https://raw.githubusercontent.com/{REPOSITORY}/{commit}/{PACKAGE}/{name}')
            if git_blob(data) != digest:
                raise ValueError(f'Maintenance package integrity check failed for {name}')
            if name.endswith('.py'):
                compile(data, name, 'exec')
            target = directory / name
            target.write_bytes(data)
            target.chmod(0o644)

        modules = directory / 'node_modules'
        modules.mkdir()
        directory.chmod(0o755)
        shutil.chown(modules, user=LISTENER_USER)
        # npm needs write access to its cache and node_modules only. The worker code stays root-owned.
        with tempfile.TemporaryDirectory(prefix='symcon-z2m-npm-') as cache:
            shutil.chown(cache, user=LISTENER_USER)
            run('runuser', '-u', LISTENER_USER, '--', 'npm', 'ci', '--omit=dev',
                '--ignore-scripts', '--no-audit', '--no-fund', '--cache', cache,
                cwd=directory, timeout=300)

    def select(self, release):
        candidate = self.release(release)
        link = self.program / '.current-next'
        link.unlink(missing_ok=True)
        link.symlink_to(Path('releases') / candidate.name)
        link.replace(self.current)
        sync_directory(self.program)

    def restart(self, release):
        since = time.time_ns() // 1_000_000
        run('systemctl', 'restart', UNIT)
        deadline = time.monotonic() + 45
        while time.monotonic() < deadline:
            try:
                ready = read_json(self.ready)
                if ready['release'] == release and ready['at'] >= since and type(ready['pid']) is int:
                    pid = int(run('systemctl', 'show', '-p', 'MainPID', '--value', UNIT, capture=True, timeout=2).stdout)
                    if pid > 0 and pid == ready['pid']:
                        return
            except (OSError, KeyError, ValueError, TypeError, subprocess.SubprocessError):
                pass
            time.sleep(1)
        raise RuntimeError('The maintenance listener did not reconnect and subscribe after starting')

    def complete(self, job, status):
        result = {'id': job['id'], 'target': job['target'], 'status': status, 'installed': self.version()}
        write_json(self.result, result, mode=0o644)
        return result

    def clear_pending(self):
        self.pending.unlink(missing_ok=True)
        sync_directory(self.pending.parent)

    def recover_on_start(self):
        if not self.pending.exists():
            return
        job = read_json(self.pending)
        try:
            owner_alive = boot_id() == job['boot'] and process_start(job['pid']) == job['processStart']
        except (OSError, IndexError):
            owner_alive = False
        if not owner_alive:
            self.select(job['previous'])
            self.complete(job, 'rolled-back')
            self.clear_pending()

    def apply(self, target, request_id):
        if self.pending.exists():
            return {'status': 'busy', 'installed': self.version()}
        previous = self.installed_release().name
        job = {'id': request_id, 'target': target, 'previous': previous, 'boot': boot_id(),
               'pid': os.getpid(), 'processStart': process_start(os.getpid())}
        candidate = None
        try:
            latest, manifest = official_package()
            if latest != target:
                return self.complete(job, 'failed')
            if self.is_current(manifest):
                return self.complete(job, 'current')
            candidate = Path(tempfile.mkdtemp(prefix=f'release-{target[:12]}-', dir=self.releases))
            self.stage(candidate, target, manifest)
            write_json(self.pending, job)
            self.select(candidate.name)
            self.restart(candidate.name)
            result = self.complete(job, 'updated')
            self.clear_pending()
            return result
        except (OSError, KeyError, TypeError, ValueError, SyntaxError, RuntimeError, subprocess.SubprocessError) as error:
            print(f'Maintenance service update failed: {error}', file=sys.stderr)
            if self.pending.exists():
                try:
                    self.select(previous)
                    self.restart(previous)
                    result = self.complete(job, 'rolled-back')
                    self.clear_pending()
                    return result
                except (OSError, ValueError, RuntimeError, subprocess.SubprocessError) as rollback_error:
                    print(f'Maintenance service rollback failed: {rollback_error}', file=sys.stderr)
                    return self.complete(job, 'rollback-failed')
            return self.complete(job, 'failed')
        finally:
            if candidate is not None and not self.pending.exists() and self.installed_release() != candidate:
                shutil.rmtree(candidate, ignore_errors=True)


if __name__ == '__main__' and sys.argv[1:] == ['recover']:
    ServiceUpdate().recover_on_start()
