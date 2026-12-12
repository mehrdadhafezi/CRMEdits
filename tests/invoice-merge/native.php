<?php
/** Actual synthetic WordPress/MySQL only. No operational export is imported. */
if (PHP_SAPI!=='cli' || !defined('SN_MERGE_TEST_SANDBOX') || SN_MERGE_TEST_SANDBOX!==true
    || wp_get_environment_type()!=='local' || !preg_match('/^sn_case_[a-f0-9]+_test$/D',DB_NAME)
    || realpath(ABSPATH)!=='/var/www/html' || SN_VERSION!=='2.0.252'
    || getenv('SN_INVOICE_MERGE_LOCAL')!=='YES' || file_exists('/home/payasetareh')) {
    throw new RuntimeException('Fresh isolated synthetic merge target required');
}
if (!defined('DOING_AJAX')) { define('DOING_AJAX',true); }
sn_bootstrap_plugin_instance(true); wp_set_current_user(1);
require_once __DIR__.'/fixtures.php';
$GLOBALS['merge_native_checks']=0;
function mn_ok($condition,string $label): void { if(!$condition)throw new RuntimeException('FAIL '.$label);++$GLOBALS['merge_native_checks'];echo 'PASS '.$label.PHP_EOL; }
function mn_insert(string $suffix,array $row): void {
    global $wpdb;$t=$wpdb->prefix.$suffix;
    foreach($wpdb->get_results("SHOW COLUMNS FROM {$t}",ARRAY_A) as $c){
        if(array_key_exists($c['Field'],$row)||$c['Null']==='YES'||$c['Default']!==null||strpos($c['Extra'],'auto_increment')!==false)continue;
        $row[$c['Field']]=preg_match('/int|decimal|float|double|bit/',$c['Type'])?0:(preg_match('/date|time/',$c['Type'])?current_time('mysql'):'');
    }
    if($wpdb->insert($t,$row)===false)throw new RuntimeException('Synthetic insert failed: '.$suffix.' '.$wpdb->last_error);
}
function mn_refuse(callable $operation,string $label): void {
    try{$operation();}catch(Throwable $e){mn_ok(true,$label);return;}throw new RuntimeException('FAIL '.$label);
}
global $wpdb;$wpdb->hide_errors();$f=sn_merge_fixture();
foreach($f['invoices'] as $i){
    $paid=(int)$i['id']===101?50000000:10000000;
    mn_insert('sn_invoices',$i+['customer_name'=>'Synthetic Merge Customer','customer_phone'=>'00000000000',
        'product_id'=>0,'product_price'=>$i['payment_total_amount'],'final_total'=>$i['payment_total_amount'],
        'original_total'=>$i['payment_total_amount'],'paid_total_amount'=>$paid,
        'remaining_amount'=>(float)$i['payment_total_amount']-$paid,'current_due_amount'=>(int)$i['id']===101?10000000:0,
        'status'=>(int)$i['id']===101?'rejected':((int)$i['id']===102?'approved':'partial_paid'),
        'invoice_status'=>(int)$i['id']===101?'rejected':'approved','payment_status'=>(int)$i['id']===101?'rejected':'approved',
        'payment_plan'=>'partial','payment_workflow_status'=>(int)$i['id']===102?'completed':'awaiting_assignment',
        'access_token'=>str_repeat('synthetic-'.$i['id'],3),'created_at'=>'2026-01-03 09:00:00']);
}
foreach($f['stages'] as $s)mn_insert('sn_invoice_payment_stages',$s+['stage_type'=>'partial','created_at'=>'2026-01-03 09:00:00']);
foreach($f['payments'] as $p)mn_insert('sn_payments',$p+['authority'=>$p['pay_method']==='online'?'synthetic:'.$p['id']:null,'ref_id'=>$p['status']==='approved'?'SYN-REF-'.$p['id']:null]);
foreach([[101,10000000],[101,190000000],[102,10000000],[103,190000000]] as [$i,$amount])mn_insert('sn_invoice_items',['invoice_id'=>$i,'product_id'=>0,'product_name'=>'Synthetic component','qty'=>1,'total_price'=>$amount]);
mn_insert('sn_dot_cases',['id'=>701,'source_invoice_id'=>102,'customer_wp_id'=>301,'seller_id'=>202,'status'=>'completed']);
mn_insert('sn_dot_invoice_links',['invoice_id'=>102,'case_id'=>701,'flow_kind'=>'conversion_payment']);
mn_insert('sn_dot_invoice_links',['invoice_id'=>103,'case_id'=>701,'flow_kind'=>'conversion_cash']);
mn_insert('sn_dot_payments',['invoice_id'=>102,'case_id'=>701,'status'=>'paid','requested_amount'=>10000000]);
mn_insert('sn_project_memberships',['id'=>601,'source_invoice_id'=>102,'first_payment_invoice_id'=>102,'customer_wp_id'=>301,'status'=>'active']);
foreach([[901,103,'suspended'],[902,101,'awaiting_payment']] as [$id,$source,$status])mn_insert('sn_subscription_plus_sales',['id'=>$id,'source_invoice_id'=>$source,'status'=>$status]);
foreach([801,802,803,804] as $n){mn_insert('sn_wallets',['id'=>$n,'user_id'=>$n+1000,'wallet_type'=>'seller','balance'=>275000,'total_credit'=>275000]);mn_insert('sn_wallet_transactions',['id'=>$n,'wallet_id'=>$n,'invoice_id'=>102,'user_id'=>$n+1000,'wallet_type'=>'seller','type'=>'purpose_commission','direction'=>'credit','amount'=>275000,'status'=>'approved','idempotency_key'=>'synthetic-original-'.$n]);}
$spec=$f['spec'];$spec['activation_authorized']=true;$spec['plugin_version']=SN_VERSION;$spec['runtime_sha256']=SN_Invoice_Merge::runtime_digest();
$spec['expected_rows']=['sn_project_memberships'=>[601=>['status'=>'active','source_invoice_id'=>'102','first_payment_invoice_id'=>'102']],
    'sn_wallet_transactions'=>[801=>['user_id'=>'1801','amount'=>'275000.00','idempotency_key'=>'synthetic-original-801']]];
