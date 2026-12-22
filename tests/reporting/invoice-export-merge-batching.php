<?php
/** Include only while the guarded native merge fixture has its active overlay. */
if (PHP_SAPI !== 'cli' || !defined('SN_MERGE_TEST_SANDBOX') || SN_MERGE_TEST_SANDBOX !== true
    || wp_get_environment_type() !== 'local' || !preg_match('/^sn_case_[a-f0-9]+_test$/D', DB_NAME)
    || realpath(ABSPATH) !== '/var/www/html' || SN_VERSION !== '2.0.254'
    || getenv('SN_INVOICE_MERGE_LOCAL') !== 'YES' || file_exists('/home/payasetareh')
    || !function_exists('mn_ok') || !SN_Invoice_Merge::installed()) {
    throw new RuntimeException('Active disposable synthetic merge fixture required');
}
$oracle_path = getenv('SN_INVOICE_EXPORT_ORACLE');
if (!$oracle_path || hash_file('sha256', $oracle_path) !== '0efe4573bae1bcdf40699e5c4d63149c83734ada5f48f1a9a980bc52e20dd453') {
    throw new RuntimeException('Pinned 2.0.251 report source required');
}
$oracle_source = str_replace('final class SN_Invoice_Financial_Report', 'final class SN_Invoice_Financial_Report_251_Oracle', file_get_contents($oracle_path));
eval('?>'.$oracle_source);
$oracle_report = new SN_Invoice_Financial_Report_251_Oracle($wpdb);
$new_report = new SN_Invoice_Financial_Report($wpdb);
$before_checks = $GLOBALS['merge_native_checks'];
foreach ([['1=1', []], ['i.id=%d', [101]], ['i.seller_id=%d', [201]], ['i.seller_id=%d', [202]],
          SN_Invoice_Financial_Report::condition($wpdb, 'needs_review'),
          SN_Invoice_Financial_Report::condition($wpdb, 'paid')] as $case_index => [$where, $args]) {
    foreach ([1, 200] as $page_size) {
        mn_ok($new_report->invoices($where, $args, 0, $page_size) === $oracle_report->invoices($where, $args, 0, $page_size),
            'bounded active merge projection equals 251 oracle '.$case_index.'/'.$page_size);
    }
}
$bounded_rows = $new_report->invoices('1=1', [], 0, 200);
mn_ok(array_map('intval', array_column($bounded_rows, 'id')) === [101], 'bounded invoice CSV excludes original merged sources');
mn_ok((float)$bounded_rows[0]['confirmed_amount'] === 70000000.0 && (float)$bounded_rows[0]['remaining_amount'] === 130000000.0
    && (int)$bounded_rows[0]['confirmed_count'] === 6, 'bounded canonical ledger retains receipts and independent administrative approval exactly once');
$full_relation = SN_Invoice_Merge::payment_source($wpdb);
$bounded_relation = SN_Invoice_Merge::payment_source($wpdb, [101, 102, 103]);
$full_events = $wpdb->get_results("SELECT p.* FROM {$full_relation} p WHERE p.invoice_id=101 ORDER BY p.id", ARRAY_A);
$bounded_events = $wpdb->get_results("SELECT p.* FROM {$bounded_relation} p WHERE p.invoice_id=101 ORDER BY p.id", ARRAY_A);
mn_ok($bounded_events === $full_events && count($bounded_events) === 9, 'bounded physical union retains every rejected and approved original event');
$empty_relation = SN_Invoice_Merge::payment_source($wpdb, []);
mn_ok((int)$wpdb->get_var("SELECT COUNT(*) FROM {$empty_relation} p") === 0, 'empty original family cannot become an unbounded ledger read');
mn_ok(hash_equals(SN_Invoice_Merge::dry_run($spec)['snapshot_hash'], $dry['snapshot_hash']), 'bounded export leaves original invoice payment approval membership and commission snapshot unchanged');
$GLOBALS['export_merge_batch_checks'] = $GLOBALS['merge_native_checks'] - $before_checks;
echo 'EXPORT_MERGE_BATCH_TOTAL '.$GLOBALS['export_merge_batch_checks'].PHP_EOL;
