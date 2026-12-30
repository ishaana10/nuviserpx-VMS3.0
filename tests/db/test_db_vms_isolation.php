<?php
// Two companies with fiscal signing on: each signs with its own certificate, PAC, labels and receipts, and neither can
// read, retry, copy, print or change the other's fiscal documents by id. FRCS is never contacted.
require __DIR__ . '/_vms.php';
use App\Services\FiscalisationService;
use App\Services\FiscalizationService;
use App\Services\VmsSettingsService;
use App\Support\Permissions;

class TenantSettings extends SystemSettings {
    public function __construct(public int $t) {}
    public function active_tenant_id() { return $this->t; }
}

[$c, $f, $invA, $cnA, $db] = vms_world();

// Company B: its own chart, customer, certificate and PAC. FRCS gives B a different label for 15%.
$c->query("INSERT INTO tenants (id, tenant_code, name) VALUES (2, 'T2', 'Second Co')");
\App\Services\ChartProvisioner::provision($c, 2);
$c->query("INSERT INTO party_list (id,tenant_id,party_code,name,email,type,tin) VALUES (2,2,'C2','Beta','b@x.fj','customer','60-99999-0-1')");
$vms = new VmsSettingsService($c);
$why = $vms->save(2, ['enabled' => '1', 'pfx_password' => 'other-secret', 'pac' => 'ZZ99YY'], vms_pfx('other-secret'));
check('company B saves its own settings', $why === null);
$sB = new TenantSettings(2);
$invB = new \App\Services\InvoiceService($c, $sB);
$cnB = new \App\Services\CreditNoteService($c, $sB);

$pac = fn (array $call): string => implode('', array_map(fn ($h) => substr($h, 5), array_filter($call[2], fn ($h) => str_starts_with($h, 'PAC: '))));
$frcs = function (string $m, string $url, array $h, ?string $b) use ($f) {
    $res = $f($m, $url, $h, $b);
    if (str_ends_with($url, '/status') && in_array('PAC: ZZ99YY', $h, true)) {
        $res['body'] = json_encode(['currentTaxRates' => ['taxCategories' => [['name' => 'VAT', 'categoryType' => 0, 'taxRates' => [['rate' => 15, 'label' => 'C']]]]]]);
    }
    return $res;
};
FiscalisationService::$transport = $frcs;

/* ---- stored secrets and the client built from them ---- */
$a = $vms->get(1); $b = $vms->get(2);
check('each company has its own encrypted certificate, password and PAC', $a['pfx_enc'] !== $b['pfx_enc'] && $a['pac_enc'] !== $b['pac_enc']
    && str_starts_with($b['pac_enc'], 'enc:v1:') && !str_contains($b['pac_enc'], 'ZZ99YY'));
$prop = fn (object $o, string $p) => (new ReflectionProperty($o, $p))->getValue($o);
$ka = $vms->client(1, $frcs); $kb = $vms->client(2, $frcs); $ka2 = $vms->client(1, $frcs);
check('a client carries only its own company certificate, key and PAC', $prop($ka, 'pac') === 'AB12CD' && $prop($kb, 'pac') === 'ZZ99YY'
    && $prop($ka, 'keyPem') !== $prop($kb, 'keyPem') && $prop($ka2, 'keyPem') === $prop($ka, 'keyPem') && $ka2 !== $ka);
check('a company with no settings gets no client, never a neighbour\'s', is_string($vms->client(3, $frcs)));
$vms->save(2, ['enabled' => '1', 'pos_number' => 'POS-B']);
check('saving B leaves A untouched', $vms->get(1) == $a);

/* ---- signing ---- */
$r = vms_invoice($invA, [['Alpha goods', 1, 100, 15]]); $a1 = (int)$r['id'];
$callA = $f->posts()[count($f->posts()) - 1];
$r = vms_invoice($invB, [['Beta goods', 1, 200, 15]], ['party_id' => '2']); $b1 = (int)$r['id'];
$callB = $f->posts()[count($f->posts()) - 1];
$fs = new FiscalisationService($c);
$docA = $fs->documents(1, 'invoice', $a1)[0] ?? []; $docB = $fs->documents(2, 'invoice', $b1)[0] ?? [];
check('both sign', ($docA['status'] ?? '') === 'signed' && ($docB['status'] ?? '') === 'signed');
check('each request goes with its own PAC', $pac($callA) === 'AB12CD' && $pac($callB) === 'ZZ99YY');
check('each request uses its own buyer, lines, cashier settings and POS number', $callA[3]['buyerId'] === '50-12345-0-1' && $callB[3]['buyerId'] === '60-99999-0-1'
    && $callB[3]['invoiceNumber'] === 'POS-B' && $callA[3]['invoiceNumber'] !== 'POS-B');