$uploads=wp_upload_dir(null,false);wp_mkdir_p($uploads['basedir'].'/synthetic-merge');
$proof_path=$uploads['basedir'].'/synthetic-merge/original.txt';file_put_contents($proof_path,'synthetic original receipt bytes');
$wpdb->update($wpdb->prefix.'sn_payments',['proof_data'=>wp_json_encode(['receipt_url'=>$uploads['baseurl'].'/synthetic-merge/original.txt','_review'=>['revision'=>1]])],['id'=>502]);
mn_ok(!SN_Invoice_Merge::installed(),'ordinary activation does not install merge schema');
SN_Invoice_Merge::install();SN_Invoice_Merge::install();mn_ok(SN_Invoice_Merge::installed(),'explicit schema setup is repeatable');
$dry=SN_Invoice_Merge::dry_run($spec);
mn_refuse(fn()=>SN_Invoice_Merge::dry_run(array_replace($spec,['runtime_sha256'=>str_repeat('0',64)])),'different runtime fingerprint refuses preflight');
$wrong=$spec;$wrong['expected_rows']['sn_project_memberships'][601]['source_invoice_id']='103';
mn_refuse(fn()=>SN_Invoice_Merge::dry_run($wrong),'membership source drift refuses preflight');
mn_ok($dry['writes']===0 && $dry['wallet_postings']===0 && $dry['projection']['paid']==='70000000.00','actual native dry-run projects seventy million without posting');
$backup=SN_Invoice_Merge::backup($spec,$dry['snapshot_hash']);$backup_hash=SN_Invoice_Merge_Projection::digest($backup);
$private_dir='/var/lib/sn-merge-synthetic-private';mkdir($private_dir,0700);chmod($private_dir,0700);
$private_input=$private_dir.'/scope.json';file_put_contents($private_input,SN_Invoice_Merge_Projection::canonical_json($spec));chmod($private_input,0600);
$path_guard=new ReflectionMethod(SN_Invoice_Merge_CLI::class,'private_path');$path_guard->setAccessible(true);
mn_ok($path_guard->invoke(null,$private_input,true)===$private_input,'CLI accepts private 0600 input outside the web root');
mn_refuse(fn()=>$path_guard->invoke(null,ABSPATH.'wp-config.php',true),'CLI refuses sensitive web-root input');
symlink($private_input,$private_dir.'/alias.json');mn_refuse(fn()=>$path_guard->invoke(null,$private_dir.'/alias.json',true),'CLI refuses symlink input');
chmod($private_dir,0755);mn_refuse(fn()=>$path_guard->invoke(null,$private_input,true),'CLI refuses shared-readable backup directory');chmod($private_dir,0700);
ob_start();(new SN_Invoice_Merge_CLI())->__invoke(['backup'],['scope'=>$private_input,'snapshot'=>$dry['snapshot_hash'],'destination'=>$private_dir.'/scoped.json']);$cli_result=json_decode(trim(ob_get_clean()),true);
mn_ok(is_array($cli_result)&&hash_equals($cli_result['backup_sha256'],hash_file('sha256',$private_dir.'/scoped.json'))&&(fileperms($private_dir.'/scoped.json')&0077)===0,'actual CLI writes a complete private backup with verified byte checksum');
mn_ok(count($backup['proof_archive'])===1 && base64_decode(array_values($backup['proof_archive'])[0]['base64'])==='synthetic original receipt bytes','private scoped backup contains exact original proof bytes');
file_put_contents($proof_path,'changed synthetic bytes');
mn_refuse(fn()=>SN_Invoice_Merge::backup($spec,$dry['snapshot_hash']),'receipt byte drift refuses backup');
file_put_contents($proof_path,'synthetic original receipt bytes');
$broken=$backup;unset($broken['proof_archive']);
mn_refuse(fn()=>SN_Invoice_Merge::apply($spec,$dry['snapshot_hash'],$broken,SN_Invoice_Merge_Projection::digest($broken),'incomplete archive'),'missing receipt archive refuses activation');
$other=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);$writer=SN_Invoice_Merge::writer_lock_name(102);
$other->get_var($other->prepare('SELECT GET_LOCK(%s,0)',$writer));
mn_refuse(fn()=>SN_Invoice_Merge::apply($spec,$dry['snapshot_hash'],$backup,$backup_hash,'contended activation'),'in-flight original writer gate blocks activation');
$other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)',$writer));
$other->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$other->query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
mn_ok((int)$other->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sn_invoice_merge_groups")===0,'second connection pins pre-activation MVCC snapshot');
$result=SN_Invoice_Merge::apply($spec,$dry['snapshot_hash'],$backup,$backup_hash,'Synthetic approved merge');
$primary=$wpdb;$other->prefix=$primary->prefix;$GLOBALS['wpdb']=$other;
try{mn_ok(SN_Invoice_Merge::mutation_error(102,1)!=='','locked current read prevents stale MVCC transaction from writing retired source');}
finally{$GLOBALS['wpdb']=$primary;$other->query('ROLLBACK');$other->close();}
mn_ok($result['original_rows_changed']===0 && $result['wallet_postings']===0 && $result['sms']===0,'native merge writes only identity overlay and audit');
$after=SN_Invoice_Merge::dry_run($spec);
mn_ok(hash_equals($dry['snapshot_hash'],$after['snapshot_hash']),'all original financial and protected business rows remain byte-identical');
mn_ok(SN_Invoice_Merge::apply($spec,$dry['snapshot_hash'],$backup,$backup_hash,'Synthetic replay')['already'],'exact replay is idempotent');
mn_refuse(fn()=>SN_Invoice_Merge::apply($spec,$dry['snapshot_hash'],$backup,str_repeat('0',64),'wrong backup'),'backup digest mismatch refused');
mn_ok(count(SN_Invoice_Merge::member_ids(SN_Invoice_Merge::group(102)))===3,'both original sources remain reversibly mapped');
mn_ok(SN_Invoice_Merge::mutation_error(102,1)!=='' && SN_Invoice_Merge::mutation_error(103,1)!=='','source writes denied in native storage');
mn_ok(SN_Invoice_Merge::mutation_error(101,4)!=='','rejected fourth-stage requests remain held');
$totals=SN_Invoice_Merge::summary(101);mn_ok($totals['paid']===70000000.0 && $totals['remaining']===130000000.0,'native canonical effective balance is one hundred thirty million');
mn_ok($wpdb->get_var("SELECT paid_total_amount FROM {$wpdb->prefix}sn_invoices WHERE id=101")==50000000,'stored original canonical snapshot is not overwritten');
$relation=SN_Invoice_Merge::invoice_source($wpdb);$effective=$wpdb->get_results("SELECT id,paid_total_amount,remaining_amount FROM {$relation} i ORDER BY id",ARRAY_A);
mn_ok(count($effective)===1 && (int)$effective[0]['id']===101,'report relation counts one canonical invoice before pagination');
mn_ok((float)$effective[0]['paid_total_amount']===70000000.0 && (float)$effective[0]['remaining_amount']===130000000.0,'report invoice relation uses the same canonical balance');
$payments=SN_Invoice_Merge::payment_source($wpdb);$sum=$wpdb->get_var("SELECT SUM(amount) FROM {$payments} p WHERE p.invoice_id=101 AND p.status IN ('approved','paid')");
mn_ok((float)$sum===70000000.0,'report event relation includes administrative stage exactly once');
mn_ok((int)$wpdb->get_var("SELECT COUNT(*) FROM {$payments} p WHERE p.event_kind='stage_approval'")===1,'admin approval remains a distinct non-bank event');
$invoice=$wpdb->get_row("SELECT * FROM {$wpdb->prefix}sn_invoices WHERE id=101");
$rows=SN_Payment_Transactions::rows($invoice,true,static fn($i)=>true);
mn_ok(count($rows)===9 && count(array_filter($rows,static fn($p)=>$p['status']==='rejected'))===3,'actual transaction read model retains rejected entries and admin approval');
$own=SN_Payment_Transactions::rows($invoice,true,static fn($i)=>(int)$i->id===101);
mn_ok(count($own)===6 && !array_filter($own,static fn($r)=>(int)$r['original_invoice_id']!==101),'original-invoice authorization filters merged proofs and history');
$reflection=new ReflectionMethod(SN_Plugin::class,'sn_invoice_payment_totals');$reflection->setAccessible(true);
$plugin=sn_bootstrap_plugin_instance();$view=$reflection->invoke($plugin,$invoice);
mn_ok($view['paid']===70000000.0 && $view['remaining']===130000000.0 && (float)$view['due']===0.0 && $view['workflow_status']==='merge_hold','actual shared invoice totals preserve merge hold and exact balance');
$report=new SN_Invoice_Financial_Report($wpdb);$record=$report->for_ids([101])[101];
mn_ok((float)$record['confirmed_amount']===70000000.0 && (float)$record['remaining_amount']===130000000.0,'actual invoice financial report uses consolidated ledger');
$export=$report->payments('1=1',[]);mn_ok(count($export)===9 && count(array_filter($export,static fn($r)=>($r['event_kind']??'')==='stage_approval'))===1,'actual financial export cursor retains administrative approval');
$legacy_stats=new ReflectionMethod(SN_Plugin::class,'sn_successful_payment_report_stats');$legacy_stats->setAccessible(true);
$legacy_rows=new ReflectionMethod(SN_Plugin::class,'sn_successful_payment_report_rows');$legacy_rows->setAccessible(true);
$legacy=$legacy_stats->invoke($plugin,['seller_id'=>0]);$legacy_events=$legacy_rows->invoke($plugin,['seller_id'=>0]);
mn_ok((int)$legacy['invoice_count']===1 && (int)$legacy['payment_count']===6 && (float)$legacy['total_amount']===70000000.0,'legacy successful-payment report counts one purchase and six distinct accepted events');
$admin_event=array_values(array_filter($legacy_events,static fn($r)=>($r['event_kind']??'')==='stage_approval'))[0]??[];
mn_ok(($admin_event['transaction_code']??'')==='stage-approval:406'&&($admin_event['stage_reference']??'')==='STG-406','legacy successful-payment CSV identifies original administrative stage without fake bank transaction');
$filters=SN_Report_Service::filters([]);$service=new SN_Report_Service($wpdb,null);
$invoice_report=$service->query('invoices',$filters);$event_report=$service->query('payments',$filters);
mn_ok($invoice_report['total']===1 && (float)$invoice_report['amount']===200000000.0,'current report counts one face before pagination');
mn_ok($event_report['total']===9 && (float)$event_report['amount']===70000000.0,'current report retains rejected audit but sums only accepted financial events');
mn_ok((float)(new SN_Report_Service($wpdb,[201]))->query('payments',$filters)['amount']===50000000.0,'canonical seller payment attribution remains original fifty million');
mn_ok((float)(new SN_Report_Service($wpdb,[202]))->query('payments',$filters)['amount']===20000000.0,'source seller attribution includes only own receipts and own admin approval');
$executive=new SN_Report_Executive($wpdb,null);$exec_filters=SN_Report_Executive::filters([]);
foreach(['pre_invoices','sales','online_sales','card_sales','finance_pending','finance_rejected'] as $type){$r=$executive->query($type,$exec_filters);mn_ok($r['available'],'actual executive '.$type.' relation executes');}
$online=$executive->query('online_sales',$exec_filters);$card=$executive->query('card_sales',$exec_filters);
mn_ok($online['total']===1 && (float)$online['amount']===30000000.0 && $card['total']===1 && (float)$card['amount']===30000000.0,'method reports count canonical once and retain actual online and card receipt sums');
mn_ok(count($online['rows'])===1 && count($online['breakdown'])===2,'executive pagination shows one purchase while breakdown preserves original sellers');
require_once SN_PLUGIN_DIR.'includes/class-sn-patra-plus-records.php';
$patra=new SN_Patra_Plus_Records();$page=$patra->page('invoice',0,50,'');
mn_ok(count($page['items'])===6 && count(array_unique(array_column($page['items'],'record_id')))===6,'Patra invoice API retains six uniquely identified original stages under one purchase');
mn_ok(count($patra->page('invoice',0,50,'SYN-MERGE-103')['items'])===6,'Patra source-code lookup resolves to canonical invoice history');
$customer=new WP_User();$customer->ID=301;
$portal=new ReflectionMethod(SN_Customer_Portal::class,'customer_invoices');$portal->setAccessible(true);
mn_ok(count($portal->invoke(SN_Customer_Portal::instance(),$customer))===1,'customer portal purchase list counts canonical once without re-keying memberships');
$review_detail=new ReflectionMethod(SN_Invoice_Review::class,'detail');$review_detail->setAccessible(true);
$review_filters=new ReflectionMethod(SN_Invoice_Review::class,'filters');$review_filters->setAccessible(true);
ob_start();$review_detail->invoke(null,101,$review_filters->invoke(null,[]));$review_html=ob_get_clean();
mn_ok(strpos($review_html,'stage-approval:406')!==false && strpos($review_html,'SYN-MERGE-103')!==false,'read-only invoice review shows original administrative approval and source identity');
$history=SN_Payment_Transactions::stage_history([(array)$invoice],true,static fn($i)=>true)[101];
mn_ok(count($history['stages'])===6 && count(array_unique(array_column($history['stages'],'original_stage_id')))===6,'merged display preserves all original stage identities');
$review=new SN_Receipt_Review(['view'=>static fn($r)=>true,'approve'=>static fn()=>true,'totals'=>static fn($i)=>SN_Invoice_Merge::summary((int)$i->id)]);
$read=$review->read($invoice);
mn_ok(count($read['payments'])===9 && !array_filter($read['payments'],static fn($r)=>array_filter($r['actions']??[])),'native finance history exposes all original events and holds retired decisions');
$stage_before=$wpdb->get_row("SELECT * FROM {$wpdb->prefix}sn_invoice_payment_stages WHERE id=404",ARRAY_A);
$wallet_before=SN_Invoice_Merge_Projection::digest($wpdb->get_results("SELECT * FROM {$wpdb->prefix}sn_wallet_transactions ORDER BY id",ARRAY_A));
do_action('sn_invoice_paid',101,$invoice);do_action('sn_invoice_payment_stage_approved',101,$invoice,['stage_no'=>4,'amount'=>10000000]);
mn_ok($wallet_before===SN_Invoice_Merge_Projection::digest($wpdb->get_results("SELECT * FROM {$wpdb->prefix}sn_wallet_transactions ORDER BY id",ARRAY_A)),'replayed paid and stage hooks cannot create or reverse imported commissions');
$calls=0;$denied=SN_Invoice_Merge::guarded_request(102,1,function()use(&$calls){++$calls;return ['success'=>true];},10000000);
mn_ok(isset($denied['error']) && $calls===0,'source payment blocked before provider callback');
$old_gate=new ReflectionMethod(SN_Plugin::class,'sn_validate_public_invoice_access');$old_gate->setAccessible(true);
$_POST=[];$source=$wpdb->get_row("SELECT * FROM {$wpdb->prefix}sn_invoices WHERE id=103");
mn_ok(!$old_gate->invoke($plugin,$source->invoice_code,$source->access_token,'pay_online')['success'],'original source public token cannot request payment');
mn_ok($old_gate->invoke($plugin,$source->invoice_code,$source->access_token,'view')['success'],'original source public token retains read-only history');
mn_ok(hash_equals(SN_Invoice_Merge::dry_run($spec)['snapshot_hash'],$dry['snapshot_hash']),'all original rows remain unchanged after scoped reads and replayed business hooks');
require __DIR__.'/../reporting/invoice-export-merge-batching.php';
$rollback=SN_Invoice_Merge::rollback(101,$dry['snapshot_hash'],'Synthetic safe reversal');
mn_ok($rollback['reversed'] && $rollback['payment_hold'],'rollback keeps audit mapping and payment holds');
mn_ok(hash_equals(SN_Invoice_Merge::dry_run($spec)['snapshot_hash'],$dry['snapshot_hash']),'rollback does not rewrite any original record');
mn_ok(SN_Invoice_Merge::mutation_error(102,1)!=='' && SN_Invoice_Merge::mutation_error(101,4)!=='','rollback never reopens an old payment link');
// Test-only restoration of this disposable fixture lets us exercise a separately requested later stage.
$wpdb->update($wpdb->prefix.'sn_invoice_merge_groups',['state'=>'active'],['canonical_invoice_id'=>101]);SN_Invoice_Merge::clear_cache();
mn_refuse(fn()=>SN_Invoice_Merge::issue_next_stage(101,$dry['snapshot_hash'],'130000001.00','synthetic excessive stage'),'explicit continuation cannot exceed consolidated outstanding');
$next=SN_Invoice_Merge::issue_next_stage(101,$dry['snapshot_hash'],'10000000.00','Synthetic explicit continuation');
mn_ok($next['stage_no']===5 && $next['sms']===0 && $next['provider_calls']===0,'explicit continuation appends stage five without links SMS or provider calls');
$fresh=$wpdb->get_row("SELECT * FROM {$wpdb->prefix}sn_invoices WHERE id=101");
mn_ok(SN_Invoice_Merge::public_payment_error($fresh,'')!=='' && SN_Invoice_Merge::public_payment_error($fresh,$next['stage_grant'])==='','old root token alone never authorizes fresh stage; exact explicit grant does');
mn_ok($stage_before===$wpdb->get_row("SELECT * FROM {$wpdb->prefix}sn_invoice_payment_stages WHERE id=404",ARRAY_A),'explicit continuation does not rewrite rejected fourth stage audit');
mn_refuse(fn()=>SN_Invoice_Merge::rollback(101,$dry['snapshot_hash'],'unsafe reversal'),'new legitimate stage blocks historical rollback');
$rejected=$wpdb->get_row("SELECT * FROM {$wpdb->prefix}sn_payments WHERE id=506",ARRAY_A);
$observed=SN_Invoice_Merge::retired_callback($rejected,'SYN-LATE-REF');SN_Invoice_Merge::retired_callback($rejected,'SYN-LATE-REF');
mn_ok($observed['reconciliation_required'] && $wpdb->get_var("SELECT status FROM {$wpdb->prefix}sn_payments WHERE id=506")==='rejected','late verified callback preserves rejected original transaction');
mn_ok((int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sn_invoice_merge_events WHERE kind='bank_observation'")===1,'late callback evidence is idempotent and not a new receipt');
mn_ok(SN_Invoice_Merge::summary(101)['paid']===70000000.0 && SN_Invoice_Merge::mutation_error(101,5)!=='','late historical result is uncounted and holds fresh payments');
mn_ok($wallet_before===SN_Invoice_Merge_Projection::digest($wpdb->get_results("SELECT * FROM {$wpdb->prefix}sn_wallet_transactions ORDER BY id",ARRAY_A)),'all four original commission rows and recipients remain unchanged');
wp_set_current_user(0);mn_refuse(fn()=>SN_Invoice_Merge::install(),'unauthenticated operator cannot prepare schema');
file_put_contents('/evidence/merge-native.json',wp_json_encode(['passed'=>true,'assertions'=>$GLOBALS['merge_native_checks'],'export_batch_assertions'=>$GLOBALS['export_merge_batch_checks']??0,'synthetic'=>true,'real_wordpress_mysql'=>true,'php'=>PHP_VERSION,'wordpress'=>get_bloginfo('version'),'mysql'=>$wpdb->db_version(),'version'=>SN_VERSION,'production_touched'=>false,'original_rows_unchanged_by_merge'=>true,'runtime_sha256'=>SN_Invoice_Merge::runtime_digest()]));
echo 'MERGE_NATIVE_TOTAL '.$GLOBALS['merge_native_checks'].PHP_EOL;
