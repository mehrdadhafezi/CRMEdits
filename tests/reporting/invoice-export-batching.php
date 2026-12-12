<?php
/** Read-only bounded-query equivalence against the pinned 2.0.251 SQL oracle. */
require __DIR__.'/invoice-financial.php';
$wpdb->last_error = '';
$startChecks = $checks;

// Export the trusted Git blob to a private temporary path; see README.md.
$path = getenv('SN_INVOICE_EXPORT_ORACLE');
if (!$path || hash_file('sha256', $path) !== '0efe4573bae1bcdf40699e5c4d63149c83734ada5f48f1a9a980bc52e20dd453') {
    throw new RuntimeException('Pinned 2.0.251 report source required');
}
$oracle = str_replace('final class SN_Invoice_Financial_Report', 'final class SN_Invoice_Financial_Report_251_Oracle', file_get_contents($path));
eval('?>'.$oracle);
$legacy = new SN_Invoice_Financial_Report_251_Oracle($wpdb);
$cases = [
    filters(), filters(['status'=>'paid']), filters(['status'=>'needs_review']),
    filters(['status'=>'pre_invoice']), filters(['status'=>'cancelled']),
    filters(['finance'=>'partial']), filters(['finance'=>'settled']),
    filters(['finance'=>'mismatch']), filters(['finance'=>'unapplied']),
    filters(['seller_ids'=>[20]]), filters(['seller_ids'=>[999]]),
    filters(['status'=>"paid' OR 1=1 --"]),
];
foreach ($cases as $index => $f) {
    [$where, $args] = invoke('build_invoices_where', $f);
    ok($report->invoices($where, $args, 0, 500) === $legacy->invoices($where, $args, 0, 500),
        'bounded projection exactly matches legacy financial/filter rows '.$index);
    $expected = array_map('intval', array_column($legacy->groups($where, $args), 'group_key'));
    $actual = $report->seller_ids($where, $args);
    sort($expected); sort($actual);
    ok($actual === $expected, 'lightweight seller IDs match legacy grouped seller set '.$index);
}

$before = count($wpdb->queries);
$page = $report->invoices('1=1', [], 0, 200);
$queries = array_slice($wpdb->queries, $before);
$bounded = false;
foreach ($queries as $sql) {
    if (preg_match('/ p WHERE p[.]invoice_id IN \(([^)]+)\) GROUP BY p[.]invoice_id/', $sql, $match)) {
        $ids = array_map('intval', explode(',', $match[1]));
        $bounded = count($ids) === 200 && $ids === array_map('intval', array_column($page, 'id'));
    }
}
ok($bounded, 'ledger aggregate contains exactly the selected 200 invoice IDs');
ok(SN_Invoice_Merge::payment_source($wpdb) === 'test_sn_payments', 'omitted ledger bound preserves the default uninstalled relation');
$empty = SN_Invoice_Merge::payment_source($wpdb, []);
ok((int)$wpdb->get_var("SELECT COUNT(*) FROM {$empty} p") === 0, 'empty ledger bound cannot read the full payment table');
$selected = SN_Invoice_Merge::payment_source($wpdb, [1, 2, 2, -1, 0]);
ok($selected === '(SELECT * FROM test_sn_payments WHERE invoice_id IN (1,2))', 'physical ledger bounds use unique positive integer identifiers');

$before = count($wpdb->queries);
$report->seller_ids('1=1', []);
$queries = array_slice($wpdb->queries, $before);
ok(count($queries) === 1 && !str_contains($queries[0], 'SUM(') && !str_contains($queries[0], 'GROUP BY'),
    'seller identity discovery performs no unused financial aggregation');
$all = []; $cursor = 0;
do {
    $batch = $report->invoices('1=1', [], $cursor);
    foreach ($batch as $row) { $all[] = (int)$row['id']; $cursor = (int)$row['id']; }
} while (count($batch) === 200);
$expected = array_map('intval', array_column($wpdb->get_results('SELECT id FROM test_sn_invoices ORDER BY id'), 'id'));
ok($all === $expected && count($all) > 5000 && count($all) === count(array_unique($all)),
    'full keyset traversal retains more than 5000 rows with no gaps or duplicate invoices');
ok($report->invoices('1=1', [], PHP_INT_MAX) === [], 'exhausted cursor returns no ledger rows');
try {
    SN_Invoice_Financial_Report::condition($wpdb, 'paid', 'i', 'f;invalid');
    ok(false, 'invalid alias');
} catch (InvalidArgumentException $e) {
    ok(true, 'invalid joined-ledger alias is rejected');
}

final class ExportFilterRaceDB {
    public string $prefix = 'test_';
    public string $last_error = '';
    private $db;
    public bool $changed = false;
    public function __construct($db) { $this->db = $db; }
    public function prepare($sql, ...$args) { return $this->db->prepare($sql, ...$args); }
    public function get_results($sql, $format = ARRAY_A) {
        $rows = $this->db->get_results($sql, $format);
        if (!$this->changed && str_starts_with($sql, 'SELECT i.id FROM')) {
            $this->changed = true;
            $this->db->memory->exec('UPDATE test_sn_invoices SET seller_id=999 WHERE id=1');
        }
        return $rows;
    }
}
$race = new ExportFilterRaceDB($wpdb);
try {
    $raced = (new SN_Invoice_Financial_Report($race))->invoices('i.seller_id=%d', [10], 0, 200);
    ok(count($raced) === 200 && !in_array(1, array_column($raced, 'id')) && array_unique(array_column($raced, 'seller_id')) === [10],
        'row leaving its filter is excluded and the batch fills from later IDs');
} finally {
    $wpdb->memory->exec('UPDATE test_sn_invoices SET seller_id=10 WHERE id=1');
}
echo 'EXPORT_BATCH_TOTAL '.($checks - $startChecks).PHP_EOL;
