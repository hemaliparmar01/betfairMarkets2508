import ast
import base64
import contextlib
import io
import os
from pathlib import Path
import tempfile
from types import SimpleNamespace
import unittest
import zipfile

ROOT = Path(__file__).resolve().parents[2]
MIGRATION = 'database/migrations/2026_10_09_130000_add_deleted_at_to_customers_table.php'


class AdminCleanupMigrationTest(unittest.TestCase):
    def setUp(self):
        script = (ROOT / 'main/admin-cleanup-upload.sh').read_text()
        start = script.index('encoded = """') + len('encoded = """')
        end = script.index('"""', start)
        with zipfile.ZipFile(io.BytesIO(base64.b64decode(script[start:end]))) as archive:
            module = ast.parse(archive.read('deploy.py').decode())
            self.payload = archive.read('payload/' + MIGRATION)
        helper = next(node for node in module.body if isinstance(node, ast.FunctionDef) and node.name == 'run_customer_migration')
        self.code = compile(ast.Module(body=[helper], type_ignores=[]), 'deploy.py', 'exec')
        self.root = tempfile.TemporaryDirectory(prefix='bf-admin-upload-test-')
        self.addCleanup(self.root.cleanup)
        self.ownership = {}
        self.created = []
        self.calls = []

    def helper(self, run):
        def temporary_directory(**options):
            self.assertEqual(options['dir'], '/run')
            directory = tempfile.TemporaryDirectory(prefix=options['prefix'], dir=self.root.name)
            self.created.append(Path(directory.name))
            return directory

        namespace = {
            'tempfile': SimpleNamespace(TemporaryDirectory=temporary_directory),
            'os': SimpleNamespace(chown=lambda path, uid, gid: self.ownership.update({Path(path): (uid, gid)}), chmod=os.chmod),
            'pathlib': __import__('pathlib'), 'run': run, 'APP': Path('/production/app'),
        }
        exec(self.code, namespace)
        return namespace['run_customer_migration']

    def inspect_run(self, arguments, cwd):
        self.calls.append(arguments)
        self.assertEqual(arguments[:4], ['runuser', '-u', 'www', '--'])
        self.assertIn('--realpath', arguments)
        self.assertIn('--force', arguments)
        path = Path(next(value.removeprefix('--path=') for value in arguments if value.startswith('--path=')))
        self.assertEqual(path.name, Path(MIGRATION).name)
        self.assertEqual(path.read_bytes(), self.payload)
        self.assertEqual(set(path.parent.iterdir()), {path})
        self.assertEqual(path.parent.stat().st_mode & 0o777, 0o750)
        self.assertEqual(path.stat().st_mode & 0o777, 0o640)
        self.assertEqual(self.ownership[path.parent], (0, 42))
        self.assertEqual(self.ownership[path], (0, 42))
        self.assertEqual(cwd, Path('/production/app'))
        return 'Migration verified.\n'

    def test_only_verified_migration_is_copied_with_www_read_access_and_removed_after_success(self):
        private_stage = Path(self.root.name) / 'private-upload'
        private_stage.mkdir(mode=0o700)
        (private_stage / '.env').write_text('private fixture; never copied')
        helper = self.helper(self.inspect_run)
        with contextlib.redirect_stdout(io.StringIO()):
            helper({MIGRATION: self.payload}, ['runuser', '-u', 'www', '--'], SimpleNamespace(pw_gid=42))
        self.assertEqual(private_stage.stat().st_mode & 0o777, 0o700)
        self.assertEqual(len(self.calls), 1)
        self.assertTrue(all(not path.exists() for path in self.created))

    def test_temporary_read_access_is_cleaned_up_if_migration_fails(self):
        def failing_run(arguments, cwd):
            self.inspect_run(arguments, cwd)
            raise RuntimeError('Migration failed')

        helper = self.helper(failing_run)
        with self.assertRaisesRegex(RuntimeError, 'Migration failed'):
            helper({MIGRATION: self.payload}, ['runuser', '-u', 'www', '--'], SimpleNamespace(pw_gid=42))
        self.assertTrue(all(not path.exists() for path in self.created))

    def test_missing_verified_payload_does_not_invoke_artisan(self):
        helper = self.helper(self.inspect_run)
        with self.assertRaises(KeyError):
            helper({}, ['runuser', '-u', 'www', '--'], SimpleNamespace(pw_gid=42))
        self.assertEqual(self.calls, [])
        self.assertTrue(all(not path.exists() for path in self.created))


if __name__ == '__main__':
    unittest.main()
