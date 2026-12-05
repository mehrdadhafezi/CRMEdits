<?php
if (!defined('ABSPATH')) { exit; }
require_once __DIR__.'/class-sn-payment-gateway-guard.php';

/** Independent bank transactions; invoice fields are only a compatibility projection. */
class SN_Payment_Transactions
{
    /** Read-only stage cards for an already scoped, paginated invoice list. */
    public static function stage_history(array $invoices, bool $include_merge=true, ?callable $authorize_original=null): array
    {
        global $wpdb;
        $result = []; $codes = []; $families=[];
        if($include_merge && class_exists('SN_Invoice_Merge') && SN_Invoice_Merge::installed()){
            SN_Invoice_Merge::preload(array_column($invoices,'id'));
            foreach($invoices as $invoice){
                $root=(object)$invoice;
                $authorize=$authorize_original??static fn($r)=>(int)$r->id===(int)$root->id ||
                    (function_exists('is_user_logged_in') && is_user_logged_in() && (current_user_can('manage_options') ||
                    (class_exists('SN_Scope_Service') && (new SN_Scope_Service())->can_view_invoice(get_current_user_id(),(int)$r->id))));
                $originals=SN_Invoice_Merge::scoped_originals($root,$authorize);
                if(count($originals)>1){$families[(int)$root->id]=array_map(static fn($r)=>(int)$r->id,$originals);foreach($originals as $r)$invoices[]=(array)$r;}
            }
        }
        foreach ($invoices as $invoice) {
            $id = (int)($invoice['id'] ?? 0);
            if ($id > 0) { $codes[$id] = (string)($invoice['invoice_code'] ?? ''); $result[$id] = ['available'=>false,'stages'=>[]]; }
        }
        foreach (array_chunk(array_keys($codes), 500) as $ids) {
            $marks = implode(',', array_fill(0, count($ids), '%d'));
            $rows = $wpdb->get_results($wpdb->prepare("SELECT id,invoice_id,stage_no,requested_amount,status FROM {$wpdb->prefix}sn_invoice_payment_stages WHERE invoice_id IN ({$marks}) ORDER BY invoice_id,stage_no,id", ...$ids), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($rows)) { continue; }
            foreach ($ids as $id) { $result[$id]['available'] = true; }
            foreach ($rows as $row) {
                $id = (int)$row['invoice_id']; $no = (int)$row['stage_no'];
                if (!isset($codes[$id]) || $no < 1) { continue; }
                $result[$id]['stages'][] = ['stage_no'=>$no,'stage_reference'=>'STG-'.(int)$row['id'],
                    'stage_invoice_code'=>self::stage_code($codes[$id],$no,true),'amount'=>(float)$row['requested_amount'],
                    'status'=>(string)$row['status'],'original_invoice_id'=>$id,'original_stage_id'=>(int)$row['id']];
            }
        }
        foreach($families as $root=>$members){
            $all=[];$available=true;
            foreach($members as $id){$available=$available && $result[$id]['available'];$all=array_merge($all,$result[$id]['stages']);}
            $result[$root]=['available'=>$available,'stages'=>$all];
        }
        return $result;
    }

    /** Presentation only. Missing/invalid balances never imply settlement. */
    public static function stages_settled(array $summary): bool
    {
        $value = $summary['remaining'] ?? null;
        return (is_int($value) || is_float($value) || is_string($value))
            && is_numeric($value) && is_finite((float)$value) && (float)$value <= 0.5;
    }

    private static function stage_content(array $stage): string
    {
        $labels = ['pending'=>'در انتظار پرداخت','pending_payment'=>'در انتظار پرداخت','pre_invoice'=>'در انتظار پرداخت',
            'pending_financial_approval'=>'واریز ثبت شده؛ در انتظار تأیید مالی','receipt_uploaded'=>'رسید در انتظار بررسی مالی',
            'paid'=>'پرداخت مرحله تأیید شده','approved'=>'پرداخت مرحله تأیید شده','rejected'=>'رد شده','cancelled'=>'لغو شده'];
        return '<bdi dir="ltr">'.esc_html((string)($stage['stage_invoice_code'] ?? '')).'</bdi> — مبلغ مرحله: '
            .esc_html(SN_Helpers::format_price((float)($stage['amount'] ?? 0))).'<br><small>'
            .esc_html($labels[$stage['status'] ?? ''] ?? 'وضعیت مرحله نیازمند بررسی').' · <bdi dir="ltr">'
            .esc_html((string)($stage['stage_reference'] ?? '')).'</bdi></small>';
    }

