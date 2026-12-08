import importlib.util
from pathlib import Path
import sys
import tempfile
import unittest
from unittest import mock


source = Path(__file__).resolve().parents[1] / 'Bridge' / 'HostMaintenance' / 'worker.py'
sys.path.insert(0, str(source.parent))
spec = importlib.util.spec_from_file_location('z2m_worker', source)
worker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(worker)


def write_commit(app, commit):
    build = app / 'dist'
    build.mkdir(exist_ok=True)
    (build / '.hash').write_text(commit[:8], encoding='utf-8')


class FixtureInstallation(worker.Installation):
    def __init__(self, config):
        self.config = config
        self.started = []
        self.running = True
        self.failed_start = ''
        self.failed_commit = ''
        super().__init__(config)

    def unit_property(self, name):
        return {'User': 'zigbee2mqtt', 'WorkingDirectory': self.config['appDirectory'],
                'ActiveState': 'active' if self.running else 'inactive'}[name]

    def stage_upstream(self, job, action, target, current):
        candidate = job / 'build' / 'app'
        candidate.mkdir(parents=True)
        version = '2.15.0-dev' if action == 'apply-dev' else target
        worker.write_json(candidate / 'package.json', {'name': 'zigbee2mqtt', 'version': version})
        if action == 'apply-dev':
            write_commit(candidate, target)
        return candidate, version

    def start(self, version, commit=''):
        self.started.append(version)
        if version == self.failed_start or (self.failed_commit and commit == self.failed_commit):
            (self.data / 'configuration.yaml').write_text('changed by new version', encoding='utf-8')
            raise RuntimeError('No fresh online message')
        self.running = True


class NativeMaintenanceWorkerTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name).resolve()
        self.original_command = worker.command
        for patch in (
            mock.patch.object(worker, 'protected_parent'),
            mock.patch.object(worker.shutil, 'chown'),
            mock.patch.object(worker, 'command', self.run_command)
        ):
            patch.start()
            self.addCleanup(patch.stop)

    def run_command(self, command, *args, **kwargs):
        if command == 'systemctl':
            self.host.running = args[0] == 'start'
            return None
        return self.original_command(command, *args, **kwargs)

    def configure(self, nested, version='2.14.4'):
        app = self.root / 'application'
        data = (app if nested else self.root) / 'data'
        app.mkdir()
        data.mkdir(parents=True)
        worker.write_json(app / 'package.json', {'name': 'zigbee2mqtt', 'version': version})
        (data / 'configuration.yaml').write_text('saved Stable data', encoding='utf-8')
        self.host = FixtureInstallation({
            'service': 'zigbee2mqtt.service', 'appDirectory': str(app), 'dataDirectory': str(data)
        })
        return self.host

    def test_native_dev_switch_and_restore_with_nested_data(self):
        host = self.configure(nested=True)
        self.assertEqual(host.apply('apply-dev', 'a' * 40), 'updated')
        self.assertEqual(host.inspect()['installed'], '2.15.0-dev')
        backup = host.inspect()['stableBackup']
        self.assertRegex(backup, r'^2\.14\.4@[a-f0-9]{32}$')
        config = host.data / 'configuration.yaml'
        config.write_text('changes during Dev', encoding='utf-8')
        self.assertEqual(host.apply('apply-dev', 'b' * 40), 'updated')
        self.assertEqual(host.inspect()['stableBackup'], backup)
        host.failed_commit = 'c' * 40
        self.assertEqual(host.apply('apply-dev', 'c' * 40), 'rolled-back')
        self.assertEqual(host.inspect()['commit'], 'b' * 8)
        self.assertEqual(host.inspect()['stableBackup'], backup)
        self.assertEqual(config.read_text(encoding='utf-8'), 'changes during Dev')
        host.running = False
        self.assertEqual(host.apply('apply-restore', backup), 'updated')
        self.assertEqual(host.inspect(), {'installed': '2.14.4', 'commit': '', 'stableBackup': '', 'running': True})
        self.assertEqual(config.read_text(encoding='utf-8'), 'saved Stable data')
        self.assertTrue(any('changes during Dev' == p.read_text(encoding='utf-8')
                            for p in host.snapshots.glob('*/app/data/configuration.yaml')))

    def test_unhealthy_stable_update_rolls_back_separate_data(self):
        host = self.configure(nested=False)
        host.failed_start = '2.14.5'
        self.assertEqual(host.apply('apply', '2.14.5'), 'rolled-back')
        self.assertEqual(host.started, ['2.14.5', '2.14.4'])
        self.assertEqual(host.inspect()['installed'], '2.14.4')
        self.assertEqual((host.data / 'configuration.yaml').read_text(encoding='utf-8'), 'saved Stable data')
        self.assertFalse(host.pending.exists())

    def test_dev_update_without_stable_backup_restores_previous_dev_and_separate_data(self):
        host = self.configure(nested=False, version='2.15.0-dev')
        config = host.data / 'configuration.yaml'
        config.write_text('local Dev data', encoding='utf-8')

        self.assertEqual(host.apply('apply-dev', 'b' * 40), 'updated')
        self.assertEqual(host.apply('apply-dev', 'b' * 40), 'current')
        host.failed_commit = 'c' * 40
        self.assertEqual(host.apply('apply-dev', 'c' * 40), 'rolled-back')
        self.assertEqual(host.inspect(), {'installed': '2.15.0-dev', 'commit': 'b' * 8, 'stableBackup': '', 'running': True})
        self.assertEqual(config.read_text(encoding='utf-8'), 'local Dev data')
        self.assertFalse(host.marker.exists())
        self.assertFalse(host.pending.exists())

    def test_cannot_restore_an_unknown_snapshot(self):
        host = self.configure(nested=False)
        self.assertEqual(host.apply('apply-restore', '2.14.4@' + 'a' * 32), 'failed')
        self.assertEqual(host.started, [])
        self.assertEqual(host.inspect()['installed'], '2.14.4')

    def test_interrupted_switch_is_recovered_before_another_operation(self):
        host = self.configure(nested=True)
        job = host.snapshots / ('a' * 32)
        job.mkdir(parents=True)
        host.app.rename(job / 'app')
        host.running = False
        worker.write_json(host.pending, {
            'job': job.name, 'dataStage': '', 'version': '2.14.4', 'running': True, 'stable': '',
            'hadApp': True, 'hadData': True, 'attemptedStart': False
        })

        self.assertEqual(host.apply('apply', '2.14.5'), 'rolled-back')
        self.assertEqual(host.inspect()['installed'], '2.14.4')
        self.assertEqual(host.started, ['2.14.4'])
        self.assertFalse(host.pending.exists())

    def test_start_rejects_stale_health_before_accepting_fresh_reports(self):
        host = self.configure(nested=False)
        startup = 1_800_000_000_000
        reports = [
            {'info': {'version': '2.14.4', 'at': startup - 1}, 'state': {'value': 'online', 'at': startup - 1}},
            {'info': {'version': '2.14.4', 'at': startup + 1}, 'state': {'value': 'online', 'at': startup + 1}}
        ]
        with (mock.patch.object(worker.time, 'time_ns', return_value=startup * 1_000_000),
              mock.patch.object(worker.time, 'sleep'),
              mock.patch.object(worker, 'read_json', side_effect=reports) as health):
            worker.Installation.start(host, '2.14.4')
        self.assertEqual(health.call_count, 2)

    def test_dev_start_requires_the_expected_commit_even_when_the_version_matches(self):
        host = self.configure(nested=True, version='2.15.0-dev')
        startup = 1_800_000_000_000
        reports = [
            {'info': {'version': '2.15.0-dev', 'commit': 'a' * 8, 'at': startup + 1}, 'state': {'value': 'online', 'at': startup + 1}},
            {'info': {'version': '2.15.0-dev', 'commit': 'b' * 8, 'at': startup + 2}, 'state': {'value': 'online', 'at': startup + 2}}
        ]
        with (mock.patch.object(worker.time, 'time_ns', return_value=startup * 1_000_000),
              mock.patch.object(worker.time, 'sleep'),
              mock.patch.object(worker, 'read_json', side_effect=reports) as health):
            worker.Installation.start(host, '2.15.0-dev', 'b' * 40)
        self.assertEqual(health.call_count, 2)


if __name__ == '__main__':
    unittest.main()
