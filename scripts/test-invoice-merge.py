from pathlib import Path
import subprocess,secrets,json,time,hashlib,zipfile,urllib.request,shutil,sys,os,re,tempfile
repo=Path(__file__).resolve().parents[1]
parent=Path(tempfile.mkdtemp(prefix='sn-merge-ci-'))
os.umask(0o077)
out=repo/'test-results/hr/invoice-merge';out.mkdir(parents=True,exist_ok=True)
subprocess.run([sys.executable,'-B',str(repo/'scripts/package.py'),'--output',str(parent/'dist')],cwd=repo,check=True)
archives=list((parent/'dist').glob('*.zip'));assert len(archives)==1
installation=parent/'installation';installation.mkdir()
with zipfile.ZipFile(archives[0]) as z:
 for n in z.namelist():
  target=installation/n;assert target.resolve().is_relative_to(installation.resolve())
  target.parent.mkdir(parents=True,exist_ok=True);target.write_bytes(z.read(n))
plugin=installation/'sales-network-v4'
# Runtime source is public code; Apache must be able to read a private host install.
# Credentials, sessions and logs remain under the separate mode-700 evidence root.
def readable_source(path):
 path.chmod(0o755)
 for member in path.rglob('*'):member.chmod(0o755 if member.is_dir() else 0o644)
readable_source(plugin)
tag='sn-case-'+secrets.token_hex(4);root=parent/tag;root.mkdir();(root/'mu').mkdir();out.mkdir(exist_ok=True)
label='com.crmedits.invoice-merge';net=tag+'-net';web=tag+'-web';db=tag+'-db';volume=tag+'-wp'
wpimage='wordpress@sha256:848b03bb7b4b160e3a670454e8e928e309c9aaeb1c2584e917f42ab5197662e2'
dbimage='mysql@sha256:7dcddc01f13bab2f15cde676d44d01f61fc9f99fe7785e86196dfc07d358ae2b'
cliimage='wordpress@sha256:ab5fb76caa861f32c21e1d95a057f52007f4af7130fb16a0f68874dabe0549a4'
browser='mcr.microsoft.com/playwright@sha256:f1e7e01021efd65dd1a2c56064be399f3e4de00fd021ac561325f2bfbb2b837a'
def run(label_,args,timeout=240):
 p=subprocess.run(args,stdout=subprocess.PIPE,stderr=subprocess.STDOUT,timeout=timeout)
 (root/(label_+'.private.log')).write_bytes(p.stdout)
 if p.returncode:raise RuntimeError(label_+' failed; private diagnostics retained in '+str(root))
 print('PASS '+label_,flush=True);return p.stdout
