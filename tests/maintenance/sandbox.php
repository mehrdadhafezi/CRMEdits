<?php
/** Only mounted into a newly created, internal-network synthetic test site. */
if (!defined('SN_MAINTENANCE_TEST_SANDBOX') || SN_MAINTENANCE_TEST_SANDBOX !== true
    || WP_ENVIRONMENT_TYPE !== 'local' || DB_HOST !== 'maintenance-db:3306'
    || !preg_match('/^sn_maintenance_[a-f0-9]+_test$/D', DB_NAME) || file_exists('/home/payasetareh')) {
    throw new RuntimeException('Fresh isolated maintenance test site required');
}
add_filter('pre_wp_mail', static fn()=>false);
add_filter('pre_http_request', static function($pre,$args,$url) {
    if ($url === 'https://gateway.zibal.ir/v1/verify') {
        $body=json_decode($args['body']??'',true);
        if (($body['trackId']??0) !== 97531001) { return new WP_Error('synthetic_gateway','Unknown synthetic payment'); }
        return ['response'=>['code'=>200],'headers'=>[], 'body'=>wp_json_encode(['result'=>100,'status'=>1,'amount'=>50000,'refNumber'=>'SYN-MAINTENANCE-REF','orderId'=>'SYN-MAINTENANCE/1'])];
    }
    return new WP_Error('synthetic_external_blocked','External network disabled');
},1,3);
add_action('wp_ajax_sn_maintenance_test_probe', static function(){
    check_ajax_referer('sn_maintenance_test','nonce');
    if (!current_user_can('read')) { wp_send_json_error('denied',403); }
    wp_send_json_success(['id'=>get_current_user_id()]);
});

add_shortcode('sn_maintenance_test_nonce',static fn()=>'<span id="synthetic-nonce">'.esc_html(wp_create_nonce('sn_maintenance_test')).'</span>');

add_action('init',static function(){
 if(!headers_sent())header('X-Synthetic-Script: '.basename((string)($_SERVER['SCRIPT_FILENAME']??'')));
},-2000);
add_shortcode('sn_renamed_identity',static fn()=>'<script type="application/json" id="synthetic-login-identity">'.wp_json_encode(['id'=>get_current_user_id(),'nonce'=>wp_create_nonce('sn_public'),'logout'=>html_entity_decode(wp_logout_url(wp_login_url()),ENT_QUOTES,'UTF-8')]).'</script>');
