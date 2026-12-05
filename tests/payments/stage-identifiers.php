<?php
/** Pure synthetic identifier projections; no WordPress, network or database. */
if(PHP_SAPI!=='cli')exit(74);
define('ABSPATH','/synthetic-stage-identifiers/');
require dirname(__DIR__,2).'/includes/class-sn-payment-transactions.php';
$checks=0;
function identity_ok($v,string $name): void {global $checks;if(!$v)throw new RuntimeException('FAIL '.$name);++$checks;echo 'PASS '.$name.PHP_EOL;}
$code='12345678';$context=['invoice_code'=>$code,'stage_ids'=>[1=>31,2=>32,3=>33],'stage_count'=>3,'transaction_count'=>4];
$row=['id'=>71,'invoice_id'=>21,'payment_stage_no'=>1,'proof_data'=>json_encode(['_gateway_order_id'=>$code.'/1'])];
$first=SN_Payment_Transactions::trace_reference($row,$context);
identity_ok($first['registered_invoice_code']===$code && $first['stage_invoice_code']===$code.'/1','invoice code and issued payment-stage alias are distinct');
identity_ok($first['gateway_order_id']===$code.'/1' && $first['gateway_order_evidence']==='stored','exact stored gateway order remains available');
identity_ok($first['historical_stage_no']===1,'payment owns its historical stage');
$another=SN_Payment_Transactions::trace_reference(array_replace($row,['id'=>72]),$context);
identity_ok($another['transaction_code']!==$first['transaction_code'] && $another['stage_invoice_code']===$first['stage_invoice_code'],'two attempts share a stage but never a payment identity');
$second=SN_Payment_Transactions::trace_reference(array_replace($row,['id'=>73,'payment_stage_no'=>2,'proof_data'=>json_encode(['_gateway_order_id'=>$code.'/2'])]),$context);
identity_ok($second['stage_invoice_code']===$code.'/2' && $second['gateway_order_id']===$code.'/2','second payment stage remains distinct');
$simple=SN_Payment_Transactions::trace_reference(array_replace($row,['proof_data'=>json_encode(['_gateway_order_id'=>$code])]),$context);
identity_ok($simple['gateway_order_id']===$code && $first['gateway_order_id']===$code.'/1','plain and suffixed recorded orders coexist without normalization');
$missing=SN_Payment_Transactions::trace_reference(array_replace($row,['proof_data'=>null,'current_payment_stage'=>3]),$context);
identity_ok($missing['gateway_order_id']==='' && $missing['gateway_order_evidence']==='not_recorded','missing gateway snapshot never rebuilt from current invoice stage');
identity_ok($missing['stage_invoice_code']===$code.'/1','missing order evidence does not erase independently issued historical stage');
$bad=SN_Payment_Transactions::gateway_order_identity(['proof_data'=>json_encode(['_gateway_order_id'=>['wrong']])]);
identity_ok($bad['gateway_order_id']==='' && $bad['gateway_order_evidence']==='invalid','malformed order snapshot is explicit');
$unknown=SN_Payment_Transactions::trace_reference(['id'=>99,'invoice_id'=>21,'invoice_code'=>$code],$context);
identity_ok($unknown['historical_stage_no']===0 && $unknown['stage_reference']==='' && $unknown['stage_invoice_code']==='','unknown payment stage never becomes stage one');
$orphan=SN_Payment_Transactions::trace_reference(array_replace($row,['payment_stage_no'=>8]),$context);
identity_ok($orphan['stage_reference']==='' && $orphan['stage_invoice_code']==='','unissued stage never gets an issued alias');
$history=['available'=>true,'stages'=>[['stage_no'=>1,'original_invoice_id'=>21],['stage_no'=>3,'original_invoice_id'=>21],['stage_no'=>3,'original_invoice_id'=>22]]];
$invoice=['id'=>21,'invoice_code'=>$code,'current_payment_stage'=>3,'display_invoice_code'=>'SHARED-PURCHASE'];
$identity=SN_Payment_Transactions::invoice_identity($invoice,$history);
identity_ok($identity['registered_invoice_code']===$code && $identity['current_stage_invoice_code']===$code.'/3','invoice current stage is separate from historical payment and shared purchase reference');
identity_ok($first['stage_invoice_code']===$code.'/1','advancing invoice leaves earlier payment alias unchanged');
$history['stages'][]=['stage_no'=>3,'original_invoice_id'=>21];
identity_ok(SN_Payment_Transactions::invoice_identity($invoice,$history)['current_stage_invoice_code']==='','ambiguous issued stage fails closed for display alias');
identity_ok(SN_Payment_Transactions::invoice_identity($invoice,['available'=>false])['current_stage_invoice_code']==='','unavailable stage history never invents alias');
$local=[];$provider=[];
foreach([['4001',$code,1,71],['4002',$code.'/1',1,72],['4003',$code.'/2',2,73]] as [$track,$order,$stage,$payment]){
 $local[]=['trackId'=>$track,'orderId'=>$order,'amount'=>'1000','_invoice'=>['id'=>21,'invoice_code'=>$code,'payment_row_id'=>$payment,'trace_stage_no'=>$stage]];
 $provider[]=['trackId'=>$track,'orderId'=>$order,'amount'=>'1000','status'=>'1'];
}
$matched=SN_Payment_Transactions::match_zibal_rows($provider,$local);
identity_ok(count($matched)===3 && array_column(array_column($matched,'_invoice'),'payment_row_id')===[71,72,73],'exact tracks retain all attempts and the two stage identities');
identity_ok(array_column($matched,'orderId')===array_column($provider,'orderId'),'provider order strings remain byte-for-byte unchanged');
identity_ok(SN_Payment_Transactions::match_zibal_rows($provider,$local)===$matched,'repeat projection is idempotent and read-only');
foreach([
 ['trackId'=>'4999','orderId'=>$code.'/1','amount'=>'1000'],
 ['trackId'=>'4001','orderId'=>$code.'/1','amount'=>'1000'],
 ['trackId'=>'4001','orderId'=>$code,'amount'=>'999'],
 ['trackId'=>'','orderId'=>'SHARED-PURCHASE','amount'=>'1000'],
] as $n=>$remote){
 $remote['_invoice']=['id'=>999,'payment_row_id'=>999];
 $out=SN_Payment_Transactions::match_zibal_rows([$remote],$local)[0];
 identity_ok(!isset($out['_invoice']),'unmatched/conflicting provider row cannot borrow invoice '.$n);
 identity_ok($out['orderId']===$remote['orderId'],'unmatched order is preserved '.$n);
}
$duplicate=$local;$duplicate[]=$local[0];$ambiguous=SN_Payment_Transactions::match_zibal_rows([$provider[0]],$duplicate)[0];
identity_ok(!isset($ambiguous['_invoice']) && $ambiguous['_match_state']==='ambiguous_track','duplicate local track cannot silently choose a payment');
identity_ok($row['proof_data']===json_encode(['_gateway_order_id'=>$code.'/1']),'original stored proof remains unchanged');
$blocked=false;try{SN_Payment_Transactions::match_zibal_rows([$provider[0],array_replace($provider[0],['orderId'=>$code.'/9'])],$local);}catch(InvalidArgumentException $expected){$blocked=true;}
identity_ok($blocked,'conflicting provider duplicate cannot silently replace an order');
identity_ok(SN_Payment_Transactions::gateway_order_identity([])['gateway_order_evidence']==='not_loaded','unloaded metadata is distinct from missing recorded evidence');
$malformed=SN_Payment_Transactions::match_zibal_rows([['trackId'=>['4001'],'orderId'=>$code,'amount'=>'1000']],$local);
identity_ok(!isset($malformed[0]['_invoice']),'nonscalar provider reference fails closed without conversion warnings');
echo 'STAGE_IDENTITY_TOTAL '.$checks.PHP_EOL;