def docker(label_,*args,**kw):return run(label_,['docker',*args],**kw)
def wp(label_,*args):return docker(label_,'exec','-e','SN_INVOICE_MERGE_LOCAL=YES','-e','SN_INVOICE_EXPORT_ORACLE=/evidence/report-251-oracle.php',web,'php','/tools/wp-cli.phar',*args,'--path=/var/www/html','--allow-root')
try:
 for name,image in [('wordpress',wpimage),('mysql',dbimage),('cli',cliimage),('browser',browser)]:
  found=subprocess.run(['docker','image','inspect',image],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
  if found.returncode:docker('pull-'+name,'pull',image,timeout=600)
  docker('image-'+name,'image','inspect',image)
 (root/'report-251-oracle.php').write_bytes(subprocess.check_output(['git','show','9a2cb256c00bd764ebc8edf865c1f511dca5376f:includes/reports/class-sn-invoice-financial-report.php'],cwd=repo))
 (root/'wp-cli.phar').write_bytes(docker('cli-copy','run','--rm','--network','none','--entrypoint','cat',cliimage,'/usr/local/bin/wp'))
 password=secrets.token_hex(24);adminpassword=secrets.token_hex(24);database='sn_case_'+secrets.token_hex(5)+'_test'
 (root/'db.env').write_text('MYSQL_RANDOM_ROOT_PASSWORD=1\nMYSQL_DATABASE='+database+'\nMYSQL_USER=synthetic_case\nMYSQL_PASSWORD='+password+'\n')
 extra="define('WP_ENVIRONMENT_TYPE','local');define('SN_MERGE_TEST_SANDBOX',true);define('SN_INVOICE_MERGE_OPERATOR_ENABLED',true);define('DISABLE_WP_CRON',true);define('AUTOMATIC_UPDATER_DISABLED',true);define('WP_HTTP_BLOCK_EXTERNAL',true);define('DISALLOW_FILE_MODS',true);"
 (root/'wp.env').write_text('WORDPRESS_DB_HOST=case-db:3306\nWORDPRESS_DB_NAME='+database+'\nWORDPRESS_DB_USER=synthetic_case\nWORDPRESS_DB_PASSWORD='+password+'\nWORDPRESS_CONFIG_EXTRA='+extra+'\n')
 (root/'mu/sandbox.php').write_text("<?php\nif(!defined('SN_MERGE_TEST_SANDBOX')||!SN_MERGE_TEST_SANDBOX||WP_ENVIRONMENT_TYPE!=='local'||!preg_match('/^sn_case_[a-f0-9]+_test$/D',DB_NAME))throw new RuntimeException('Wrong synthetic target');\nadd_filter('pre_http_request',static fn()=>new WP_Error('blocked','Synthetic external network blocked'),1);add_filter('pre_wp_mail',static fn()=>false);\n")
 readable_source(root/'mu')
 docker('internal-network','network','create','--internal','--label',label+'='+tag,net)
 docker('fresh-volume','volume','create','--label',label+'='+tag,volume)
 docker('database','run','-d','--name',db,'--label',label+'='+tag,'--network',net,'--network-alias','case-db','--env-file',str(root/'db.env'),'--tmpfs','/var/lib/mysql:rw,size=768m',dbimage)
 docker('wordpress','run','-d','--name',web,'--label',label+'='+tag,'--network',net,'--network-alias','case-web','--env-file',str(root/'wp.env'),'--mount',f'type=volume,source={volume},target=/var/www/html','--mount',f'type=bind,source={plugin},target=/var/www/html/wp-content/plugins/sales-network-v4,readonly','--mount',f'type=bind,source={repo},target=/test-source,readonly','--mount',f'type=bind,source={root}/mu,target=/var/www/html/wp-content/mu-plugins,readonly','--mount',f'type=bind,source={root}/wp-cli.phar,target=/tools/wp-cli.phar,readonly','--mount',f'type=bind,source={root},target=/evidence',wpimage)
 ready=False
 for _ in range(60):
  p=subprocess.run(['docker','exec',web,'php','-r','try{if(!is_file("/var/www/html/wp-config.php"))exit(1);$db=new mysqli("case-db",getenv("WORDPRESS_DB_USER"),getenv("WORDPRESS_DB_PASSWORD"),getenv("WORDPRESS_DB_NAME"),3306);exit($db->connect_errno?1:0);}catch(Throwable $e){exit(1);}'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
  if p.returncode==0:ready=True;break
  time.sleep(1)
 assert ready
 wp('install','core','install','--url=http://case-web','--title=Synthetic stage cases','--admin_user=synthetic_admin','--admin_password='+adminpassword,'--admin_email=synthetic@example.invalid','--skip-email')
 wp('timezone','option','update','timezone_string','Asia/Tehran')
 woo=parent/'woocommerce.10.4.3.zip'
 if not woo.exists():run('dependency-download',[shutil.which('curl') or 'curl.exe','--fail','--location','--silent','--show-error','--retry','3','https://downloads.wordpress.org/plugin/woocommerce.10.4.3.zip','--output',str(woo)])
 assert hashlib.sha256(woo.read_bytes()).hexdigest()=='3b1bbe109a0ab653863a6c8b4ccbdf75c519fd5ebf51151c54b8ca37b325f242'
 target=root/'dependencies';target.mkdir()
 with zipfile.ZipFile(woo)as z:
  for n in z.namelist():assert n.startswith('woocommerce/')and(target/n).resolve().is_relative_to(target.resolve())
  z.extractall(target)
 readable_source(target/'woocommerce')
 docker('woocommerce-copy','cp',str(target/'woocommerce'),web+':/var/www/html/wp-content/plugins/woocommerce')
 wp('activate','plugin','activate','woocommerce','sales-network-v4')
 wp('warmup','eval','do_action("admin_init");','--skip-plugins=woocommerce','--user=synthetic_admin')
 setup="<?php\n$a=wp_insert_user(['user_login'=>'synthetic_seller','user_pass'=>wp_generate_password(32,false),'role'=>'sn_seller']);if(is_wp_error($a))throw new RuntimeException('Synthetic actor failed');file_put_contents('/evidence/hr239-fixture.json',wp_json_encode(['users'=>['seller_a'=>['id'=>(int)$a]]]));chmod('/evidence/hr239-fixture.json',0600);\n"
 (root/'setup.php').write_text(setup)
 wp('synthetic-actor','eval-file','/evidence/setup.php')
 wp('admin-native','eval-file','/test-source/tests/invoice-merge/native.php')
 assert not re.search(rb'WordPress database error|PHP Warning|PHP Notice|PHP Deprecated',(root/'admin-native.private.log').read_bytes())
 (out/'merge-native.json').write_bytes((root/'merge-native.json').read_bytes())
 wp('http-fixture','eval-file','/test-source/tests/invoice-merge/http-fixture.php')
 (root/'run-browser.cjs').write_text("require('/repo/tests/invoice-merge/browser.cjs')({playwright:'/tooling/node_modules/playwright',jquery:'/tooling/node_modules/jquery/dist/jquery.min.js',evidence:'/evidence',fixture:'/evidence/http-fixture.private.json'}).then(r=>require('node:fs').writeFileSync('/evidence/merge-browser.json',JSON.stringify(r))).catch(e=>{console.error(e);process.exitCode=1;});")
 tooling=Path(os.environ.get('SN_MERGE_BROWSER_TOOLING',str(parent/'tooling')))
 if not (tooling/'node_modules/playwright').is_dir():
  run('browser-tooling',['npm','install','--prefix',str(tooling),'--ignore-scripts','--no-audit','--no-fund','playwright@1.56.1','jquery@3.7.1'])
 docker('browser','run','--rm','--label',label+'='+tag,'--network',net,'--mount',f'type=bind,source={repo},target=/repo,readonly','--mount',f'type=bind,source={tooling},target=/tooling,readonly','--mount',f'type=bind,source={root},target=/evidence',browser,'node','/evidence/run-browser.cjs')
 (out/'merge-browser.json').write_bytes((root/'merge-browser.json').read_bytes())
 for picture in root.glob('merge-history-*.png'):shutil.copyfile(picture,out/picture.name)
 docker('inspect','inspect',web,db)
 containers=json.loads((root/'inspect.private.log').read_bytes());assert all(not c['HostConfig']['PortBindings']for c in containers)
 assert any(m['Destination']=='/var/www/html/wp-content/plugins/sales-network-v4'and not m['RW']for m in containers[0]['Mounts'])
 (out/'isolation.json').write_text(json.dumps({'synthetic':True,'network_internal':True,'published_ports':False,'readonly_source':True,'wordpress':'7.1.4','mysql':'8.0.46','version':'2.0.253','installed_from_candidate_zip':plugin!=repo},indent=2)+'\n')
 native=json.loads((out/'merge-native.json').read_text())
 revision=subprocess.check_output(['git','rev-parse','HEAD'],cwd=repo).decode().strip()
 (out/'revision.json').write_text(json.dumps({'merge':revision,'runtime_sha256':native['runtime_sha256']})+'\n')
 print('NATIVE_INVOICE_MERGE_PASS',flush=True)
finally:
 for item,kind in [(web,'container'),(db,'container'),(volume,'volume'),(net,'network')]:
  args=['docker']+([]if kind=='container'else[kind])+['inspect',item]
  p=subprocess.run(args,stdout=subprocess.PIPE,stderr=subprocess.DEVNULL)
  if p.returncode:continue
  obj=json.loads(p.stdout)[0];labels=obj.get('Config',{}).get('Labels',{})if kind=='container'else obj.get('Labels',{})
  if labels.get(label)==tag:subprocess.run(['docker']+(['rm','-f',item]if kind=='container'else[kind,'rm',item]),stdout=subprocess.DEVNULL,check=True)
 print('CLEANED_TASK_RESOURCES',flush=True)
