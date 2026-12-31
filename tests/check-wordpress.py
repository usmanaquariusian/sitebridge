"""Run both built editions on a temporary WordPress 6.5 installation."""
import hashlib
import os
from pathlib import Path
import re
import secrets
import subprocess
import sys
from tempfile import TemporaryDirectory
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('PHP_BIN', 'php')
SLUG = 'sitebridge-deployment-manager'
CORE_HASH = 'b4b5a2795eb8948a7d97f6d152c95502fe5dadb9958f15f142094a3936a4b7c2'


def database(action, name):
    if not re.fullmatch(r'sbt_[a-f0-9]{12}_[ab]', name):
        raise ValueError('Invalid test database')
    sql = {'create': 'CREATE DATABASE %s CHARACTER SET utf8mb4',
           'drop': 'DROP DATABASE %s'}[action] % name
    command = """mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli('127.0.0.1', getenv('SB_TEST_USER'), getenv('SB_TEST_PASSWORD'), '',
                     (int)getenv('SB_TEST_PORT'));
    $db->query($argv[1]);"""
    subprocess.run([PHP, '-r', command, '--', sql], check=True)


def exercise(work, modes, directory):
    base = 'sbt_' + secrets.token_hex(6)
    created = []
    try:
        for suffix in ('_a', '_b'):
            database('create', base + suffix)
            created.append(base + suffix)
        for mode in modes:
            result = subprocess.run(
                [PHP, '-d', 'memory_limit=256M',
                 str(ROOT / 'tests/integration.php'), mode, base, str(work / 'wordpress'), str(work)],
                env=dict(os.environ, TMPDIR=str(work), TEMP=str(work), TMP=str(work)),
                stdout=subprocess.PIPE, timeout=180)
            print(result.stdout.decode(errors='replace'), flush=True)
            result.check_returncode()
            if mode == 'verify' and not directory and os.getenv('SB_CHECK_WORKFLOWS') == '1':
                for stage in ('staging', 'production'):
                    subprocess.run(['ruby', str(ROOT / 'tests/workflow.rb'), str(work / f'generated-{stage}.yml'), stage], check=True)
            if f'Finished {mode}'.encode() not in result.stdout:
                raise RuntimeError(f'Fixture stopped early during {mode}')
            if directory and mode == 'target' and b'Directory edition delivery guards passed' not in result.stdout:
                raise RuntimeError('Wrong edition loaded')
    finally:
        for name in created:
            database('drop', name)


def main(core):
    if not os.getenv('SB_TEST_USER') or not os.getenv('SB_TEST_PORT', '').isdigit():
        raise SystemExit('Set SB_TEST_USER and SB_TEST_PORT for a disposable local database server')
    if hashlib.sha256(core.read_bytes()).hexdigest() != CORE_HASH:
        raise SystemExit('Unexpected WordPress 6.5 archive')
    for flag in ('SB_TEST_SOFTWARE', 'SB_LARGE_TEST', 'SB_MIGRATION_ONLY', 'SB_TEST_VIEWS'):
        os.environ.pop(flag, None)
    header = (ROOT / 'plugin' / (SLUG + '.php')).read_text(encoding='utf8')
    version = re.search(r'(?m)^ \* Version: (\d+\.\d+\.\d+)$', header)[1]
    for suffix in ('', '-directory'):
        with TemporaryDirectory(prefix='sb-test-') as tmp:
            work = Path(tmp).resolve()
            with ZipFile(core) as archive:
                archive.extractall(work)
            with ZipFile(ROOT / 'dist' / f'{SLUG}{suffix}-{version}.zip') as package:
                package.extractall(work)
            (work / SLUG).rename(work / 'plugin')
            with ZipFile(ROOT / 'dist' / f'sitebridge-recovery-kit-{version}.zip') as kit:
                kit.extractall(work)
            for pair in [('restore', 'verify'), ('populated', 'undo')]:
                print(suffix or 'full', *pair, flush=True)
                exercise(work, ('source', 'target', *pair), bool(suffix))


if __name__ == '__main__':
    main(Path(sys.argv[1]))