check('each company signs with its own FRCS labels', $callA[3]['items'][0]['labels'] === ['A'] && $callB[3]['items'][0]['labels'] === ['C']
    && isset($fs->taxRates(1)['A']) && !isset($fs->taxRates(1)['C']) && isset($fs->taxRates(2)['C']));
check('a label of the other company is refused', is_array($fs->labelForRate(1, 15.0, 'C')) && is_array($fs->labelForRate(2, 15.0, 'A')));
$c->query("INSERT INTO tax_codes (tenant_id, name, rate, fiscal_label) VALUES (2, 'B VAT', 15, 'C')");
check('a tax code of B does not label A\'s lines', $fs->labelForRate(1, 15.0) === 'A' && $fs->labelForRate(2, 15.0) === 'C');

/* ---- company B presenting company A's ids ---- */
$note = fn ($svc, int $inv) => json_decode($svc->issue(['note_type' => 'credit', 'document_id' => (string)$inv, 'note_date' => '2026-03-28', 'reason' => 'Faulty',
    'line_desc' => ['Returned'], 'line_qty' => ['1'], 'line_price' => ['10'], 'line_tax' => ['15'], 'line_product' => ['0'], 'line_return' => ['0']]), true);
$r = $note($cnA, $a1); $nA = (int)($r['id'] ?? 0);
check('A has a signed credit note', (vms_docs($c, 'credit_note', $nA)[0]['status'] ?? '') === 'signed');
// An invoice of A still waiting for FRCS.
$f->mode = 'down'; $r = vms_invoice($invA, [['Alpha waiting', 1, 50, 15]]); $a2 = (int)$r['id']; $f->mode = 'ok';
$docA2 = $fs->documents(1, 'invoice', $a2)[0];
// And one with no record at all.
putenv('VMS_ENABLED'); $r = vms_invoice($invA, [['Alpha unrecorded', 1, 30, 15]]); $a3 = (int)$r['id']; putenv('VMS_ENABLED=1');

$dump = fn (string $sql) => json_encode($c->query($sql)->fetch_all(MYSQLI_ASSOC));
$mine = fn () => $dump('SELECT * FROM fiscal_documents WHERE tenant_id = 1 ORDER BY id') . $dump('SELECT * FROM invoice_list WHERE tenant_id = 1 ORDER BY id')
    . $dump("SELECT ii.* FROM invoice_items ii JOIN invoice_list i ON i.id = ii.invoice_id WHERE i.tenant_id = 1 ORDER BY ii.id")
    . $dump('SELECT * FROM credit_notes WHERE tenant_id = 1 ORDER BY id') . $dump('SELECT * FROM vms_settings WHERE tenant_id = 1');
$before = $mine(); $calls = count($f->calls);

check('B cannot read A\'s fiscal records by id', $fs->documents(2, 'invoice', $a1) === [] && $fs->documents(2, 'credit_note', $nA) === []
    && $fs->lockProblem(2, 'invoice', $a1) === null && $fs->lockProblem(2, 'invoice', $a2) === null);
check('B cannot retry, sign, refund or copy A\'s documents', $fs->retry(2, (int)$docA2['id']) === null && $fs->retry(2, (int)$docA['id']) === null
    && $fs->signInvoice(2, $a3) === null && $fs->signInvoice(2, $a2, true) === null && $fs->refundInvoice(2, $a1) === null
    && $fs->copy(2, 'invoice', $a1) === null && $fs->copy(2, 'credit_note', $nA) === null && $fs->signCreditNote(2, $nA) === null);
$fs->voidUnsigned(2, 'invoice', $a2);

$screen = new FiscalizationService($c, $sB);
$act = function (string $method, array $post) use ($screen): array { $_POST = $post; return json_decode($screen->$method(), true); };
foreach ([
    ['retry_fiscal_document', ['id' => (string)$docA2['id']]],
    ['retry_fiscal_document', ['id' => (string)$docA['id']]],
    ['retry_fiscal_document', ['id' => (string)$a3, 'source_type' => 'sign']],
    ['issue_fiscal_copy', ['id' => (string)$a1, 'source_type' => 'invoice']],
    ['issue_fiscal_copy', ['id' => (string)$nA, 'source_type' => 'credit_note']],
] as [$method, $post]) {
    check("action $method " . json_encode($post) . ' by B is refused', ($act($method, $post)['status'] ?? '') === 'failed');
}
// A tenant_id posted by the browser is not listened to.
check('a posted tenant_id does not change whose document it is', ($act('issue_fiscal_copy', ['id' => (string)$a1, 'tenant_id' => '1'])['status'] ?? '') === 'failed');
$_POST = [];

