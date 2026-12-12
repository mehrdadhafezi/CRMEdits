<?php
if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/class-sn-invoice-merge-projection.php';

/** Audited identity overlay. Original invoices, receipts, approvals and entitlements are never re-keyed. */
final class SN_Invoice_Merge
{
    public const SCHEMA = '2026-12-03-canonical-merge-v1';
    private const TABLES = ['groups','sources','events','audit'];
    private static array $lookup = [];
    private static array $members = [];
    private static array $column_cache = [];

    public static function clear_cache(): void { self::$lookup=[];self::$members=[]; }

    private static function table(string $suffix): string
    {
        global $wpdb;
        $name = $wpdb->prefix . 'sn_invoice_merge_' . $suffix;
        if (!in_array($suffix, self::TABLES, true) || !preg_match('/^[a-zA-Z0-9_]+$/D', $name)) { throw new RuntimeException('Invalid merge storage'); }
        return $name;
    }

    private static function rows(string $sql, array $args = []): array
    {
        global $wpdb;
        $result = $wpdb->get_results($args ? $wpdb->prepare($sql, ...$args) : $sql, ARRAY_A);
        if (!is_array($result) || $wpdb->last_error !== '') { throw new RuntimeException('خواندن کامل سابقه ادغام ممکن نشد؛ عملیات مالی متوقف است.'); }
        return $result;
    }

    private static function must($result): void
    {
        if ($result === false) { throw new RuntimeException('ثبت امن ادغام کامل نشد.'); }
    }

    public static function installed(): bool
    {
        if (!function_exists('get_option') || get_option('sn_invoice_merge_schema') !== self::SCHEMA) { return false; }
        return true;
    }

    private static function operator(bool $mutation=true): void
    {
        if (($mutation && (!defined('SN_INVOICE_MERGE_OPERATOR_ENABLED') || SN_INVOICE_MERGE_OPERATOR_ENABLED !== true))
            || !function_exists('current_user_can') || !current_user_can('manage_options') || get_current_user_id() < 1) {
            throw new RuntimeException('ابزار ادغام غیرفعال است؛ مجوز صریح اپراتور و دسترسی مدیر لازم است.');
        }
    }

