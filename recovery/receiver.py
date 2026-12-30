#!/usr/bin/env python3
"""Administrator-installed SiteBridge receiver. Use a restricted unprivileged account."""
import contextlib, hashlib, io, json, os, pathlib, re, secrets, subprocess, sys, tarfile, tempfile, time, urllib.request
from pathlib import Path

LIMIT=32*1024*1024
def require(ok, reason):
    if not ok:raise RuntimeError(reason)

def write(path,data,mode=0o644):
    with tempfile.NamedTemporaryFile(dir=path.parent,delete=False) as f:
        tmp=Path(f.name)
        f.write(data)
        f.flush()
        os.fsync(f.fileno())
    try:
        tmp.chmod(mode)
        tmp.replace(path)
    finally:tmp.unlink(missing_ok=True)

def checksum(data):return hashlib.sha256(data).hexdigest()

def approved(root,paths):
    result={}
    for name in paths:
        require(re.fullmatch(r'wp-content/(?:themes|mu-plugins)/[a-zA-Z0-9_@+./-]+\.(?:php|js|css|json|mjs|html|twig|scss|txt)',name) and '/.' not in name and '//' not in name,'Invalid allowlist')
        p=root/name
        require(p.is_file() and p.resolve()==p and p.stat().st_size<=LIMIT,'Check managed paths and symbolic links')
        result[name]=p
    require(result,'Empty allowlist')
    return result

def unpack(raw,allow):
    require(0<len(raw)<=LIMIT,'Archive too large')
    result={};total=0
    with tarfile.open(fileobj=io.BytesIO(raw),mode='r:') as tar:
        for item in tar:
            if item.isdir():continue
            total+=item.size
            require(item.isfile() and item.name in allow and item.name not in result and 0<=item.size<=LIMIT and total<=LIMIT,'Unexpected release member')
            result[item.name]=tar.extractfile(item).read()
    require(result.keys()==allow.keys(),'Archive and allowlist differ')
    return result

def probe(config):
    url=config['site'].rstrip('/')
    require(url.startswith('https://'),'Use HTTPS')
    for path,needle in config['probes'].items():
        require(path.startswith('/') and not path.startswith('//') and needle,'Configure expected response markers')
        test=url+path+('&' if '?' in path else '?')+'sbd_probe='+secrets.token_hex(12)
        request=urllib.request.Request(test,headers={'Cache-Control':'no-cache'})
        with urllib.request.urlopen(request,timeout=15) as r:
            require(r.status==200 and r.url.startswith(url+'/') and needle.encode() in r.read(4194304),'Unexpected HTTP response')

def health(config):
    require(config['probes'],'Configure at least one health probe')
    for i in range(3):
        try:probe(config);return
        except Exception:
            if i==2:raise
            time.sleep(3)

def restore(paths,state):
    marker=state/'pending.json'
    receipt=json.loads(marker.read_text())
    require(re.fullmatch('[0-9a-f]{32}',receipt['id']),'Bad receipt')
    entries=[]
    for name,pair in receipt['files'].items():
        file=paths[name]
        original=(state/receipt['id']/name).read_bytes()
        require(checksum(original)==pair[0] and checksum(file.read_bytes()) in pair,'Unexpected newer edit. Manual review required')
        entries.append((file,original))
    for file,data in reversed(entries):write(file,data)

def deploy(paths,state,release,check,delay=4):
    marker=state/'pending.json'
    require(not marker.exists(),'Resolve interrupted release first')
    check()
    previous={name:p.read_bytes() for name,p in paths.items() if p.read_bytes()!=release[name]}
    if not previous:return
    rid=secrets.token_hex(16)
    receipt={'id':rid,'files':{}}
    for name,old in previous.items():
        backup=state/rid/name
        backup.parent.mkdir(parents=True,exist_ok=True)
        write(backup,old,0o600)
        receipt['files'][name]=[checksum(old),checksum(release[name])]
    write(marker,json.dumps(receipt).encode(),0o600)
    try:
        for name,old in previous.items():
            require(paths[name].read_bytes()==old,'Concurrent edit')
            write(paths[name],release[name])
        time.sleep(delay)
        check()
        time.sleep(delay)
        check()
    except BaseException:
        restore(paths,state)
        time.sleep(delay)
        check()
        marker.unlink()
        print('Reverted failed release',rid,file=sys.stderr)
        raise
    marker.replace(state/rid/'verified.json')
    print('Verified release',rid)

def main():
    import fcntl
    os.umask(0o077)
    config=json.loads(Path(sys.argv[1]).read_text())
    root=Path(config['root']).resolve(strict=True)
    state=Path(config['state']).resolve(strict=True)
    require(root not in [state,*state.parents] and (root/'wp-load.php').is_file(),'Backups must stay outside WordPress')
    with (state/'lock').open('a') as lock:
        fcntl.flock(lock,fcntl.LOCK_EX)
        paths=approved(root,config['files'])
        if sys.argv[2:] == ['--recover']:
            if (state/'pending.json').exists():
                restore(paths,state)
                time.sleep(4)
                health(config)
                (state/'pending.json').unlink()
            return
        require(len(sys.argv)==2,'Invalid request')
        deploy(paths,state,unpack(sys.stdin.buffer.read(LIMIT+1),paths),lambda:health(config))
if __name__=='__main__':main()
