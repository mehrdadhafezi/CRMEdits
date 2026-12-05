<?php
/** Fresh local WordPress/MySQL only; no real provider or existing database. */
require dirname(__DIR__).'/hr/native-support.php';hr239_bootstrap();
$identity250Local=getenv('SN_LOCAL_STAGE_IDENTITY')==='YES';
$identity250CI=getenv('SN_APPROVAL_ALLOW_SYNTHETIC')==='YES' && getenv('GITHUB_ACTIONS')==='true' && getenv('RUNNER_ENVIRONMENT')==='github-hosted';
if($identity250Local===$identity250CI)throw new RuntimeException('One guarded local or hosted synthetic identity namespace required');
$f=hr239_data();global $wpdb;$plugin=sn_bootstrap_plugin_instance();$admin=(int)$f['admin_id'];$seller=(int)$f['users']['seller_a']['id'];
wp_set_current_user($admin);$it=$wpdb->prefix.'sn_invoices';$pt=$wpdb->prefix.'sn_payments';$st=$wpdb->prefix.'sn_invoice_payment_stages';
$seed=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$it} WHERE seller_id=%d ORDER BY id LIMIT 1",$seller),ARRAY_A);
if(!$seed)throw new RuntimeException('Synthetic baseline invoice missing');unset($seed['id']);
$code='12345678';$seed=array_replace($seed,['invoice_code'=>$code,'access_token'=>bin2hex(random_bytes(24)),'short_code'=>bin2hex(random_bytes(4)),
 'customer_name'=>'Synthetic identity customer','customer_phone'=>'00000000000','customer_wp_id'=>0,
 'product_price'=>300,'original_total'=>300,'final_total'=>300,'discount_total'=>0,'coupon_discount_amount'=>0,
 'payment_total_amount'=>300,'paid_total_amount'=>200,'remaining_amount'=>100,
 'current_due_amount'=>100,'current_payment_stage'=>3,'payment_plan'=>'partial','status'=>'partial_paid',
 'pay_method'=>'online','payment_status'=>'pending_payment','invoice_status'=>'pre_invoice','payment_workflow_status'=>'in_progress']);
hr239_ok($wpdb->insert($it,$seed)!==false,'new synthetic multi-stage invoice');$id=(int)$wpdb->insert_id;
$call=static function(string $name,...$args)use($plugin){$m=new ReflectionMethod($plugin,$name);$m->setAccessible(true);return $m->invoke($plugin,...$args);};
for($no=1;$no<=3;$no++){
 $call('sn_create_invoice_payment_stage',$id,$no,'partial',100,$seller,'Synthetic identity stage');
 $wpdb->update($st,['status'=>$no<3?'paid':'pending'],['invoice_id'=>$id,'stage_no'=>$no]);
}
$ids=[];
foreach([[1,'9100101',$code,'paid'],[1,'9100102',$code.'/1','failed'],[2,'9100103',$code.'/2','paid'],[3,'9100104',$code.'/3','pending']] as [$no,$track,$order,$status]){
 hr239_ok($wpdb->insert($pt,['invoice_id'=>$id,'payment_stage_no'=>$no,'authority'=>'zibal:'.$track,'amount'=>100,
  'status'=>$status,'pay_method'=>'online','payment_source'=>'zibal','proof_data'=>wp_json_encode(['_gateway_order_id'=>$order]),
  'created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')])!==false,'synthetic recorded order '.$track);
 $ids[]=(int)$wpdb->insert_id;
}
$before=hr239_financial_fingerprint();$invoice=(object)array_merge($seed,['id'=>$id]);
$history=SN_Payment_Transactions::stage_history([(array)$invoice])[$id];$identity=SN_Payment_Transactions::invoice_identity((array)$invoice,$history);
hr239_ok($identity['registered_invoice_code']===$code && $identity['current_stage_invoice_code']===$code.'/3','native invoice identity owns current issued stage three');
$rows=SN_Payment_Transactions::rows($invoice);
hr239_ok(count($rows)===4 && $rows[0]['stage_invoice_code']===$code.'/1' && $rows[2]['stage_invoice_code']===$code.'/2','native payment history retains historical stages after advancement');
hr239_ok($rows[0]['gateway_order_id']===$code && $rows[1]['gateway_order_id']===$code.'/1','native plain and suffixed order evidence coexist exactly');
hr239_ok(!isset($rows[0]['proof_data'],$rows[0]['authority'],$rows[0]['submission_key']),'new metadata does not expose raw proof or authority');
$filters=['seller_id'=>$seller,'q'=>$code,'status'=>'','date_from'=>'','date_to'=>'','pay_method'=>'','product_type'=>''];
$export=$call('sn_export_report_rows','payments',$filters,100);
hr239_ok(count($export)===4 && count(array_unique(array_column($export,'transaction_code')))===4,'native payment export retains every independent attempt');
$byid=[];foreach($export as $r)$byid[(int)$r['payment_id']]=$r;
hr239_ok($byid[$ids[0]]['gateway_order_id']===$code && $byid[$ids[2]]['stage_invoice_code']===$code.'/2','native CSV projection uses exact order and payment stage');
hr239_ok(!isset($byid[$ids[0]]['proof_data']),'raw proof removed from report projection');
$local=$call('sn_zibal_local_successful_transactions');
$remote=[['trackId'=>'9100101','orderId'=>$code,'amount'=>'1000','status'=>'1'],
 ['trackId'=>'9100103','orderId'=>$code.'/2','amount'=>'1000','status'=>'1'],
 ['trackId'=>'9100199','orderId'=>$code.'/1','amount'=>'1000','status'=>'1']];
