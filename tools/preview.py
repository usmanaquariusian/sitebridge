"""Run a fresh, loopback-only WordPress playground. Requires Docker Compose v2+."""
import argparse
import json
import secrets
import subprocess
import time
from pathlib import Path
from urllib.request import ProxyHandler, build_opener

ROOT = Path(__file__).resolve().parents[1]


def preview(port, minutes, smoke):
    name = 'sbpreview' + secrets.token_hex(8)
    url = f'http://127.0.0.1:{port}'
    password = secrets.token_hex(24)
    env = dict(WORDPRESS_DB_HOST='db', WORDPRESS_DB_NAME='preview',
               WORDPRESS_DB_USER='preview', WORDPRESS_DB_PASSWORD=password,
               WORDPRESS_CONFIG_EXTRA="define('WP_ENVIRONMENT_TYPE','local'); define('WP_HTTP_BLOCK_EXTERNAL',true);")
    mount = ['wp:/var/www/html',
             {'type': 'bind', 'source': str(ROOT / 'plugin'), 'read_only': True,
              'target': '/var/www/html/wp-content/plugins/sitebridge-deployment-manager'}]
    web = dict(image='wordpress:php8.3-apache', environment=env, volumes=mount)
    db = dict(image='mysql:8.4', environment=dict(MYSQL_DATABASE='preview',
              MYSQL_USER='preview', MYSQL_PASSWORD=password, MYSQL_RANDOM_ROOT_PASSWORD='yes'))
    spec = json.dumps({'volumes': {'wp': {}}, 'services': {
        'db': db, 'init': web, 'web': dict(web, ports=[f'127.0.0.1:{port}:80']),
        'cli': dict(image='wordpress:cli-php8.3', user='33:33', volumes=mount, environment=env)
    }})

    def compose(*args, capture=False):
        return subprocess.run(['docker', 'compose', '--project-name', name, '-f', '-', *args],
                              input=spec, text=True, check=True, timeout=240,
                              stdout=subprocess.PIPE if capture else None).stdout

    def wp(*args, capture=False):
        return compose('run', '--rm', '-T', 'cli', 'wp', *args, capture=capture)

    print('Disposable project', name, flush=True)
    admin = secrets.token_hex(16)
    try:
        compose('up', '-d', 'db', 'init')
        compose('exec', '-T', 'init', 'sh', '-ec',
                'for i in $(seq 1 90); do test -s wp-config.php && exit 0; sleep 1; done; exit 1')
        compose('exec', '-T', 'db', 'sh', '-ec',
                'export MYSQL_PWD="$MYSQL_PASSWORD"; for i in $(seq 1 90); do '
                'mysql -h127.0.0.1 -u preview -e "SELECT 1" >/dev/null 2>&1 && exit 0; sleep 1; done; exit 1')
        wp('core', 'install', '--url='+url, '--title=SiteBridge preview', '--admin_user=preview',
           '--admin_email=preview@example.invalid', '--admin_password='+admin, '--skip-email')
        wp('plugin', 'activate', 'sitebridge-deployment-manager')
        status = json.loads(wp('sitebridge', 'status', '--user=preview', capture=True))
        if status['environment'] != 'local' or status['pending']:
            raise RuntimeError('Unexpected preview state')
        compose('stop', 'init')
        compose('up', '-d', 'web')
        client = build_opener(ProxyHandler({}))
        for attempt in range(20):
            try:
                with client.open(url, timeout=4) as page:
                    if b'SiteBridge preview' in page.read(1000000):
                        break
            except OSError:
                pass
            time.sleep(1)
        else:
            raise RuntimeError('Preview failed its homepage check')
        print('Preview verified', status['version'], flush=True)
        if not smoke:
            print(url+'/wp-admin/', 'user preview', 'temporary password', admin, flush=True)
            print('Keep this terminal open. Ctrl+C ends the preview early.', flush=True)
            time.sleep(minutes * 60)
    finally:
        compose('down', '--volumes', '--timeout', '5')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--minutes', type=int, choices=range(1, 121), metavar='1-120', default=30)
    parser.add_argument('--port', type=int, default=18761)
    parser.add_argument('--smoke', action='store_true')
    args = parser.parse_args()
    if not 1024 <= args.port <= 65535:
        parser.error('Choose an available port between 1024 and 65535.')
    try:
        preview(args.port, args.minutes, args.smoke)
    except KeyboardInterrupt:
        print('Preview stopped.')
