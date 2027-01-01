"""Offline checks for the GitHub Actions publisher. Never contact the live server."""
import io
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

from deploy import aruba


class Remote:
    def __init__(self):
        self.data = {'VERSION': b'1.0.0\r\n', 'index.php': b'previous'}
        self.activated = []

    def read(self, name):
        return self.data.get(name)

    def storbinary(self, command, source):
        self.data[command.removeprefix('STOR ' + aruba.ROOT + '/')] = source.read()

    def rename(self, old, new):
        name = new.removeprefix(aruba.ROOT + '/')
        self.activated.append(name)
        self.data[name] = self.data.pop(old.removeprefix(aruba.ROOT + '/'))


class TestAruba(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.backup = Path(tmp.name)
        self.ftp = Remote()
        self.files = {
            'VERSION': (b'1.0.0\n', b'1.1.0\n'),
            'index.php': (b'previous', b'current'),
            'assets/theme.js': (None, b'theme')
        }

    def test_release(self):
        version, files = aruba.release()
        self.assertIn('VERSION', files)
        self.assertEqual(version, Path('VERSION').read_text().strip())
        for path in ['config/config.local.php', 'storage/file.php', '../index.php',
                     'deploy/aruba.py', 'sql/schema.sql', 'vendor/test.js', 'assets/../bad.js']:
            self.assertFalse(aruba.allowed(path))

    def test_verified_backup_and_repeat(self):
        aruba.prepare(self.ftp, self.files, self.backup)
        self.assertEqual((self.backup / 'before/VERSION').read_bytes(), b'1.0.0\r\n')
        self.assertEqual(len(self.ftp.data), 2)
        aruba.publish(self.ftp, self.files, self.backup)
        self.assertEqual(self.ftp.activated, ['assets/theme.js', 'index.php', 'VERSION'])
        aruba.prepare(self.ftp, self.files, self.backup)
        self.assertEqual((self.backup / 'plan.json').read_text(), '{}')

    def test_unknown_content_never_archived(self):
        self.ftp.data['index.php'] = b'private data'
        with self.assertRaises(RuntimeError):
            aruba.prepare(self.ftp, self.files, self.backup)
        self.assertFalse((self.backup / 'before/index.php').exists())
        self.assertFalse((self.backup / 'plan.json').exists())

    def test_drift_or_bad_backup_before_upload(self):
        for changed in ['server', 'backup']:
            with self.subTest(changed=changed):
                self.ftp = Remote()
                aruba.prepare(self.ftp, self.files, self.backup)
                if changed == 'server':
                    self.ftp.data['index.php'] = b'other change'
                else:
                    (self.backup / 'before/index.php').write_bytes(b'changed')
                with self.assertRaises(RuntimeError):
                    aruba.publish(self.ftp, self.files, self.backup)
                self.assertEqual(len(self.ftp.data), 2)

    def test_activation_order_for_shared_php_files(self):
        self.ftp.data['lib/account_history_export.php'] = b'old lib'
        self.ftp.data['partials/economic_dashboard.php'] = b'old view'
        self.files.update({
            'lib/history_year.php': (None, b'new dependency'),
            'lib/account_history_export.php': (b'old lib', b'new lib'),
            'partials/economic_dashboard.php': (b'old view', b'new view'),
            'dashboard.php': (None, b'controller'),
        })
        aruba.prepare(self.ftp, self.files, self.backup)
        aruba.publish(self.ftp, self.files, self.backup)
        self.assertEqual(self.ftp.activated, [
            'lib/history_year.php', 'assets/theme.js', 'lib/account_history_export.php',
            'dashboard.php', 'index.php', 'partials/economic_dashboard.php', 'VERSION',
        ])

    def test_corrupted_stage_never_activated(self):
        aruba.prepare(self.ftp, self.files, self.backup)
        store = self.ftp.storbinary
        with patch.object(self.ftp, 'storbinary', lambda cmd, _: store(cmd, io.BytesIO(b'bad'))):
            with self.assertRaises(RuntimeError):
                aruba.publish(self.ftp, self.files, self.backup)
        self.assertFalse(self.ftp.activated)

    def test_requires_exact_version_before_connect(self):
        with patch.dict('os.environ', CONFIRM='PUBBLICA 0.0.0'), patch.object(aruba, 'ArubaFTPS') as ftp:
            with self.assertRaisesRegex(RuntimeError, 'Conferma'):
                aruba.main('publish')
            ftp.assert_not_called()
