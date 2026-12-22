<?php
/** Code-only upgrade/rollback on a new local database; never a customer clone. */
if(PHP_SAPI!=='cli'||!defined('SN_MAINTENANCE_TEST_SANDBOX')||!SN_MAINTENANCE_TEST_SANDBOX
 ||WP_ENVIRONMENT_TYPE!=='local'||DB_HOST!=='maintenance-db:3306'
 ||!preg_match('/^sn_maintenance_[a-f0-9]+_test$/D',DB_NAME)||realpath(ABSPATH)!=='/var/www/html'
 ||file_exists('/home/payasetareh'))throw new RuntimeException('Wrong lifecycle sandbox');
global $wpdb;
$phase=$args[0]??'';
if($phase==='baseline'){
 if(SN_VERSION!=='2.0.253'||!class_exists('SN_Maintenance')||get_option('sn_maintenance_settings',null)!==null)throw new RuntimeException('Fresh 253 baseline required');
 echo 'PASS maintenance default-off on installed 253 baseline'.PHP_EOL;return;
}
function ml_digest():string{
 global$wpdb;$rows=[];
 foreach(['sn_invoices','sn_invoice_items','sn_invoice_payment_stages','sn_payments','sn_wallets','sn_wallet_transactions','sn_project_memberships']as$t){$rows[$t]=$wpdb->get_results("SELECT * FROM {$wpdb->prefix}{$t} ORDER BY id",ARRAY_A);if($wpdb->last_error)throw new RuntimeException('Lifecycle snapshot failed');}
 $f=json_decode(file_get_contents('/evidence/private-fixture.json'),true);
 foreach($f['actors']as$a){$rows['actors'][$a['id']]=get_user_meta($a['id'],$wpdb->prefix.'capabilities',true);}
 $rows['settings']=get_option('sn_maintenance_settings');return hash('sha256',wp_json_encode($rows));
}
if($phase==='snapshot'){
 if(SN_VERSION!=='2.0.254')throw new RuntimeException('Candidate required');
 $f=json_decode(file_get_contents('/evidence/private-fixture.json'),true);$s=SN_Maintenance::settings();$s['enabled']=true;$s['users']=[$f['actors']['allowed']['id']];update_option(SN_Maintenance::OPTION,$s,false);
 file_put_contents('/evidence/private-lifecycle.json',wp_json_encode(['digest'=>ml_digest()]));
}elseif(in_array($phase,['rollback','restored'],true)){
 $version=$phase==='rollback'?'2.0.253':'2.0.254';if(SN_VERSION!==$version)throw new RuntimeException('Unexpected lifecycle version');
 $saved=json_decode(file_get_contents('/evidence/private-lifecycle.json'),true);if(ml_digest()!==$saved['digest'])throw new RuntimeException('Code swap changed data, settings or permissions');
 if($phase==='rollback'&&!class_exists('SN_Maintenance'))throw new RuntimeException('Rollback must restore the baseline maintenance class');
 if($phase==='restored'){$s=SN_Maintenance::settings();if(!$s['enabled'])throw new RuntimeException('Maintenance choice lost');$s['enabled']=false;update_option(SN_Maintenance::OPTION,$s,false);}
}else{throw new RuntimeException('Unknown lifecycle phase');}
echo 'PASS code-only '.$phase.' preserves financial rows, membership, capabilities and settings'.PHP_EOL;