$merged=$call('sn_zibal_merge_export_transactions',$remote,$local);$zibal=$call('sn_zibal_build_finance_export_rows',$merged);
$bytrack=[];foreach($zibal as $r)$bytrack[$r[0]]=$r;
hr239_ok($bytrack['9100101'][1]===$code && $bytrack['9100103'][1]===$code.'/2','provider order strings remain unchanged in actual export builder');
hr239_ok($bytrack['9100103'][28]==='PAY-'.$ids[2] && $bytrack['9100103'][29]==='2' && $bytrack['9100103'][34]===$code.'/2','provider stage-two row does not inherit invoice current stage three');
hr239_ok($bytrack['9100199'][12]==='' && $bytrack['9100199'][28]==='' && $bytrack['9100199'][33]==='' && $bytrack['9100199'][34]==='','same-prefix orphan gets no invoice/customer/payment metadata');
$conflict=$call('sn_zibal_merge_export_transactions',[['trackId'=>'9100103','orderId'=>$code.'/1','amount'=>'1000','status'=>'1']],$local);
hr239_ok(!isset($conflict[0]['_invoice']) && $conflict[0]['_match_state']==='reference_conflict','native exact-track order conflict remains unmatched');
// Exercise the real provider-payload extractor before exact matching, not only its DTO helper.
$extracted=$call('sn_zibal_report_extract_transactions',['data'=>[['trackId'=>'9100103','orderId'=>$code.'/1','amount'=>'1000'],['trackId'=>'9100103','orderId'=>$code.'/2','amount'=>'1000']]]);
hr239_ok(count($extracted)===2,'provider extractor does not discard conflicting order evidence by track');
$normalized=array_map(static fn($raw)=>$call('sn_zibal_normalize_report_transaction',$raw),$extracted);$blocked=false;
try{$call('sn_zibal_merge_export_transactions',$normalized,$local);}catch(InvalidArgumentException $expected){$blocked=true;}
hr239_ok($blocked,'actual extract-normalize-match pipeline blocks conflicting duplicate provider orders');
$raw=$call('sn_zibal_normalize_report_transaction',['trackId'=>'9100103','orderId'=>' '.$code.'/2 ','amount'=>'1000']);
hr239_ok($raw['orderId']===' '.$code.'/2 ' && !isset($call('sn_zibal_merge_export_transactions',[$raw],$local)[0]['_invoice']),'provider exact order is not trimmed into an apparent match');
$raw=$call('sn_zibal_normalize_report_transaction',['trackId'=>true,'orderId'=>false,'amount'=>1000]);
hr239_ok($raw===[],'malformed provider identity types do not become valid track strings');
$child=$GLOBALS['hr239_root'].'/identity250-child.php';
file_put_contents($child,str_replace('__IDENTITY_SUPPORT__',var_export(realpath(dirname(__DIR__).'/hr/native-support.php'),true),<<<'PHP'
<?php
$identity250Local=getenv('SN_LOCAL_STAGE_IDENTITY')==='YES';
$identity250CI=getenv('SN_APPROVAL_ALLOW_SYNTHETIC')==='YES' && getenv('GITHUB_ACTIONS')==='true' && getenv('RUNNER_ENVIRONMENT')==='github-hosted';
if($identity250Local===$identity250CI)exit(74);
$identity250Root=(string)getenv($identity250Local?'SN_IDENTITY_ROOT':'SN_APPROVAL_ROOT');
$identity250Pattern=$identity250Local?'#^/tmp/sn-identity-[a-f0-9]{8}$#D':'#^/tmp/sn-approval-[A-Za-z0-9]{8}$#D';
if(!preg_match($identity250Pattern,$identity250Root)||realpath($identity250Root)!==$identity250Root||is_link($identity250Root))exit(74);
define('WP_ADMIN',true);$identity250Action=(string)$argv[2];if($identity250Action!=='identity-export')define('DOING_AJAX',true);
require $identity250Root.'/wordpress/wp-load.php';
require __IDENTITY_SUPPORT__;hr239_bootstrap(false);sn_bootstrap_plugin_instance(true);
wp_set_current_user((int)$argv[1]);$_SERVER['REQUEST_METHOD']='POST';
$fields=json_decode(base64_decode($argv[3]),true,512,JSON_THROW_ON_ERROR);
if($identity250Action==='identity-export'){
 $_GET=['sn_export'=>'invoices','sn_invoice_report'=>$fields['view'],'_wpnonce'=>wp_create_nonce('sn_export_invoices')];$_REQUEST=$_GET;
 sn_bootstrap_plugin_instance()->handle_admin_export();exit;
}
$_POST=array_merge(['action'=>$identity250Action,'nonce'=>wp_create_nonce('sn_public'),'q'=>'12345678','tab'=>'all'],$fields);$_REQUEST=$_POST;
do_action('wp_ajax_'.$identity250Action);
PHP
));chmod($child,0600);
$subprocess=static function(int $actor,string $action,array $fields=[])use($child):string{
 $pipes=[];$process=proc_open([PHP_BINARY,'-d','sendmail_path=/bin/false',$child,(string)$actor,$action,base64_encode(wp_json_encode($fields))],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
 if(!is_resource($process))throw new RuntimeException('Synthetic child could not start');fclose($pipes[0]);
 $stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);
 file_put_contents($GLOBALS['hr239_root'].'/identity-child-stdout.private.log',$stdout);file_put_contents($GLOBALS['hr239_root'].'/identity-child-stderr.private.log',$stderr);
 if($exit!==0 || $stderr!==''){file_put_contents($GLOBALS['hr239_root'].'/identity-child-error.private.log',$stderr);throw new RuntimeException('Synthetic controller child failed');}return$stdout;
};
$ajax=static function(int $actor,string $action,array $fields=[])use($subprocess):array{
 $out=json_decode($subprocess($actor,$action,$fields),true);if(!is_array($out))throw new RuntimeException('Synthetic controller did not return JSON');
 return isset($out['data'])&&is_array($out['data'])?array_merge($out,$out['data']):$out;
};
$sellerList=$ajax($seller,'sn_seller_invoices');$items=$sellerList['items']??$sellerList['invoices']??[];
hr239_ok(!empty($sellerList['success']) && count($items)===1 && $items[0]['invoice_code']===$code,'actual seller list keeps the unique registered base code');
$finance=$ajax($admin,'sn_financial_invoices');$items=$finance['items']??[];
hr239_ok(!empty($finance['success']) && count($items)===1 && $items[0]['invoice_code']===$code && (int)$items[0]['current_payment_stage']===3,'actual finance list separates invoice code from current stage');
$foreign=$ajax((int)$f['users']['seller_b']['id'],'sn_seller_invoices');
hr239_ok(empty($foreign['items']??$foreign['invoices']??[]),'foreign seller cannot use the same base code to expand scope');
$denied=$ajax((int)$f['users']['subscriber']['id'],'sn_financial_invoices');
hr239_ok(empty($denied['success']),'unrelated role still cannot read finance list');
$denied=$ajax($admin,'sn_financial_invoices',['nonce'=>'invalid']);hr239_ok(empty($denied['success']),'invalid nonce still blocks finance list');
foreach(['invoices','payments'] as $view){
 $csv=$subprocess($admin,'identity-export',['view'=>$view]);$lines=preg_split('/\r?\n/',ltrim($csv,"\xEF\xBB\xBF"));$headers=str_getcsv(array_shift($lines));$found=[];
 foreach($lines as $line){if($line==='')continue;$values=str_getcsv($line);if(($values[$view==='invoices'?1:2]??'')===$code)$found[]=array_combine($headers,$values);}
 if($view==='invoices')hr239_ok(count($found)===1 && $found[0]['شماره مرحلهٔ جاری فاکتور']==='3' && $found[0]['کد مرحلهٔ جاری فاکتور؛ نمایشی']===$code.'/3','actual invoice CSV keeps base code and separately labels current native stage');
 else{hr239_ok(count($found)===4,'actual ledger CSV keeps every attempt');$match=array_values(array_filter($found,static fn($r)=>$r['شناسه تراکنش']==='PAY-'.$ids[0]));hr239_ok(count($match)===1 && $match[0]['کد مرحلهٔ همین تراکنش؛ نمایشی']===$code.'/1' && $match[0]['شماره سفارش ثبت‌شدهٔ درگاه']===$code,'actual ledger CSV preserves historical stage and plain recorded order');}
}
wp_set_current_user($admin);hr239_ok($before===hr239_financial_fingerprint(),'all identity projections preserve original financial rows and commissions');
file_put_contents($GLOBALS['hr239_output'].'/stage-identifiers-native.json',wp_json_encode(['passed'=>true,'assertions'=>$GLOBALS['hr239_checks'],'version'=>SN_VERSION,'real_wordpress_mysql'=>true,'real_controllers'=>true,'synthetic'=>true,'production_touched'=>false,'real_provider_calls'=>0,'actual_csv_export'=>true,'scope_nonce_negative'=>true,'financial_rows_unchanged'=>true,'model_sha256'=>hash_file('sha256',SN_PLUGIN_DIR.'includes/class-sn-payment-transactions.php'),'core_sha256'=>hash_file('sha256',SN_PLUGIN_DIR.'includes/class-sn-plugin.php')]));
hr239_private('identity250-browser.json',['synthetic'=>true,'invoice_id'=>$id,'invoice_code'=>$code,'payments'=>$ids,'finance_row'=>$items[0]]);
echo 'STAGE_IDENTITY_NATIVE_TOTAL '.$GLOBALS['hr239_checks'].PHP_EOL;
