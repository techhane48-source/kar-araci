<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/xlsx.php';

$fail = 0;
function check_xlsx(bool $ok, string $name): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }

$tmp = tempnam(sys_get_temp_dir(), 'xlsx_rt_') . '.xlsx';
$product = [
    'barcode' => '868000000001', 'model_kodu' => 'M1', 'category' => 'Test',
    'name' => 'Ürün', 'price' => 200.0, 'quantity' => 3, 'cost' => 1000.0,
    'cost_vat' => 20.0, 'kdv' => 20.0, 'kesilen_desi' => 1.0,
    'cargo_type' => 'standart', 'extra_fee' => 13.19,
];
xlsx_write_maliyet([$product], $tmp);

$zip = new ZipArchive();
check_xlsx($zip->open($tmp) === true, 'written xlsx opens');
$sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
$zip->close();
@unlink($tmp);

$rowXml = '';
if (preg_match('/<row r="5"[^>]*>(.*?)<\/row>/s', (string)$sheet, $m)) $rowXml = $m[1];

$cells = [];
if (preg_match_all('/<c r="([A-Z]+)\d+"[^>]*><v>([^<]+)<\/v><\/c>/', $rowXml, $mm, PREG_SET_ORDER)) {
    foreach ($mm as $c) $cells[$c[1]] = $c[2];
}

// F=fiyat, G=stok, H=maliyet, I=KDV oranı, K=desi, N=ekstra maliyet(TL)
check_xlsx(($cells['F'] ?? null) === '200', 'sale price 200 stays 200 (got ' . var_export($cells['F'] ?? null, true) . ')');
check_xlsx(($cells['G'] ?? null) === '3', 'quantity 3 stays 3 (got ' . var_export($cells['G'] ?? null, true) . ')');
check_xlsx(($cells['H'] ?? null) === '1000', 'cost 1000 stays 1000 (got ' . var_export($cells['H'] ?? null, true) . ')');
check_xlsx(($cells['I'] ?? null) === '20', 'cost VAT 20 stays 20 (got ' . var_export($cells['I'] ?? null, true) . ')');
check_xlsx(($cells['N'] ?? null) === '13.19', 'extra fee 13.19 stays 13.19 (got ' . var_export($cells['N'] ?? null, true) . ')');

exit($fail ? 1 : 0);
