"""Build only the reviewed standalone plugin and the separate recovery kit."""
from pathlib import Path
from zipfile import ZipFile, ZipInfo, ZIP_DEFLATED
import hashlib
import json
import os
import re
import subprocess

ROOT = Path(__file__).resolve().parent
PLUGIN = 'sitebridge-deployment-manager'
PACKAGES = {
    PLUGIN: ('plugin', [PLUGIN + '.php', 'manager.php', 'copy.php', 'replace.php', 'pull.php', 'workspace.php', 'dashboard.php', 'guide.php', 'software.php', 'readme.txt']),
    'sitebridge-recovery-kit': ('recovery', ['README.txt', 'receiver.py',
         'config.example.json', 'staging.yml', 'production.yml']),
}


def read(source):
    if source.is_symlink() or not source.is_file():
        raise ValueError(f'Expected regular file {source}')
    return source.read_bytes().replace(b'\r\n', b'\n')


def build():
    header = read(ROOT / 'plugin' / (PLUGIN + '.php')).decode()
    version = re.search(r'(?m)^ \* Version: (\d+\.\d+\.\d+)$', header)[1]
    manager = read(ROOT / 'plugin/manager.php').decode()
    readme = read(ROOT / 'plugin/readme.txt').decode()
    if (f"const VER = '{version}';" not in manager or
            f'Stable tag: {version}' not in readme.splitlines() or
            f'### {version} ' not in read(ROOT / 'sitebridge.md').decode()):
        raise ValueError('Align the loader, manager, readme and release history')
    if any(marker in manager for marker in ('function queue_job(', 'push_plugin', 'request.job')):
        raise ValueError('The private updater cannot ship in the standalone plugin')
    if os.getenv('GITHUB_REF_TYPE') == 'tag' and os.environ['GITHUB_REF_NAME'] != 'v' + version:
        raise ValueError('Release tag differs from package version')
    out = ROOT / 'dist'
    out.mkdir(exist_ok=True)
    for label, (folder, names) in PACKAGES.items():
        src = ROOT / folder
        if set(p.name for p in src.iterdir() if p.name != '__pycache__') != set(names):
            raise ValueError(f'Review changed file list for {folder} before packaging')
        files = {name: read(src / name) for name in names}
        for name, data in files.items():
            if name.endswith('.php'):
                subprocess.run([os.getenv('PHP_BIN', 'php'), '-n', '-l'], input=data, check=True)
            elif name.endswith('.py'):
                compile(data, name, 'exec')
            elif name.endswith('.json'):
                json.loads(data)
        prefix = PLUGIN if folder == 'plugin' else 'sitebridge-recovery'
        path = out / f'{label}-{version}.zip'
        with ZipFile(path, 'w') as archive:
            for name, data in files.items():
                info = ZipInfo(prefix + '/' + name)
                info.create_system = 3
                info.external_attr = 0o100644 << 16
                archive.writestr(info, data, compress_type=ZIP_DEFLATED)
        with ZipFile(path) as archive:
            if archive.testzip() or len(archive.namelist()) != len(files):
                raise ValueError(f'Archive verification failed for {path}')
        print(hashlib.sha256(path.read_bytes()).hexdigest(), path.name)


if __name__ == '__main__':
    build()
