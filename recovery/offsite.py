"""Copy a completed encrypted restore point to an administrator's rclone remote."""
import argparse
import re
import subprocess
from pathlib import Path


def transfer(point, remote):
    if not re.fullmatch(r'[a-f0-9]{32}', point.name) or point.is_symlink() or not point.is_dir():
        raise ValueError('Choose a restore point directory')
    if not re.fullmatch(r'[a-zA-Z0-9_][a-zA-Z0-9_-]*:[a-zA-Z0-9_-][a-zA-Z0-9_./-]*', remote) or '..' in remote:
        raise ValueError('Use a configured remote and a dedicated prefix such as drive:site-backups')
    names = set()
    for entry in point.iterdir():
        if entry.is_symlink() or not entry.is_file() or not re.fullmatch(r'index\.sbi|ready|[a-f0-9]{64}\.block', entry.name):
            raise ValueError('Unexpected file in restore point')
        names.add(entry.name)
    if not {'index.sbi', 'ready'} <= names or (point / 'ready').read_bytes() != b'1\n':
        raise ValueError('Point is incomplete')
    target = remote.rstrip('/') + '/' + point.name
    # Never sync deletions. Verify bytes even on backends without matching checksums.
    subprocess.run(['rclone', 'copy', str(point.resolve()), target, '--immutable', '--exclude', '/ready'], check=True)
    subprocess.run(['rclone', 'check', str(point.resolve()), target, '--download', '--exclude', '/ready'], check=True)
    subprocess.run(['rclone', 'copyto', str(point.resolve() / 'ready'), target + '/ready', '--immutable'], check=True)
    print('Verified remote backup', point.name)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('point', type=Path)
    parser.add_argument('remote')
    parser.add_argument('--latest', action='store_true', help='Select newest ready point in the given storage root')
    args = parser.parse_args()
    point = args.point
    if args.latest:
        ready = [p for p in point.iterdir() if re.fullmatch(r'[a-f0-9]{32}', p.name)
                 and not p.is_symlink() and (p / 'ready').is_file()]
        if not ready:
            parser.error('No completed restore points')
        point = max(ready, key=lambda p: (p / 'ready').stat().st_mtime_ns)
    transfer(point, args.remote)