    public static function render_stage_history(array $history, array $summary): string
    {
        if (empty($history['available'])) { return '<small role="status">دریافت مراحل کامل نشد؛ صفحه را بازخوانی کنید.</small>'; }
        if (empty($history['stages']) || !self::stages_settled($summary)) { return ''; }
        $html = '<details class="sn-invoice-stage-history"><summary>مراحل پرداخت ('.count($history['stages']).')</summary>';
        foreach ($history['stages'] as $stage) { $html .= '<p>'.self::stage_content($stage).'</p>'; }
        return $html.'</details>';
    }

    public static function render_stage_rows(array $history, array $summary, int $columns): string
    {
        if (empty($history['available']) || self::stages_settled($summary) || $columns < 1 || $columns > 30) { return ''; }
        $html = '';
        foreach ($history['stages'] ?? [] as $stage) {
            $html .= '<tr class="sn-invoice-stage-row" data-sn-stage-row="true"><td colspan="'.$columns.'">'
                .'<div class="sn-stage-amounts"><small>مرحله پرداخت</small><div>'.self::stage_content($stage).'</div></div></td></tr>';
        }
        return $html;
    }

    /** Display alias only; callers must have an independently issued stage. */
    public static function stage_code(string $code, int $number, bool $issued): string
    {
        return $issued && $code !== '' && $number > 0 ? $code.'/'.$number : '';
    }

    /** Never substitute the current stage or a shared purchase reference. */
    public static function invoice_identity(array $row, array $history): array
    {
        $code=(string)($row['invoice_code'] ?? $row['code'] ?? '');
        $number=(int)($row['current_payment_stage'] ?? 0);$matches=[];
        foreach(($history['available'] ?? false) ? ($history['stages'] ?? []) : [] as $stage){
            if((int)$stage['stage_no']===$number && (!isset($stage['original_invoice_id']) || (int)$stage['original_invoice_id']===(int)$row['id']))$matches[]=$stage;
        }
        return ['registered_invoice_code'=>$code,'current_stage_no'=>$number,
            'current_stage_invoice_code'=>self::stage_code($code,$number,count($matches)===1)];
    }

    /** Exact recorded metadata, for display only. Missing evidence stays missing. */
    public static function gateway_order_identity(array $row): array
    {
        if(!array_key_exists('proof_data',$row))return ['gateway_order_id'=>'','gateway_order_evidence'=>'not_loaded','gateway_order_evidence_label'=>'شماره سفارش در این نما خوانده نشده'];
        $proof=is_array($row['proof_data'] ?? null) ? $row['proof_data'] : json_decode((string)($row['proof_data'] ?? ''),true);
        $recorded=is_array($proof) && array_key_exists('_gateway_order_id',$proof);
        $value=$recorded ? $proof['_gateway_order_id'] : null;
        $valid=is_string($value) && $value!=='' && !preg_match('/[\x00-\x1f\x7f]/',$value);
        return ['gateway_order_id'=>$valid ? $value : '',
            'gateway_order_evidence'=>$valid ? 'stored' : ($recorded ? 'invalid' : 'not_recorded'),
            'gateway_order_evidence_label'=>$valid ? 'ثبت‌شده در همین تراکنش' : ($recorded ? 'شاهد ذخیره‌شده معتبر نیست' : 'در دادهٔ محلی ثبت نشده')];
    }

    /** Report enrichment only: exact unique track, exact order and exact amount. */
    public static function match_zibal_rows(array $provider, array $local): array
    {
        $scalar=static fn($value)=>(is_string($value)||is_int($value))?(string)$value:'';
        $by_track=[];$provider_keys=[];
        foreach($provider as $row){
            $track=$scalar($row['trackId']??'');if($track==='')continue;
            $reference=[$scalar($row['orderId']??''),$scalar($row['amount']??'')];
            if(isset($provider_keys[$track]) && $provider_keys[$track]!==$reference)throw new InvalidArgumentException('شماره سفارش یا مبلغ یک شناسهٔ درگاه متعارض است؛ گزارش نیازمند بررسی است.');
            $provider_keys[$track]=$reference;
        }
        foreach($local as $row){$track=$scalar($row['trackId']??'');if($track!=='')$by_track[$track][]=$row;}
        foreach($provider as &$row){
            unset($row['_invoice']);$track=$scalar($row['trackId']??'');$candidates=$by_track[$track]??[];
            $row['_match_state']=count($candidates)>1 ? 'ambiguous_track' : 'unmatched';
            if(count($candidates)!==1 || !preg_match('/^[1-9][0-9]*$/D',$track))continue;
            $candidate=$candidates[0];$invoice=$candidate['_invoice']??null;
            if(!is_array($invoice) || (int)($invoice['payment_row_id']??0)<1)continue;
            if($scalar($row['orderId']??'')==='' || $scalar($row['orderId']??'')!==$scalar($candidate['orderId']??'') ||
                $scalar($row['amount']??'')==='' || $scalar($row['amount']??'')!==$scalar($candidate['amount']??'')){
                $row['_match_state']='reference_conflict';continue;
            }
            $row['_invoice']=$invoice;$row['_match_state']='exact_track_order_amount';
        }
        unset($row);return $provider;
    }

