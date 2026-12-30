<?php
/** The fiscal daily report is added up from what FRCS signed. */
require __DIR__ . '/_vms.php';
date_default_timezone_set('Pacific/Fiji');

use App\Services\FiscalisationService;
use App\Services\FiscalReportService;

/** A fake FRCS whose answers carry the tax it worked out. */
class TaxFrcs extends FakeFrcs
{
    public function __invoke(string $method, string $url, array $headers, ?string $body): array
    {
        $res = parent::__invoke($method, $url, $headers, $body);
        if ($method !== 'POST' || $res['status'] !== 200) return $res;
        $tax = [];
        foreach (json_decode((string)$body, true)['items'] as $it) {
            $l = $it['labels'][0];
            $rate = $l === 'A' ? 15 : 0;
            $tax[$l] = ['label' => $l, 'categoryName' => $rate ? 'VAT' : 'Zero', 'rate' => $rate, 'amount' => ($tax[$l]['amount'] ?? 0) + round($it['totalAmount'] * $rate / (100 + $rate), 4)];
        }
        $res['body'] = json_encode(json_decode($res['body'], true) + ['taxItems' => array_values($tax)]);
        return $res;
    }
}

[$c, , $inv] = vms_world();
FiscalisationService::$transport = $fake = new TaxFrcs();
$report = new FiscalReportService($c);
$day = fn () => $report->build(1, '2026-03-10', '2026-03-10');

$a = (int)vms_invoice($inv, [['a', 2, 10, 15], ['z', 1, 5, 0]], ['fiscal_payment_type' => 'cash'])['id'];   // 28.00
$b = (int)vms_invoice($inv, [['b', 1, 100, 15]], ['fiscal_payment_type' => 'card'])['id'];                   // 115.00
$d = (int)vms_invoice($inv, [['d', 1, 20, 15]])['id'];                                                        // 23.00, cancelled
$inv->cancel($d);
$fiscal = new FiscalisationService($c, 1, 'Ana');
$fiscal->copy(1, 'invoice', $a);
$fake->mode = 'down';
$q = vms_invoice($inv, [['q', 1, 10, 15]]);
$fake->mode = 'ok';
$c->query("UPDATE fiscal_documents SET created_at = '2026-03-10 09:00:00'");

$r = $day();
check('counts by invoice and transaction type', $r['counts'][0] === [0 => 3, 1 => 1] && $r['counts'][2] === [0 => 1, 1 => 0]);
check('sales and refunds leave out the copy and the unsigned', abs($r['sales'] - 166) < 0.001 && abs($r['refunds'] - 23) < 0.001);
check('totals by payment type', abs($r['payments'][1]['sale'] - 28) < 0.001 && abs($r['payments'][2]['sale'] - 115) < 0.001 && abs($r['payments'][0]['sale'] - 23) < 0.001 && abs($r['payments'][0]['refund'] - 23) < 0.001);
$tax = array_column($r['taxes'], null, 'label');
check('totals by tax label and rate', count($r['taxes']) === 2 && abs($tax['A']['sale'] - 161) < 0.001 && abs($tax['A']['sale_tax'] - 21) < 0.001 && abs($tax['A']['refund_tax'] - 3) < 0.001 && abs($tax['B']['sale'] - 5) < 0.001 && $tax['A']['rate'] === 15.0);
check('every signed document is listed with its SDC number', count($r['documents']) === 5 && !in_array('', array_column($r['documents'], 'number'), true));
check('the unsigned one is listed as queued', count($r['missing']) === 1 && $r['missing'][0]['state'] === 'Queued' && abs($r['missing'][0]['amount'] - 11.5) < 0.001);
check('another day is empty', ($e = $report->build(1, '2026-03-11', '2026-03-12')) && !$e['documents'] && $e['sales'] == 0.0);
check('a range includes the day', abs($report->build(1, '2026-03-01', '2026-03-31')['sales'] - 166) < 0.001);
check('another company sees nothing', ($o = $report->build(2, '2026-03-10', '2026-03-10')) && !$o['documents'] && !$o['missing']);

// Several payment entries on one sale, and a training document.
$set = function (int $invoiceId, callable $f) use ($c) {
    $doc = vms_docs($c, 'invoice', $invoiceId)[0];
    $body = json_encode($f(json_decode($doc['request_json'], true)));
    $u = $c->prepare('UPDATE fiscal_documents SET request_json = ? WHERE id = ?');
    $u->bind_param('si', $body, $doc['id']);
    $u->execute();
};
$set($b, fn ($j) => array_replace($j, ['payment' => [['amount' => 15, 'paymentType' => 1], ['amount' => 60, 'paymentType' => 2], ['amount' => 40, 'paymentType' => 6]]]));
$r = $day();
check('split payments are added to their own types', abs($r['payments'][1]['sale'] - 43) < 0.001 && abs($r['payments'][2]['sale'] - 60) < 0.001 && abs($r['payments'][6]['sale'] - 40) < 0.001);
$set($b, fn ($j) => array_replace($j, ['invoiceType' => 3]));
$r = $day();
check('a training document is counted but not totalled', $r['counts'][3][0] === 1 && abs($r['sales'] - 51) < 0.001);

$c->query("UPDATE fiscal_documents SET environment = 'production' WHERE source_id = $a");
$r = $day();
check('the other environment is left out and said so', $r['other_environment'] === 2 && count($r['documents']) === 3);

// Pro forma and training receipts, as the app signs them.
$c->query("UPDATE fiscal_documents SET environment = 'sandbox'");
$c->query("INSERT INTO sales_order_list (id, tenant_id, order_no, party_id, order_date, total, subtotal, tax_amount, status) VALUES (5, 1, 'QT-5', 1, '2026-03-10', 23, 20, 3, 'confirmed')");
$c->query("INSERT INTO sales_order_items (sales_order_id, item_name, qty, unit_price, tax_rate, amount) VALUES (5, 'p', 1, 20, 15, 23)");
$before = $day();
$fiscal->signProforma(1, 5);
$fiscal->signTraining(1, str_repeat('a', 32), [['name' => 't', 'qty' => 1, 'price' => 50, 'label' => 'A']], '', 'cash');
$c->query("UPDATE fiscal_documents SET created_at = '2026-03-10 09:00:00'");
$r = $day();
check('pro forma and training are counted, listed by their own numbers and not totalled',
    $r['counts'][1][0] === 1 && $r['counts'][3][0] === $before['counts'][3][0] + 1 && $r['sales'] === $before['sales'] && $r['payments'] === $before['payments']
    && in_array('QT-5', array_column($r['documents'], 'document'), true) && count(preg_grep('/^TRAINING-/', array_column($r['documents'], 'document'))) === 1);

// The page renders.
$_GET = ['from' => '2026-03-10', 'to' => '2026-03-10'];
define('base_url', '/');
$conn = $c;
$_settings = new SystemSettings();
ob_start();
include base_app . 'admin/reports/fiscal_daily.php';
$html = ob_get_clean();
check('the report page shows totals, numbers and CSV export', str_contains($html, 'Total refunds') && str_contains($html, 'SDC-TEST-2') && str_contains($html, 'data-nvr="csv"') && !preg_match('/Warning:|Deprecated:|Notice:/', $html));
nv_done();
