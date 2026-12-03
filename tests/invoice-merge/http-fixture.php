<?php
/** Private disposable HTTP sessions, never usable outside the synthetic local site. */
if(PHP_SAPI!=='cli'||!defined('SN_MERGE_TEST_SANDBOX')||!SN_MERGE_TEST_SANDBOX||wp_get_environment_type()!=='local'||getenv('SN_INVOICE_MERGE_LOCAL')!=='YES'||!preg_match('/^sn_case_[a-f0-9]+_test$/D',DB_NAME))throw new RuntimeException('Synthetic HTTP target required');
global $wpdb;$actors=[];
foreach([201,202] as $id){
    $wpdb->insert($wpdb->users,['ID'=>$id,'user_login'=>'synthetic_merge_'.$id,'user_pass'=>wp_hash_password(wp_generate_password(40)),'user_nicename'=>'synthetic-merge-'.$id,'user_email'=>'synthetic-'.$id.'@example.invalid','display_name'=>'Synthetic seller '.$id,'user_registered'=>current_time('mysql')]);
    clean_user_cache($id);$u=new WP_User($id);$u->set_role('sn_seller');
}
foreach([1,201,202] as $id){
    $cookie=wp_generate_auth_cookie($id,time()+600,'logged_in');$_COOKIE[LOGGED_IN_COOKIE]=$cookie;wp_set_current_user($id);
    $actors[(string)$id]=['cookie_name'=>LOGGED_IN_COOKIE,'cookie'=>$cookie,'public_nonce'=>wp_create_nonce('sn_public'),'admin_nonce'=>wp_create_nonce('sn_admin')];
}
unset($_COOKIE[LOGGED_IN_COOKIE]);wp_set_current_user(0);
$tokens=[];foreach($wpdb->get_results("SELECT invoice_code,access_token FROM {$wpdb->prefix}sn_invoices WHERE id IN (101,102,103)",ARRAY_A) as $row)$tokens[$row['invoice_code']]=$row['access_token'];
$result=['actors'=>$actors,'anonymous_nonce'=>wp_create_nonce('sn_public'),'tokens'=>$tokens,'synthetic'=>true];
file_put_contents('/evidence/http-fixture.private.json',wp_json_encode($result));chmod('/evidence/http-fixture.private.json',0600);
