<?php
/** Entirely synthetic data. No production invoice/customer/recipient identities. */
function sn_merge_fixture(): array
{
    $invoices=[];
    foreach ([[101,201,200000000,4],[102,202,10000000,1],[103,202,190000000,1]] as [$id,$seller,$face,$stage]) {
        $invoices[]=['id'=>(string)$id,'invoice_code'=>'SYN-MERGE-'.$id,'customer_wp_id'=>'301','seller_id'=>(string)$seller,
            'payment_total_amount'=>(string)$face.'.00','current_payment_stage'=>(string)$stage];
    }
    $stages=[];
    foreach ([[401,101,1,20000000,'approved','online'],[402,101,2,20000000,'approved','card'],
        [403,101,3,10000000,'approved','card'],[404,101,4,10000000,'rejected','card'],
        [405,102,1,10000000,'approved','online'],[406,103,1,10000000,'approved','admin']] as [$id,$invoice,$n,$amount,$status,$method]) {
        $stages[]=['id'=>(string)$id,'invoice_id'=>(string)$invoice,'stage_no'=>(string)$n,'requested_amount'=>(string)$amount.'.00',
            'status'=>$status,'pay_method'=>$method,'approved_at'=>$status==='approved'?'2026-01-03 12:00:00':null];
    }
    $payments=[];
    foreach ([[501,101,1,20000000,'approved'],[502,101,2,10000000,'approved'],[503,101,2,10000000,'approved'],
        [504,101,3,10000000,'approved'],[505,102,1,10000000,'approved'],[506,103,1,10000000,'rejected'],
        [507,101,2,10000000,'rejected'],[508,101,4,10000000,'rejected']] as [$id,$invoice,$n,$amount,$status]) {
        $payments[]=['id'=>(string)$id,'invoice_id'=>(string)$invoice,'payment_stage_no'=>(string)$n,'amount'=>(string)$amount.'.00',
            'status'=>$status,'pay_method'=>in_array($id,[501,505,506],true)?'online':'card','payment_source'=>'synthetic',
            'created_at'=>'2026-01-03 10:00:00','updated_at'=>'2026-01-03 12:00:00'];
    }
    $spec=['canonical_invoice_id'=>101,'source_invoice_ids'=>[102,103],'customer_wp_id'=>301,
        'expected_face'=>'200000000.00','expected_paid'=>'70000000.00','expected_remaining'=>'130000000.00',
        'administrative_approvals'=>[['stage_id'=>406,'amount'=>'10000000.00','approved_at'=>'2026-01-03 12:00:00','evidence'=>'synthetic administrative review']],
        'protected'=>['sn_project_memberships'=>[601],'sn_dot_cases'=>[701],'sn_wallet_transactions'=>[801,802,803,804],'sn_subscription_plus_sales'=>[901,902]]];
    return compact('invoices','stages','payments','spec');
}
