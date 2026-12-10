<?php
/** Real WordPress/WooCommerce notification entry points on a fresh synthetic DB. */
if (PHP_SAPI!=='cli' || !defined('SN_MAIL_TEST_SANDBOX') || SN_MAIL_TEST_SANDBOX!==true
    || WP_ENVIRONMENT_TYPE!=='local' || DB_HOST!=='mail-db:3306'
    || !preg_match('/^sn_mail_[a-f0-9]+_test$/D',DB_NAME)
    || !($GLOBALS['phpmailer'] instanceof SN_Native_Mail_Capture)) { throw new RuntimeException('Isolated mail fixture required'); }
function mail_financial_snapshot(): string {
    global $wpdb;$rows=[];
    foreach (['sn_invoices','sn_payments','sn_invoice_payment_stages','sn_wallets','sn_wallet_transactions'] as $name) {
        $rows[$name]=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}{$name} ORDER BY id",ARRAY_A);
        if($wpdb->last_error!=='')throw new RuntimeException('Synthetic snapshot failed');
    }
    return hash('sha256',wp_json_encode($rows));
}
$GLOBALS['sn_mail_checks']=0;$capture=$GLOBALS['phpmailer'];$failed=[];
function mail_native_ok($v,$label) { if(!$v)throw new RuntimeException('FAIL '.$label);++$GLOBALS['sn_mail_checks'];echo 'PASS '.$label.PHP_EOL; }
function mail_count():int { return count($GLOBALS['phpmailer']->deliveries); }
function mail_last():array { return end($GLOBALS['phpmailer']->deliveries); }
add_action('wp_mail_failed',static function($error)use(&$failed){$failed[]=$error->get_error_code();});
mail_native_ok(SN_VERSION==='2.0.252','actual plugin version loaded');
mail_native_ok(has_action('phpmailer_init',[SN_Placeholder_Email_Guard::class,'filter_recipients'])===PHP_INT_MAX,'actual bootstrap registers guard without loading a CRM page');
// Demonstrate the original failure using only the in-memory transport.
remove_action('phpmailer_init',[SN_Placeholder_Email_Guard::class,'filter_recipients'],PHP_INT_MAX);
try { $baseline=wp_mail('baseline@sn-customer.local','Before guard','Synthetic'); }
finally { SN_Placeholder_Email_Guard::register(); }
mail_native_ok($baseline===true && mail_last()['to']===[['baseline@sn-customer.local','']],'without guard the placeholder reaches capture, reproducing the regression');
$start=mail_count();
mail_native_ok(wp_mail('ordinary@example.invalid','Synthetic subject','Synthetic body'),'ordinary WordPress message succeeds through capture');
mail_native_ok(mail_count()===$start+1 && mail_last()['to']===[['ordinary@example.invalid','']],'ordinary recipient reaches capture unchanged');
foreach (['mobile@sn-customer.local','mobile@SN-CUSTOMER.LOCAL','Synthetic mobile <mobile@sn-customer.local>'] as $to) {
    $start=mail_count();$failures=count($failed);
    mail_native_ok(wp_mail($to,'Synthetic','Synthetic')===false,'placeholder-only WordPress call returns false');
    mail_native_ok(mail_count()===$start && count($failed)===$failures+1,'real preSend rejects before SMTP and uses standard WordPress failure event');
}
$start=mail_count();
mail_native_ok(wp_mail(['mobile@sn-customer.local','Real Person <real@example.invalid>'],'Mixed','Body'),'mixed array remains deliverable');
mail_native_ok(mail_count()===$start+1 && mail_last()['to']===[['real@example.invalid','Real Person']],'WordPress parsed real address and name survive');
mail_native_ok(wp_mail('mobile@sn-customer.local, second@example.invalid','Mixed string','Body'),'mixed comma-separated recipients remain deliverable');
mail_native_ok(mail_last()['to']===[['second@example.invalid','']],'only real recipient remains from mixed string');
foreach (["Cc: mobile@sn-customer.local, Copy <copy@example.invalid>\r\nBcc: mobile2@SN-CUSTOMER.LOCAL, Blind <blind@example.invalid>\r\nReply-To: reply@example.invalid",['Cc: mobile@sn-customer.local, Copy <copy@example.invalid>','Bcc: mobile2@SN-CUSTOMER.LOCAL, Blind <blind@example.invalid>','Reply-To: reply@example.invalid']] as $headers) {
    mail_native_ok(wp_mail('mobile3@sn-customer.local','Header test','Body',$headers),'Cc/Bcc real recipients survive empty To');
    $last=mail_last();mail_native_ok($last['to']===[] && $last['cc']===[['copy@example.invalid','Copy']] && $last['bcc']===[['blind@example.invalid','Blind']],'placeholder removed from To/Cc/Bcc independently');
    mail_native_ok($last['reply']===[['reply@example.invalid','']],'Reply-To is preserved');
}
foreach (['Cc: copy@sn-customer.local','Bcc: blind@SN-CUSTOMER.LOCAL'] as $header) {
    $start=mail_count();mail_native_ok(wp_mail('mobile@sn-customer.local','Synthetic','Body',$header)===false && mail_count()===$start,'all-placeholder envelope never reaches SMTP capture');
}
foreach (['user@sub.sn-customer.local','user@sn-customer.local.example.invalid','user@sn-customer.localhost','sn-customer.local@example.invalid'] as $to) {
    mail_native_ok(wp_mail($to,'Lookalike','Body') && mail_last()['to']===[[$to,'']],'similar domain remains an ordinary recipient');
}
// Exercise the unchanged mobile account creator and preserve login/Digits data.
$plugin=sn_bootstrap_plugin_instance(false);$creator=new ReflectionMethod($plugin,'get_or_create_customer_account');$creator->setAccessible(true);
$uid=$creator->invoke($plugin,'09120000000','Synthetic mobile customer');
mail_native_ok($uid>0,'unchanged CRM mobile account creator still succeeds');
global $wpdb;
$created=current_time('mysql');
$fixture_invoice=$wpdb->insert($wpdb->prefix.'sn_invoices',['invoice_code'=>'SYN-MAIL-1','seller_id'=>$uid,'customer_name'=>'Synthetic customer','customer_phone'=>'09120000000','status'=>'pre_invoice','invoice_status'=>'pre_invoice','payment_status'=>'pending_payment','payment_total_amount'=>10000,'final_total'=>10000,'paid_total_amount'=>2000,'remaining_amount'=>8000,'current_payment_stage'=>1,'created_at'=>$created,'updated_at'=>$created]);
$invoice_id=(int)$wpdb->insert_id;
$fixture_payment=$wpdb->insert($wpdb->prefix.'sn_payments',['invoice_id'=>$invoice_id,'payment_stage_no'=>1,'amount'=>2000,'status'=>'approved','pay_method'=>'card','created_at'=>$created,'updated_at'=>$created]);
$fixture_stage=$wpdb->insert($wpdb->prefix.'sn_invoice_payment_stages',['invoice_id'=>$invoice_id,'stage_no'=>1,'stage_type'=>'partial','requested_amount'=>10000,'status'=>'pending','created_at'=>$created,'updated_at'=>$created]);
mail_native_ok($fixture_invoice!==false && $fixture_payment!==false && $fixture_stage!==false,'nonempty synthetic invoice, payment and stage controls exist before notifications');
$known_password=wp_generate_password(24,false);wp_set_password($known_password,$uid);
$financial_before=mail_financial_snapshot();
$user=get_userdata($uid);$all_meta=get_user_meta($uid);
$start=mail_count();wp_mail($user->user_email,'Direct guard data check','Synthetic');
mail_native_ok(mail_count()===$start && get_user_meta($uid)===$all_meta,'direct guarded delivery preserves every customer metadata row');
// WooCommerce itself maintains these activity timestamps during profile/order events.
$activity_keys=['last_update'=>true,'wc_last_active'=>true];
$identity=[$user->user_login,$user->user_email,$user->user_pass,$user->roles,array_diff_key($all_meta,$activity_keys)];
mail_native_ok($user->user_email==='09120000000@sn-customer.local' && get_user_meta($uid,'digits_phone',true)==='09120000000','placeholder account email and Digits phone are not rewritten');
$start=mail_count();wp_new_user_notification($uid,null,'both');
mail_native_ok(mail_count()===$start+1 && mail_last()['to']===[['synthetic-admin@example.invalid','']],'WordPress new-user notification keeps admin mail and blocks only mobile recipient');
$start=mail_count();$reset=retrieve_password($user->user_login);
mail_native_ok(is_wp_error($reset) && mail_count()===$start,'WordPress password-reset email cannot reach placeholder transport');
$realuid=wp_insert_user(['user_login'=>'synthetic_real','user_email'=>'realuser@example.invalid','user_pass'=>wp_generate_password(24,false),'role'=>'customer']);
$start=mail_count();wp_new_user_notification($realuid,null,'user');
mail_native_ok(mail_count()===$start+1 && mail_last()['to']===[['realuser@example.invalid','']],'ordinary WordPress user notification still works');
$start=mail_count();mail_native_ok(retrieve_password('synthetic_real')===true && mail_count()===$start+1,'ordinary WordPress reset email still works');
// Actual WooCommerce trigger reads billing_email, then WC_Email::send -> wp_mail.
$emails=WC()->mailer()->get_emails();$email=$emails['WC_Email_Customer_Completed_Order'];$outcomes=[];
add_action('woocommerce_email_sent',static function($sent,$id)use(&$outcomes){if($id==='customer_completed_order')$outcomes[]=$sent;},10,2);
$orders=[];
foreach (['mobile@sn-customer.local','buyer@example.invalid'] as $address) {
    $order=wc_create_order(['customer_id'=>$uid]);$order->set_billing_email($address);$order->set_billing_first_name('Synthetic');$order->save();$orders[]=$order;
    $order=wc_get_order($order->get_id());$before=wp_json_encode($order->get_data());$start=mail_count();$email->trigger($order->get_id(),$order);
    mail_native_ok(mail_count()===$start+($address==='buyer@example.invalid'?1:0),'WooCommerce completed-order trigger filters only placeholder billing recipient');
    mail_native_ok(end($outcomes)===($address==='buyer@example.invalid'),'WooCommerce receives the honest mail success/failure outcome');
    $order=wc_get_order($order->get_id());if(wp_json_encode($order->get_data())!==$before){echo 'ORDER_CHANGED_KEYS '.wp_json_encode(array_keys(array_filter($order->get_data(),static fn($v,$k)=>wp_json_encode($v)!==wp_json_encode(json_decode($before,true)[$k]??null),ARRAY_FILTER_USE_BOTH))).PHP_EOL;}mail_native_ok(wp_json_encode($order->get_data())===$before,'WooCommerce billing, customer and order fields are unchanged by notification');
}
$start=mail_count();mail_native_ok($email->send('mobile@sn-customer.local, buyer@example.invalid','Mixed Woo','Synthetic','',[])===true && mail_count()===$start+1 && mail_last()['to']===[['buyer@example.invalid','']],'WooCommerce mixed recipients retain their real recipient');
$user=get_userdata($uid);
$identity_after=[$user->user_login,$user->user_email,$user->user_pass,$user->roles,array_diff_key(get_user_meta($uid),$activity_keys)];
mail_native_ok($identity_after===$identity,'customer login, password, roles and all Digits/billing metadata remain unchanged');
$authenticated=wp_authenticate($user->user_login,$known_password);mail_native_ok(!is_wp_error($authenticated) && $authenticated->ID===$uid,'WordPress phone-username password authentication still works');
$start=mail_count();mail_native_ok(wp_mail('after@example.invalid','After rejection','Body') && mail_count()===$start+1,'global WordPress mailer remains usable after blocked notifications');
mail_native_ok(mail_financial_snapshot()===$financial_before,'invoice, payment, stage, wallet and commission rows remain unchanged');
file_put_contents('/evidence/native-mail-summary.json',wp_json_encode(['passed'=>true,'assertions'=>$GLOBALS['sn_mail_checks'],'wordpress'=>get_bloginfo('version'),'woocommerce'=>WC_VERSION,'php'=>PHP_VERSION,'plugin'=>SN_VERSION,'synthetic'=>true,'real_mail_sent'=>false,'production_touched'=>false,'smtp_transport'=>'in-memory capture only'],JSON_PRETTY_PRINT));
echo 'MAIL_NATIVE_TOTAL '.$GLOBALS['sn_mail_checks'].PHP_EOL;