    /** Explicit operator action only; never attached to activation, init or an HTTP handler. */
    public static function install(): void
    {
        self::operator(); global $wpdb;
        $collate = $wpdb->get_charset_collate();
        $definitions = [
            'groups'=>"id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, canonical_invoice_id BIGINT UNSIGNED NOT NULL,
                customer_wp_id BIGINT UNSIGNED NOT NULL, state VARCHAR(30) NOT NULL, epoch CHAR(64) NOT NULL,
                historical_stage_cutoff INT UNSIGNED NOT NULL, face DECIMAL(18,2) NOT NULL,
                imported_paid DECIMAL(18,2) NOT NULL, spec_hash CHAR(64) NOT NULL, snapshot_hash CHAR(64) NOT NULL,
                snapshot_json LONGTEXT NOT NULL, spec_json LONGTEXT NOT NULL, backup_hash CHAR(64) NOT NULL,
                actor_user_id BIGINT UNSIGNED NOT NULL, reason TEXT NOT NULL, created_at DATETIME NOT NULL,
                PRIMARY KEY(id), UNIQUE KEY canonical_invoice(canonical_invoice_id)",
            'sources'=>"source_invoice_id BIGINT UNSIGNED NOT NULL, canonical_invoice_id BIGINT UNSIGNED NOT NULL,
                merge_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(source_invoice_id), KEY canonical_invoice(canonical_invoice_id), KEY merge_id(merge_id)",
            'events'=>"id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, merge_id BIGINT UNSIGNED NOT NULL,
                event_key VARCHAR(100) NOT NULL, original_invoice_id BIGINT UNSIGNED NOT NULL,
                original_payment_id BIGINT UNSIGNED DEFAULT NULL, original_stage_id BIGINT UNSIGNED NOT NULL,
                original_seller_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(30) NOT NULL, amount DECIMAL(18,2) NOT NULL,
                counted TINYINT UNSIGNED NOT NULL, event_at DATETIME NOT NULL, event_json LONGTEXT NOT NULL,
                PRIMARY KEY(id), UNIQUE KEY original_event(event_key), KEY merge_id(merge_id), KEY original_invoice(original_invoice_id)",
            'audit'=>"id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, merge_id BIGINT UNSIGNED NOT NULL,
                actor_user_id BIGINT UNSIGNED NOT NULL, action VARCHAR(40) NOT NULL, reason TEXT NOT NULL,
                evidence_json LONGTEXT NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY(id), KEY merge_id(merge_id)",
        ];
        foreach ($definitions as $key=>$columns) {
            $table = self::table($key);
            self::must($wpdb->query("CREATE TABLE IF NOT EXISTS {$table} ({$columns}) ENGINE=InnoDB {$collate}"));
            $engine = $wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table));
            if (strtolower((string)$engine) !== 'innodb') { throw new RuntimeException('Merge tables must be InnoDB'); }
            $required = ['groups'=>['snapshot_hash','spec_json','epoch','backup_hash'], 'sources'=>['source_invoice_id','canonical_invoice_id','merge_id'],
                'events'=>['event_key','event_json','original_invoice_id','counted'], 'audit'=>['actor_user_id','evidence_json','merge_id']][$key];
            if (array_diff($required, (array)$wpdb->get_col("SHOW COLUMNS FROM {$table}",0))) { throw new RuntimeException('Existing merge schema is incompatible'); }
            $indexes=self::rows("SHOW INDEX FROM {$table}");$unique=[];
            foreach($indexes as $index)if((int)$index['Non_unique']===0)$unique[$index['Key_name']][(int)$index['Seq_in_index']]=$index['Column_name'];
            $expected=['groups'=>['PRIMARY'=>['id'],'canonical_invoice'=>['canonical_invoice_id']],
                'sources'=>['PRIMARY'=>['source_invoice_id']],'events'=>['PRIMARY'=>['id'],'original_event'=>['event_key']],
                'audit'=>['PRIMARY'=>['id']]][$key];
            foreach($expected as $name=>$columns){$actual=$unique[$name]??[];ksort($actual);if(array_values($actual)!==$columns)throw new RuntimeException('Required unique merge index missing');}
        }
        update_option('sn_invoice_merge_schema', self::SCHEMA, false);
        self::clear_cache();
    }

    public static function group(int $invoice_id, bool $current_read=false): ?array
    {
        if ($invoice_id < 1 || !self::installed()) { return null; }
        if(!$current_read && array_key_exists($invoice_id,self::$lookup))return self::$lookup[$invoice_id];
        $groups = self::table('groups'); $sources = self::table('sources');
        $rows = self::rows("SELECT g.* FROM {$groups} g LEFT JOIN {$sources} s ON s.merge_id=g.id AND s.source_invoice_id=%d WHERE g.canonical_invoice_id=%d OR s.source_invoice_id=%d".($current_read?' LOCK IN SHARE MODE':''), [$invoice_id,$invoice_id,$invoice_id]);
        if (count($rows)>1) { throw new RuntimeException('هویت ادغام مبهم است؛ عملیات مالی متوقف شد.'); }
        if(!$current_read)self::$lookup[$invoice_id]=$rows[0]??null;
        return $rows[0] ?? null;
    }

    public static function preload(array $ids): void
    {
        if(!self::installed())return;
        $ids=array_values(array_unique(array_filter(array_map('intval',$ids))));if(!$ids)return;
        $groups=self::table('groups');$sources=self::table('sources');
        foreach(array_chunk($ids,500) as $chunk){
            $marks=implode(',',array_fill(0,count($chunk),'%d'));
            $rows=self::rows("SELECT g.*,s.source_invoice_id FROM {$groups} g LEFT JOIN {$sources} s ON s.merge_id=g.id WHERE g.canonical_invoice_id IN ({$marks}) OR g.id IN (SELECT merge_id FROM {$sources} WHERE source_invoice_id IN ({$marks}))",array_merge($chunk,$chunk));
            foreach($chunk as $id)self::$lookup[$id]=null;
            foreach($rows as $row){$source=(int)$row['source_invoice_id'];unset($row['source_invoice_id']);
                if($source<1)throw new RuntimeException('Incomplete merge mapping');
                self::$lookup[(int)$row['canonical_invoice_id']]=$row;self::$lookup[$source]=$row;
                self::$members[(int)$row['id']][]= $source;
                self::$members[(int)$row['id']][]=(int)$row['canonical_invoice_id'];
            }
            foreach(self::$members as &$members){$members=array_values(array_unique($members));sort($members,SORT_NUMERIC);}unset($members);
        }
    }

    public static function member_ids(array $group): array
    {
        if(isset(self::$members[(int)$group['id']])){
            if(count(self::$members[(int)$group['id']])!==3)throw new RuntimeException('Incomplete merge mapping');
            return self::$members[(int)$group['id']];
        }
        $sources = self::table('sources');
        $ids = [(int)$group['canonical_invoice_id']];
        foreach (self::rows("SELECT source_invoice_id FROM {$sources} WHERE merge_id=%d ORDER BY source_invoice_id",[(int)$group['id']]) as $r) { $ids[]=(int)$r['source_invoice_id']; }
        if (count($ids)!==3 || count(array_unique($ids))!==3) { throw new RuntimeException('نگاشت ادغام ناقص است.'); }
        sort($ids,SORT_NUMERIC); self::$members[(int)$group['id']]=$ids; return $ids;
    }

    public static function mutation_error(int $id, int $stage_no = 0): string
    {
        try {
            $g=self::group($id,true); if (!$g) { return ''; }
            if ((int)$g['canonical_invoice_id']!==$id) { return 'این فاکتور در خرید مرجع ادغام شده است؛ ثبت پرداخت یا تغییر سابقه منبع مجاز نیست.'; }
            if ($g['state']!=='active' || $stage_no<=(int)$g['historical_stage_cutoff']) { return 'سابقه ادغام و مرحله ردشده محفوظ است؛ ابتدا مرحله تازه را از مسیر مجاز صادر کنید.'; }
            if (self::observation_pending($g)) { return 'نتیجه بانکی تاریخی نیازمند تطبیق مالی است؛ پرداخت تازه موقتاً متوقف است.'; }
            return '';
        } catch (Throwable $e) { return 'بررسی ادغام کامل نشد؛ برای جلوگیری از ثبت تکراری، عملیات مالی متوقف است.'; }
    }

    public static function historical(int $id, int $stage_no = 0): bool
    {
        try { $g=self::group($id,true); return $g && ((int)$g['canonical_invoice_id']!==$id || $stage_no<=(int)$g['historical_stage_cutoff']); }
        catch (Throwable $e) { return true; }
    }

    /** Current invoice/sale lists exclude sources before aggregation and pagination; historical audit does not. */
    public static function active_condition(string $alias='i'): string
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/D',$alias)) { throw new InvalidArgumentException('Invalid invoice alias'); }
        if (!self::installed()) { return '1=1'; }
        $s=self::table('sources'); $g=self::table('groups');
        return "NOT EXISTS (SELECT 1 FROM {$s} ms INNER JOIN {$g} mg ON mg.id=ms.merge_id WHERE ms.source_invoice_id={$alias}.id AND mg.state='active')";
    }

    private static function capture(array $spec, bool $lock=false): array
    {
        global $wpdb;
        $ids=array_map('intval',array_merge([(int)($spec['canonical_invoice_id']??0)],$spec['source_invoice_ids']??[]));
        if (count($ids)!==3 || min($ids)<1 || count(array_unique($ids))!==3) { throw new RuntimeException('Invalid invoice group'); }
        sort($ids,SORT_NUMERIC); $marks=implode(',',array_fill(0,count($ids),'%d'));
        $suffixes=['sn_invoices','sn_invoice_items','sn_invoice_payment_stages','sn_payments','sn_payment_review_events',
            'sn_activity_logs','sn_report_invoice_state_events','sn_dot_cases','sn_dot_invoice_links','sn_dot_payments','sn_dot_case_logs','sn_dot_operational_archives',
            'sn_project_memberships','sn_project_membership_items','sn_project_events','sn_project_actions','sn_project_invoice_links',
            'sn_project_operations','sn_project_notes','sn_project_messages','sn_project_message_reads','sn_project_commissions',
            'sn_subscription_plus_sales','sn_wallet_transactions','sn_wallets','sn_seller_flow_states','sn_seller_flow_events','sn_distribution_items'];
        $protected=$spec['protected']??[];
        if (!is_array($protected) || !$protected) { throw new RuntimeException('Protected business closure is required'); }
        foreach (array_keys($protected) as $table) { if (!in_array($table,$suffixes,true)) { throw new RuntimeException('Unknown protected table'); } }
        $capture=[]; $discovered=['case_id'=>[], 'membership_id'=>[], 'wallet_id'=>[]];
        foreach ($suffixes as $suffix) {
            $table=$wpdb->prefix.$suffix;
            $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));
            if (!$engine) {
                if (isset($protected[$suffix]) || in_array($suffix,['sn_invoices','sn_invoice_items','sn_invoice_payment_stages','sn_payments','sn_payment_review_events'],true)) { throw new RuntimeException('Required closure table missing'); }
                continue;
            }
            if (strtolower((string)$engine)!=='innodb') { throw new RuntimeException('Nontransactional closure table'); }
            $cols=(array)$wpdb->get_col("SHOW COLUMNS FROM {$table}",0);
            if ($wpdb->last_error!=='' || !in_array('id',$cols,true)) { throw new RuntimeException('Closure schema unknown'); }
            $where=[]; $args=[];
            foreach (['invoice_id','source_invoice_id','first_payment_invoice_id','ref_invoice_id'] as $col) {
                if (in_array($col,$cols,true)) { $where[]="{$col} IN ({$marks})"; $args=array_merge($args,$ids); }
            }
            if ($suffix==='sn_invoices') { $where[]="id IN ({$marks})"; $args=array_merge($args,$ids); }
            foreach ($discovered as $col=>$known) {
                if ($known && in_array($col,$cols,true)) { $where[]=$col.' IN ('.implode(',',array_fill(0,count($known),'%d')).')'; $args=array_merge($args,$known); }
            }
            if ($suffix==='sn_wallets' && $discovered['wallet_id']) {
                $known=$discovered['wallet_id']; $where[]='id IN ('.implode(',',array_fill(0,count($known),'%d')).')'; $args=array_merge($args,$known);
            }
            $explicit=array_map('intval',$protected[$suffix]??[]);
            if ($explicit) {
                if (min($explicit)<1 || count(array_unique($explicit))!==count($explicit)) { throw new RuntimeException('Invalid protected identities'); }
                $where[]='id IN ('.implode(',',array_fill(0,count($explicit),'%d')).')'; $args=array_merge($args,$explicit);
            }
            if (!$where) { continue; }
            $rows=self::rows("SELECT * FROM {$table} WHERE (".implode(' OR ',$where).') ORDER BY id'.($lock?' FOR UPDATE':''),$args);
            if ($explicit && array_diff($explicit,array_map('intval',array_column($rows,'id')))) { throw new RuntimeException('Protected row missing'); }
            if ($suffix==='sn_dot_cases') { $discovered['case_id']=array_map('intval',array_column($rows,'id')); }
            if ($suffix==='sn_project_memberships') { $discovered['membership_id']=array_map('intval',array_column($rows,'id')); }
            if ($suffix==='sn_wallet_transactions' && in_array('wallet_id',$cols,true)) { $discovered['wallet_id']=array_values(array_unique(array_filter(array_map('intval',array_column($rows,'wallet_id'))))); }
            // Wallet rows use id, not wallet_id, as their primary identity.
            if ($suffix==='sn_wallets' && $discovered['wallet_id']) {
                $known=$discovered['wallet_id']; $rows=self::rows("SELECT * FROM {$table} WHERE id IN (".implode(',',array_fill(0,count($known),'%d')).') ORDER BY id'.($lock?' FOR UPDATE':''),$known);
            }
            $capture[$suffix]=$rows;
        }
        foreach ($capture['sn_project_memberships']??[] as $r) { if (($r['status']??'')!=='active') { throw new RuntimeException('Protected membership is not active'); } }
        foreach ($capture['sn_dot_cases']??[] as $r) { if (($r['status']??'')!=='completed') { throw new RuntimeException('Protected Dot case is not complete'); } }
        foreach ($capture['sn_wallet_transactions']??[] as $r) {
            if (($r['direction']??'')!=='credit' || ($r['status']??'')!=='approved') { throw new RuntimeException('Unexpected protected wallet state'); }
        }
        foreach(($spec['expected_rows']??[]) as $table=>$expected){
            if(!isset($capture[$table]) || !is_array($expected))throw new RuntimeException('Unknown expected business state');
            $by=array_column($capture[$table],null,'id');
            foreach($expected as $id=>$fields){
                if(!isset($by[$id]) || !is_array($fields))throw new RuntimeException('Expected business identity missing');
                foreach($fields as $field=>$value)if(!array_key_exists($field,$by[$id]) || (string)$by[$id][$field]!== (string)$value)throw new RuntimeException('Protected business field differs from reviewed manifest');
            }
        }
        $capture['_proof_files']=self::proof_files($capture,false);
        return $capture;
    }

    /** Hash every referenced original/revision receipt; never fetch remote URLs or follow an external path. */
    private static function proof_files(array $snapshot,bool $contents): array
    {
        $urls=[];
        $walk=function($node,bool $receipt=false) use (&$walk,&$urls){
            if(is_array($node)){foreach($node as $key=>$value)$walk($value,$receipt || in_array((string)$key,['receipt_url','receipt_urls','receipt_file'],true));return;}
            if(!is_string($node) || $node==='')return;
            if($node[0]==='{' || $node[0]==='['){$decoded=json_decode($node,true);if(is_array($decoded))$walk($decoded,$receipt);return;}
            if($receipt)$urls[$node]=true;
        };
        unset($snapshot['_proof_files']);$walk($snapshot);
        if(!$urls)return [];
        $uploads=wp_upload_dir(null,false);$base=rtrim((string)$uploads['baseurl'],'/').'/';$dir=realpath($uploads['basedir']);
        if(!$dir || !empty($uploads['error']))throw new RuntimeException('Receipt backup root unavailable');
        $out=[];$total=0;
        foreach(array_keys($urls) as $url){
            if(strpos($url,$base)!==0 || strpos($url,'?')!==false || strpos($url,'#')!==false)throw new RuntimeException('Receipt is outside verified local uploads; archive it before merge');
            $relative=rawurldecode(substr($url,strlen($base)));
            if($relative==='' || preg_match('#(^|[\\\\/])\.\.?([\\\\/]|$)|[\x00-\x1f]#',$relative))throw new RuntimeException('Invalid receipt path');
            $path=$dir.DIRECTORY_SEPARATOR.$relative;$real=realpath($path);
            if(!$real || !is_file($real) || is_link($path) || strpos($real,$dir.DIRECTORY_SEPARATOR)!==0)throw new RuntimeException('Original receipt file missing');
            $bytes=file_get_contents($real);if($bytes===false || strlen($bytes)>20971520)throw new RuntimeException('Receipt cannot be safely archived');
            $total+=strlen($bytes);if($total>33554432)throw new RuntimeException('Scoped receipt archive exceeds reviewed size limit');
            $entry=['relative_path'=>$relative,'sha256'=>hash('sha256',$bytes),'size'=>strlen($bytes)];
            if($contents)$entry['base64']=base64_encode($bytes);
            $out[$url]=$entry;
        }
        ksort($out,SORT_STRING);return $out;
    }

    private static function build(array $snapshot,array $spec): array
    {
        return SN_Invoice_Merge_Projection::project($snapshot['sn_invoices'],$snapshot['sn_payments'],$snapshot['sn_invoice_payment_stages'],$spec);
    }

    public static function runtime_digest(): string
    {
        $root=dirname(__DIR__);$files=['sales-network.php'=>hash_file('sha256',$root.'/sales-network.php')];
        foreach(['includes','assets','templates'] as $dir){
            $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir,FilesystemIterator::SKIP_DOTS));
            foreach($iterator as $file){
                if($file->isLink())throw new RuntimeException('Runtime symlink not supported');
                if($file->isFile())$files[str_replace('\\','/',substr($file->getPathname(),strlen($root)+1))]=hash_file('sha256',$file->getPathname());
            }
        }
        return SN_Invoice_Merge_Projection::digest($files);
    }

    private static function version_guard(array $spec): void
    {
        if(($spec['plugin_version']??'')!==SN_VERSION || !is_string($spec['runtime_sha256']??null)
            || !hash_equals(self::runtime_digest(),$spec['runtime_sha256']))throw new RuntimeException('Plugin version/source changed; refresh reviewed manifest');
    }

    private static function public_projection(array $projection): array
    {
        foreach($projection['events'] as &$event)unset($event['snapshot']);unset($event);
        return $projection;
    }

    public static function dry_run(array $spec): array
    {
        self::operator(false); self::version_guard($spec); global $wpdb;
        self::must($wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'));
        self::must($wpdb->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY'));
        try {
            $snapshot=self::capture($spec); $projection=self::build($snapshot,$spec);
            return ['mode'=>'dry-run','version'=>defined('SN_VERSION')?SN_VERSION:'unknown',
                'spec_hash'=>SN_Invoice_Merge_Projection::digest($spec),'snapshot_hash'=>SN_Invoice_Merge_Projection::digest($snapshot),
                'projection'=>self::public_projection($projection),'protected_counts'=>array_map('count',$snapshot),
                'writes'=>0,'sms'=>0,'payment_links'=>0,'wallet_postings'=>0];
        } finally { $wpdb->query('ROLLBACK'); }
    }

    private static function audit(int $group,string $action,string $reason,array $evidence): void
    {
        global $wpdb;
        self::must($wpdb->insert(self::table('audit'),['merge_id'=>$group,'actor_user_id'=>get_current_user_id(),
            'action'=>$action,'reason'=>$reason,'evidence_json'=>wp_json_encode($evidence),'created_at'=>current_time('mysql')]));
    }

    /** Returns backup bytes to the private operator tool, never to an HTTP response. */
    public static function backup(array $spec,string $expected_hash): array
    {
        self::operator(false); self::version_guard($spec); global $wpdb;
        self::must($wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'));
        self::must($wpdb->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY'));
        try {
            $rows=self::capture($spec);
            if (!hash_equals(SN_Invoice_Merge_Projection::digest($rows),$expected_hash)) { throw new RuntimeException('Backup snapshot drift'); }
            $proofs=self::proof_files($rows,true);$manifest=$proofs;foreach($manifest as &$file)unset($file['base64']);unset($file);
            if($manifest!==$rows['_proof_files'])throw new RuntimeException('Receipt changed during backup');
            return ['format'=>1,'schema'=>self::SCHEMA,'version'=>SN_VERSION,'spec'=>$spec,'rows'=>$rows,'proof_archive'=>$proofs,'snapshot_hash'=>$expected_hash];
        } finally { $wpdb->query('ROLLBACK'); }
    }

    public static function apply(array $spec,string $snapshot_hash,array $backup,string $backup_hash,string $reason): array
    {
        self::operator(); self::version_guard($spec); global $wpdb;
        if (($spec['activation_authorized']??false)!==true || !self::installed() || !preg_match('/^[a-f0-9]{64}$/D',$snapshot_hash) || !preg_match('/^[a-f0-9]{64}$/D',$backup_hash)
            || trim($reason)==='' || ($backup['snapshot_hash']??'')!==$snapshot_hash
            || SN_Invoice_Merge_Projection::digest($backup['rows']??[])!==$snapshot_hash
            || !hash_equals(SN_Invoice_Merge_Projection::digest($backup),$backup_hash)
            || SN_Invoice_Merge_Projection::digest($backup['spec']??[])!==SN_Invoice_Merge_Projection::digest($spec)) {
            throw new RuntimeException('Verified private backup, schema and reason required');
        }
        $id=(int)$spec['canonical_invoice_id']; $ids=array_map('intval',array_merge([$id],$spec['source_invoice_ids'])); sort($ids,SORT_NUMERIC);
        $manifest=[];foreach($backup['proof_archive']??[] as $url=>$file){
            $bytes=base64_decode((string)($file['base64']??''),true);
            if($bytes===false || strlen($bytes)!==(int)$file['size'] || !hash_equals(hash('sha256',$bytes),$file['sha256']))throw new RuntimeException('Receipt archive integrity failed');
            unset($file['base64']);$manifest[$url]=$file;
        }
        if($manifest!==($backup['rows']['_proof_files']??[]))throw new RuntimeException('Complete scoped proof archive required');
        $lock='sn-invoice-merge:'.hash('sha256',implode(',',$ids)); $lock=substr($lock,0,64); $held=[]; $transaction=false;
        try {
            if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lock))!==1) { throw new RuntimeException('Merge is busy'); } $held[]=$lock;
            foreach ($ids as $member) {
                $name=self::writer_lock_name($member);
                if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$name))!==1) { throw new RuntimeException('Payment writer is busy'); } $held[]=$name;
            }
            // Serialize the same provider/manual stage gates before taking invoice row locks.
            $stages=self::rows("SELECT invoice_id,stage_no FROM {$wpdb->prefix}sn_invoice_payment_stages WHERE invoice_id IN (%d,%d,%d) ORDER BY invoice_id,stage_no",$ids);
            foreach ($stages as $s) {
                $name=SN_Invoice::stage_lock_name((int)$s['invoice_id'],(int)$s['stage_no']);
                if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$name))!==1) { throw new RuntimeException('Payment stage is busy'); } $held[]=$name;
            }
            self::must($wpdb->query('START TRANSACTION')); $transaction=true;
            self::rows("SELECT id FROM {$wpdb->prefix}sn_invoices WHERE id IN (%d,%d,%d) ORDER BY id FOR UPDATE",$ids);
            $existing=self::group($id,true);
            if ($existing) {
                if ((int)$existing['canonical_invoice_id']!==$id || $existing['state']!=='active'
                    || !hash_equals($existing['spec_hash'],SN_Invoice_Merge_Projection::digest($spec)) || !hash_equals($existing['snapshot_hash'],$snapshot_hash)) { throw new RuntimeException('Conflicting merge replay'); }
                self::must($wpdb->query('COMMIT')); $transaction=false;
                return ['merge_id'=>(int)$existing['id'],'already'=>true,'writes'=>0];
            }
            foreach ($ids as $member) { if (self::group($member,true)) { throw new RuntimeException('Overlapping merge group'); } }
            $snapshot=self::capture($spec,true);
            if (!hash_equals(SN_Invoice_Merge_Projection::digest($snapshot),$snapshot_hash)) { throw new RuntimeException('Live preflight drift; nothing merged'); }
            $p=self::build($snapshot,$spec);
            self::must($wpdb->insert(self::table('groups'),['canonical_invoice_id'=>$id,'customer_wp_id'=>$p['customer_wp_id'],
                'state'=>'active','epoch'=>bin2hex(random_bytes(32)),'historical_stage_cutoff'=>$p['historical_stage_cutoff'],
                'face'=>$p['face'],'imported_paid'=>$p['paid'],'spec_hash'=>SN_Invoice_Merge_Projection::digest($spec),
                'snapshot_hash'=>$snapshot_hash,'snapshot_json'=>wp_json_encode($snapshot),'spec_json'=>wp_json_encode($spec),
                'backup_hash'=>$backup_hash,'actor_user_id'=>get_current_user_id(),'reason'=>$reason,'created_at'=>current_time('mysql')]));
            $group=(int)$wpdb->insert_id;
            foreach ($p['source_invoice_ids'] as $source) { self::must($wpdb->insert(self::table('sources'),['source_invoice_id'=>$source,'canonical_invoice_id'=>$id,'merge_id'=>$group])); }
            foreach ($p['events'] as $event) {
                self::must($wpdb->insert(self::table('events'),['merge_id'=>$group,'event_key'=>$event['event_key'],
                    'original_invoice_id'=>$event['original_invoice_id'],'original_payment_id'=>$event['original_payment_id'],
                    'original_stage_id'=>$event['original_stage_id'],'original_seller_id'=>$event['original_seller_id'],
                    'kind'=>$event['kind'],'amount'=>$event['amount'],'counted'=>(int)$event['counted'],
                    'event_at'=>$event['event_at'],'event_json'=>wp_json_encode($event)]));
            }
            self::audit($group,'merge_activated',$reason,['snapshot_hash'=>$snapshot_hash,'backup_hash'=>$backup_hash,'version'=>SN_VERSION,'sources'=>$p['source_invoice_ids']]);
            if (!hash_equals(SN_Invoice_Merge_Projection::digest(self::capture($spec,true)),$snapshot_hash)) { throw new RuntimeException('Protected state changed during merge'); }
            self::must($wpdb->query('COMMIT')); $transaction=false;
            self::clear_cache();
            return ['merge_id'=>$group,'already'=>false,'projection'=>self::public_projection($p),'original_rows_changed'=>0,'wallet_postings'=>0,'sms'=>0,'payment_links'=>0];
        } finally {
            if ($transaction) { $wpdb->query('ROLLBACK'); }
            foreach (array_reverse($held) as $name) { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name)); }
        }
    }

    public static function writer_lock_name(int $id): string { return 'sn-merge-writer:'.hash('sha1',(string)$id); }

    /** Provider calls retain their original invoice; a merge cannot pass an in-flight request. */
    public static function guarded_request(int $id,int $stage,callable $request,float $amount=0): array
    {
        if (!self::installed()) { return $request(); }
        global $wpdb; $name=self::writer_lock_name($id);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,8)',$name))!==1) { return ['error'=>'عملیات مالی هم‌زمان در حال اجراست؛ وضعیت را بازخوانی کنید.']; }
        try {
            $error=self::mutation_error($id,$stage); if($error!=='')return ['error'=>$error];
            $g=self::group($id);
            if($g){
                $current=self::rows("SELECT i.current_payment_stage,s.requested_amount,s.status FROM {$wpdb->prefix}sn_invoices i INNER JOIN {$wpdb->prefix}sn_invoice_payment_stages s ON s.invoice_id=i.id AND s.stage_no=i.current_payment_stage WHERE i.id=%d",[$id]);
                $totals=self::summary($id);
                if(!$current || (int)$current[0]['current_payment_stage']!==$stage || in_array($current[0]['status'],['approved','paid','rejected','cancelled'],true)
                    || $amount<=0 || SN_Invoice_Merge_Projection::minor((string)$amount)!==SN_Invoice_Merge_Projection::minor($current[0]['requested_amount'])
                    || $amount>(float)$totals['remaining'])return ['error'=>'مبلغ یا هویت مرحله تازه با مانده تجمیعی سازگار نیست.'];
            }
            return $request();
        }
        finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name)); }
    }

    public static function summary(int $id): ?array
    {
        $g=self::group($id);
        if (!$g || $g['state']!=='active' || (int)$g['canonical_invoice_id']!==$id) { return null; }
        global $wpdb;
        $extra=self::rows("SELECT id,amount FROM {$wpdb->prefix}sn_payments WHERE invoice_id=%d AND payment_stage_no>%d AND status IN ('approved','paid') ORDER BY id",[$id,(int)$g['historical_stage_cutoff']]);
        $paid=SN_Invoice_Merge_Projection::minor($g['imported_paid']);
        foreach ($extra as $p) { $paid+=SN_Invoice_Merge_Projection::minor($p['amount']); }
        $face=SN_Invoice_Merge_Projection::minor($g['face']);
        if ($paid>$face) { throw new RuntimeException('مبلغ تجمیعی از مبلغ مرجع بیشتر است؛ تطبیق مالی لازم است.'); }
        return ['total'=>(float)$g['face'],'paid'=>(float)SN_Invoice_Merge_Projection::decimal($paid),
            'remaining'=>(float)SN_Invoice_Merge_Projection::decimal($face-$paid),'merge_id'=>(int)$g['id'],
            'historical_stage_cutoff'=>(int)$g['historical_stage_cutoff'],'held'=>self::observation_pending($g)];
    }

    public static function effective_invoice(object $invoice): object
    {
        $summary=self::summary((int)($invoice->id??0));
        if (!$summary) { return $invoice; }
        $row=clone $invoice;
        $row->payment_total_amount=$summary['total']; $row->paid_total_amount=$summary['paid']; $row->remaining_amount=$summary['remaining'];
        if ((int)($row->current_payment_stage??0)<=$summary['historical_stage_cutoff'] || $summary['held']) {
            $row->current_due_amount=0; $row->payment_workflow_status='merge_hold';
        }
        return $row;
    }

    private static function columns($db,string $suffix): array
    {
        $table=$db->prefix.$suffix;
        if (!preg_match('/^[a-zA-Z0-9_]+$/D',$table)) { throw new RuntimeException('Invalid report table'); }
        if(isset(self::$column_cache[$table]))return self::$column_cache[$table];
        $columns=(array)$db->get_col("SHOW COLUMNS FROM {$table}",0);
        if ($db->last_error!=='' || !$columns) { throw new RuntimeException('Read model schema unavailable'); }
        foreach ($columns as $c) { if (!preg_match('/^[a-zA-Z0-9_]+$/D',$c)) { throw new RuntimeException('Invalid report column'); } }
        self::$column_cache[$table]=$columns;return $columns;
    }

    /** Explicit read relation, never used as a target for INSERT/UPDATE or a global query rewrite. */
    public static function invoice_source($db,bool $include_sources=false): string
    {
        if (!self::installed()) { return $db->prefix.'sn_invoices'; }
        $g=self::table('groups'); $i=$db->prefix.'sn_invoices'; $p=$db->prefix.'sn_payments';
        $paid="(mg.imported_paid+COALESCE((SELECT SUM(np.amount) FROM {$p} np WHERE np.invoice_id=mi.id AND np.payment_stage_no>mg.historical_stage_cutoff AND np.status IN ('approved','paid')),0))";
        $fields=[];
        foreach (self::columns($db,'sn_invoices') as $col) {
            $original="mi.`{$col}`";
            $override=['payment_total_amount'=>'mg.face','paid_total_amount'=>$paid,'remaining_amount'=>"GREATEST(0,mg.face-{$paid})",
                'current_due_amount'=>'CASE WHEN mi.current_payment_stage<=mg.historical_stage_cutoff THEN 0 ELSE mi.current_due_amount END',
                'payment_workflow_status'=>"CASE WHEN mi.current_payment_stage<=mg.historical_stage_cutoff THEN 'merge_hold' ELSE mi.payment_workflow_status END",
                'status'=>"CASE WHEN mg.face-{$paid}<=0.005 THEN 'paid' ELSE 'partial_paid' END"][$col]??null;
            $fields[]=$override ? "CASE WHEN mg.id IS NOT NULL THEN {$override} ELSE {$original} END AS `{$col}`" : $original;
        }
        return '(SELECT '.implode(',',$fields)." FROM {$i} mi LEFT JOIN {$g} mg ON mg.canonical_invoice_id=mi.id AND mg.state='active' WHERE ".($include_sources?'1=1':self::active_condition('mi')).')';
    }

    /** Financial-event relation retains original identities/attribution, including stage-only approval. */
    public static function payment_source($db, ?array $original_ids=null): string
    {
        // A bounded report supplies whole canonical families. The default
        // relation and every financial write/callback caller remain unchanged.
        $ids = $original_ids === null ? null : array_values(array_unique(array_filter(array_map('intval',$original_ids),static fn($id)=>$id>0)));
        $set = $ids === null ? '' : implode(',', $ids ?: [0]);
        if (!self::installed()) { return $ids === null ? $db->prefix.'sn_payments' : "(SELECT * FROM {$db->prefix}sn_payments WHERE invoice_id IN ({$set}))"; }
        $physical_where = $ids === null ? '' : " WHERE mp.invoice_id IN ({$set})";
        $approval_where = $ids === null ? '' : " AND ag.canonical_invoice_id IN ({$set})";
        $p=$db->prefix.'sn_payments'; $i=$db->prefix.'sn_invoices'; $s=self::table('sources'); $g=self::table('groups'); $e=self::table('events');
        $fields=[]; $admin=[];
        foreach (self::columns($db,'sn_payments') as $col) {
            $fields[]=$col==='invoice_id' ? 'CASE WHEN mg.id IS NOT NULL THEN mg.canonical_invoice_id ELSE mp.invoice_id END AS invoice_id' : "mp.`{$col}`";
            $virtual=['id'=>'0','invoice_id'=>'ag.canonical_invoice_id','payment_stage_no'=>"CAST(JSON_UNQUOTE(JSON_EXTRACT(me.event_json,'$.original_stage_no')) AS UNSIGNED)",
                'amount'=>'me.amount','status'=>"'approved'",'pay_method'=>"'admin'",'payment_source'=>"'administrative_stage_approval'",'created_at'=>'me.event_at','updated_at'=>'me.event_at'][$col]??'NULL';
            $admin[]=$virtual." AS `{$col}`";
        }
        return '(SELECT '.implode(',',$fields).",mp.invoice_id original_invoice_id,oi.seller_id original_seller_id,'payment' event_kind,CONCAT('payment:',mp.id) event_key,mp.id*2 merge_cursor,CASE WHEN mg.id IS NOT NULL OR rg.id IS NOT NULL THEN 1 ELSE 0 END is_merged_event
            FROM {$p} mp INNER JOIN {$i} oi ON oi.id=mp.invoice_id LEFT JOIN {$s} ms ON ms.source_invoice_id=mp.invoice_id
            LEFT JOIN {$g} mg ON mg.id=ms.merge_id AND mg.state='active' LEFT JOIN {$g} rg ON rg.canonical_invoice_id=mp.invoice_id AND rg.state='active'{$physical_where}
            UNION ALL SELECT ".implode(',',$admin).",me.original_invoice_id,me.original_seller_id,'stage_approval',me.event_key,me.id*2+1,1 FROM {$e} me INNER JOIN {$g} ag ON ag.id=me.merge_id AND ag.state='active' WHERE me.kind='stage_approval' AND me.counted=1{$approval_where})";
    }

    public static function observation_pending(array $g): bool
    {
        $t=self::table('events');
        return (bool)self::rows("SELECT id FROM {$t} WHERE merge_id=%d AND kind='bank_observation' LIMIT 1",[(int)$g['id']]);
    }

    /** A late bank result is new audit evidence, never permission to rewrite a rejected original. */
    public static function retired_callback(array $payment,string $ref_id): ?array
    {
        $id=(int)$payment['invoice_id']; $g=self::group($id,true);
        if (!$g || ((int)$g['canonical_invoice_id']===$id && (int)$payment['payment_stage_no']>(int)$g['historical_stage_cutoff'])) { return null; }
        if (in_array($payment['status'],['approved','paid'],true) && $ref_id!=='' && hash_equals((string)($payment['ref_id']??''),$ref_id)) {
            return ['success'=>true,'already'=>true,'merged_history'=>true,'invoice_id'=>$id];
        }
        global $wpdb;
        $original=self::rows("SELECT i.seller_id,s.id stage_id FROM {$wpdb->prefix}sn_invoices i INNER JOIN {$wpdb->prefix}sn_invoice_payment_stages s ON s.invoice_id=i.id AND s.stage_no=%d WHERE i.id=%d",[(int)$payment['payment_stage_no'],$id]);
        if(count($original)!==1)throw new RuntimeException('Original bank observation attribution missing');
        $key='bank-observation:'.(int)$payment['id'].':'.substr(hash('sha256',$ref_id),0,24);
        $t=self::table('events');
        if (!self::rows("SELECT id FROM {$t} WHERE event_key=%s",[$key])) {
            self::must($wpdb->insert($t,['merge_id'=>(int)$g['id'],'event_key'=>$key,'original_invoice_id'=>$id,
                'original_payment_id'=>(int)$payment['id'],'original_stage_id'=>(int)$original[0]['stage_id'],'original_seller_id'=>(int)$original[0]['seller_id'],
                'kind'=>'bank_observation','amount'=>(string)$payment['amount'],'counted'=>0,'event_at'=>current_time('mysql'),
                'event_json'=>wp_json_encode(['original_payment_id'=>(int)$payment['id'],'ref_id'=>$ref_id,'status'=>'reconciliation_required'])]));
        }
        return ['success'=>false,'reconciliation_required'=>true,'message'=>'نتیجه بانکی برای درخواست تاریخی حفظ شد؛ پرداخت ردشده تغییر نکرد و تطبیق مالی جداگانه لازم است.'];
    }

    public static function imported_events(int $canonical): array
    {
        $g=self::group($canonical); if (!$g || (int)$g['canonical_invoice_id']!==$canonical) { return []; }
        $t=self::table('events'); $out=[];
        foreach (self::rows("SELECT event_json FROM {$t} WHERE merge_id=%d AND kind IN ('payment','stage_approval') ORDER BY event_at,id",[(int)$g['id']]) as $r) {
            $e=json_decode($r['event_json'],true,512,JSON_THROW_ON_ERROR);
            unset($e['snapshot']); $out[]=$e;
        }
        return $out;
    }

    public static function scoped_originals(object $invoice,callable $authorize): array
    {
        $g=self::group((int)$invoice->id);
        if(!$g || $g['state']!=='active' || (int)$g['canonical_invoice_id']!==(int)$invoice->id)return [$invoice];
        global $wpdb;$out=[];
        foreach(self::member_ids($g) as $id){
            $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}sn_invoices WHERE id=%d",$id));
            if($row && $authorize($row))$out[]=$row;
        }
        return $out;
    }

    public static function case_is_merged(int $case_id): bool
    {
        if(!self::installed() || $case_id<1)return false;
        global $wpdb;
        $rows=self::rows("SELECT invoice_id FROM {$wpdb->prefix}sn_dot_invoice_links WHERE case_id=%d",[$case_id]);
        foreach($rows as $r)if(self::group((int)$r['invoice_id'],true))return true;
        return false;
    }

    /** Original rows, never normalized write targets; scope is checked separately for each invoice. */
    public static function original_history(object $invoice,callable $authorize,string $suffix): array
    {
        if(!in_array($suffix,['sn_invoice_payment_stages','sn_payments','sn_activity_logs','sn_payment_review_events'],true))throw new InvalidArgumentException('Invalid history relation');
        global $wpdb;$out=[];
        foreach(self::scoped_originals($invoice,$authorize) as $original){
            foreach(self::rows("SELECT * FROM {$wpdb->prefix}{$suffix} WHERE invoice_id=%d ORDER BY id",[(int)$original->id]) as $row){
                $row['original_invoice_id']=(int)$original->id;$row['original_invoice_code']=(string)$original->invoice_code;$out[]=$row;
            }
        }
        usort($out,static fn($a,$b)=>[($a['created_at']??''),(int)$a['id']]<=>[($b['created_at']??''),(int)$b['id']]);return $out;
    }

    /** The caller must independently authorize every original invoice before exposing its proofs/history. */
    public static function transaction_rows(object $invoice,callable $authorize): ?array
    {
        $g=self::group((int)$invoice->id);
        if (!$g || $g['state']!=='active' || (int)$g['canonical_invoice_id']!==(int)$invoice->id) { return null; }
        global $wpdb; $rows=[]; $allowed=[];
        foreach (self::scoped_originals($invoice,$authorize) as $original) {
            $id=(int)$original->id;
            $allowed[$id]=true;
            foreach (SN_Payment_Transactions::rows($original,false) as $row) {
                $row['event_key']='payment:'.(int)$row['id']; $row['event_kind']='payment';
                $row['original_invoice_id']=$id; $row['original_invoice_code']=(string)$original->invoice_code;
                $row['canonical_invoice_id']=(int)$invoice->id; $rows[]=$row;
            }
        }
        foreach (self::imported_events((int)$invoice->id) as $event) {
            if ($event['kind']!=='stage_approval' || empty($allowed[$event['original_invoice_id']])) { continue; }
            $rows[]=['id'=>0,'event_key'=>$event['event_key'],'event_kind'=>'stage_approval','invoice_id'=>$event['original_invoice_id'],
                'original_invoice_id'=>$event['original_invoice_id'],'original_invoice_code'=>$event['original_invoice_code'],
                'canonical_invoice_id'=>(int)$invoice->id,'payment_stage_no'=>$event['original_stage_no'],'stage_no'=>$event['original_stage_no'],
                'original_stage_id'=>$event['original_stage_id'],'amount'=>(float)$event['amount'],'amount_fmt'=>SN_Helpers::format_price((float)$event['amount']),
                'status'=>'approved','status_label'=>'تأیید اداری مرحله؛ بدون تغییر تراکنش درگاه',
                'pay_method'=>'admin','payment_source'=>'administrative_stage_approval','source_label'=>'تأیید اداری مستند',
                'created_at'=>$event['event_at'],'updated_at'=>$event['event_at'],
                'created_at_jalali'=>SN_Helpers::gregorian_to_jalali_date($event['event_at']),
                'is_gateway'=>false,'is_transaction'=>false,'receipt_urls'=>[],'proof'=>[], 'read_only'=>true];
        }
        usort($rows,static fn($a,$b)=>[($a['updated_at']??$a['created_at']),$a['event_key']]<=>[($b['updated_at']??$b['created_at']),$b['event_key']]);
        return $rows;
    }

    public static function group_annotation(int $id): ?array
    {
        $g=self::group($id); if (!$g) { return null; }
        global $wpdb;
        $code=$wpdb->get_var($wpdb->prepare("SELECT invoice_code FROM {$wpdb->prefix}sn_invoices WHERE id=%d",(int)$g['canonical_invoice_id']));
        return ['canonical_invoice_id'=>(int)$g['canonical_invoice_id'],'canonical_invoice_code'=>(string)$code,
            'is_source'=>$id!==(int)$g['canonical_invoice_id'],'state'=>$g['state'],'read_only_source'=>$id!==(int)$g['canonical_invoice_id'],
            'notice'=>$id!==(int)$g['canonical_invoice_id']?'این فاکتور سابقهٔ خرید مرجع است؛ مبلغ آن دوباره در فروش و مانده شمرده نمی‌شود.':'سوابق ادغام با هویت اصلی حفظ شده‌اند؛ مرحلهٔ ردشده تغییر نکرده و بازتولید خودکار پورسانت متوقف است.',
            'bank_reconciliation_required'=>self::observation_pending($g)];
    }

    public static function stage_grant(array $group,int $stage): string
    {
        if ($stage<=(int)$group['historical_stage_cutoff'] || $group['state']!=='active') { return ''; }
        return hash_hmac('sha256',$group['id'].'|'.$group['canonical_invoice_id'].'|'.$stage.'|'.$group['epoch'],wp_salt('auth'));
    }

    /** A later, explicit operator action; never invoked by merge, customer view, SMS or a callback. */
    public static function issue_next_stage(int $canonical,string $expected_hash,string $amount,string $reason): array
    {
        self::operator();global $wpdb;$name=self::writer_lock_name($canonical);$transaction=false;
        if(trim($reason)==='' || (int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$name))!==1)throw new RuntimeException('Stage issuance is held');
        try{
            self::must($wpdb->query('START TRANSACTION'));$transaction=true;
            $invoice=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}sn_invoices WHERE id=%d FOR UPDATE",$canonical));
            $g=self::group($canonical,true);
            if(!$g || $g['state']!=='active' || (int)$g['canonical_invoice_id']!==$canonical || !$invoice
                || (int)$invoice->current_payment_stage!==(int)$g['historical_stage_cutoff'] || self::observation_pending($g))throw new RuntimeException('Historical stage is not eligible for controlled continuation');
            $spec=json_decode($g['spec_json'],true,512,JSON_THROW_ON_ERROR);self::version_guard($spec);
            $snapshot=self::capture($spec,true);
            if(!hash_equals(SN_Invoice_Merge_Projection::digest($snapshot),$expected_hash))throw new RuntimeException('Fresh issuance preflight changed');
            $p=self::build($snapshot,$spec);$minor=SN_Invoice_Merge_Projection::minor($amount);
            if($minor<=0 || $minor>SN_Invoice_Merge_Projection::minor($p['remaining']))throw new RuntimeException('New stage exceeds verified canonical outstanding');
            $next=(int)$g['historical_stage_cutoff']+1;
            $latest=(int)$wpdb->get_var($wpdb->prepare("SELECT MAX(stage_no) FROM {$wpdb->prefix}sn_invoice_payment_stages WHERE invoice_id=%d",$canonical));
            if($latest+1!==$next)throw new RuntimeException('Another stage already exists');
            self::must($wpdb->insert($wpdb->prefix.'sn_invoice_payment_stages',['invoice_id'=>$canonical,'stage_no'=>$next,
                'stage_type'=>$minor===SN_Invoice_Merge_Projection::minor($p['remaining'])?'remaining':'partial','requested_amount'=>$amount,
                'status'=>'pending','issued_by_user_id'=>get_current_user_id(),'note'=>$reason,'created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')]));
            self::must($wpdb->update($wpdb->prefix.'sn_invoices',['current_payment_stage'=>$next,'current_due_amount'=>$amount,
                'payment_workflow_status'=>'awaiting_payment','status'=>'pre_invoice','invoice_status'=>'pre_invoice','payment_status'=>'pending_payment',
                'current_stage_issued_by_user_id'=>get_current_user_id(),'updated_at'=>current_time('mysql')],['id'=>$canonical]));
            self::audit((int)$g['id'],'new_stage_explicitly_issued',$reason,['old_stage'=>(int)$g['historical_stage_cutoff'],'new_stage'=>$next,'amount'=>$amount,'snapshot_hash'=>$expected_hash,'sms'=>0]);
            self::must($wpdb->query('COMMIT'));$transaction=false;
            return ['stage_no'=>$next,'amount'=>$amount,'stage_grant'=>self::stage_grant($g,$next),'sms'=>0,'provider_calls'=>0];
        }finally{if($transaction)$wpdb->query('ROLLBACK');$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$name));}
    }

    public static function public_payment_error(object $invoice,string $grant): string
    {
        $stage=(int)($invoice->current_payment_stage??0); $id=(int)$invoice->id;
        $error=self::mutation_error($id,$stage); if ($error!=='') { return $error; }
        $g=self::group($id); if (!$g) { return ''; }
        $expected=self::stage_grant($g,$stage);
        return $grant!=='' && $expected!=='' && hash_equals($expected,$grant) ? '' : 'این لینک فقط سابقه تاریخی را نمایش می‌دهد؛ مجوز مرحله تازه لازم است.';
    }

    /** Guarded reversal keeps tombstones and payment holds. No old link becomes payable again. */
    public static function rollback(int $canonical,string $expected_hash,string $reason): array
    {
        self::operator(); global $wpdb; $transaction=false;
        try {
            self::must($wpdb->query('START TRANSACTION')); $transaction=true;
            $g=self::group($canonical,true);
            if (!$g || (int)$g['canonical_invoice_id']!==$canonical || $g['state']!=='active' || trim($reason)==='') { throw new RuntimeException('Invalid rollback state'); }
            $spec=json_decode($g['spec_json'],true,512,JSON_THROW_ON_ERROR);
            $current=self::capture($spec,true);
            if (!hash_equals($expected_hash,$g['snapshot_hash']) || !hash_equals(SN_Invoice_Merge_Projection::digest($current),$expected_hash)
                || self::observation_pending($g)) { throw new RuntimeException('New legitimate activity exists; destructive rollback refused'); }
            self::must($wpdb->update(self::table('groups'),['state'=>'reversed_hold'],['id'=>(int)$g['id'],'state'=>'active']));
            self::audit((int)$g['id'],'merge_reversed_hold',$reason,['snapshot_hash'=>$expected_hash,'original_rows_changed'=>0]);
            self::must($wpdb->query('COMMIT')); $transaction=false;
            self::clear_cache();
            return ['reversed'=>true,'payment_hold'=>true,'original_rows_changed'=>0];
        } finally { if ($transaction) { $wpdb->query('ROLLBACK'); } }
    }
}
