<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/pricing.php';

$vectors = json_decode(
    file_get_contents(__DIR__ . '/pricing-vectors.json'),
    true,
    512,
    JSON_THROW_ON_ERROR
);

$fail = 0;
$total = 0;

function pricing_input_from_json(array $in): array
{
    $shipping = Pricing::parseMoney((string)($in['shipping'] ?? '0'));
    return [
        'cost_micro' => Pricing::parseMoney((string)($in['cost'] ?? '0')),
        'commission_bp' => Pricing::parsePercentBp((string)($in['commissionRate'] ?? '0')),
        'shipping_micro' => $shipping,
        'buyer_pays_shipping' => !empty($in['buyerPaysShipping']),
        'sale_vat_bp' => Pricing::parsePercentBp((string)($in['saleVatRate'] ?? '20')),
        'cost_vat_bp' => Pricing::parsePercentBp((string)($in['costVatRate'] ?? '20')),
        'service_fee_micro' => Pricing::parseMoney((string)($in['serviceFee'] ?? '0')),
        'withholding_bp' => Pricing::parsePercentBp((string)($in['withholdingRate'] ?? '1')),
        'other_micro' => Pricing::parseMoney((string)($in['other'] ?? '0')),
        'allow_negative_vat' => !empty($in['allowNegativeVat']),
    ];
}

function fmt_money(int $micro): string
{
    return Pricing::formatKurus($micro);
}

function fmt_pct(?int $bp): string
{
    if ($bp === null) {
        return 'null';
    }
    $neg = $bp < 0;
    $abs = $neg ? -$bp : $bp;
    return ($neg ? '-' : '') . intdiv($abs, 100) . '.' . str_pad((string)($abs % 100), 2, '0', STR_PAD_LEFT);
}

function check(string $id, string $field, string $got, string $want): int
{
    if ($got !== $want) {
        fwrite(STDERR, "FAIL $id.$field got=$got want=$want\n");
        return 1;
    }
    return 0;
}

foreach ($vectors as $v) {
    $id = (string)$v['id'];
    $kind = (string)$v['kind'];
    $expect = $v['expect'] ?? null;
    $in = pricing_input_from_json($v['input']);

    if ($kind === 'unreachable') {
        $total++;
        $price = Pricing::solvePrice($in, Pricing::parseMoney((string)($v['input']['targetProfit'] ?? '0')), null);
        if ($price !== null) {
            fwrite(STDERR, "FAIL $id got price=" . fmt_money($price) . " want null\n");
            $fail++;
        }
        continue;
    }

    if ($kind === 'calc') {
        $priceMicro = Pricing::parseMoney((string)$v['input']['price']);
        $r = Pricing::calculate($in, $priceMicro);
        if (isset($expect['profit'])) { $total++; $fail += check($id, 'profit', fmt_money($r['profit_micro']), (string)$expect['profit']); }
        if (isset($expect['commission'])) { $total++; $fail += check($id, 'commission', fmt_money($r['commission_micro']), (string)$expect['commission']); }
        if (isset($expect['netVat'])) { $total++; $fail += check($id, 'netVat', fmt_money($r['net_vat_micro']), (string)$expect['netVat']); }
        if (isset($expect['withholding'])) { $total++; $fail += check($id, 'withholding', fmt_money($r['withholding_micro']), (string)$expect['withholding']); }
        if (isset($expect['margin'])) {
            $total++;
            $fail += check($id, 'margin', fmt_pct($r['margin_bp']), (string)$expect['margin']);
        }
        if (isset($expect['markup'])) {
            $total++;
            $fail += check($id, 'markup', fmt_pct($r['markup_bp']), (string)$expect['markup']);
        }
        if (isset($expect['displayPrice'])) {
            $total++;
            $fail += check($id, 'displayPrice', fmt_money($priceMicro), (string)$expect['displayPrice']);
        }
        continue;
    }

    // targetProfit / breakEven / targetMargin
    $targetProfit = Pricing::parseMoney((string)($v['input']['targetProfit'] ?? '0'));
    $targetMargin = isset($v['input']['targetMargin']) ? Pricing::parsePercentBp((string)$v['input']['targetMargin']) : null;
    if ($kind === 'breakEven') {
        $priceMicro = Pricing::breakEven($in);
    } else {
        $priceMicro = Pricing::solvePrice($in, $targetProfit, $targetMargin);
    }

    $total++;
    if ($priceMicro === null) {
        fwrite(STDERR, "FAIL $id got null want price=" . ($expect['price'] ?? '') . "\n");
        $fail++;
        continue;
    }
    $fail += check($id, 'price', fmt_money($priceMicro), (string)$expect['price']);

    if (isset($expect['profit']) || isset($expect['netVat']) || isset($expect['withholding']) || isset($expect['commission']) || isset($expect['margin'])) {
        $r = Pricing::calculate($in, $priceMicro);
        if (isset($expect['profit'])) { $total++; $fail += check($id, 'profit', fmt_money($r['profit_micro']), (string)$expect['profit']); }
        if (isset($expect['netVat'])) { $total++; $fail += check($id, 'netVat', fmt_money($r['net_vat_micro']), (string)$expect['netVat']); }
        if (isset($expect['withholding'])) { $total++; $fail += check($id, 'withholding', fmt_money($r['withholding_micro']), (string)$expect['withholding']); }
        if (isset($expect['commission'])) { $total++; $fail += check($id, 'commission', fmt_money($r['commission_micro']), (string)$expect['commission']); }
        if (isset($expect['margin'])) { $total++; $fail += check($id, 'margin', fmt_pct($r['margin_bp']), (string)$expect['margin']); }
    }
}

if ($fail === 0) {
    echo "PASS pricing golden vectors ($total assertions; " . count($vectors) . " cases)\n";
    exit(0);
}
fwrite(STDERR, "$fail failure(s) across $total assertions\n");
exit(1);
