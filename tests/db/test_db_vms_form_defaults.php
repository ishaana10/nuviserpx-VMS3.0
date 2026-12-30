<?php
// New lines and new items start on the company's own defaults, not on whatever sorts first.
require __DIR__ . '/_vms.php';
[$c, $fake] = vms_world();
$_settings = new SystemSettings();
$conn = $c;
$render = static function (string $page) use ($conn, $_settings): string {
    // The page without its own bootstrap line: the test has already loaded everything it needs.
    $src = preg_replace('/^require_once\(__DIR__ \. .\/\.\.\/\.\.\/config\.php.\);$/m', '', (string)file_get_contents(dirname(__DIR__, 2) . '/admin/invoices/' . $page));
    ob_start();
    eval('?>' . $src);
    return (string)ob_get_clean();
};
$selected = static function (string $html, string $name): ?string {
    if (!preg_match('/<select[^>]*name="' . preg_quote($name, '/') . '"[^>]*>(.*?)<\/select>/s', $html, $m)) {
        return null;
    }
    return preg_match('/<option value="([^"]*)"[^>]*\bselected\b/', $m[1], $o) ? $o[1] : '';
};

// The fake FRCS offers A 15% and B 0%; make 0% the company's default so the right answer is not the first label.
(new \App\Services\TaxService($c, $_settings))->codes();
$c->query("UPDATE tax_codes SET is_default = (name = 'Zero rated') WHERE tenant_id = 1");

check('a new training line starts on the label for the default tax rate', $selected($render('training.php'), 'label[]') === 'B');

$want = (new \App\Services\AccountDefaultsService($c, $_settings))->resolve('revenue');
$got = $selected($render('manage_invoice.php'), 'sales_account_id');
check('a new item starts on the company sales account', $want > 0 && $got === (string)$want);
nv_done();
