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
    PLUGIN: ('plugin', [PLUGIN + '.php', 'manager.php', 'security.php', 'developer.php', 'automation.php', 'sync.php', 'copy.php', 'backup-format.php', 'backups.php', 'replace.php', 'pull.php', 'workspace.php', 'dashboard.php', 'deployment.php', 'guide.php', 'software.php', 'readme.txt']),
    'sitebridge-recovery-kit': ('recovery', ['README.txt', 'receiver.py', 'recover.php', 'offsite.py',
         'config.example.json', 'staging.yml', 'production.yml']),
}


def read(source):
    if source.is_symlink() or not source.is_file():
        raise ValueError(f'Expected regular file {source}')
    return source.read_bytes().replace(b'\r\n', b'\n')


def directory_files(files):
    """Omit the pull implementation even if a site has an older module on disk."""
    edition = dict(files)
    del edition['pull.php']
    flag = b'const MANUAL_DELIVERY = true;'
    if edition['manager.php'].count(flag) != 1:
        raise ValueError('Check the manual delivery switch')
    edition['manager.php'] = edition['manager.php'].replace(flag, b'const MANUAL_DELIVERY = false;')
    loader = PLUGIN + '.php'
    edition[loader] = edition[loader].replace(b' * Update URI: false\n', b'')
    manual = edition['readme.txt'].decode()
    lines = manual.splitlines()
    for prefix, replacement in (
        ('Restore a trusted encrypted', 'Restore a trusted encrypted backup on an isolated non-production site. Use Standard for content and optional Advanced workflows for external code delivery. This package cannot pull website code from GitHub into WordPress.'),
        ('5. Optionally authorize', '5. Optional. Connect a private GitHub App on each sending site to one private website repository.'),
        ('6. Alternatively, use Advanced', '6. Configure an independent GitHub Actions workflow and external receiver for code deployments. Test rollback before promotion.'),
    ):
        index, = [i for i, line in enumerate(lines) if line.startswith(prefix)]
        lines[index] = replacement
    text = '\n'.join(lines).replace('Read-only production registration requests Contents read. ', '')
    edition['readme.txt'] = (text + '\n').encode()
    return edition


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
        if folder == 'recovery':
            files['backup-format.php'] = read(ROOT / 'plugin/backup-format.php')
        for name, data in files.items():
            if name.endswith('.php'):
                subprocess.run([os.getenv('PHP_BIN', 'php'), '-n', '-l'], input=data, check=True)
            elif name.endswith('.py'):
                compile(data, name, 'exec')
            elif name.endswith('.json'):
                json.loads(data)
        prefix = PLUGIN if folder == 'plugin' else 'sitebridge-recovery'
        variants = {label: files}
        if folder == 'plugin':
            variants[label + '-directory'] = directory_files(files)
        for label, files in variants.items():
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
