import importlib.util
import json
from pathlib import Path
import shutil
import subprocess
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch


BUNDLE = Path(__file__).resolve().parents[1] / 'Bridge' / 'HostMaintenance'
spec = importlib.util.spec_from_file_location('maintenance_setup', BUNDLE / 'setup.py')
setup = importlib.util.module_from_spec(spec)
spec.loader.exec_module(setup)


def container(name, topic, network='mqtt_default'):
    return {
        'Id': name,
        'Config': {
            'Image': 'ghcr.io/koenkk/zigbee2mqtt:latest',
            'WorkingDir': '/app',
            'Labels': {'com.docker.compose.project': name, 'com.docker.compose.service': 'zigbee2mqtt'},
            'Env': [f'ZIGBEE2MQTT_CONFIG_MQTT_BASE_TOPIC={topic}']
        },
        'HostConfig': {'NetworkMode': network},
        'NetworkSettings': {'Networks': {network: {}}}
    }


class MaintenanceSetupTest(unittest.TestCase):
    def test_existing_zigbee2mqtt_parser_resolves_secrets_and_environment(self):
        source = {
            'configuration.yaml': {'mqtt': {'server': 'mqtt://broker:1883', 'password': '!secret.yaml pass', 'user': 'z2m', 'version': 4}},
            'secret.yaml': {'pass': 'test-token'}
        }
        with patch.object(setup, 'yaml', None):
            settings = setup.mqtt_settings(lambda name: self.fail(name), {'ZIGBEE2MQTT_CONFIG_MQTT_VERSION': '5'}, source.__getitem__)
        self.assertEqual('zigbee2mqtt', settings['base_topic'])
        self.assertEqual('test-token', settings['password'])
        self.assertEqual('5', settings['version'])
        with self.assertRaises(ValueError):
            setup.confirm_topic(settings, 'different/zigbee2mqtt')

    def test_detects_the_right_compose_project_and_joins_its_private_broker_network(self):
        first = container('elsewhere', 'zigbee2mqtt')
        target = container('actual', 'home/zigbee', 'actual_private')

        def fake_cli(*command):
            if command[:3] == ('docker', 'compose', 'version'):
                return 'Docker Compose version'
            if command[1] == 'context':
                return 'unix:///run/docker.sock'
            if command[1] == 'info':
                return '[]'
            if command[1] == 'ps':
                return 'elsewhere\nactual'
            if command[1] == 'inspect':
                return json.dumps([first, target])
            if command[1] == 'exec' and command[3] == 'cat':
                return 'mqtt: {}'
            if command[1] == 'exec' and command[3] == 'node':
                return json.dumps({'mqtt': {'server': 'mqtt://mosquitto:1883', 'user': 'z2m', 'password': 'test-token'}})
            self.fail(command)

        with tempfile.TemporaryDirectory() as bundle, tempfile.TemporaryDirectory() as home:
            bundle = Path(bundle)
            (bundle / 'setup-key').write_text('b' * 64 + '\n')
            for name in ('native-update.cjs', 'package.json', 'package-lock.json'):
                (bundle / name).write_bytes((BUNDLE / name).read_bytes())
            with patch.object(setup, 'yaml', None), patch.object(setup, 'BUNDLE', bundle), patch.object(setup, 'run', side_effect=fake_cli), \
                    patch.object(setup, 'confirm') as confirm, patch.object(setup.Path, 'home', return_value=Path(home)), \
                    patch.object(setup.subprocess, 'run') as deploy, patch('builtins.print') as output:
                setup.install_compose('home/zigbee')
            confirm.assert_called_once_with('actual / zigbee2mqtt · home/zigbee')
            directory = deploy.call_args.kwargs['cwd']
            self.assertEqual('maintenance', deploy.call_args.args[0][-1])
            recipe = json.loads((directory / 'compose.json').read_text())
            self.assertEqual({'broker0': {'external': True, 'name': 'actual_private'}}, recipe['networks'])
            self.assertEqual(['./config:/config:ro', './state:/state'], recipe['services']['maintenance']['volumes'])
            self.assertNotIn('ports', recipe['services']['maintenance'])
            config = json.loads((directory / 'config/config.json').read_text())
            self.assertEqual('compose', config['mode'])
            self.assertEqual('home/zigbee', config['baseTopic'])
            self.assertEqual('mqtt://mosquitto:1883', config['mqtt']['server'])
            self.assertEqual('test-token', config['mqtt']['password'])
            self.assertEqual('b' * 64 + '\n', (directory / 'config/key').read_text())
            self.assertIn('Continue in the Symcon Bridge', output.call_args.args[0])
            self.assertNotIn('b' * 64, str(output.call_args_list))
            self.assertNotIn('test-token', str(output.call_args_list))

    def test_native_setup_passes_detected_service_paths_to_the_existing_installer(self):
        with tempfile.TemporaryDirectory() as bundle:
            bundle = Path(bundle)
            (bundle / 'setup-key').write_text('a' * 64 + '\n')
            app = bundle / 'nonstandard-app'
            data = app / 'network-data'
            data.mkdir(parents=True)
            (data / 'configuration.yaml').write_text('mqtt: {}')
            native_config = bundle / 'installed.json'

            def fake_cli(*command):
                if command[0] == 'systemctl':
                    return f'User=zigbee2mqtt\nLoadState=loaded\nWorkingDirectory={app}\nEnvironment=ZIGBEE2MQTT_DATA=network-data'
                if command[0] == 'runuser':
                    self.assertEqual(('-u', 'zigbee2mqtt', '--', 'node'), command[1:5])
                    return json.dumps({'mqtt': {'server': 'mqtt://broker:1883', 'base_topic': 'zigbee2mqtt', 'user': ''}})
                self.fail(command)

            with patch.object(setup, 'yaml', None), patch.object(setup, 'BUNDLE', bundle), patch.object(setup, 'NATIVE_CONFIG', native_config), \
                    patch.object(setup, 'NATIVE_SETUP_LOCK', bundle / 'lock'), \
                    patch.object(setup, 'is_debian_lxc', return_value=False), \
                    patch.object(setup, 'run', side_effect=fake_cli), patch.object(setup.pwd, 'getpwnam', return_value=SimpleNamespace(pw_uid=42)), \
                    patch.object(setup, 'confirm'), patch.object(setup.subprocess, 'run') as install:
                setup.install_native('zigbee2mqtt')
                arguments = install.call_args.args[0]
                self.assertEqual(['bash', str(bundle / 'install.sh')], arguments[:2])
                config = json.loads(Path(arguments[-1]).read_text())
                self.assertEqual('a' * 64 + '\n', Path(arguments[-1]).with_name('key').read_text())
                self.assertEqual(str(app), config['appDirectory'])
                self.assertEqual(str(data), config['dataDirectory'])
                self.assertEqual('zigbee2mqtt.service', config['service'])
                native_config.write_text(json.dumps({**config, 'baseTopic': 'other'}))
                with self.assertRaises(ValueError):
                    setup.install_native('zigbee2mqtt')
                install.assert_called_once()

    def test_community_scripts_lxc_keeps_the_bridge_key_after_a_successful_account_change(self):
        self.community_scripts_setup()

    def test_community_scripts_lxc_restores_the_original_service_and_data_when_startup_fails(self):
        self.community_scripts_setup(failure='startup')

    def test_community_scripts_lxc_restores_the_old_service_when_maintenance_installation_fails(self):
        self.community_scripts_setup(failure='install')

    def community_scripts_setup(self, failure=''):
        with tempfile.TemporaryDirectory() as work:
            work = Path(work)
            bundle = work / 'bundle'
            bundle.mkdir()
            app = work / 'zigbee2mqtt'
            data = app / 'data'
            data.mkdir(parents=True)
            (bundle / 'setup-key').write_text('c' * 64 + '\n')
            (data / 'configuration.yaml').write_text('mqtt: {}')
            database = data / 'database.db'
            database.write_text('original database')
            database.chmod(0o600)
            original_inode = database.stat().st_ino
            drop_in = work / 'zigbee2mqtt.service.d' / '99-symcon-maintenance-user.conf'
            commands = []

            def fake_cli(*command, **kwargs):
                commands.append(command[:2])
                if command[:2] == ('systemctl', 'show'):
                    properties = {'ActiveState': 'active', 'User': setup.LXC_USER, 'Group': setup.LXC_USER}
                    if '--value' in command:
                        return properties[command[3]]
                    return f'User=root\nLoadState=loaded\nWorkingDirectory={app}'
                if command[0] == 'runuser':
                    self.assertEqual('nobody', command[2])
                    self.assertEqual('mqtt: {}', kwargs['input_text'])
                    return json.dumps({'mqtt': {'server': 'mqtt://broker:1883'}})
                if command[0] == 'cp':
                    shutil.copytree(*command[-2:], symlinks=True)
                return ''

            def start(config, directory):
                self.assertEqual('zigbee2mqtt', config['baseTopic'])
                self.assertEqual('mqtt://broker:1883', config['mqtt']['server'])
                self.assertIn(f'User={setup.LXC_USER}', drop_in.read_text())
                self.assertIn('SupplementaryGroups=dialout', drop_in.read_text())
                self.assertNotEqual(original_inode, database.stat().st_ino)
                database.write_text('database after account change')
                if failure == 'startup':
                    raise RuntimeError('No fresh online message')

            original_stat = Path.stat

            def stat(path, **kwargs):
                if path in app.parents:
                    return SimpleNamespace(st_uid=0, st_mode=0o755)
                return original_stat(path, **kwargs)

            with patch.object(setup, 'BUNDLE', bundle), patch.object(setup, 'NATIVE_CONFIG', work / 'installed.json'), \
                    patch.object(setup, 'NATIVE_SETUP_LOCK', work / 'lock'), patch.object(setup, 'LXC_APP', app), \
                    patch.object(setup, 'LXC_DROP_IN', drop_in), patch.object(setup, 'is_debian_lxc', return_value=True), \
                    patch.object(setup, 'yaml', None), patch.object(setup.Path, 'stat', stat), \
                    patch.object(setup, 'account_exists', return_value=False), patch.object(setup, 'run', side_effect=fake_cli), \
                    patch.object(setup, 'start_lxc_zigbee2mqtt', side_effect=start), patch.object(setup, 'prompt', return_value='y'), \
                    patch.object(setup.subprocess, 'run') as install, patch('builtins.print') as output:
                if failure == 'startup':
                    with self.assertRaisesRegex(RuntimeError, 'No fresh online message'):
                        setup.install_native('zigbee2mqtt')
                    self.assertFalse(any(call.args[0][0] == 'bash' for call in install.call_args_list))
                elif failure == 'install':
                    def fail_install(command, **kwargs):
                        if command[0] == 'bash':
                            raise subprocess.CalledProcessError(1, command)

                    install.side_effect = fail_install
                    with self.assertRaises(subprocess.CalledProcessError):
                        setup.install_native('zigbee2mqtt')
                else:
                    setup.install_native('zigbee2mqtt')
                    arguments = install.call_args.args[0]
                    self.assertEqual('bash', arguments[0])
                    self.assertEqual('1', install.call_args.kwargs['env']['SYMCON_Z2M_SETUP_WAIT_READY'])
                    self.assertEqual('c' * 64 + '\n', Path(arguments[-1]).with_name('key').read_text())
                self.assertNotIn('c' * 64, str(output.call_args_list))

            if failure:
                self.assertFalse(drop_in.exists())
                self.assertEqual(original_inode, database.stat().st_ino)
                self.assertEqual(0o600, database.stat().st_mode & 0o777)
                self.assertEqual('original database', database.read_text())
                self.assertIn(('systemctl', 'start'), commands)
                self.assertIn(('userdel', '--'), commands)
            else:
                self.assertTrue(drop_in.exists())
                self.assertEqual('database after account change', database.read_text())
                self.assertNotIn(('userdel', '--'), commands)
            self.assertEqual([], list(work.glob('.symcon-z2m-lxc-*')))


if __name__ == '__main__':
    unittest.main()
