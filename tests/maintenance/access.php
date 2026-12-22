<?php
/** No WordPress bootstrap, database, network or operational data. */
if (PHP_SAPI !== 'cli') { exit(1); }
$stub = sys_get_temp_dir().'/sn-maintenance-'.bin2hex(random_bytes(6)).'/';
mkdir($stub.'wp-admin',0700,true);
foreach (['wp-login.php','wp-admin/admin-post.php','index.php'] as $name) { file_put_contents($stub.$name,'<?php'); }
register_shutdown_function(static function()use($stub){foreach(['wp-login.php','wp-admin/admin-post.php','index.php']as$n)unlink($stub.$n);rmdir($stub.'wp-admin');rmdir($stub);});
define('ABSPATH',$stub);
class WP_User {public int $ID;public array $caps;public function __construct($id,$caps=[]){$this->ID=$id;$this->caps=$caps;}public function exists(){return isset($GLOBALS['users'][$this->ID]);}}
class WP_Error {public $code;public $message;public $data;public function __construct($c,$m='',$d=[]){$this->code=$c;$this->message=$m;$this->data=$d;}}
class MaintenanceResponse extends RuntimeException {public $status;public $body;public function __construct($s,$b){$this->status=$s;$this->body=$b;parent::__construct('Synthetic response');}}
$GLOBALS['options']=[];$GLOBALS['users']=[1=>new WP_User(1,['manage_options'=>true]),2=>new WP_User(2,['read'=>true,'sn_view_finance'=>true]),3=>new WP_User(3,['read'=>true,'sn_view_finance'=>true]),4=>new WP_User(4,['read'=>true]),5=>new WP_User(5,['read'=>true])];$GLOBALS['current']=0;$GLOBALS['ajax']=false;$GLOBALS['admin']=false;$GLOBALS['hooks']=[];
function get_option($n,$d=false){return $GLOBALS['options'][$n]??$d;}function get_user_by($k,$id){return $GLOBALS['users'][$id]??false;}function wp_get_current_user(){return get_user_by('id',$GLOBALS['current'])?:new WP_User(0);}function user_can($u,$c){return !empty($u->caps[$c]);}function current_user_can($c){return user_can(wp_get_current_user(),$c);}function get_current_user_id(){return $GLOBALS['current'];}function is_user_logged_in(){return $GLOBALS['current']>0;}function wp_unslash($s){return stripslashes($s);}function is_admin(){return $GLOBALS['admin'];}function wp_doing_ajax(){return $GLOBALS['ajax'];}function nocache_headers(){}function status_header($s){}function wp_parse_url($u,$part){return parse_url($u,$part);}function rest_url(){return 'http://synthetic.invalid/wp-json/';}function trailingslashit($s){return rtrim($s,'/').'/';}function untrailingslashit($s){return rtrim($s,'/');}function get_permalink($id){return $GLOBALS['links'][$id]??false;}function home_url($p=''){return 'http://synthetic.invalid'.$p;}function wp_login_url($r='',$a=false){return $GLOBALS['wordpress_login_url']??'http://synthetic.invalid/wp-login.php';}function sn_crm_login_url(){return 'http://synthetic.invalid/crm-login/';}function wp_logout_url($r=''){return 'http://synthetic.invalid/wp-login.php?action=logout';}function esc_html($s){return htmlspecialchars($s,ENT_QUOTES,'UTF-8');}function esc_url($s){return htmlspecialchars($s,ENT_QUOTES,'UTF-8');}function wp_die($b,$t='',$a=[]){throw new MaintenanceResponse($a['response']??500,$b);}function wp_send_json($b,$s=200){throw new MaintenanceResponse($s,$b);}function check_admin_referer($a){if(empty($GLOBALS['nonce']))throw new MaintenanceResponse(403,'nonce');}function sanitize_textarea_field($v){return strip_tags($v);}function add_action($n,$cb,$p=10,$a=1){$GLOBALS['hooks'][$n][]=[$cb,$p,$a];}function add_filter(...$a){add_action(...$a);}
$GLOBALS['callback_count']=0;function sn_bootstrap_plugin_instance($r=false){return new class{function handle_zarinpal_callback(){$GLOBALS['callback_count']++;throw new MaintenanceResponse(302,'existing callback only');}};}
$root=getenv('SN_MAINTENANCE_SOURCE')?:dirname(__DIR__,2);
require $root.'/includes/class-sn-maintenance.php';
$checks=0;function ok($c,$label){global$checks;if(!$c)throw new RuntimeException('FAIL '.$label);$checks++;echo 'PASS '.$label.PHP_EOL;}
function request_case($path='/',array$get=[],array$post=[],$script='index.php',$ajax=false,$admin=false){$_GET=$get;$_POST=$post;$_REQUEST=array_merge($get,$post);$_SERVER=['REQUEST_URI'=>$path,'SCRIPT_FILENAME'=>ABSPATH.$script,'REQUEST_METHOD'=>$post?'POST':'GET'];$GLOBALS['ajax']=$ajax;$GLOBALS['admin']=$admin;}
function denied($fn,$status,$label){try{$fn();ok(false,$label);}catch(MaintenanceResponse$e){ok($e->status===$status,$label);return$e;}}
SN_Maintenance::register();SN_Maintenance::register();ok(count($GLOBALS['hooks']['init'])===1 && $GLOBALS['hooks']['init'][0][1]===-1000,'early guard is registered exactly once');
ok(isset($GLOBALS['hooks']['set_auth_cookie'],$GLOBALS['hooks']['send_auth_cookies'],$GLOBALS['hooks']['rest_pre_dispatch']),'cookie and REST routes are covered');
request_case();ok(SN_Maintenance::allowed() && SN_Maintenance::guard_request()===null,'default is disabled and normal requests stay unchanged');
$original=serialize($GLOBALS['users']);$GLOBALS['options'][SN_Maintenance::OPTION]=['enabled'=>true,'users'=>[2,'2',-3,[],0,'invalid']];
ok(SN_Maintenance::settings()['users']===[2],'allowlist is unique positive scalar identifiers only');
foreach([0=>false,1=>true,2=>true,3=>false,4=>false,5=>false,99=>false]as$id=>$expected){$GLOBALS['current']=$id;ok(SN_Maintenance::allowed()===$expected,'explicit user permission '.$id);}
$GLOBALS['current']=0;
$error=new WP_Error('bad_password');ok(SN_Maintenance::authenticate($error,'','')===$error,'existing authentication errors are preserved');
ok(SN_Maintenance::authenticate($GLOBALS['users'][2],'','')===$GLOBALS['users'][2],'allowed account authenticates normally');
ok(SN_Maintenance::authenticate($GLOBALS['users'][3],'','') instanceof WP_Error,'another finance user is not automatically admitted');
ok(!SN_Maintenance::auth_cookies(true,1,1,3,'auth','synthetic'),'manual cookie creation cannot admit denied account');
ok(SN_Maintenance::auth_cookies(true,1,1,2,'auth','synthetic'),'allowed cookie creation is preserved');
ok(!SN_Maintenance::auth_cookies(false,1,1,2,'auth','synthetic'),'upstream cookie denial cannot be overridden');
ok(SN_Maintenance::auth_cookies(true,0,0,0,'',''),'logout can clear denied users cookies');
SN_Maintenance::cookie_target('',1,1,3,'auth');ok(!SN_Maintenance::auth_cookies(true),'legacy single-argument cookie hook denies unlisted account');
SN_Maintenance::cookie_target('',1,1,2,'auth');ok(SN_Maintenance::auth_cookies(true),'legacy single-argument cookie hook permits selected account');
ok(SN_Maintenance::auth_cookies(true),'legacy cookie clearing stays possible after login decision');
foreach([['/private/',[],[], 'index.php',false,false],['/invoice/',['invoice'=>'SYN','access_token'=>'synthetic'],[],'index.php',false,false],['/wp-admin/',[],[],'index.php',false,true],['/wp-admin/admin-ajax.php',[],['action'=>'sn_mis_view'],'index.php',true,true],['/wp-admin/admin-post.php',[],['action'=>'sn_maintenance_save'],'wp-admin/admin-post.php',false,true],['/xmlrpc.php',[],[],'index.php',false,false]]as$i=>$case){request_case(...$case);denied([SN_Maintenance::class,'guard_request'],503,'blocked route '.$i);}
request_case('/?sn_maintenance=0',['sn_maintenance'=>'0']);denied([SN_Maintenance::class,'guard_request'],503,'query parameter cannot disable maintenance');
$GLOBALS['current']=4;request_case('/panel/');denied([SN_Maintenance::class,'guard_request'],503,'existing login session is blocked immediately');
$GLOBALS['current']=2;ok(SN_Maintenance::guard_request()===null,'selected finance user keeps access');
$sentinel=new WP_Error('original');ok(SN_Maintenance::guard_rest($sentinel,null,null)===$sentinel,'allowed user does not bypass original REST permission error');
$GLOBALS['current']=0;$e=SN_Maintenance::guard_rest(null,null,null);ok($e instanceof WP_Error && $e->data['status']===503,'REST data is blocked before dispatch');
request_case('/wp-json/wp/v2/users');ok(SN_Maintenance::guard_request()===null,'REST authentication is deferred to the real REST dispatch guard');denied([SN_Maintenance::class,'guard_front'],503,'forged REST-looking URL cannot fall through to a normal page');
request_case('/wp-json/wp/v2/users',['action'=>'sn_sensitive']);denied([SN_Maintenance::class,'guard_request'],503,'mixed REST action does not bypass early guard');
request_case('/wp-login.php',[],[],'wp-login.php');ok(SN_Maintenance::guard_request()===null,'WordPress sign-in remains reachable');
request_case('/wp-login.php',['action'=>'register'],[],'wp-login.php');denied([SN_Maintenance::class,'guard_request'],503,'registration is closed');
request_case('/wp-admin/admin-post.php',[],['action'=>'sn_unified_login'],'wp-admin/admin-post.php',false,true);ok(SN_Maintenance::guard_request()===null,'existing staff login handler remains reachable');
denied(static fn()=>SN_Maintenance::assert_login($GLOBALS['users'][3]),503,'staff login target is checked after credential validation');
ok(SN_Maintenance::assert_login($GLOBALS['users'][2])===null,'selected staff login target is admitted');
foreach(['sn_customer_portal_send_otp','sn_customer_portal_verify_otp']as$action){request_case('/wp-admin/admin-ajax.php',[],['action'=>$action],'index.php',true,true);ok(SN_Maintenance::guard_request()===null,'existing OTP handler is reachable: '.$action);denied(static fn()=>SN_Maintenance::assert_login($GLOBALS['users'][5]),503,'OTP target permission is required: '.$action);}
$GLOBALS['options']['sn_login_page_id']=10;$GLOBALS['links'][10]='http://synthetic.invalid/crm-login/';request_case('/crm-login/');ok(SN_Maintenance::guard_request()===null && SN_Maintenance::guard_front()===null,'existing CRM login page is reused');
foreach([['page_id'=>'99'],['page_id'=>['10']],['action'=>'sn_secret'],['rest_route'=>'/private']]as$q){request_case('/crm-login/',$q);if(isset($q['rest_route']))denied([SN_Maintenance::class,'guard_front'],503,'fake REST query cannot open a page');else denied([SN_Maintenance::class,'guard_request'],503,'login query cannot select another route '.json_encode(array_keys($q)));}
$GLOBALS['links'][10]='http://synthetic.invalid/?page_id=10';request_case('/',['page_id'=>'10']);ok(SN_Maintenance::guard_request()===null,'plain permalink login is supported');request_case('/',['page_id'=>'99']);denied([SN_Maintenance::class,'guard_request'],503,'plain permalink cannot select another page');
$GLOBALS['current']=4;$GLOBALS['links'][10]='http://synthetic.invalid/crm-login/';request_case('/crm-login/');denied([SN_Maintenance::class,'guard_request'],503,'entry pages do not expose an already signed-in denied user panel');
$GLOBALS['current']=0;request_case('/return/',['sn_callback'=>'1','invoice_id'=>'101','trackId'=>'synthetic']);denied([SN_Maintenance::class,'guard_request'],302,'callback dispatch invokes only the existing verifier');ok($GLOBALS['callback_count']===1,'callback is dispatched exactly once');
foreach([['sn_callback'=>'1','invoice_id'=>'101','action'=>'sn_secret'],['sn_callback'=>'1','invoice_id'=>['101']],['sn_callback'=>'1','invoice_id'=>'-1']]as$get){request_case('/private/',$get);denied([SN_Maintenance::class,'guard_request'],503,'forged callback cannot exempt a whole request');}ok($GLOBALS['callback_count']===1,'forged callbacks never reach the verifier');
request_case('/wp-admin/admin-ajax.php',['sn_callback'=>'1','invoice_id'=>'101'],['action'=>'sn_secret'],'index.php',true,true);denied([SN_Maintenance::class,'guard_request'],503,'AJAX callback flag cannot open an unrelated handler');
$GLOBALS['current']=2;denied([SN_Maintenance::class,'save'],403,'selected employee cannot administer maintenance');
$GLOBALS['current']=1;$GLOBALS['nonce']=false;denied([SN_Maintenance::class,'save'],403,'administrator save requires nonce');
$GLOBALS['nonce']=true;request_case('/wp-admin/admin-post.php',[],['operation'=>'unexpected'],'wp-admin/admin-post.php',false,true);denied([SN_Maintenance::class,'save'],400,'unexpected settings operation is rejected');
ok(serialize($GLOBALS['users'])===$original,'allowlist changes no account role capability or financial permission');
$source=file_get_contents($root.'/sales-network.php');ok(strpos($source,'SN_Maintenance::register()')<strpos($source,'SN_MIS_HTTP::is_request()'),'maintenance registers before lightweight MIS early return');
echo 'MAINTENANCE_UNIT_TOTAL '.$checks.PHP_EOL;
