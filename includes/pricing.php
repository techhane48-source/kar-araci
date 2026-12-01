<?php
declare(strict_types=1);

/**
 * Trendyol pricing core (single source of truth).
 *
 * Unit economics for a single product/order line aggregated to one package.
 * All money is integer "micro-TL" (1 TL = 1_000_000). All rates are basis
 * points (%100 = 10_000 bp). No floats; intermediate results truncate via
 * intdiv, matching the reference model. Display rounding to kurus happens at
 * the edge, not inside the core.
 */
final class Pricing
{
    public const SCALE = 1_000_000;                       // 1 TL = 1.000.000 micro-TL
    public const RATE = 10_000;                           // %100 = 10.000 bp
    public const KURUS_MICRO = 10_000;                    // 1 kurus = 10.000 micro-TL
    public const MAX_PRICE_MICRO = 10_000_000 * self::SCALE; // 10M TL ceiling
    public const COMMISSION_VAT_BP = 2000;                // komisyon/kargo/hizmet KDV'si her zaman %20

    /** Trendyol constants. */
    public const TRENDYOL_SERVICE_FEE_MICRO = 13_190_000; // 13,19 TL
    public const TRENDYOL_SAME_DAY_FEE_MICRO = 5_990_000; // 5,99 TL
    public const TRENDYOL_WITHHOLDING_BP = 100;           // %1

    /**
     * @param array{
     *   cost_micro:int,
     *   commission_bp:int,
     *   shipping_micro:int,
     *   buyer_pays_shipping?:bool,
     *   sale_vat_bp:int,
     *   cost_vat_bp:int,
     *   service_fee_micro:int,
     *   withholding_bp:int,
     *   other_micro?:int,
     *   allow_negative_vat?:bool
     * } $in
     * @return array<string,int|null>
     */
    public static function calculate(array $in, int $priceMicro): array
    {
        // sale_vat: explicit total (order summation) OR VAT part of price at sale_vat_bp.
        $saleVat = array_key_exists('sale_vat_micro', $in)
            ? $in['sale_vat_micro']
            : self::vatPart($priceMicro, $in['sale_vat_bp']);
        $netSale = $priceMicro - $saleVat;
        // commission: explicit total (order commission_override / line sum) OR price * commission_bp.
        $commission = array_key_exists('commission_micro', $in)
            ? $in['commission_micro']
            : intdiv($priceMicro * ($in['commission_bp'] ?? 0), self::RATE);
        $serviceFee = $in['service_fee_micro'] ?? 0;
        $shipping = !empty($in['buyer_pays_shipping']) ? 0 : $in['shipping_micro'];
        $extra = $in['extra_fee_micro'] ?? 0;
        $cost = $in['cost_micro'];
        $costVat = array_key_exists('cost_vat_micro', $in)
            ? $in['cost_vat_micro']
            : self::vatPart($cost, $in['cost_vat_bp'] ?? 0);

        $commissionVatBp = $in['commission_vat_bp'] ?? self::COMMISSION_VAT_BP;
        $cargoVatBp = $in['cargo_vat_bp'] ?? self::COMMISSION_VAT_BP;
        $extraVatBp = $in['extra_vat_bp'] ?? self::COMMISSION_VAT_BP;
        $serviceVatBp = $in['service_vat_bp'] ?? self::COMMISSION_VAT_BP;

        $deductible = $costVat
            + self::vatPart($shipping, $cargoVatBp)
            + self::vatPart($commission, $commissionVatBp)
            + self::vatPart($serviceFee, $serviceVatBp)
            + self::vatPart($extra, $extraVatBp);

        $netVat = $saleVat - $deductible;
        if (empty($in['allow_negative_vat']) && $netVat < 0) {
            $netVat = 0;
        }

        if (array_key_exists('withholding_micro', $in)) {
            $withholding = $in['withholding_micro'];                 // fixed stopaj (calc_price fixed_stopaj)
        } else {
            $withholding = intdiv($netSale * ($in['withholding_bp'] ?? 0), self::RATE); // stopajRate % on VAT-exclusive sale
        }

        // return_loss_micro: explicit loss; OR return_rate_bp applied to price (calc_price returnRate parity).
        $returnLoss = array_key_exists('return_loss_micro', $in)
            ? $in['return_loss_micro']
            : intdiv($priceMicro * ($in['return_rate_bp'] ?? 0), self::RATE);
        $profit = $priceMicro - $cost - $commission - $serviceFee
            - $shipping - ($in['other_micro'] ?? 0) - $extra - $netVat - $withholding
            - $returnLoss;

        return [
            'price_micro' => $priceMicro,
            'commission_micro' => $commission,
            'service_fee_micro' => $serviceFee,
            'shipping_micro' => $shipping,
            'net_vat_micro' => $netVat,
            'withholding_micro' => $withholding,
            'profit_micro' => $profit,
            'margin_bp' => $priceMicro > 0 ? self::roundDiv($profit * self::RATE, $priceMicro) : 0,
            'markup_bp' => $in['cost_micro'] > 0 ? self::roundDiv($profit * self::RATE, $in['cost_micro']) : null,
        ];
    }

