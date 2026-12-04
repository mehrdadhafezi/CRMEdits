<?php
if (PHP_SAPI!=='cli') { exit(1); }
define('ABSPATH','/synthetic-merge-contract/');
require_once dirname(__DIR__,2).'/includes/class-sn-invoice-merge-projection.php';
require_once __DIR__.'/fixtures.php';
$checks=0;
function merge_ok($ok,string $label): void { global $checks; if (!$ok) { throw new RuntimeException('FAIL '.$label); } ++$checks; echo 'PASS '.$label.PHP_EOL; }
function merge_project(array $f): array { return SN_Invoice_Merge_Projection::project($f['invoices'],$f['payments'],$f['stages'],$f['spec']); }
function merge_reject(callable $change,string $label): void { $f=sn_merge_fixture(); $change($f); try { merge_project($f); } catch (Throwable $e) { merge_ok(true,$label); return; } throw new RuntimeException('FAIL '.$label); }
$f=sn_merge_fixture(); $before=SN_Invoice_Merge_Projection::digest($f); $p=merge_project($f);
merge_ok($p['face']==='200000000.00' && $p['paid']==='70000000.00' && $p['remaining']==='130000000.00','one canonical face and exact consolidated money');
merge_ok($p['accepted_event_count']===6 && count($p['events'])===9,'six accepted events and three visible rejections');
$admin=array_values(array_filter($p['events'],static fn($e)=>$e['kind']==='stage_approval'));
merge_ok(count($admin)===1 && $admin[0]['event_key']==='stage-approval:406' && $admin[0]['original_payment_id']===null,'stage approval is distinct from rejected gateway receipt');
merge_ok(count(array_filter($p['events'],static fn($e)=>$e['original_stage_id']===402 && $e['counted']))===2,'two independent approved receipts retained on original stage two');
merge_ok(array_sum(array_map(static fn($e)=>$e['kind']==='payment' && $e['counted']?(float)$e['amount']:0,$p['events']))===60000000.0,'accepted physical receipts remain sixty million');
merge_ok(count(array_filter($p['events'],static fn($e)=>$e['status']==='rejected' && !$e['counted']))===3,'rejected transactions never count');
merge_ok($p['historical_stage_cutoff']===4 && $f['stages'][3]['status']==='rejected','rejected fourth stage is not rewritten or reused');
merge_ok(SN_Invoice_Merge_Projection::digest($f)===$before,'projection leaves every input record unchanged');
merge_ok(count(array_unique(array_column($p['events'],'event_key')))===9,'stable original event identities are unique');
merge_ok(merge_project($f)===$p,'repeat projection is deterministic and idempotent');
merge_ok(count(array_filter($p['events'],static fn($e)=>$e['original_invoice_id']===103 && $e['original_seller_id']===202))===2,'original attribution survives canonical seller difference');
merge_reject(static function(&$f){$f['invoices'][1]['customer_wp_id']='999';},'different customer blocked');
merge_reject(static function(&$f){$f['spec']['source_invoice_ids']=[102,102];},'duplicate source mapping blocked');
merge_reject(static function(&$f){$f['spec']['source_invoice_ids']=[101,102];},'self mapping blocked');
merge_reject(static function(&$f){$f['payments'][]=$f['payments'][0];},'duplicate receipt blocked');
merge_reject(static function(&$f){$f['stages'][]=array_merge($f['stages'][0],['id'=>'999']);},'original stage unique-key collision blocked');
merge_reject(static function(&$f){$f['payments'][0]['status']='verified';},'unapplied bank verification stops stale merge');
merge_reject(static function(&$f){$f['payments'][0]['status']='pending';},'new unresolved payment stops merge');
merge_reject(static function(&$f){$f['spec']['administrative_approvals']=[];},'unproven admin stage is not silently counted');
merge_reject(static function(&$f){$f['stages'][5]['pay_method']='online';},'gateway rejection cannot masquerade as admin approval');
merge_reject(static function(&$f){$f['spec']['administrative_approvals'][0]['approved_at']='2026-01-04 12:00:00';},'admin approval timestamp must match evidence');
merge_reject(static function(&$f){$f['payments'][1]['amount']='9999999.99';},'stage and accepted receipt sum mismatch stops merge');
merge_reject(static function(&$f){$f['stages'][3]['status']='approved';},'changed rejected fourth stage requires new review');
merge_reject(static function(&$f){$f['invoices'][0]['payment_total_amount']='400000000.00';},'source faces cannot be added to canonical face');
foreach (['NaN','Infinity','-1','1.001','1e20','bad'] as $value) { try { SN_Invoice_Merge_Projection::minor($value); } catch (Throwable $e) { merge_ok(true,'invalid exact amount rejected '.$value); continue; } throw new RuntimeException('Invalid amount accepted'); }
merge_ok(SN_Invoice_Merge_Projection::decimal(SN_Invoice_Merge_Projection::minor('10000000.01'))==='10000000.01','decimal money round trips exactly');
echo 'MERGE_PROJECTION_TOTAL '.$checks.PHP_EOL;