check('B cannot print or download A\'s invoice', $invB->pdf($a1) === null && $invB->pdfForPortal($a1, 2, 2) === null && $invB->pdfForPortal($a1, 1, 2) === null);
$fail = fn (string $json) => (json_decode($json, true)['status'] ?? '') === 'failed';
check('B cannot cancel or delete A\'s invoice', $fail($invB->cancel($a1)) && $fail($invB->deleteInvoice($a2)));
check('B cannot edit A\'s invoice and its lines', (vms_invoice($invB, [['hijack', 1, 1, 15]], ['id' => (string)$a3, 'party_id' => '2'])['status'] ?? '') === 'failed');
check('B cannot credit A\'s invoice', ($note($cnB, $a1)['status'] ?? '') === 'failed');
check('nothing reached FRCS and nothing of A changed', count($f->calls) === $calls && $mine() === $before);

/* ---- the invoice list's FRCS status and filter ---- */
$rowsA = $c->query('SELECT * FROM invoice_list WHERE tenant_id = 1')->fetch_all(MYSQLI_ASSOC);
$states = $fs->invoiceStates(2, $rowsA);
check('B learns nothing signed or refunded about A\'s invoices from the list status', !array_intersect($states, ['signed', 'refunded', 'action']));
$listed = fn (int $t, string $state): array => array_map('intval', array_column($c->query("SELECT i.id FROM invoice_list i WHERE i.tenant_id = $t" . FiscalisationService::stateFilterSql($state))->fetch_all(MYSQLI_ASSOC), 'id'));
check('the FRCS filter lists only the company\'s own invoices', in_array($a1, $listed(1, 'signed'), true) && in_array($b1, $listed(2, 'signed'), true)
    && !array_intersect($listed(2, 'signed'), [$a1, $a2, $a3]) && !array_intersect($listed(2, 'queued'), [$a2, $a3]));

/* ---- the permission each action needs ---- */
check('settings need settings_manage; retry and copy need invoices_edit', Permissions::forAction('save_tenant_vms_settings') === 'settings_manage'
    && Permissions::forAction('test_vms_connection') === 'settings_manage' && Permissions::forAction('retry_fiscal_document', true) === 'invoices_edit'
    && Permissions::forAction('issue_fiscal_copy', true) === 'invoices_edit' && Permissions::forPage('settings/vms_settings') === 'settings_manage'
    && !array_intersect(['save_tenant_vms_settings', 'test_vms_connection', 'retry_fiscal_document', 'issue_fiscal_copy', 'run_fiscal_queue'], Permissions::PUBLIC_ACTIONS));

/* ---- locks are per company ---- */
[$h, $u, $p] = nv_db_server();
$other = new mysqli($h, $u, $p, $db);
$r = vms_invoice($invB, [['held', 1, 10, 15]], ['party_id' => '2', 'status' => 'draft']); $b2 = (int)$r['id'];
$lockName = 'fiscal:' . substr(md5($db), 0, 8) . ":1:invoice:$b2";
$other->query("SELECT GET_LOCK('" . $lockName . "', 0)");
$c->query("UPDATE invoice_list SET status = 'unpaid' WHERE id = $b2");
$t = microtime(true);
check('a lock held for company 1 does not hold up company 2', ($fs->signInvoice(2, $b2, true)['status'] ?? '') === 'signed' && microtime(true) - $t < 10);
$other->query("SELECT RELEASE_LOCK('" . $lockName . "')");

/* ---- the retry queue: one company at a time ---- */
$f->mode = 'down'; $r = vms_invoice($invB, [['Beta waiting', 1, 60, 15]], ['party_id' => '2']); $b3 = (int)$r['id']; $f->mode = 'ok';
$bWaiting = $dump('SELECT * FROM fiscal_documents WHERE tenant_id = 2 ORDER BY id');
$c->query('UPDATE invoice_list SET date_updated = NOW() - INTERVAL 5 MINUTE');
$fs->makeDue(1);
check('making A\'s queue due does not touch B\'s', $dump('SELECT * FROM fiscal_documents WHERE tenant_id = 2 ORDER BY id') === $bWaiting);
$n = count($f->posts());
$res = (new FiscalisationService($c))->retryPending(1);
$sent = array_slice($f->posts(), $n);
check('retrying A signs only A\'s, all with A\'s PAC', $res['signed'] === 2 && array_unique(array_map($pac, $sent)) === ['AB12CD']
    && $dump('SELECT * FROM fiscal_documents WHERE tenant_id = 2 ORDER BY id') === $bWaiting);
