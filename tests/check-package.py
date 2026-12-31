"""Fail release checks on common private data patterns without logging the values."""
from pathlib import Path
import re
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[1]
PATTERNS = {
    'email address': rb'[\w.+-]+@[\w.-]+\.[a-z]{2,}',
    'private key': rb'-----BEGIN (?:[A-Z0-9]+ )*PRIVATE KEY-----',
    'access token': rb'\b(?:gh[pousr]_|github_pat_|xox[baprs]-|sk_live_)[\w-]{16,}|\bAKIA[A-Z0-9]{16}',
    'local profile': rb'(?:[a-z]:[\\/]+users[\\/]+|/Users/|/home/)[a-z0-9._-]+[\\/]',
    'credentials in URL': rb'https?://[^/\s:@]+:[^/\s@]+@',
    'IPv4 address': rb'(?<![\w.])(?!127\.0\.0\.1\b)(?:\d{1,3}\.){3}\d{1,3}(?![\w.])',
}


def findings(data):
    return [label for label, pattern in PATTERNS.items() if re.search(pattern, data, re.I)]


if __name__ == '__main__':
    header = (ROOT / 'plugin/sitebridge-deployment-manager.php').read_text(encoding='utf8')
    version = re.search(r'(?m)^ \* Version: (\d+\.\d+\.\d+)$', header)[1]
    for suffix in ('', '-directory'):
        path = ROOT / 'dist' / f'sitebridge-deployment-manager{suffix}-{version}.zip'
        with ZipFile(path) as archive:
            module = 'sitebridge-deployment-manager/pull.php'
            if (module in archive.namelist()) != (suffix == ''):
                raise SystemExit('Unexpected manual delivery module')
            for item in archive.infolist():
                issues = findings(archive.read(item))
                if issues:
                    raise SystemExit(f'{item.filename} needs private review for {", ".join(issues)}')
        print('Plugin ZIP passed private data pattern checks')