    /** VAT portion of a VAT-inclusive amount at rate $rateBp. */
    public static function vatPart(int $amount, int $rateBp): int
    {
        return $amount - intdiv($amount * self::RATE, self::RATE + $rateBp);
    }

    /** Round half-up (magnitude) integer division. */
    private static function roundDiv(int $num, int $den): int
    {
        if ($den === 0) {
            return 0;
        }
        $neg = $num < 0;
        $n = $neg ? -$num : $num;
        $q = intdiv($n + intdiv($den, 2), $den);
        return $neg ? -$q : $q;
    }

    /**
     * Minimum price (micro-TL, kurus granularity) meeting profit>=0 or profit>=target.
     * Returns null when no price in [1 kurus, MAX] satisfies the objective.
     */
    public static function solvePrice(array $in, ?int $targetProfitMicro, ?int $targetMarginBp = null, int $minCents = 1, ?int $limitCents = null): ?int
    {
        $maxCents = intdiv(self::MAX_PRICE_MICRO, self::KURUS_MICRO);
        $minCents = max(1, $minCents);
        $maxCents = min($maxCents, $limitCents ?? $maxCents);
        $objective = static function (int $cents) use ($in, $targetProfitMicro, $targetMarginBp): int {
            $priceMicro = $cents * self::KURUS_MICRO;
            $r = self::calculate($in, $priceMicro);
            if ($targetMarginBp !== null && $targetMarginBp > 0) {
                return $r['profit_micro'] * self::RATE - $priceMicro * $targetMarginBp;
            }
            return $r['profit_micro'] - ($targetProfitMicro ?? 0);
        };

        $segments = [[$minCents, $maxCents]];
        $breakpoint = self::vatBreakpointCents($in);
        if ($breakpoint !== null && $breakpoint > $minCents && $breakpoint < $maxCents) {
            $split = (int)floor($breakpoint);
            $segments = [[$minCents, $split], [$split + 1, $maxCents]];
        }

        $eps = 0;
        foreach ($segments as [$lo, $hi]) {
            if ($hi < $lo) {
                continue;
            }
            if ($objective($lo) >= -$eps) {
                return $lo * self::KURUS_MICRO;
            }
            if ($objective($hi) < -$eps) {
                continue;
            }
            while ($lo < $hi) {
                $mid = $lo + intdiv($hi - $lo, 2);
                if ($objective($mid) >= -$eps) {
                    $hi = $mid;
                } else {
                    $lo = $mid + 1;
                }
            }
            if ($objective($lo) >= -$eps) {
                return $lo * self::KURUS_MICRO;
            }
        }
        return null;
    }

    public static function breakEven(array $in): ?int
    {
        return self::solvePrice($in, 0, null);
    }

