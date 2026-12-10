#!/usr/bin/env python3
"""Local-only disposable notification regression. Uses cached images/dependency ZIP."""
import argparse
import hashlib
import json
import re
from pathlib import Path
import secrets
import subprocess
import tempfile
import time
import zipfile

parser=argparse.ArgumentParser(description=__doc__)
parser.add_argument('--woocommerce-zip',required=True,type=Path)
parser.add_argument('--output',type=Path,help='Sanitized result path outside the private sandbox')
args=parser.parse_args()
repo=Path(__file__).resolve().parents[1]
woo=args.woocommerce_zip.resolve()
if hashlib.sha256(woo.read_bytes()).hexdigest()!='3b1bbe109a0ab653863a6c8b4ccbdf75c519fd5ebf51151c54b8ca37b325f242':
    raise SystemExit('Expected public WooCommerce 10.4.3 archive')
root=Path(tempfile.mkdtemp(prefix='sn-mail-local-'));root.chmod(0o700)
tag='sn-mail-'+secrets.token_hex(4);label='com.crmedits.mail-test'
web=tag+'-web';db=tag+'-db';net=tag+'-net';volume=tag+'-wp'
wpimage='wordpress@sha256:848b03bb7b4b160e3a670454e8e928e309c9aaeb1c2584e917f42ab5197662e2'
dbimage='mysql@sha256:7dcddc01f13bab2f15cde676d44d01f61fc9f99fe7785e86196dfc07d358ae2b'
cliimage='wordpress@sha256:ab5fb76caa861f32c21e1d95a057f52007f4af7130fb16a0f68874dabe0549a4'
print('Private local evidence: '+str(root),flush=True)
def run(name,*cmd,timeout=240):
    p=subprocess.run(cmd,capture_output=True,timeout=timeout)
    (root/(name+'.private.log')).write_bytes(p.stdout+p.stderr)
    if p.returncode:raise RuntimeError(name+' failed; see private local evidence')
    print('PASS '+name,flush=True);return p.stdout

