<?php
if (!defined('ABSPATH')) { exit; }

/** Exact, read-only event projection. A stage is not a second copy of its receipts. */
final class SN_Invoice_Merge_Projection
{
    public static function minor($value): int
    {
        $text = (string)$value;
        if (!preg_match('/^(0|[1-9][0-9]{0,15})(?:\.([0-9]{1,2}))?$/D', $text, $m)) {
            throw new InvalidArgumentException('Invalid merge amount');
        }
        return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
    }

    public static function decimal(int $value): string
    {
        if ($value < 0) { throw new InvalidArgumentException('Negative merge amount'); }
        return intdiv($value, 100) . '.' . str_pad((string)($value % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function ordered($value)
    {
        if (!is_array($value)) { return $value; }
        if ($value && array_keys($value) !== range(0, count($value)-1)) { ksort($value, SORT_STRING); }
        foreach ($value as &$item) { $item = self::ordered($item); }
        unset($item);
        return $value;
    }

    public static function digest(array $value): string
    {
        return hash('sha256', self::canonical_json($value));
    }

    public static function canonical_json(array $value): string
    {
        return json_encode(self::ordered($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function indexed(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id < 1 || isset($result[$id])) { throw new RuntimeException('Duplicate/missing original identity'); }
            $result[$id] = $row;
        }
        ksort($result, SORT_NUMERIC);
        return $result;
    }

    public static function project(array $invoices, array $payments, array $stages, array $spec): array
    {
        $canonical = (int)($spec['canonical_invoice_id'] ?? 0);
        $sources = array_map('intval', $spec['source_invoice_ids'] ?? []);
        if ($canonical < 1 || count($sources) !== 2 || count(array_unique($sources)) !== 2
            || in_array($canonical, $sources, true) || min($sources) < 1) {
            throw new RuntimeException('Exactly two distinct sources and one canonical invoice required');
        }
        $ids = array_merge([$canonical], $sources); sort($ids, SORT_NUMERIC);
        $inv = self::indexed($invoices);
        if (array_keys($inv) !== $ids) { throw new RuntimeException('Unexpected invoice closure'); }
        $customer = (int)($spec['customer_wp_id'] ?? 0);
        if ($customer < 1) { throw new RuntimeException('Verified customer identity required'); }
        foreach ($inv as $row) {
            if ((int)($row['customer_wp_id'] ?? 0) !== $customer) { throw new RuntimeException('Cross-customer merge forbidden'); }
        }
        $face = self::minor($inv[$canonical]['payment_total_amount']);
        if ($face <= 0 || $face !== self::minor($spec['expected_face'])) { throw new RuntimeException('Canonical face changed'); }
        $by_pair = []; $stage_ids = self::indexed($stages);
        if (!$stage_ids) { throw new RuntimeException('Original stages missing'); }
        foreach ($stage_ids as $id => $row) {
            $invoice = (int)$row['invoice_id']; $number = (int)$row['stage_no'];
            $pair = $invoice . ':' . $number;
            if (!isset($inv[$invoice]) || $number < 1 || isset($by_pair[$pair])) { throw new RuntimeException('Original stage identity collision'); }
            self::minor($row['requested_amount']); $by_pair[$pair] = $row;
        }
        $approved_by_pair = []; $events = [];
        foreach (self::indexed($payments) as $id => $row) {
            $invoice = (int)$row['invoice_id']; $number = (int)$row['payment_stage_no'];
            $pair = $invoice . ':' . $number; $stage = $by_pair[$pair] ?? null;
            if (!$stage) { throw new RuntimeException('Payment has no original stage'); }
            $amount = self::minor($row['amount']); $status = (string)$row['status'];
            if (!in_array($status, ['approved','paid','rejected','failed','expired','cancelled'], true)) {
                throw new RuntimeException('Unresolved/new bank or receipt event; refresh preflight');
            }
            $counted = in_array($status, ['approved','paid'], true);
            if ($counted && ($amount <= 0 || !in_array($stage['status'], ['approved','paid'], true))) {
                throw new RuntimeException('Inconsistent financial approval');
            }
            if ($counted) { $approved_by_pair[$pair] = ($approved_by_pair[$pair] ?? 0) + $amount; }
            $events[] = self::event('payment:' . $id, 'payment', $row, $stage, $inv[$invoice], $amount, $counted);
        }
        $fallbacks = [];
        foreach ($spec['administrative_approvals'] ?? [] as $approval) {
            $id = (int)($approval['stage_id'] ?? 0);
            if (!$id || isset($fallbacks[$id]) || !isset($stage_ids[$id]) || trim((string)($approval['evidence'] ?? '')) === '') {
                throw new RuntimeException('Explicit administrative evidence required');
            }
            $fallbacks[$id] = $approval;
        }
        foreach ($stage_ids as $id => $stage) {
            $pair = $stage['invoice_id'] . ':' . $stage['stage_no'];
            $sum = $approved_by_pair[$pair] ?? 0; $amount = self::minor($stage['requested_amount']);
            if ($sum > 0) {
                if ($sum !== $amount) { throw new RuntimeException('Stage/receipt amount mismatch'); }
                continue;
            }
            if (in_array($stage['status'], ['paid','approved'], true)) {
                $approval = $fallbacks[$id] ?? [];
                if (($stage['pay_method'] ?? '') !== 'admin' || $amount <= 0
                    || self::minor($approval['amount'] ?? '') !== $amount
                    || empty($stage['approved_at']) || $stage['approved_at'] !== ($approval['approved_at'] ?? '')) {
                    throw new RuntimeException('Unexplained approved stage without accepted receipts');
                }
                $row = ['id'=>0,'invoice_id'=>$stage['invoice_id'],'amount'=>self::decimal($amount),
                    'status'=>'approved','pay_method'=>'admin','payment_source'=>'administrative_stage_approval',
                    'created_at'=>$stage['approved_at'],'updated_at'=>$stage['approved_at']];
                $events[] = self::event('stage-approval:' . $id, 'stage_approval', $row, $stage, $inv[(int)$stage['invoice_id']], $amount, true);
            } elseif (!in_array($stage['status'], ['rejected','cancelled'], true)) {
                throw new RuntimeException('Unresolved stage; merge held');
            }
        }
        $paid = array_sum(array_map(static fn($e) => $e['counted'] ? self::minor($e['amount']) : 0, $events));
        if ($paid > $face || $paid !== self::minor($spec['expected_paid']) || $face - $paid !== self::minor($spec['expected_remaining'])) {
            throw new RuntimeException('Verified consolidated totals changed');
        }
        $last = max(array_map(static fn($s) => (int)$s['invoice_id'] === $canonical ? (int)$s['stage_no'] : 0, $stage_ids));
        $rejected = $by_pair[$canonical . ':' . $last] ?? [];
        if (!$last || ($rejected['status'] ?? '') !== 'rejected' || (int)$inv[$canonical]['current_payment_stage'] !== $last) {
            throw new RuntimeException('Canonical rejected-stage audit no longer matches');
        }
        usort($events, static fn($a,$b) => [$a['event_at'],$a['event_key']] <=> [$b['event_at'],$b['event_key']]);
        return ['canonical_invoice_id'=>$canonical,'source_invoice_ids'=>$sources,'customer_wp_id'=>$customer,
            'face'=>self::decimal($face),'paid'=>self::decimal($paid),'remaining'=>self::decimal($face-$paid),
            'historical_stage_cutoff'=>$last,'accepted_event_count'=>count(array_filter($events,static fn($e)=>$e['counted'])),
            'events'=>$events];
    }

    private static function event(string $key, string $kind, array $row, array $stage, array $invoice, int $amount, bool $counted): array
    {
        return ['event_key'=>$key,'kind'=>$kind,'original_invoice_id'=>(int)$invoice['id'],
            'original_invoice_code'=>(string)$invoice['invoice_code'],'original_payment_id'=>$kind==='payment' ? (int)$row['id'] : null,
            'original_stage_id'=>(int)$stage['id'],'original_stage_no'=>(int)$stage['stage_no'],
            'original_seller_id'=>(int)$invoice['seller_id'],'amount'=>self::decimal($amount),'counted'=>$counted,
            'status'=>(string)$row['status'],'pay_method'=>(string)($row['pay_method'] ?? ''),
            'payment_source'=>(string)($row['payment_source'] ?? ''),
            'event_at'=>(string)(($row['updated_at'] ?? '') ?: ($row['created_at'] ?? '')),
            'original_row_sha256'=>self::digest($kind==='payment' ? $row : $stage),
            'snapshot'=>$row];
    }
}