$fs->makeDue(2);
$n = count($f->posts());
$res = (new FiscalisationService($c))->retryPending(2);
$sent = array_slice($f->posts(), $n);
check('retrying B signs only B\'s, all with B\'s PAC', $res['signed'] === 1 && array_map($pac, $sent) === ['ZZ99YY'] && ($fs->documents(2, 'invoice', $b3)[0]['status'] ?? '') === 'signed');

$aDocs = $dump('SELECT * FROM fiscal_documents WHERE tenant_id = 1 ORDER BY id');
$f->mode = 'down'; vms_invoice($invB, [['Beta again', 1, 70, 15]], ['party_id' => '2']); $f->mode = 'ok';
$fs->makeDue(2);
$n = count($f->posts());
$screen->run_fiscal_queue();
$sent = array_slice($f->posts(), $n);
check('the queue run started from B\'s invoice list sends only B\'s, with B\'s PAC', array_map($pac, $sent) === ['ZZ99YY'] && $dump('SELECT * FROM fiscal_documents WHERE tenant_id = 1 ORDER BY id') === $aDocs);

/* ---- switching one company off or to another environment ---- */
$b = $vms->get(2);
$vms->save(1, ['enabled' => '']);
check('A switching off does not switch B off or clear its labels', !$fs->enabled(1) && $fs->enabled(2) && $vms->get(2) == $b);
$vms->save(1, ['enabled' => '1']);

/* ---- the API: a key of company B against company A's invoice ---- */
$root = rtrim(base_app, '/');
$tmp = sys_get_temp_dir() . '/nviso_' . bin2hex(random_bytes(4));
mkdir("$tmp/api/v1", 0700, true); mkdir("$tmp/install");
foreach (['src', 'classes', 'vendor'] as $d) symlink("$root/$d", "$tmp/$d");
foreach (['api/v1/invoices.php', 'api/v1/auth.php', 'initialize.php'] as $file) copy("$root/$file", "$tmp/$file");
foreach (glob("$root/*.php") as $x) if (!file_exists("$tmp/" . basename($x))) copy($x, "$tmp/" . basename($x));
touch("$tmp/.env"); touch("$tmp/install/installed.lock");
file_put_contents("$tmp/prepend.php", '<?php require ' . var_export("$tmp/vendor/autoload.php", true) . ';
\App\Services\FiscalisationService::$transport = fn () => ["status"=>0,"error"=>"test","sent"=>false,"body"=>""];');
$key = 'nvk_' . bin2hex(random_bytes(16));
$hash = hash('sha256', $key);
$c->query("INSERT INTO api_keys (tenant_id, api_key, key_hash, permissions, status) VALUES (2, 'x$hash', '$hash', '*', 1)");
check('API key of B created', $c->affected_rows === 1);
$s = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1); fclose($s);
$env = ['DB_SERVER' => $h, 'DB_USERNAME' => $u, 'DB_PASSWORD' => $p, 'DB_NAME' => $db, 'VMS_ENABLED' => '1', 'APP_KEY' => 'vms-test-key', 'PATH' => getenv('PATH'), 'HTTPS_PROXY' => 'http://127.0.0.1:9'];
$proc = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$tmp/prepend.php", '-S', "127.0.0.1:$port", '-t', $tmp], [1 => ['file', "$tmp/out.log", 'w'], 2 => ['file', "$tmp/err.log", 'w']], $pipes, $tmp, $env);
register_shutdown_function(function () use ($proc, $tmp) {
    proc_terminate($proc);
    $rm = function ($d) use (&$rm) { foreach (scandir($d) as $e) { if ($e === '.' || $e === '..') continue; $p = "$d/$e"; is_dir($p) && !is_link($p) ? $rm($p) : unlink($p); } rmdir($d); };
    $rm($tmp);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$req = function (string $m, string $q, ?array $body = null) use ($port, $key) {
    $ch = curl_init("http://127.0.0.1:$port/api/v1/invoices.php$q");
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => ["X-API-Key: $key", 'Content-Type: application/json']]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $out = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($out, true) ?? ['raw' => $out]];
};
$before = $mine();
[$g] = $req('GET', "?id=$a1"); [$pa] = $req('PATCH', "?id=$a1", ['total' => 1]); [$de] = $req('DELETE', "?id=$a1"); [$py] = $req('POST', "?id=$a1&action=pay", ['amount' => 1]);
check('API: A\'s invoice is 404 to B for read, change, delete and pay', [$g, $pa, $de, $py] === [404, 404, 404, 404] && $mine() === $before);
[$code, $j] = $req('GET', '?per_page=100');
$ids = array_map('intval', array_column($j['data'] ?? [], 'id'));
check('API: B\'s list holds only B\'s invoices', $code === 200 && in_array($b1, $ids, true) && !array_intersect($ids, [$a1, $a2, $a3]));
nv_done();
