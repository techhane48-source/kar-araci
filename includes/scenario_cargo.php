<?php
declare(strict_types=1);
/**
 * Fiyat senaryolarında kargo (katalog, tarife Excel'leri, kampanyalar, Chrome eklentisi).
 *
 * Ürün kartında kargo girilmişse o kullanılır. Girilmemişse (0) kargo yok sayılmaz:
 *  - desi: ürünün beklenen desisi / ölçüleri, yoksa bu barkodun tek kalemli siparişlerinde faturalanan son desi
 *  - kargo firması: mağazanın son siparişlerinde en çok kullanılan firma (yoksa Trendyol Express)
 *  - tutar: senaryodaki satış fiyatına göre Trendyol kargo tarifesi (350 TL ve üstü standart desi tarifesi;
 *    altında barem — güncel barem doğrulanamazsa son bilinen barem tablosu, "tahmini" olarak işaretli)
 * Hiçbiri bulunamazsa null döner ve kâr kargo olmadan, bu durum belirtilerek hesaplanır.
 */
require_once __DIR__ . '/cargo_estimate.php';

function scenario_cargo_context(int $uid): array
{
    static $cache = [];
    if (isset($cache[$uid])) return $cache[$uid];
    $db = db();
    $carrier = 'TEX';
    try {
        $q = $db->prepare("SELECT cargo_provider, COUNT(*) n FROM orders WHERE user_id=? AND marketplace='trendyol' AND cargo_provider IS NOT NULL AND cargo_provider<>'' AND order_date>=? GROUP BY cargo_provider ORDER BY n DESC LIMIT 5");
        $q->execute([$uid, time() - 120 * 86400]);
        foreach ($q->fetchAll() as $r) { $c = cargo_carrier((string)$r['cargo_provider']); if ($c !== null) { $carrier = $c; break; } }
    } catch (Throwable $e) { /* eski şema: varsayılan */ }
    // Fatura sipariş numarasına bağlıdır. Çok paketli siparişte desiyi bir barkoda atamayız.
    $desi = [];
    try {
        $q = $db->prepare("SELECT o.lines, c.desi FROM orders o JOIN trendyol_cargo_items c ON c.user_id=o.user_id AND c.order_number=o.order_number
                           WHERE o.user_id=? AND o.marketplace='trendyol' AND c.shipment_type='Gönderi Kargo Bedeli' AND c.desi>0
                             AND NOT EXISTS (SELECT 1 FROM orders p WHERE p.user_id=o.user_id AND p.marketplace=o.marketplace AND p.order_number=o.order_number AND p.id<>o.id)
                             AND NOT EXISTS (SELECT 1 FROM trendyol_cargo_items d WHERE d.user_id=c.user_id AND d.order_number=c.order_number AND d.shipment_type=c.shipment_type AND d.rowid<>c.rowid)
                           ORDER BY o.order_date DESC,o.id DESC LIMIT 3000");
        $q->execute([$uid]);
        foreach ($q->fetchAll() as $r) {
            $lines = json_decode((string)$r['lines'], true);
            if (!is_array($lines) || count($lines) !== 1) continue;
            $l = $lines[0]; $bc = (string)($l['barcode'] ?? '');
            if ($bc === '' || (int)($l['quantity'] ?? 0) !== 1 || isset($desi[$bc])) continue;
            $desi[$bc] = (float)$r['desi'];
        }
    } catch (Throwable $e) { /* tablo yoksa geçmiş desi yok */ }
    $tariffs = [];
    try { $tariffs = cargo_tariffs(); } catch (Throwable $e) {}
    return $cache[$uid] = ['carrier' => $carrier, 'desi' => $desi, 'tariffs' => $tariffs];
}

/** A quote can change at a row's first cent or just after its last cent. */
function scenario_cargo_band_starts(int $uid): array
{
    if ($uid <= 0) return [];
    $starts = [1 => true];
    $ctx = scenario_cargo_context($uid);
    foreach ($ctx['tariffs'] as $tariff) {
        foreach ($tariff['rows'] as $row) {
            if ($row['carrier'] !== $ctx['carrier']) continue;
            $starts[max(1, (int)ceil(finance_units($row['min_sale']) / 100))] = true;
            if ($row['max_sale'] !== null) {
                $starts[intdiv(finance_units($row['max_sale']), 100) + 1] = true;
            }
        }
    }
    $cents = array_keys($starts);
    sort($cents, SORT_NUMERIC);
    return $cents;
}

/** ['amount' => KDV dahil TL, 'desi', 'carrier', 'source' => açıklama] ya da null */
function scenario_cargo(array $product, float $sale): ?array
{
    if (is_numeric($product['cargo'] ?? null) && (float)$product['cargo'] > 0) {
        return ['amount' => (float)$product['cargo'], 'desi' => null, 'carrier' => null, 'source' => 'ürün kartı'];
    }
    $uid = (int)($product['user_id'] ?? 0);
    if ($uid <= 0 || ($product['marketplace'] ?? 'trendyol') !== 'trendyol' || !is_finite($sale) || $sale <= 0) return null;
    $ctx = scenario_cargo_context($uid);
    $bc = (string)($product['barcode'] ?? '');
    $d = cargo_positive_desi($product['expected_desi'] ?? null); $dsrc = 'ürün desisi';
    if ($d === null && (float)($product['en'] ?? 0) > 0 && (float)($product['boy'] ?? 0) > 0 && (float)($product['yukseklik'] ?? 0) > 0) {
        $d = cargo_positive_desi((float)$product['en'] * (float)$product['boy'] * (float)$product['yukseklik'] / 3000); $dsrc = 'ürün ölçüleri';
    }
    if ($d === null && isset($ctx['desi'][$bc])) { $d = cargo_positive_desi($ctx['desi'][$bc]); $dsrc = 'son fatura desisi'; }
    if ($d === null) { $d = cargo_positive_desi($product['trendyol_catalog_desi'] ?? null); $dsrc = 'Trendyol katalog desisi'; }
    if ($d === null) return null;
    $day = date('Y-m-d');
    $quotes = [];
    foreach ($ctx['tariffs'] as $t) {
        if (($t['confidence'] ?? '') === 'secondary_partial') continue;
        $q = cargo_tariff_quote($t, $ctx['carrier'], $d, $sale, $day);
        if ($q) $quotes[] = $q;
    }
    $estimated = false;
    if (!$quotes) {
        // Barem (350 TL altı): güncel tablo yoksa son bilinen barem tablosu, kendi tarih aralığının son gününe göre
        foreach ($ctx['tariffs'] as $t) {
            if (($t['confidence'] ?? '') !== 'secondary_partial') continue;
            $q = cargo_tariff_quote($t, $ctx['carrier'], $d, $sale, $day <= ($t['through'] ?? '') ? $day : (string)$t['through']);
            if ($q && ($q['kind'] ?? '') === 'barem_scenario') { $quotes[] = $q; $estimated = $day > ($t['through'] ?? ''); }
        }
    }
    if (count($quotes) !== 1) return null;
    $q = $quotes[0];
    $src = (($q['kind'] ?? '') === 'barem_scenario' ? 'barem' : 'desi tarifesi') . ' · ' . rtrim(rtrim(number_format($d, 1, ',', ''), '0'), ',') . ' desi (' . $dsrc . ')' . ($estimated ? ' · son bilinen barem, tahmini' : '');
    return ['amount' => (float)$q['amount'], 'desi' => $d, 'carrier' => $ctx['carrier'], 'source' => $src];
}
