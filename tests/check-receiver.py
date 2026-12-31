"""Exercise the receiver on temporary files without a web server, SSH key or live repository."""
from pathlib import Path
import io
import runpy
import tarfile
import tempfile
import unittest

receiver = runpy.run_path(str(Path(__file__).resolve().parents[1] / 'recovery' / 'receiver.py'))


class ReceiverTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        root = Path(tmp.name).resolve()
        self.state = root / 'state'
        self.state.mkdir()
        self.name = 'wp-content/themes/demo/style.css'
        self.file = root / 'site' / self.name
        self.file.parent.mkdir(parents=True)
        self.file.write_bytes(b'old')
        self.paths = receiver['approved'](root / 'site', [self.name])
        self.pending = self.state / 'pending.json'

    def package(self, *names):
        stream = io.BytesIO()
        with tarfile.open(fileobj=stream, mode='w') as archive:
            for name in names:
                item = tarfile.TarInfo(name)
                item.size = 3
                archive.addfile(item, io.BytesIO(b'new'))
        return receiver['unpack'](stream.getvalue(), self.paths)

    def deploy(self, check):
        receiver['deploy'](self.paths, self.state, self.package(self.name), check, delay=0)

    def test_healthy(self):
        self.deploy(lambda: None)
        self.assertEqual(self.file.read_bytes(), b'new')
        self.assertFalse(self.pending.exists())
        self.assertEqual(len(list(self.state.glob('*/verified.json'))), 1)

    def test_rejected_packages(self):
        for names in [(), (self.name, self.name), ('untracked.txt',)]:
            with self.assertRaises(RuntimeError):
                self.package(*names)
        self.assertEqual(self.file.read_bytes(), b'old')

    def test_automatic_recovery(self):
        def health():
            if self.file.read_bytes() == b'new':
                raise RuntimeError('unhealthy')
        with self.assertRaisesRegex(RuntimeError, 'unhealthy'):
            self.deploy(health)
        self.assertEqual(self.file.read_bytes(), b'old')
        self.assertFalse(self.pending.exists())

    def test_newer_edit_preserved(self):
        def edited():
            if self.file.read_bytes() == b'new':
                self.file.write_bytes(b'other edit')
                raise RuntimeError('unhealthy')
        with self.assertRaisesRegex(RuntimeError, 'newer edit'):
            self.deploy(edited)
        self.assertEqual(self.file.read_bytes(), b'other edit')
        self.assertTrue(self.pending.exists())
        with self.assertRaisesRegex(RuntimeError, 'interrupted release'):
            self.deploy(lambda: None)


if __name__ == '__main__':
    unittest.main()
