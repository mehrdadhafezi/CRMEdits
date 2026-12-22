<?php
/** Supplement the existing suite; all prior 64 access assertions still run. */
require __DIR__.'/access.php';
$start=$checks;$GLOBALS['current']=0;
$GLOBALS['wordpress_login_url']='http://synthetic.invalid/synthetic-sign-in/';
request_case('/synthetic-sign-in/');
ok(SN_Maintenance::guard_request()===null,'filtered WordPress login route reaches the existing login handler');
ok(SN_Maintenance::guard_front()===null,'filtered login form remains available before authentication');
request_case('/synthetic-sign-in/',[],['log'=>'synthetic-admin','pwd'=>'synthetic-password','redirect_to'=>'/wp-admin/']);
ok(SN_Maintenance::guard_request()===null,'filtered login credential POST reaches normal authentication');
foreach(['register','lostpassword','sn_secret']as$action){request_case('/synthetic-sign-in/',['action'=>$action]);denied([SN_Maintenance::class,'guard_request'],503,'filtered route does not open action '.$action);}
foreach([['page_id'=>'99'],['rest_route'=>'/wp/v2/users'],['wc-ajax'=>'checkout'],['sn_callback'=>'1','invoice_id'=>'101'],['action'=>['login']]]as$query){request_case('/synthetic-sign-in/',$query);denied([SN_Maintenance::class,'guard_request'],503,'filtered login query cannot switch to another handler');}
request_case('/another-page/',['redirect_to'=>'/synthetic-sign-in/']);denied([SN_Maintenance::class,'guard_request'],503,'login URL in a query does not exempt another page');
$GLOBALS['wordpress_login_url']='https://another.invalid/private/';request_case('/private/');denied([SN_Maintenance::class,'guard_request'],503,'external filtered login host cannot exempt a local page');
$GLOBALS['wordpress_login_url']='http://synthetic.invalid/';request_case('/');denied([SN_Maintenance::class,'guard_request'],503,'a bare homepage is not a WordPress login exemption');
$GLOBALS['wordpress_login_url']='http://synthetic.invalid/?synthetic-sign-in=';request_case('/',['synthetic-sign-in'=>'']);ok(SN_Maintenance::guard_request()===null,'fixed-query renamed login works without pretty permalinks');
request_case('/',['synthetic-sign-in'=>'different']);denied([SN_Maintenance::class,'guard_request'],503,'fixed login query cannot be replaced');
request_case('/',['synthetic-sign-in'=>'','page_id'=>'99']);denied([SN_Maintenance::class,'guard_request'],503,'fixed login query cannot expose another page');
$GLOBALS['wordpress_login_url']='http://synthetic.invalid/subdir/synthetic-sign-in/';request_case('/subdir/synthetic-sign-in/');ok(SN_Maintenance::guard_request()===null,'renamed login supports a subdirectory');
$GLOBALS['current']=4;request_case('/subdir/synthetic-sign-in/');ok(SN_Maintenance::guard_request()===null,'a denied existing session can reach the WordPress reauthentication form');
ok(($_REQUEST['action']??'')==='login','denied existing session uses the normal login action before renamed-plugin redirects');
ok(SN_Maintenance::authenticate($GLOBALS['users'][4],'','') instanceof WP_Error,'renamed route still rejects unlisted valid user');
ok(SN_Maintenance::authenticate($GLOBALS['users'][1],'','')===$GLOBALS['users'][1],'administrator target stays valid on renamed login');
ok(SN_Maintenance::authenticate($GLOBALS['users'][2],'','')===$GLOBALS['users'][2],'selected target stays valid on renamed login');
echo 'RENAMED_LOGIN_TOTAL '.($checks-$start).PHP_EOL;