    /** Price where net VAT hits 0 (VAT floor breakpoint), in kurus, or null. */
    private static function vatBreakpointCents(array $in): ?float
    {
        if (!empty($in['allow_negative_vat'])) {
            return null;
        }
        $saleVatFrac = $in['sale_vat_bp'] / (self::RATE + $in['sale_vat_bp']);
        $commissionVatFrac = self::COMMISSION_VAT_BP / self::RATE;
        $a = $saleVatFrac - ($in['commission_bp'] / self::RATE) * $commissionVatFrac;
        if ($a <= 0) {
            return null;
        }
        $costVatFrac = $in['cost_vat_bp'] / (self::RATE + $in['cost_vat_bp']);
        $shipping = !empty($in['buyer_pays_shipping']) ? 0 : $in['shipping_micro'];
        $cargoVat = self::vatPart($shipping, self::COMMISSION_VAT_BP);
        $serviceVat = self::vatPart($in['service_fee_micro'], self::COMMISSION_VAT_BP);
        $b = $in['cost_micro'] * $costVatFrac + $cargoVat + $serviceVat;
        $micro = $b / $a;
        return $micro / self::KURUS_MICRO;
    }

    /** Parse Turkish money or plain decimal to micro-TL. Invalid -> 0. */
    public static function parseMoney(string $raw): int
    {
        $v = trim(str_replace(["\xE2\x82\xBA", 'TL', 'tl', "\xC2\xA0", "\xE2\x80\xAF", ' '], '', $raw));
        $v = preg_replace('/[₺%]/u', '', $v) ?? $v;
        if ($v === '') {
            return 0;
        }
        if (str_contains($v, ',')) {
            $v = str_replace(['.', ','], ['', '.'], $v);
        } elseif (preg_match('/^[1-9]\d{0,2}(\.\d{3})+$/D', $v)) {
            $v = str_replace('.', '', $v);
        }
        if (!preg_match('/^-?\d+(\.\d+)?$/D', $v)) {
            return 0;
        }
        [$int, $frac] = array_pad(explode('.', $v, 2), 2, '');
        $neg = str_starts_with($int, '-');
        $int = ltrim($int, '-');
        $int = ltrim($int, '0');
        if ($int === '') {
            $int = '0';
        }
        if (strlen($int) > 12) {
            return $neg ? -self::MAX_PRICE_MICRO : self::MAX_PRICE_MICRO;
        }
        $micro = ((int)$int) * self::SCALE + (int)substr(($frac . '000000') . '', 0, 6);
        if (strlen($frac) > 6) {
            // truncate extra decimals (matching reference model)
        }
        $micro = min($micro, self::MAX_PRICE_MICRO);
        return $neg ? -$micro : $micro;
    }

    /** Percent (e.g. "19", "23,5", 19.5) to basis points. */
    public static function parsePercentBp(string|int|float $raw): int
    {
        if (is_int($raw)) {
            return $raw * 100;
        }
        if (is_float($raw)) {
            return (int)round($raw * 100);
        }
        $v = trim(str_replace(["\xC2\xA0", ' '], '', $raw));
        $v = preg_replace('/[₺%]/u', '', $v) ?? $v;
        if ($v === '') {
            return 0;
        }
        if (str_contains($v, ',')) {
            $v = str_replace(['.', ','], ['', '.'], $v);
        }
        if (!preg_match('/^-?\d+(\.\d+)?$/D', $v)) {
            return 0;
        }
        return (int)round(((float)$v) * 100);
    }

    /** micro-TL -> "1234.56" string rounded half-up to kurus. */
    public static function formatKurus(int $micro): string
    {
        $neg = $micro < 0;
        $abs = $neg ? -$micro : $micro;
        $cents = intdiv($abs + intdiv(self::KURUS_MICRO, 2), self::KURUS_MICRO);
        $tl = intdiv($cents, 100);
        $kurus = $cents % 100;
        return ($neg ? '-' : '') . $tl . '.' . str_pad((string)$kurus, 2, '0', STR_PAD_LEFT);
    }
}
