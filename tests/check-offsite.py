"""Exercise rclone locally, including a corrupted remote and a linked source."""
import os
from pathlib import Path
import subprocess
import sys
from tempfile import TemporaryDirectory

helper = Path(__file__).resolve().parents[1] / 'recovery' / 'offsite.py'
with TemporaryDirectory() as root:
    base = Path(root)
    env = dict(os.environ, RCLONE_CONFIG=str(base / 'rclone.conf'), RCLONE_CONFIG_FIXTURE_TYPE='local')
    source = base / 'vault'
    point = source / ('a' * 32)
    point.mkdir(parents=True)
    (point / 'index.sbi').write_bytes(os.urandom(128))
    block = 'b' * 64 + '.block'
    (point / block).write_bytes(os.urandom(2048))
    remote = base / 'remote' / point.name

    def transfer(ok):
        run = subprocess.run([sys.executable, '-I', str(helper), '--latest', str(source), 'fixture:remote'],
                             cwd=base, env=env, capture_output=True, timeout=90)
        if (run.returncode == 0) != ok:
            raise RuntimeError(run.stderr.decode(errors='replace') or 'Unexpected transfer outcome')

    transfer(False)
    (point / 'ready').write_text('1\n', encoding='ascii', newline='\n')
    transfer(True)
    transfer(True)
    assert all(p.read_bytes() == (remote / p.name).read_bytes() for p in point.iterdir())
    (remote / block).write_bytes(b'damaged')
    transfer(False)
    assert (remote / block).read_bytes() == b'damaged'
    if os.name != 'nt':
        (point / ('c' * 64 + '.block')).symlink_to(point / block)
        transfer(False)
    print('Verified offsite copy, retry, incomplete point rejection and immutable conflict')
