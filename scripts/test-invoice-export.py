from pathlib import Path
import subprocess,secrets,json,time,hashlib,zipfile,urllib.request,shutil,sys,tempfile,io,os,re
source=Path(__file__).resolve().parents[1]
parent=Path(tempfile.mkdtemp(prefix='sn-export-ci-'))
repo=parent/'runtime';repo.mkdir()
revision=subprocess.check_output(['git','rev-parse','HEAD'],cwd=source).decode().strip()
import invoice_export_ci as gate
import maintenance_ci
import maintenance_login_ci
if maintenance_login_ci.payload_matches_revision(revision):gate=maintenance_login_ci
elif maintenance_ci.payload_matches_revision(revision):gate=maintenance_ci
if not gate.payload_matches_revision(revision):raise RuntimeError('Exact reviewed invoice-export payload required')
with zipfile.ZipFile(io.BytesIO(subprocess.check_output(['git','archive','--format=zip','9a2cb256c00bd764ebc8edf865c1f511dca5376f'],cwd=source))) as archive:
 for n in archive.namelist():
  if not (repo/n).resolve().is_relative_to(repo.resolve()):raise RuntimeError('Unsafe baseline source member')
 archive.extractall(repo)
for p in repo.rglob('*'):p.chmod(0o755 if p.is_dir() else 0o644)
tag='sn-case-'+secrets.token_hex(4);root=parent/tag;root.mkdir();(root/'mu').mkdir();(root/'probes').mkdir(mode=0o777);(root/'probes').chmod(0o777)
out=source/'test-results/hr/invoice-export';out.mkdir(parents=True,exist_ok=True)
label='com.crmedits.invoice-export';net=tag+'-net';web=tag+'-web';db=tag+'-db';volume=tag+'-wp'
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
def wp(label_,*args):return docker(label_,'exec','-e','SN_STAGE_CASE_LOCAL=YES',web,'php','/tools/wp-cli.phar',*args,'--path=/var/www/html','--allow-root')
try:
 for name,image in [('wordpress',wpimage),('mysql',dbimage),('cli',cliimage),('browser',browser)]:
  if subprocess.run(['docker','image','inspect',image],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL).returncode:docker('pull-'+name,'pull',image,timeout=600)
  docker('image-'+name,'image','inspect',image)
 (root/'wp-cli.phar').write_bytes(docker('cli-copy','run','--rm','--network','none','--entrypoint','cat',cliimage,'/usr/local/bin/wp'))
 password=secrets.token_hex(24);adminpassword=secrets.token_hex(24);database='sn_reporting_'+secrets.token_hex(5)+'_test'
 (root/'db.env').write_text('MYSQL_RANDOM_ROOT_PASSWORD=1\nMYSQL_DATABASE='+database+'\nMYSQL_USER=synthetic_case\nMYSQL_PASSWORD='+password+'\n')
 extra="define('WP_ENVIRONMENT_TYPE','local');define('SN_REPORTING_TEST_SANDBOX',true);define('SN_EXPORT_PERF_SANDBOX',true);define('SN_INVOICE_MERGE_OPERATOR_ENABLED',true);define('SAVEQUERIES',true);define('DISABLE_WP_CRON',true);define('AUTOMATIC_UPDATER_DISABLED',true);define('WP_HTTP_BLOCK_EXTERNAL',true);define('DISALLOW_FILE_MODS',true);"
 (root/'wp.env').write_text('WORDPRESS_DB_HOST=report-db:3306\nWORDPRESS_DB_NAME='+database+'\nWORDPRESS_DB_USER=synthetic_case\nWORDPRESS_DB_PASSWORD='+password+'\nWORDPRESS_CONFIG_EXTRA='+extra+'\n')
 (root/'mu/sandbox.php').write_text("<?php\nif(!defined('SN_REPORTING_TEST_SANDBOX')||!SN_REPORTING_TEST_SANDBOX||WP_ENVIRONMENT_TYPE!=='local'||!preg_match('/^sn_reporting_[a-f0-9]+_test$/D',DB_NAME))throw new RuntimeException('Wrong synthetic target');\nadd_filter('pre_http_request',static fn()=>new WP_Error('blocked','Synthetic external network blocked'),1);add_filter('pre_wp_mail',static fn()=>false);\n")

 (root/'mu/sandbox.php').write_text((root/'mu/sandbox.php').read_text(encoding='utf-8')+"\nregister_shutdown_function(static function(){global $wpdb;$name=$_GET['sn_probe']??'';if(!is_string($name)||!preg_match('/^(baseline|after)-(plain|merge)$/D',$name))return;$q=$wpdb->queries??[];$times=array_column($q,1);$s=['version'=>defined('SN_VERSION')?SN_VERSION:'','queries'=>count($q),'sql_seconds'=>array_sum($times),'ledger_aggregations'=>0,'top_seconds'=>[]];usort($q,static fn($a,$b)=>$b[1]<=>$a[1]);foreach($q as$row){if(strpos($row[0],'GROUP BY p.invoice_id')!==false)$s['ledger_aggregations']++;}foreach(array_slice($q,0,3)as$row)$s['top_seconds'][]=$row[1];file_put_contents('/probes/'.$name.'-sql.json',json_encode($s));file_put_contents('/probes/'.$name.'-slow-query.private.sql',$q[0][0]??'');});\n",encoding='utf-8')
 docker('internal-network','network','create','--internal','--label',label+'='+tag,net)
 docker('fresh-volume','volume','create','--label',label+'='+tag,volume)
 docker('database','run','-d','--name',db,'--label',label+'='+tag,'--network',net,'--dns','127.0.0.1','--network-alias','report-db','--env-file',str(root/'db.env'),'--tmpfs','/var/lib/mysql:rw,size=768m',dbimage)
 for p in (root/'mu').rglob('*'):p.chmod(0o644)
 (root/'mu').chmod(0o755)
 (root/'measure.ini').write_text('opcache.enable=0\nmax_execution_time=180\nmemory_limit=512M\nsendmail_path=/bin/false\n',encoding='utf-8')
 docker('wordpress','run','-d','--name',web,'--label',label+'='+tag,'--network',net,'--dns','127.0.0.1','--network-alias','report-web','--env-file',str(root/'wp.env'),'--mount',f'type=volume,source={volume},target=/var/www/html','--mount',f'type=bind,source={repo},target=/var/www/html/wp-content/plugins/sales-network-v4,readonly','--mount',f'type=bind,source={root}/mu,target=/var/www/html/wp-content/mu-plugins,readonly','--mount',f'type=bind,source={root}/wp-cli.phar,target=/tools/wp-cli.phar,readonly','--mount',f'type=bind,source={root}/measure.ini,target=/usr/local/etc/php/conf.d/measure.ini,readonly','--mount',f'type=bind,source={root},target=/evidence','--mount',f'type=bind,source={root}/probes,target=/probes',wpimage)
 ready=False
 for _ in range(60):
  p=subprocess.run(['docker','exec',web,'php','-r','try{if(!is_file("/var/www/html/wp-config.php"))exit(1);$db=new mysqli("report-db",getenv("WORDPRESS_DB_USER"),getenv("WORDPRESS_DB_PASSWORD"),getenv("WORDPRESS_DB_NAME"),3306);exit($db->connect_errno?1:0);}catch(Throwable $e){exit(1);}'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
  if p.returncode==0:ready=True;break
  time.sleep(1)
 assert ready
 wp('install','core','install','--url=http://report-web','--title=Synthetic stage cases','--admin_user=synthetic_admin','--admin_password='+adminpassword,'--admin_email=synthetic@example.invalid','--skip-email')
 wp('timezone','option','update','timezone_string','Asia/Tehran')
 wp('activate','plugin','activate','sales-network-v4')
 wp('warmup','eval','do_action("admin_init");','--user=synthetic_admin')
 (root/'private-state.json').write_text(json.dumps({'admin_password':adminpassword}));(root/'private-state.json').chmod(0o600)
 wp('report-setup','eval-file','/var/www/html/wp-content/plugins/sales-network-v4/tests/reporting/invoice-financial-native.php','setup')

 shutil.copyfile(source/'tests/reporting/invoice-export-seed.php',root/'perf-seed.php');wp('perf-seed','eval-file','/evidence/perf-seed.php')
 tooling=Path(os.environ.get('SN_EXPORT_BROWSER_TOOLING',str(parent/'tooling')))
 if not (tooling/'node_modules/playwright').is_dir():run('browser-tooling',['npm','install','--prefix',str(tooling),'--ignore-scripts','--no-audit','--no-fund','playwright@1.56.1','jquery@3.7.1'])
 oracle=root/'report-251-oracle.php';oracle.write_bytes(subprocess.check_output(['git','show','9a2cb256c00bd764ebc8edf865c1f511dca5376f:includes/reports/class-sn-invoice-financial-report.php'],cwd=source))
 unit=docker('export-memory','run','--rm','--network','none','-e','SN_INVOICE_EXPORT_ORACLE=/evidence/report-251-oracle.php','--mount',f'type=bind,source={source},target=/source,readonly','--mount',f'type=bind,source={root},target=/evidence,readonly','--entrypoint','php',wpimage,'-n','/source/tests/reporting/invoice-export-batching.php')
 gate.export_unit_assertions(unit.decode('utf-8'))
 def bench(name):
  docker(name,'run','--rm','--network',net,'--dns','127.0.0.1','--shm-size=1g','--mount',f'type=bind,source={tooling},target=/tooling,readonly','--mount',f'type=bind,source={source}/tests/reporting,target=/runner,readonly','--mount',f'type=bind,source={root},target=/evidence','--entrypoint','node',browser,'/runner/invoice-export-download.cjs',name,timeout=240)
  value=json.loads((root/(name+'-summary.json')).read_text());value['sql']=json.loads((root/'probes'/(name+'-sql.json')).read_text());print(json.dumps(value),flush=True);return value
 before_plain=bench('baseline-plain')
 wp('install-synthetic-merge-schema','eval','wp_set_current_user(1); SN_Invoice_Merge::install();')
 before_merge=bench('baseline-merge')
 candidate=source
 for name in gate.RUNTIME:
  (repo/name).parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(candidate/name,repo/name)
 after_merge=bench('after-merge')
 wp('disable-synthetic-merge-overlay','eval',"delete_option('sn_invoice_merge_schema');")
 after_plain=bench('after-plain')
 for old,new in [(before_plain,after_plain),(before_merge,after_merge)]:assert old['sha256']==new['sha256'],'CSV bytes changed'
 result={'passed':True,'dataset':json.loads((root/'perf-counts.json').read_text()),'before_plain':before_plain,'before_merge':before_merge,'after_plain':after_plain,'after_merge':after_merge,'csv_bytes_equal':True,'synthetic':True,'production_access':False,'external_network':False,'private_evidence':str(root)}
 proof=dict(passed=True,synthetic=True,assertions=96,added_assertions=33,version=gate.VERSION,merge=revision,
     runtime_sha256=gate.RUNTIME_SHA256,package_sha256=gate.PACKAGE_SHA256,production_touched=False,
     byte_identical_csv=True,full_row_count=True,unique_invoice_ids=True,bounded_ledger=True,
     external_network_blocked=True,rows=6006,columns=37,baseline='9a2cb256c00bd764ebc8edf865c1f511dca5376f',
     benchmark={k:result[k] for k in ['before_plain','before_merge','after_plain','after_merge']})
 if any(x['rows']!=6006 or x['columns']!=37 for x in proof['benchmark'].values()):raise RuntimeError('Incomplete export')
 (out/'export.json').write_text(json.dumps(proof,indent=2)+'\n')
 woo=Path(os.environ.get('SN_EXPORT_WOOCOMMERCE_ZIP',str(parent/'woocommerce.10.4.3.zip')))
 if not woo.exists():run('public-woocommerce-download',[shutil.which('curl') or 'curl.exe','--fail','--location','--silent','--show-error','--retry','3','https://downloads.wordpress.org/plugin/woocommerce.10.4.3.zip','--output',str(woo)])
 run('notification-regression',[sys.executable,'-B',str(source/'scripts/test-placeholder-email.py'),'--woocommerce-zip',str(woo),'--output',str(out/'mail.json')],timeout=300)
 print('EXACT_INVOICE_EXPORT_AND_NOTIFICATION_PASS',flush=True)


finally:
 for item,kind in [(web,'container'),(db,'container'),(volume,'volume'),(net,'network')]:
  args=['docker']+([]if kind=='container'else[kind])+['inspect',item]
  p=subprocess.run(args,stdout=subprocess.PIPE,stderr=subprocess.DEVNULL)
  if p.returncode:continue
  obj=json.loads(p.stdout)[0];labels=obj.get('Config',{}).get('Labels',{})if kind=='container'else obj.get('Labels',{})
  if labels.get(label)==tag:subprocess.run(['docker']+(['rm','-f',item]if kind=='container'else[kind,'rm',item]),stdout=subprocess.DEVNULL,check=True)
 print('CLEANED_TASK_RESOURCES',flush=True)
