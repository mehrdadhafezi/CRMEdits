<?php
/** A real renamed-login plugin, isolated synthetic WordPress only. */
if(PHP_SAPI!=='cli'||!defined('SN_MAINTENANCE_TEST_SANDBOX')||!SN_MAINTENANCE_TEST_SANDBOX
 ||WP_ENVIRONMENT_TYPE!=='local'||DB_HOST!=='maintenance-db:3306'
 ||!preg_match('/^sn_maintenance_[a-f0-9]+_test$/D',DB_NAME)||realpath(ABSPATH)!=='/var/www/html'
 ||file_exists('/home/payasetareh'))throw new RuntimeException('Synthetic renamed login target required');
$mode=$args[0]??'';
if(!is_plugin_active('wps-hide-login/wps-hide-login.php')||!class_exists('WPS\WPS_Hide_Login\Plugin'))throw new RuntimeException('Real renamed login plugin required');
if($mode==='baseline'){
 if(SN_VERSION!=='2.0.253')throw new RuntimeException('Installed baseline required');
 update_option(SN_Maintenance::OPTION,['enabled'=>true,'users'=>[],'message'=>'Synthetic maintenance login regression'],false);
 file_put_contents('/evidence/renamed-baseline.private.json',wp_json_encode(['url'=>wp_login_url(),'version'=>SN_VERSION]));
}elseif($mode==='candidate'){
 if(SN_VERSION!=='2.0.254'||SN_Maintenance::settings()['enabled'])throw new RuntimeException('Disabled candidate required before reenabling');
 global$wpdb;$f=json_decode(file_get_contents('/evidence/private-fixture.json'),true);
 $page=(int)get_option('sn_financial_panel_page_id',0);if($page<1)$page=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Synthetic finance','post_content'=>'[sn_financial_panel]']);
 $post=get_post($page);wp_update_post(['ID'=>$page,'post_content'=>$post->post_content.' [sn_renamed_identity]']);update_option('sn_financial_panel_page_id',$page);
 $rows=[];foreach(['sn_invoices','sn_invoice_items','sn_invoice_payment_stages','sn_payments','sn_wallets','sn_wallet_transactions']as$t){$rows[$t]=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}{$t} ORDER BY id",ARRAY_A);if($wpdb->last_error)throw new RuntimeException('Snapshot failed');}
 file_put_contents('/evidence/renamed-candidate.private.json',wp_json_encode(['url'=>wp_login_url(),'version'=>SN_VERSION,'finance_url'=>get_permalink($page),'snapshot'=>hash('sha256',wp_json_encode($rows))]));
}elseif($mode==='verify'){
 if(SN_VERSION!=='2.0.254'||SN_Maintenance::settings()['enabled'])throw new RuntimeException('Candidate must end disabled');
 global$wpdb;$f=json_decode(file_get_contents('/evidence/renamed-candidate.private.json'),true);$rows=[];
 foreach(['sn_invoices','sn_invoice_items','sn_invoice_payment_stages','sn_payments','sn_wallets','sn_wallet_transactions']as$t){$rows[$t]=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}{$t} ORDER BY id",ARRAY_A);if($wpdb->last_error)throw new RuntimeException('Snapshot failed');}
 if(hash('sha256',wp_json_encode($rows))!==$f['snapshot'])throw new RuntimeException('Renamed login changed financial rows');
 echo 'PASS renamed login preserves financial rows'.PHP_EOL;
}else{throw new RuntimeException('Unknown renamed fixture phase');}
