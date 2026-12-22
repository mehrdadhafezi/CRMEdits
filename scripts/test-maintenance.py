#!/usr/bin/env python3
"""Disposable, local-only maintenance access, login, callback and RTL UI regression.
Requires cached Docker images and Playwright 1.56.1; never connects to a real site.
"""
import argparse
import hashlib
import shutil
import sys
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import tempfile
import time
import zipfile

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--browser-tooling', required=True, type=Path, help='Existing Playwright 1.56.1 node_modules parent outside checkout')
parser.add_argument('--renamed-login-zip', required=True, type=Path, help='Verified public WPS Hide Login 1.9.23 test dependency')
parser.add_argument('--output', type=Path, help='Sanitized result JSON outside private sandbox')
args = parser.parse_args()
repo = Path(__file__).resolve().parents[1]
tooling = args.browser_tooling.resolve()
renamed=args.renamed_login_zip.resolve()
if hashlib.sha256(renamed.read_bytes()).hexdigest()!='7b1bd2ed0012b564141e91ca7cab95b673a12e15fb1648013b0a231ebdea8009':raise SystemExit('Expected public renamed-login dependency')
if json.loads((tooling/'node_modules/playwright/package.json').read_text())['version'] != '1.56.1':
    raise SystemExit('Cached Playwright 1.56.1 required; no dependency installation performed')
root = Path(tempfile.mkdtemp(prefix='sn-maintenance-local-'));root.chmod(0o700)
tag='sn-maintenance-'+secrets.token_hex(4);label='com.crmedits.maintenance-test'
web=tag+'-web';db=tag+'-db';net=tag+'-net';volume=tag+'-wp'
wpimage='wordpress@sha256:848b03bb7b4b160e3a670454e8e928e309c9aaeb1c2584e917f42ab5197662e2'
dbimage='mysql@sha256:7dcddc01f13bab2f15cde676d44d01f61fc9f99fe7785e86196dfc07d358ae2b'
cliimage='wordpress@sha256:ab5fb76caa861f32c21e1d95a057f52007f4af7130fb16a0f68874dabe0549a4'
browserimage='mcr.microsoft.com/playwright@sha256:f1e7e01021efd65dd1a2c56064be399f3e4de00fd021ac561325f2bfbb2b837a'
print('Private local evidence: '+str(root),flush=True)
def run(name,*cmd,timeout=240):
    p=subprocess.run(cmd,capture_output=True,timeout=timeout)
    (root/(name+'.private.log')).write_bytes(p.stdout+p.stderr)
    if p.returncode:raise RuntimeError(name+' failed; see private local evidence')
    print('PASS '+name,flush=True);return p.stdout

