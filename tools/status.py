"""Read-only SiteBridge pipeline check for a trusted runner."""
import json
import os
import re
from http.client import HTTPSConnection
from urllib.parse import urlsplit


def check(url, key, expected):
    if not re.fullmatch(r'https://[a-z0-9.-]+(?:/[\w-]+)*', url, re.ASCII):
        raise ValueError('Invalid HTTPS home URL')
    if not re.fullmatch('[a-f0-9]{64}', key) or expected not in ('staging', 'production'):
        raise ValueError('Invalid configuration')
    parts = urlsplit(url)
    connection = HTTPSConnection(parts.hostname, timeout=10)
    try:
        connection.request('POST', parts.path + '/wp-json/sitebridge/v1/status',
                           headers={'X-SiteBridge-Status': key})
        reply = connection.getresponse()
        if reply.status != 200:
            return False
        status = json.loads(reply.read(1025))
        return (status.get('environment') == expected
                and re.fullmatch(r'\d+\.\d+\.\d+', status.get('version', '')) is not None
                and all(status.get(name) is False for name in ('attention', 'reserved', 'pending'))
                and isinstance(status.get('rollback'), bool))
    finally:
        connection.close()


if __name__ == '__main__':
    try:
        ready = check(os.environ['SB_URL'], os.environ['SB_STATUS_KEY'], os.environ['SB_ENV'])
    except Exception:
        ready = False
    if not ready:
        raise SystemExit('Check SiteBridge recovery, inbox, environment and status connection.')
    print('SiteBridge reported no pending work or recovery alert.')