    /** Read-only identifiers. A stage/legacy summary is never a bank transaction. */
    public static function trace_reference(array $row, array $context = []): array
    {
        $payment_id = max(0, (int)($row['payment_id'] ?? $row['id'] ?? 0));
        $invoice_id = max(0, (int)($row['invoice_id'] ?? 0));
        $stage_no = max(0, (int)($row['payment_stage_no'] ?? $row['stage_no'] ?? 0));
        $stage_id = (int)($context['stage_ids'][$stage_no] ?? 0);
        $code=(string)($row['invoice_code']??$context['invoice_code']??'');
        return self::gateway_order_identity($row) + [
            'registered_invoice_code'=>$code,
            'historical_stage_no'=>$stage_no,
            'transaction_code'=>$payment_id ? 'PAY-'.$payment_id : '',
            'stage_id'=>$stage_id,
            'stage_reference'=>$stage_id ? 'STG-'.$stage_id : '',
            'stage_invoice_code'=>self::stage_code($code,$stage_no,$stage_id>0),
            'stage_count'=>(int)($context['stage_count'] ?? 0),
            'transaction_count'=>(int)($context['transaction_count'] ?? 0),
            'record_reference'=>$payment_id ? 'PAY-'.$payment_id : ($invoice_id ? 'INV-'.$invoice_id : ''),
            'record_type_label'=>$payment_id ? 'تراکنش ثبت‌شده' : 'خلاصه فاکتور؛ تراکنش مستقل ثبت نشده',
        ];
    }