def docker(name,*cmd,**kwargs):return run(name,'docker',*cmd,**kwargs)
def wp(name,*cmd):return docker(name,'exec',web,'php','-d','sendmail_path=/bin/false','/tools/wp-cli.phar',*cmd,'--path=/var/www/html','--allow-root')
try:
    for name,image in [('wordpress',wpimage),('mysql',dbimage),('cli',cliimage),('browser',browserimage)]:docker('cached-'+name,'image','inspect',image)
    (root/'wp-cli.phar').write_bytes(docker('cli-copy','run','--rm','--network','none','--entrypoint','cat',cliimage,'/usr/local/bin/wp'))
    run('standard-package',sys.executable,'-B',str(repo/'scripts/package.py'),'--output',str(root/'dist'))
    archives=list((root/'dist').glob('*.zip'));assert len(archives)==1
    archive=archives[0];manifest=json.loads(archive.with_suffix('.zip.manifest.json').read_text());assert manifest['version']=='2.0.254' and len(manifest['files'])==130
    (root/'candidate.manifest.json').write_text(json.dumps(manifest))
    shutil.copyfile(renamed,root/'renamed-login.zip')
    baseline=subprocess.check_output(['git','archive','--format=zip','--prefix=sales-network-v4/','ff58009432cd7b50341c65268d49a18cd853fd8a','sales-network.php','includes','assets','templates'],cwd=repo)
    (root/'baseline-253.zip').write_bytes(baseline)
    password=secrets.token_hex(24);admin=secrets.token_hex(24);database='sn_maintenance_'+secrets.token_hex(5)+'_test'
    (root/'private-state.json').write_text(json.dumps({'admin_password':admin}))
    (root/'db.env').write_text('MYSQL_RANDOM_ROOT_PASSWORD=1\nMYSQL_DATABASE='+database+'\nMYSQL_USER=synthetic_maintenance\nMYSQL_PASSWORD='+password+'\n')
    extra="define('WP_ENVIRONMENT_TYPE','local');define('SN_MAINTENANCE_TEST_SANDBOX',true);define('DISABLE_WP_CRON',true);define('AUTOMATIC_UPDATER_DISABLED',true);define('WP_HTTP_BLOCK_EXTERNAL',true);define('DISALLOW_FILE_MODS',false);"
    (root/'wp.env').write_text('WORDPRESS_DB_HOST=maintenance-db:3306\nWORDPRESS_DB_NAME='+database+'\nWORDPRESS_DB_USER=synthetic_maintenance\nWORDPRESS_DB_PASSWORD='+password+'\nWORDPRESS_CONFIG_EXTRA='+extra+'\n')
    for name in ['private-state.json','db.env','wp.env']:(root/name).chmod(0o600)
    docker('internal-network','network','create','--internal','--label',label+'='+tag,net)
    docker('fresh-volume','volume','create','--label',label+'='+tag,volume)
    docker('database','run','-d','--name',db,'--label',label+'='+tag,'--network',net,'--network-alias','maintenance-db','--env-file',str(root/'db.env'),'--tmpfs','/var/lib/mysql:rw,size=768m',dbimage)
    docker('wordpress','run','-d','--name',web,'--label',label+'='+tag,'--network',net,'--network-alias','maintenance-web','--dns','127.0.0.1','--env-file',str(root/'wp.env'),
        '--mount',f'type=volume,source={volume},target=/var/www/html',
        '--mount',f'type=bind,source={repo},target=/test-source,readonly',
        '--mount',f'type=bind,source={repo}/tests/maintenance/sandbox.php,target=/var/www/html/wp-content/mu-plugins/maintenance-sandbox.php,readonly',
        '--mount',f'type=bind,source={root}/wp-cli.phar,target=/tools/wp-cli.phar,readonly',
        '--mount',f'type=bind,source={root},target=/evidence',wpimage)
    for attempt in range(60):
        p=subprocess.run(['docker','exec',web,'php','-r','try{if(!is_file("/var/www/html/wp-config.php"))exit(1);$c=new mysqli("maintenance-db",getenv("WORDPRESS_DB_USER"),getenv("WORDPRESS_DB_PASSWORD"),getenv("WORDPRESS_DB_NAME"));exit($c->connect_errno?1:0);}catch(Throwable $e){exit(1);}'],capture_output=True)
        if p.returncode==0:break
        time.sleep(1)
    else:raise RuntimeError('Fresh synthetic database unavailable')
    wp('install','core','install','--url=http://maintenance-web','--title=Synthetic maintenance test','--admin_user=synthetic_admin','--admin_password='+admin,'--admin_email=synthetic-admin@example.invalid','--skip-email')
    wp('install-base','plugin','install','/evidence/baseline-253.zip','--activate')
    wp('baseline','eval-file','/test-source/tests/maintenance/lifecycle.php','baseline')
    wp('pretty-permalinks','rewrite','structure','/%postname%/','--hard')
    wp('login-slug','option','update','whl_page','synthetic-sign-in')
    wp('install-renamed-login','plugin','install','/evidence/renamed-login.zip','--activate')
    wp('baseline-login-fixture','eval-file','/test-source/tests/maintenance/renamed-login-native.php','baseline')
    def renamed_browser(phase):
        (root/'renamed-browser.cjs').write_text("require('/repo/tests/maintenance/renamed-login-browser.cjs')({playwright:'/tooling/node_modules/playwright',evidence:'/evidence',phase:"+json.dumps(phase)+"}).catch(e=>{console.error(e);process.exitCode=1;});")
        docker('renamed-browser-'+phase,'run','--rm','--label',label+'='+tag,'--network',net,'--dns','127.0.0.1',
            '--mount',f'type=bind,source={repo},target=/repo,readonly','--mount',f'type=bind,source={tooling},target=/tooling,readonly',
            '--mount',f'type=bind,source={root},target=/evidence',browserimage,'node','/evidence/renamed-browser.cjs')
    renamed_browser('baseline')
    wp('disable-baseline-mode','option','delete','sn_maintenance_settings')
    wp('disable-renamed-for-original-suite','plugin','deactivate','wps-hide-login')
    wp('upgrade-candidate','plugin','install','/evidence/dist/'+archive.name,'--force')
    wp('warmup','eval','do_action("admin_init");','--user=synthetic_admin')
    unit=docker('unit-access','exec','-e','SN_MAINTENANCE_SOURCE=/var/www/html/wp-content/plugins/sales-network-v4',web,'php','-n','/test-source/tests/maintenance/access.php')
    if b'MAINTENANCE_UNIT_TOTAL 64' not in unit:raise RuntimeError('Incomplete access unit run')
    renamed_unit=docker('unit-renamed-login','exec','-e','SN_MAINTENANCE_SOURCE=/var/www/html/wp-content/plugins/sales-network-v4',web,'php','-n','/test-source/tests/maintenance/renamed-login.php')
    if b'RENAMED_LOGIN_TOTAL 23' not in renamed_unit:raise RuntimeError('Incomplete renamed-login unit run')
    wp('fixture','eval-file','/test-source/tests/maintenance/native.php','setup')
    for phase in ['before-callback','after-callback']:
        (root/'run-browser.cjs').write_text("require('/repo/tests/maintenance/browser.cjs')({playwright:'/tooling/node_modules/playwright',evidence:'/evidence',phase:"+json.dumps(phase)+"}).catch(e=>{console.error(e);process.exitCode=1;});")
        docker('browser-'+phase,'run','--rm','--label',label+'='+tag,'--network',net,'--dns','127.0.0.1',
            '--mount',f'type=bind,source={repo},target=/repo,readonly','--mount',f'type=bind,source={tooling},target=/tooling,readonly',
            '--mount',f'type=bind,source={root},target=/evidence',browserimage,'node','/evidence/run-browser.cjs')
        if phase=='before-callback':wp('unchanged','eval-file','/test-source/tests/maintenance/native.php','unchanged')
    wp('verify','eval-file','/test-source/tests/maintenance/native.php','verify')
    wp('enable-renamed-login','plugin','activate','wps-hide-login')
    wp('candidate-login-fixture','eval-file','/test-source/tests/maintenance/renamed-login-native.php','candidate')
    renamed_browser('candidate')
    wp('verify-renamed-finance','eval-file','/test-source/tests/maintenance/renamed-login-native.php','verify')
    wp('lifecycle-snapshot','eval-file','/test-source/tests/maintenance/lifecycle.php','snapshot')
    wp('rollback-code','plugin','install','/evidence/baseline-253.zip','--force')
    wp('rollback-invariants','eval-file','/test-source/tests/maintenance/lifecycle.php','rollback')
    wp('restore-candidate','plugin','install','/evidence/dist/'+archive.name,'--force')
    wp('restore-invariants','eval-file','/test-source/tests/maintenance/lifecycle.php','restored')
    wp('verify-restored','eval-file','/test-source/tests/maintenance/native.php','verify')
    info=json.loads(docker('isolation','inspect',web,db));assert all(not c['HostConfig']['PortBindings'] for c in info)
    assert any(m['Destination']=='/test-source' and not m['RW'] for m in info[0]['Mounts'])
    network=json.loads(docker('internal-proof','network','inspect',net))[0];assert network['Internal'] is True
    summary=json.loads((root/'native-summary.json').read_text());assert summary['passed'] is True
    phases=[json.loads((root/('browser-'+p+'.json')).read_text()) for p in ['before-callback','after-callback']];assert all(p['passed'] for p in phases)
    summary.update(merge=manifest['commit'],package_sha256=manifest['sha256'],installed_from_candidate_zip=True,upgrade_rollback_verified=True,unit_assertions=64,http_ui_assertions=sum(p['assertions'] for p in phases),network_internal=True,published_ports=False,readonly_source=True,
        environment={'wordpress':'7.1.4','php':'8.3.36','mysql':'8.0.46','playwright':'1.56.1'},
        source_sha256={n:hashlib.sha256((repo/n).read_bytes()).hexdigest() for n in ['sales-network.php','includes/class-sn-maintenance.php','includes/class-sn-plugin.php','includes/class-sn-customer-portal.php']})
    renamed_result=json.loads((root/'renamed-browser.json').read_text());baseline_result=json.loads((root/'renamed-baseline.json').read_text())
    assert renamed_result['passed'] and baseline_result['passed']
    renamed_result.update(merge=manifest['commit'],package_sha256=manifest['sha256'],baseline_reproduced_253_503=True,financial_state_unchanged=True,unit_assertions=23,dependency_version='1.9.23',dependency_sha256=hashlib.sha256(renamed.read_bytes()).hexdigest(),real_gateway_calls=0,real_email_sms_sent=False)
    (root/'renamed-result.json').write_text(json.dumps(renamed_result,indent=2)+'\n')
    (root/'result.json').write_text(json.dumps(summary,indent=2)+'\n')
    if args.output:
        args.output.parent.mkdir(parents=True,exist_ok=True);args.output.write_text(json.dumps(summary,indent=2)+'\n')
        for name in ['maintenance-admin.png','maintenance-mobile.png','renamed-admin.png','renamed-result.json','renamed-baseline.json']:shutil.copyfile(root/name,args.output.parent/name)
    print(json.dumps(summary),flush=True)
finally:
    for name,kind in [(web,'container'),(db,'container'),(volume,'volume'),(net,'network')]:
        prefix=['docker']+([] if kind=='container' else [kind]);p=subprocess.run([*prefix,'inspect',name],capture_output=True)
        if p.returncode:continue
        item=json.loads(p.stdout)[0];labels=item.get('Config',{}).get('Labels',{}) if kind=='container' else item.get('Labels',{})
        if labels.get(label)==tag:subprocess.run(['docker','rm','-f',name] if kind=='container' else ['docker',kind,'rm',name],check=True,stdout=subprocess.DEVNULL)
    print('CLEANED_OWN_SYNTHETIC_RESOURCES',flush=True)