def docker(name,*cmd,**kwargs):return run(name,'docker',*cmd,**kwargs)
def wp(name,*cmd):return docker(name,'exec',web,'php','-d','sendmail_path=/bin/false','/tools/wp-cli.phar',*cmd,'--path=/var/www/html','--allow-root')
try:
    for name,image in [('wordpress',wpimage),('mysql',dbimage),('cli',cliimage)]:docker('cached-'+name,'image','inspect',image)
    (root/'wp-cli.phar').write_bytes(docker('cli-copy','run','--rm','--network','none','--entrypoint','cat',cliimage,'/usr/local/bin/wp'))
    password=secrets.token_hex(24);admin=secrets.token_hex(24);database='sn_mail_'+secrets.token_hex(5)+'_test'
    (root/'db.env').write_text('MYSQL_RANDOM_ROOT_PASSWORD=1\nMYSQL_DATABASE='+database+'\nMYSQL_USER=synthetic_mail\nMYSQL_PASSWORD='+password+'\n')
    extra="define('WP_ENVIRONMENT_TYPE','local');define('SN_MAIL_TEST_SANDBOX',true);define('DISABLE_WP_CRON',true);define('AUTOMATIC_UPDATER_DISABLED',true);define('WP_HTTP_BLOCK_EXTERNAL',true);define('DISALLOW_FILE_MODS',true);"
    (root/'wp.env').write_text('WORDPRESS_DB_HOST=mail-db:3306\nWORDPRESS_DB_NAME='+database+'\nWORDPRESS_DB_USER=synthetic_mail\nWORDPRESS_DB_PASSWORD='+password+'\nWORDPRESS_CONFIG_EXTRA='+extra+'\n')
    for name in ['db.env','wp.env']:(root/name).chmod(0o600)
    dependency=root/'dependency';dependency.mkdir()
    with zipfile.ZipFile(woo) as archive:
        for name in archive.namelist():
            if not name.startswith('woocommerce/') or not (dependency/name).resolve().is_relative_to(dependency.resolve()):raise ValueError('Unsafe dependency archive')
        archive.extractall(dependency)
    docker('internal-network','network','create','--internal','--label',label+'='+tag,net)
    docker('fresh-volume','volume','create','--label',label+'='+tag,volume)
    docker('database','run','-d','--name',db,'--label',label+'='+tag,'--network',net,'--network-alias','mail-db','--env-file',str(root/'db.env'),'--tmpfs','/var/lib/mysql:rw,size=768m',dbimage)
    docker('wordpress','run','-d','--name',web,'--label',label+'='+tag,'--network',net,'--network-alias','mail-web','--env-file',str(root/'wp.env'),
        '--mount',f'type=volume,source={volume},target=/var/www/html',
        '--mount',f'type=bind,source={repo},target=/var/www/html/wp-content/plugins/sales-network-v4,readonly',
        '--mount',f'type=bind,source={repo}/tests/mail/sandbox.php,target=/var/www/html/wp-content/mu-plugins/mail-sandbox.php,readonly',
        '--mount',f'type=bind,source={root}/wp-cli.phar,target=/tools/wp-cli.phar,readonly',
        '--mount',f'type=bind,source={root},target=/evidence',wpimage)
    for attempt in range(60):
        p=subprocess.run(['docker','exec',web,'php','-r','try{if(!is_file("/var/www/html/wp-config.php"))exit(1);$c=new mysqli("mail-db",getenv("WORDPRESS_DB_USER"),getenv("WORDPRESS_DB_PASSWORD"),getenv("WORDPRESS_DB_NAME"));exit($c->connect_errno?1:0);}catch(Throwable $e){exit(1);}'],capture_output=True)
        if p.returncode==0:break
        time.sleep(1)
    else:raise RuntimeError('Fresh synthetic database unavailable')
    wp('install','core','install','--url=http://mail-web','--title=Synthetic mail test','--admin_user=synthetic_admin','--admin_password='+admin,'--admin_email=synthetic-admin@example.invalid','--skip-email')
    docker('cached-woocommerce','cp',str(dependency/'woocommerce'),web+':/var/www/html/wp-content/plugins/woocommerce')
    wp('activate-woocommerce','plugin','activate','woocommerce')
    wp('activate-plugin','plugin','activate','sales-network-v4')
    wp('warmup','eval','do_action("admin_init");','--user=synthetic_admin','--skip-plugins=woocommerce')
    unit=docker('phpmailer-unit','exec','-e','SN_MAIL_WP_CORE=/var/www/html',web,'php','-n','/var/www/html/wp-content/plugins/sales-network-v4/tests/mail/placeholder-recipients.php')
    if len(re.findall(rb'^PASS ',unit,re.M))!=27 or b'MAIL_GUARD_TOTAL 27' not in unit.splitlines():raise RuntimeError('Incomplete PHPMailer unit run')
    wp('native-notifications','eval-file','/var/www/html/wp-content/plugins/sales-network-v4/tests/mail/native-placeholder-recipients.php')
    info=json.loads(docker('isolation','inspect',web,db))
    assert all(not c['HostConfig']['PortBindings'] for c in info)
    assert any(m['Destination']=='/var/www/html/wp-content/plugins/sales-network-v4' and not m['RW'] for m in info[0]['Mounts'])
    network=json.loads(docker('internal-proof','network','inspect',net))[0];assert network['Internal'] is True
    summary=json.loads((root/'native-mail-summary.json').read_text());assert summary['passed'] is True and summary['real_mail_sent'] is False
    native_log=(root/'native-notifications.private.log').read_text();count=len(re.findall(r'^PASS ',native_log,re.M))
    assert type(summary.get('assertions')) is int and summary['assertions']==count and count==46
    assert ('MAIL_NATIVE_TOTAL '+str(count)) in native_log.splitlines()
    summary.update(version=summary['plugin'],unit_assertions=27,network_internal=True,published_ports=False,readonly_source=True,source_sha256={n:hashlib.sha256((repo/n).read_bytes()).hexdigest() for n in ['sales-network.php','includes/class-sn-placeholder-email-guard.php']})
    (root/'result.json').write_text(json.dumps(summary,indent=2)+'\n')
    if args.output:
        args.output.parent.mkdir(parents=True,exist_ok=True);args.output.write_text(json.dumps(summary,indent=2)+'\n')
    print(json.dumps(summary),flush=True)
finally:
    for name,kind in [(web,'container'),(db,'container'),(volume,'volume'),(net,'network')]:
        prefix=['docker']+([] if kind=='container' else [kind]);p=subprocess.run([*prefix,'inspect',name],capture_output=True)
        if p.returncode:continue
        item=json.loads(p.stdout)[0];labels=item.get('Config',{}).get('Labels',{}) if kind=='container' else item.get('Labels',{})
        if labels.get(label)==tag:subprocess.run(['docker','rm','-f',name] if kind=='container' else ['docker',kind,'rm',name],check=True,stdout=subprocess.DEVNULL)
    print('CLEANED_OWN_SYNTHETIC_RESOURCES',flush=True)