    /** Caller must supply only invoices already authorized by its existing scope. */
    public static function trace_context(array $invoice_ids): array
    {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('absint', $invoice_ids))));
        $result = [];
        foreach ($ids as $id) { $result[$id] = ['stage_count'=>0,'transaction_count'=>0,'stage_ids'=>[]]; }
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '%d'));
            $stages = $wpdb->get_results($wpdb->prepare("SELECT id,invoice_id,stage_no FROM {$wpdb->prefix}sn_invoice_payment_stages WHERE invoice_id IN ({$marks}) ORDER BY invoice_id,stage_no", ...$chunk), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($stages)) { throw new RuntimeException('خواندن شناسه مراحل پرداخت کامل نشد.'); }
            foreach ($stages as $stage) {
                $id = (int)$stage['invoice_id']; $no = (int)$stage['stage_no'];
                if (!isset($result[$id]) || $no < 1 || isset($result[$id]['stage_ids'][$no])) { throw new RuntimeException('ارتباط مرحله پرداخت نیازمند بررسی است.'); }
                $result[$id]['stage_ids'][$no] = (int)$stage['id'];
                ++$result[$id]['stage_count'];
            }
            $counts = $wpdb->get_results($wpdb->prepare("SELECT invoice_id,COUNT(*) transaction_count FROM {$wpdb->prefix}sn_payments WHERE invoice_id IN ({$marks}) GROUP BY invoice_id", ...$chunk), ARRAY_A);
            if ($wpdb->last_error !== '' || !is_array($counts)) { throw new RuntimeException('خواندن تعداد تراکنش‌ها کامل نشد.'); }
            foreach ($counts as $count) { $result[(int)$count['invoice_id']]['transaction_count'] = (int)$count['transaction_count']; }
        }
        return $result;
    }

    public static function rows($invoice, bool $include_merge=true, ?callable $authorize_original=null): array
    {
        if ($include_merge && class_exists('SN_Invoice_Merge') && SN_Invoice_Merge::installed()) {
            $authorize_original=$authorize_original??static function($original) use($invoice): bool {
                if ((int)$original->id===(int)$invoice->id) { return true; }
                return function_exists('is_user_logged_in') && is_user_logged_in() &&
                    (current_user_can('manage_options') || (class_exists('SN_Scope_Service') && (new SN_Scope_Service())->can_view_invoice(get_current_user_id(),(int)$original->id)));
            };
            $merged=SN_Invoice_Merge::transaction_rows($invoice,$authorize_original);
            if ($merged!==null) { return $merged; }
        }
        global $wpdb;
        $invoice = (object)$invoice;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}sn_payments WHERE invoice_id=%d ORDER BY payment_stage_no ASC,id ASC", (int)$invoice->id), ARRAY_A) ?: [];
        $context = self::trace_context([(int)$invoice->id])[(int)$invoice->id] ?? [];
        $context['invoice_code'] = (string)($invoice->invoice_code ?? '');
        foreach ($rows as &$row) {
            $row += self::trace_reference($row, $context);
            $proof = json_decode((string)($row['proof_data'] ?? ''), true);
            $row['is_gateway'] = !empty($row['authority']);
            $row['is_transaction'] = !$row['is_gateway'] && is_array($proof);
            if (!is_array($proof)) {
                // Historical rows never had their own proof snapshot.
                $proof = (int)($row['payment_stage_no'] ?? 1) === (int)($invoice->current_payment_stage ?? 1) && empty($row['authority']) ? (array)$invoice : [];
            }
            $row['proof'] = array_intersect_key($proof, array_flip(self::proof_fields()));
            $row['receipt_urls'] = SN_Helpers::receipt_urls($proof);
            $row['amount_fmt'] = SN_Helpers::format_price((float)$row['amount']);
            $row['stage_no'] = (int)($row['payment_stage_no'] ?? 1);
            $row['source_label'] = SN_Helpers::payment_source_label((string)($row['payment_source'] ?? ''));
            $row['status_label'] = ['pending'=>'در انتظار بررسی','approved'=>'تأیید شده','paid'=>'پرداخت شده','verified'=>'پرداخت درگاهی ثبت شده','rejected'=>'رد شده','failed'=>'ناموفق','expired'=>'منقضی'][$row['status']] ?? (string)$row['status'];
            if($row['is_gateway'])$row['status_label']=['pending'=>'درخواست درگاه؛ پرداخت تأیید نشده','manual_hold'=>'واریز دستی انتخاب شده؛ لغو بانکی نیست','reconcile_error'=>'پرداخت درگاه نیازمند تطبیق مالی'][$row['status']]??$row['status_label'];
            $row['created_at_jalali'] = SN_Helpers::gregorian_to_jalali_date((string)$row['created_at']);
            unset($row['proof_data'], $row['submission_key'], $row['authority']);
        }
        unset($row);
        return $rows;
    }

    public static function proof_fields(): array
    {
        return ['manual_tracking_number','entry_mode','manual_transfer_type','manual_account_last6','manual_tracking_last6','manual_account_owner','manual_card_from','manual_card_to','manual_card_to_number','manual_paid_at','manual_paid_at_jalali','receipt_url','receipt_file','receipt_urls'];
    }

    public static function pending_rows(int $invoice_id, int $stage_no): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}sn_payments WHERE invoice_id=%d AND payment_stage_no=%d AND status='pending' AND COALESCE(authority,'')='' ORDER BY id ASC", $invoice_id, $stage_no), ARRAY_A) ?: [];
    }

    public static function summary(array $rows, int $stage_no, float $due): array
    {
        $pending = 0.0; $recorded = 0.0; $count = 0; $independent = false;
        foreach ($rows as $row) {
            if ((int)($row['payment_stage_no'] ?? $row['stage_no'] ?? 1) !== $stage_no) { continue; }
            $is_gateway = !empty($row['authority']) || !empty($row['is_gateway']) || in_array((string)($row['pay_method'] ?? ''), ['online','gateway','zibal','zarinpal'], true);
            if (!$is_gateway && (!empty($row['is_transaction']) || !empty($row['proof_data']))) { $independent = true; }
            // An unfinished gateway request is not a registered bank transfer.
            if ((string)($row['status'] ?? '') === 'pending' && $is_gateway) { continue; }
            if (in_array((string)($row['status'] ?? ''),['pending','approved','paid','verified'],true)) { $recorded += max(0,(float)$row['amount']); }
            if ((string)($row['status'] ?? '') !== 'pending' || !empty($row['authority']) || !empty($row['is_gateway'])) { continue; }
            if (in_array((string)($row['pay_method'] ?? ''), ['online','gateway','zibal','zarinpal'], true)) { continue; }
            $pending += max(0, (float)$row['amount']); $count++;
        }
        return ['recorded_amount'=>round($recorded,2),'pending_amount'=>round($pending,2),'pending_count'=>$count,'available_amount'=>max(0,round($due-$pending,2)), 'independent'=>$independent, 'ready'=>$count>0 && abs($pending-$due)<0.005];
    }

    public static function parse_amount($value): float
    {
        if (!is_scalar($value)) { return -1; }
        $value = SN_Helpers::to_english_nums((string)$value);
        $value = preg_replace('/[,٬\s]+/u','',$value);
        return preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D',$value) ? (float)$value : -1;
    }

    public static function amount_error(float $amount, float $due, float $pending): string
    {
        if (!is_finite($amount) || $amount <= 0 || round($amount,2) !== $amount) { return 'مبلغ این تراکنش را به‌درستی وارد کنید'; }
        if ($amount - max(0,$due-$pending) > 0.005) { return 'مبلغ تراکنش از مانده قابل ثبت این مرحله بیشتر است؛ تراکنش‌های قبلی را بررسی کنید'; }
        return '';
    }
}
