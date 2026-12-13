<?php
/** Fixture/setup and invariant checks on a fresh synthetic WordPress/MySQL only. */
if (PHP_SAPI !== 'cli' || !defined('SN_MAINTENANCE_TEST_SANDBOX') || SN_MAINTENANCE_TEST_SANDBOX !== true
    || WP_ENVIRONMENT_TYPE !== 'local' || DB_HOST !== 'maintenance-db:3306'
    || !preg_match('/^sn_maintenance_[a-f0-9]+_test$/D',DB_NAME) || realpath(ABSPATH) !== '/var/www/html'
    || SN_VERSION !== '2.0.253' || file_exists('/home/payasetareh')) { throw new RuntimeException('Wrong synthetic target'); }
global $wpdb;
function mm_rows(): array {
    global$wpdb;$all=[];
    foreach(['sn_invoices','sn_invoice_items','sn_invoice_payment_stages','sn_payments','sn_wallets','sn_wallet_transactions']as$name){$all[$name]=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}{$name} ORDER BY id",ARRAY_A);if($wpdb->last_error)throw new RuntimeException('Snapshot failed');}
    return$all;
}
function mm_insert($name,$data): int {
    global$wpdb;$t=$wpdb->prefix.$name;
    foreach($wpdb->get_results("SHOW COLUMNS FROM {$t}",ARRAY_A)as$c){if(array_key_exists($c['Field'],$data)||$c['Null']==='YES'||$c['Default']!==null||str_contains($c['Extra'],'auto_increment'))continue;$data[$c['Field']]=preg_match('/int|decimal|float|double|bit/',$c['Type'])?0:(preg_match('/date|time/',$c['Type'])?current_time('mysql'):'');}
    if(!$wpdb->insert($t,$data))throw new RuntimeException('Synthetic insert failed');return(int)$wpdb->insert_id;
}
$mode=$args[0]??'';
if($mode==='setup'){
    if($wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sn_invoices")!=='0')throw new RuntimeException('Fresh site required');
    if(!get_role('customer'))add_role('customer','Synthetic customer',['read'=>true]);
    $actors=[];
    foreach(['allowed'=>'sn_financial','denied'=>'sn_financial','seller'=>'sn_seller','customer'=>'customer']as$name=>$role){
        $pass=wp_generate_password(24,false);$id=wp_insert_user(['user_login'=>'synthetic_maintenance_'.$name,'user_pass'=>$pass,'user_email'=>$name.'@example.invalid','display_name'=>'کاربر ساختگی '.$name,'role'=>$role]);if(is_wp_error($id))throw new RuntimeException('Synthetic actor failed');
        if(in_array($name,['allowed','denied'],true)){(new WP_User($id))->add_cap('sn_view_finance');}
        $cookie=wp_generate_auth_cookie($id,time()+1800,'logged_in');
        $actors[$name]=['id'=>$id,'login'=>'synthetic_maintenance_'.$name,'password'=>$pass,'cookie_name'=>LOGGED_IN_COOKIE,'cookie'=>$cookie];
    }
    $admin_cookie=wp_generate_auth_cookie(1,time()+1800,'logged_in');wp_set_current_user(1);
    $actors['admin']=['id'=>1,'cookie_name'=>LOGGED_IN_COOKIE,'cookie'=>$admin_cookie];
    $page=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Synthetic maintenance private page','post_content'=>'SYNTHETIC_PROTECTED_CONTENT [sn_maintenance_test_nonce]']);
    $login=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Synthetic staff login','post_content'=>'[sn_login]']);update_option('sn_login_page_id',$login);
    update_user_meta($actors['customer']['id'],'billing_phone','09120000000');
    mm_insert('sn_project_memberships',['customer_wp_id'=>$actors['customer']['id'],'customer_phone'=>'09120000000','status'=>'active']);
    $challenge=str_repeat('synthetic-challenge-',3);$otp=['user_id'=>$actors['customer']['id'],'phone'=>'09120000000','code_hash'=>wp_hash_password('123456'),'attempts'=>0,'created_at'=>time()];
    set_transient('sn_customer_portal_otp_'.hash('sha256',$challenge),$otp,300);set_transient('sn_customer_portal_active_otp_'.hash('sha256','09120000000'),$challenge,300);
    wp_set_current_user(0);$otp_nonce=wp_create_nonce('sn_customer_portal_otp');
    $now=current_time('mysql');$iid=mm_insert('sn_invoices',['invoice_code'=>'SYN-MAINTENANCE','seller_id'=>$actors['seller']['id'],'customer_wp_id'=>$actors['customer']['id'],'customer_name'=>'Synthetic customer','customer_phone'=>'09120000000','access_token'=>'SYNTHETIC-MAINTENANCE-TOKEN','status'=>'pre_invoice','invoice_status'=>'pre_invoice','payment_status'=>'pending_payment','payment_total_amount'=>5000,'final_total'=>5000,'product_price'=>5000,'paid_total_amount'=>0,'remaining_amount'=>5000,'current_payment_stage'=>1,'payment_plan'=>'full','payment_workflow_status'=>'pending','created_at'=>$now,'updated_at'=>$now]);
    mm_insert('sn_invoice_payment_stages',['invoice_id'=>$iid,'stage_no'=>1,'stage_type'=>'full','requested_amount'=>5000,'status'=>'pending','created_at'=>$now,'updated_at'=>$now]);
    mm_insert('sn_payments',['invoice_id'=>$iid,'payment_stage_no'=>1,'amount'=>5000,'status'=>'pending','pay_method'=>'online','payment_source'=>'zibal','authority'=>'zibal:97531001','proof_data'=>wp_json_encode(['_gateway_order_id'=>'SYN-MAINTENANCE/1']),'created_at'=>$now,'updated_at'=>$now]);
    update_option('sn_zibal_test_mode','1');update_option('sn_payment_gateway','zibal');
    $data=['actors'=>$actors,'page_id'=>$page,'page_url'=>get_permalink($page),'login_url'=>get_permalink($login),'invoice_id'=>$iid,'otp_nonce'=>$otp_nonce,'otp_challenge'=>$challenge,'snapshot'=>hash('sha256',wp_json_encode(mm_rows()))];
    file_put_contents('/evidence/private-fixture.json',wp_json_encode($data));chmod('/evidence/private-fixture.json',0600);
    echo 'PASS guarded synthetic actors pages and pending payment prepared'.PHP_EOL;
}elseif($mode==='unchanged'){
    $f=json_decode(file_get_contents('/evidence/private-fixture.json'),true);
    if(hash('sha256',wp_json_encode(mm_rows()))!==$f['snapshot'])throw new RuntimeException('Blocked requests changed financial rows');
    echo 'PASS denied requests leave all financial and wallet rows unchanged'.PHP_EOL;
}elseif($mode==='verify'){
    $f=json_decode(file_get_contents('/evidence/private-fixture.json'),true);$iid=(int)$f['invoice_id'];
    $p=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}sn_payments WHERE invoice_id=%d",$iid),ARRAY_A);
    $invoice=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}sn_invoices WHERE id=%d",$iid),ARRAY_A);
    if($p['status']!=='approved'||(float)$p['amount']!==5000.0||(float)$invoice['paid_total_amount']!==5000.0)throw new RuntimeException('Existing pending callback did not finalize exactly once');
    if((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}sn_payments WHERE invoice_id=%d",$iid))!==1)throw new RuntimeException('Duplicate receipt');
    foreach(['allowed','denied']as$name){$u=get_userdata($f['actors'][$name]['id']);if(!in_array('sn_financial',$u->roles,true)||!user_can($u,'sn_view_finance')||user_can($u,'manage_options'))throw new RuntimeException('Finance role/capability changed');}
    if(SN_Maintenance::settings()['enabled'])throw new RuntimeException('Test must restore disabled mode');
    $manifest=json_decode(file_get_contents('/evidence/candidate.manifest.json'),true);
    if(count($manifest['files'])!==130)throw new RuntimeException('Wrong ZIP members');
    foreach($manifest['files']as$name=>$digest){$relative=substr($name,strlen('sales-network-v4/'));if(hash_file('sha256',SN_PLUGIN_DIR.$relative)!==$digest)throw new RuntimeException('Installed runtime differs from exact ZIP');}
    if(is_dir(SN_PLUGIN_DIR.'tests')||is_dir(SN_PLUGIN_DIR.'scripts')||is_dir(SN_PLUGIN_DIR.'docs'))throw new RuntimeException('Development files installed');
    file_put_contents('/evidence/native-summary.json',wp_json_encode(['passed'=>true,'synthetic'=>true,'version'=>SN_VERSION,'real_gateway_calls'=>0,'real_email_sms_sent'=>false,'callback_receipts'=>1,'role_caps_preserved'=>true,'production_touched'=>false]));
    echo 'PASS original verifier finalizes once; roles preserved; mode restored'.PHP_EOL;
}else{throw new RuntimeException('Unknown fixture mode');}
