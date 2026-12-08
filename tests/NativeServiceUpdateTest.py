import json
from pathlib import Path
import sys
import tempfile
import unittest
from types import SimpleNamespace
from unittest import mock


sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'Bridge' / 'HostMaintenance'))
import service_update as update


COMMIT = 'a' * 40
REQUEST_ID = 'b' * 32


class FixtureService(update.ServiceUpdate):
    def __init__(self, path):
        super().__init__(path / 'program', path / 'jobs', path / 'ready.json')
        self.releases.mkdir(parents=True)
        self.result.parent.mkdir()
        self.restarts = []
        self.fail_new = False
        previous = self.releases / 'bootstrap-test'
        previous.mkdir()
        update.write_json(previous / 'package.json', {'version': '1.0.0'})
        self.select(previous.name)

    def stage(self, directory, commit, manifest):
        update.write_json(directory / 'package.json', {'version': '1.1.0'})

    def restart(self, release):
        self.restarts.append(self.installed_release().name)
        if self.restarts[-1] != release:
            raise AssertionError('The selected release differs from the release being started')
        if self.fail_new and release != 'bootstrap-test':
            raise RuntimeError('No fresh broker connection')


class NativeServiceUpdateTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.service = FixtureService(Path(directory.name))
        update_source = mock.patch.object(update, 'official_package', return_value=(
            COMMIT, {'package.json': update.git_blob(b'{"version": "1.1.0"}')}
        ))
        update_source.start()
        self.addCleanup(update_source.stop)

    def test_records_success_for_delivery_after_restarting_the_listener(self):
        result = self.service.apply(COMMIT, REQUEST_ID)
        self.assertEqual({'id': REQUEST_ID, 'target': COMMIT, 'status': 'updated', 'installed': '1.1.0'}, result)
        self.assertEqual(update.read_json(self.service.result), result)
        self.assertEqual(self.service.result.stat().st_mode & 0o777, 0o644)
        self.assertFalse(self.service.pending.exists())
        self.assertEqual(len(self.service.restarts), 1)
        self.assertTrue((self.service.releases / 'bootstrap-test').is_dir())
        self.assertEqual(self.service.check()['status'], 'current')

    def test_restart_failure_restores_and_reports_the_previous_service(self):
        self.service.fail_new = True
        result = self.service.apply(COMMIT, REQUEST_ID)
        self.assertEqual('rolled-back', result['status'])
        self.assertEqual('1.0.0', self.service.version())
        self.assertEqual(2, len(self.service.restarts))
        self.assertTrue(self.service.restarts[0].startswith('release-'))
        self.assertEqual('bootstrap-test', self.service.restarts[-1])
        self.assertEqual(update.read_json(self.service.result), result)
        self.assertFalse(self.service.pending.exists())

    def test_approval_is_rejected_if_the_official_branch_has_moved(self):
        result = self.service.apply('c' * 40, REQUEST_ID)
        self.assertEqual('failed', result['status'])
        self.assertEqual('bootstrap-test', self.service.installed_release().name)
        self.assertEqual([], self.service.restarts)

    def test_unfinished_update_is_rolled_back_before_the_next_start(self):
        candidate = self.service.releases / 'release-example'
        candidate.mkdir()
        self.service.select(candidate.name)
        update.write_json(self.service.pending, {
            'previous': 'bootstrap-test', 'id': REQUEST_ID, 'target': COMMIT, 'boot': 'old'
        })
        self.service.recover_on_start()
        self.assertEqual('bootstrap-test', self.service.installed_release().name)
        self.assertEqual('rolled-back', update.read_json(self.service.result)['status'])
        self.assertFalse(self.service.pending.exists())

    def test_start_requires_fresh_broker_readiness_from_the_running_service(self):
        ready = [
            {'release': 'bootstrap-test', 'at': 99, 'pid': 42},
            {'release': 'bootstrap-test', 'at': 101, 'pid': 41},
            {'release': 'bootstrap-test', 'at': 102, 'pid': 42}
        ]
        with (mock.patch.object(update.time, 'time_ns', return_value=100_000_000),
              mock.patch.object(update.time, 'sleep'),
              mock.patch.object(update, 'run', return_value=SimpleNamespace(stdout='42')),
              mock.patch.object(update, 'read_json', side_effect=ready) as reports):
            update.ServiceUpdate.restart(self.service, 'bootstrap-test')
        self.assertEqual(3, reports.call_count)

    def test_stage_rejects_files_that_do_not_match_the_trusted_package_manifest(self):
        directory = self.service.releases / 'release-example'
        directory.mkdir()
        with mock.patch.object(update, 'fetch', return_value=b'unexpected file'):
            with self.assertRaisesRegex(ValueError, 'integrity check failed'):
                update.ServiceUpdate.stage(self.service, directory, COMMIT, {'worker.py': update.git_blob(b'expected')})
        self.assertFalse((directory / 'worker.py').exists())


if __name__ == '__main__':
    unittest.main()
