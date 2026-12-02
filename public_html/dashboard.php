<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/dashboard_orders.php';

$u = require_login();

// Bağlı pazaryerleri
$ints = db()->prepare("SELECT marketplace FROM integrations WHERE user_id = ?");
$ints->execute([$u['id']]);
$mps = array_column($ints->fetchAll(), 'marketplace');
$hasIntegration=(bool)$mps;
if (!$mps) $mps = ['trendyol'];
$mp = $_GET['mp'] ?? $mps[0];
if (!in_array($mp, $mps, true)) $mp = $mps[0];

// Tarih aralığı (gün)
$days = (int)($_GET['days'] ?? 30);
if (!in_array($days, [1, 7, 15, 30], true)) $days = 30;
$fromTs = strtotime('today') - ($days - 1) * 86400;
$aralikLabel = $days === 1 ? 'Bugün' : ('Son ' . $days . ' gün');

// Ürünler (barkod -> ürün) — maliyet girdisi kârlılığın temeli
$ps = db()->prepare("SELECT * FROM products WHERE user_id = ? AND marketplace = ?");
$ps->execute([$u['id'], $mp]);
$byBarcode = [];
$toplamUrun = 0;
$maliyetGirilen = 0;
$catalogProducts=$ps->fetchAll();
$catalogAlerts=$mp==='trendyol'?alert_catalog_summary($catalogProducts,target_rules(db(),(int)$u['id']),time()):null;
foreach ($catalogProducts as $p) {
    $toplamUrun++;
    if ($p['barcode'] !== '') $byBarcode[$p['barcode']] = $p;
    if ((float)$p['cost'] > 0) $maliyetGirilen++;
}

// Siparişler
$expenseEvidence=$mp==='trendyol'?period_expense_evidence(db(),(int)$u['id'],$fromTs,time()):null;
$returnOverview=$mp==='trendyol'?return_inventory_period(db(),(int)$u['id'],$fromTs,time()+1):null;
$tariffState=$mp==='trendyol'?cargo_tariff_status(cargo_tariffs(),(new DateTimeImmutable('now',new DateTimeZone('Europe/Istanbul')))->format('Y-m-d')):null;
$orders = dashboard_orders(db(), (int)$u['id'], $mp, $fromTs);
$partialSales = partial_sales_summary($orders);
$closedCount=0;$closedKnown=0;$closedLoss=0.0;
// Aggregasyon
$ciro = 0.0; $maliyetliCiro = 0.0;
$urunMaliyeti = 0.0; $komisyon = 0.0; $kargo = 0.0;
$hizmet = 0.0; $stopaj = 0.0; $netKdv = 0.0;
$reklam = 0.0; $ceza = 0.0; $erkenOdeme = 0.0; $diger = 0.0;
$siparis = 0; $maliyetliSiparis = 0; $urunAdet = 0;
$profitGaps=[];

foreach ($orders as $o) {
    if(isset($o['closed_loss'])){$closedCount++;if($o['closed_loss']['loss']!==null){$closedKnown++;$closedLoss+=(float)$o['closed_loss']['loss'];}continue;}
    if (!dashboard_counts_order_as_sale($o)) continue;
    $o['lines'] = is_array($o['lines'])?$o['lines']:(json_decode($o['lines']??'[]',true)?:[]);
    $sale = (float)$o['total_price'];
    $ciro += $sale;
    $siparis++;
    foreach ($o['lines'] as $l) if(is_array($l)&&is_numeric($l['quantity']??null)&&(float)$l['quantity']===(float)(int)$l['quantity']&&(int)$l['quantity']>0) $urunAdet += (int)$l['quantity'];

    $pr = calc_order_profit($o, $byBarcode);
    if ($pr['ok']) {
        $maliyetliCiro += $sale;
        $maliyetliSiparis++;
        $urunMaliyeti += $pr['cost'];
        $komisyon += $pr['commission'];
        $kargo += $pr['cargo'];
        $hizmet += $pr['service_fee'];
        $stopaj += $pr['stopaj'];
        $netKdv += $pr['net_kdv'];
    }else{
        $reason=(string)($pr['reason']??'Veri eksik');
        if(!isset($profitGaps[$reason]))$profitGaps[$reason]=['count'=>0,'sale'=>0.0];
        $profitGaps[$reason]['count']++;$profitGaps[$reason]['sale']+=$sale;
    }
}

// Bugün saatlik (dashboard mini grafik)
$todayHourly = array_fill(0, 24, 0.0);
foreach ($orders as $o) {
    if (!dashboard_counts_order_as_sale($o)) continue;
    if ((int)$o['order_date'] >= strtotime('today')) {
        $todayHourly[(int)date('G', (int)$o['order_date'])] += (float)$o['total_price'];
    }
}

// Brüt & Net kâr (Melontik ayrımı)
$brutKar = $maliyetliCiro - $urunMaliyeti - $komisyon - $kargo - $hizmet - $stopaj - $netKdv;
$netKar = $brutKar-$closedLoss; // Estimated closed-package expense deducted once.
$karSatis = $maliyetliCiro > 0 ? $netKar / $maliyetliCiro * 100 : 0.0;
$karMaliyet = $urunMaliyeti > 0 ? $netKar / $urunMaliyeti * 100 : 0.0;
$ortKomisyon = $maliyetliCiro > 0 ? $komisyon / $maliyetliCiro * 100 : 0.0;

// Funnel (Kâr Performansı) — maliyetli ciro üzerinden (dengeli)
$funnel = [
    'ciro'          => $maliyetliCiro,
    'kargoSonrasi'  => $maliyetliCiro - $kargo,
    'pzSonrasi'     => $maliyetliCiro - $kargo - $komisyon - $hizmet,
    'vergiSonrasi'  => $maliyetliCiro - $kargo - $komisyon - $hizmet - $stopaj - $netKdv,
    'kar'           => $brutKar,
];

$pageTitle = 'Genel Bakış — ' . APP_NAME;
require __DIR__ . '/../includes/header.php';
?>
<div class="wrap">
  <div class="toolbar">
    <div><h1>Genel Bakış</h1><p class="ui-muted">Mağazanızın satış, kâr ve dikkat gerektiren işlemleri.</p></div>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <select aria-label="Pazaryeri" onchange="location.href='?mp='+encodeURIComponent(this.value)+'&days=<?= $days ?>'" style="width:auto">
        <?php foreach ($mps as $c): ?>
          <option value="<?= $c ?>" <?= $mp === $c ? 'selected' : '' ?>><?= h(marketplace_label($c)) ?></option>
        <?php endforeach; ?>
      </select>
      <div class="btn-group">
        <?php foreach ([1 => 'Bugün', 7 => '7 gün', 15 => '15 gün', 30 => '30 gün'] as $d => $lbl): ?>
          <a href="?mp=<?= $mp ?>&days=<?= $d ?>" class="btn-ghost <?= $days === $d ? 'btn-active' : '' ?>" style="text-decoration:none"><?= $lbl ?></a>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <?php if(!$orders):?><section class="card ui-empty"><h2><?=$hasIntegration?'Bu dönemde kayıtlı sipariş yok':'Mağazanızı bağlayın'?></h2><p class="ui-muted"><?=$hasIntegration?'Farklı tarih aralığı seçin veya siparişlerinizi güncelleyin.':'Sipariş ve kâr bilgilerinizi görmek için Trendyol mağazanızı bağlayın.'?></p><a class="btn-primary" href="<?=$hasIntegration?'canli-performans.php':'magaza.php'?>"><?=$hasIntegration?'Siparişlere git':'Mağazamı bağla'?></a></section><?php endif;?>
  <section class="ui-kpi-grid" aria-label="Satış ve kâr göstergeleri">
    <?php ui_kpi('wallet',$mp==='trendyol'?'Aktif paket satış tutarı':'Toplam satış',$orders?tl($ciro):'—',$aralikLabel.($mp==='trendyol'?' · yurtiçi TL':' · aktif paketler'));?>
    <?php ui_kpi('finance','Tahmini Sipariş Kârı',$maliyetliSiparis+$closedKnown>0?tl($netKar):'—',$maliyetliSiparis.'/'.$siparis.' aktif paket hesaplandı',$netKar<0?'neg':'');?>
    <?php ui_kpi('orders','Satış paketi',$orders?number_format($siparis,0,',','.'):'—',$urunAdet.' ürün adedi');?>
    <?php ui_kpi('price','Tahmini kâr marjı',$maliyetliSiparis>0?'%'.number_format($karSatis,1,',','.'):'—','Hesaplanabilen satış üzerinden',$karSatis<0?'neg':'');?>
  </section>
  <?php if($partialSales['adjusted_count']): ?><p class="hint">Kısmi iade veya iptal eşleşen <?=$partialSales['adjusted_count']?> pakette kalan satış gösteriliyor. Kayıtlı paket toplamından düşülen tutar: <?=tl($partialSales['adjustment'])?>.</p><?php endif; ?>
  <?php if($partialSales['pending_count']): ?><p class="hint"><?=$partialSales['pending_count']?> pakette kısmi işlem tutarı eşleşmeyi bekliyor. Toplama giren kayıtlı paket tutarı: <?=tl($partialSales['pending_amount'])?>.</p><?php endif; ?>
  <?php $excludedCurrency=count(array_filter($orders,static fn($o)=>!order_is_domestic_try($o))); if($excludedCurrency): ?><p class="hint"><?= $excludedCurrency ?> paket ülke/para birimi doğrulanmadığından TL cirosuna dahil edilmedi. Eski kayıtları tekrar senkronize edin.</p><?php endif; ?>
  <p class="hint">Kâr tahmini <?= $maliyetliSiparis ?>/<?= $siparis ?> aktif paket ve <?=$closedKnown?>/<?=$closedCount?> iptal/iade üzerinden. İptal/iade tahmini zarar: <?= $closedKnown?tl($closedLoss):'—' ?> (bir kez düşüldü). Reklam, ceza ve diğer mağaza giderleri henüz kesin net kâra işlenmiyor.</p>
  <div class="ui-dashboard-grid">
    <section class="card ui-attention"><h2>Hemen ilgilenmeniz gerekenler</h2>
      <?php $missing=max(0,$toplamUrun-$maliyetGirilen);$uncomputed=max(0,$siparis-$maliyetliSiparis);?>
      <?php if($missing):?><a class="ui-task" href="maliyet-senaryosu.php"><span class="ui-task-icon"><?=ui_icon('products')?></span><span><strong><?=$missing?> ürünün maliyeti eksik</strong><small>Kâr hesabını tamamlamak için maliyetleri girin.</small></span><?=ui_icon('chevron')?></a><?php endif;?>
      <?php if($uncomputed):?><a class="ui-task" href="canli-performans.php"><span class="ui-task-icon"><?=ui_icon('orders')?></span><span><strong><?=$uncomputed?> paketin kârı hesaplanamadı</strong><small>Eksik sipariş bilgilerini kontrol edin.</small></span><?=ui_icon('chevron')?></a><?php endif;?>
      <?php if(($catalogAlerts['flagged']??0)>0):?><a class="ui-task" href="uyarilar.php"><span class="ui-task-icon"><?=ui_icon('bell')?></span><span><strong><?=$catalogAlerts['flagged']?> ürün uyarısı</strong><small>Fiyat ve kâr hedeflerini inceleyin.</small></span><?=ui_icon('chevron')?></a><?php endif;?>
      <?php if($closedCount>$closedKnown):?><a class="ui-task" href="iade-kontrol.php"><span class="ui-task-icon"><?=ui_icon('orders')?></span><span><strong><?=$closedCount-$closedKnown?> iptal/iade gideri bekliyor</strong><small>İade ve kargo bilgilerini kontrol edin.</small></span><?=ui_icon('chevron')?></a><?php endif;?>
      <?php if(!$missing&&!$uncomputed&&!($catalogAlerts['flagged']??0)&&$closedCount===$closedKnown):?><div class="ui-task"><span class="ui-task-icon success"><?=ui_icon('check')?></span><span><strong>Şu anda listelenen uyarı yok</strong><small>Bu kontrol yalnızca kayıtlı verileri kapsar.</small></span></div><?php endif;?>
      <a class="btn-ghost" href="uyarilar.php">Tüm uyarıları gör</a>
    </section>
    <section class="card"><h2>Bugünün satış hareketi</h2><p class="ui-muted">Saatlik satış · TL</p>
      <?php $maxH=max(1.0,max($todayHourly));?>
      <div class="ui-chart" role="img" aria-label="Bugünün saatlik satış grafiği"><?php foreach($todayHourly as $hour=>$amount):?><div class="ui-chart-col" title="<?=sprintf('%02d:00',$hour)?> — <?=h(tl($amount))?>"><span style="height:<?=max(0,min(100,$amount/$maxH*100))?>%"></span></div><?php endforeach;?></div>
      <div class="ui-chart-axis"><span>00:00</span><span>06:00</span><span>12:00</span><span>18:00</span><span>23:00</span></div><p class="ui-muted">Bugün: <?=tl(array_sum($todayHourly))?></p><a href="canli-performans.php" class="btn-ghost">Siparişlere git</a>
    </section>
  </div>
  <details class="ui-disclosure"><summary>Finans ve hesaplama ayrıntıları</summary><div class="ui-detail-body">
  <p class="hint">Kesin mağaza net kârı henüz doğrulanmadı. Aşağıdaki finans hareketleri tahmini kârdan yeniden düşülmez.</p>
  <?php if($catalogAlerts!==null): ?><div class="card" style="margin:12px 0"><h2>Mağaza kontrolü</h2>
  <p><?= $catalogAlerts['products'] ?> ürün · <?= $catalogAlerts['evaluated'] ?> kâr hesabı · <?= $catalogAlerts['flagged'] ?> uyarılı ürün</p>
  <p><?= $catalogAlerts['counts']['loss'] ?> tahmini zarar · <?= $catalogAlerts['counts']['below_target'] ?> hedef altı · <?= $catalogAlerts['counts']['missing_cost'] ?> maliyet eksik</p>
  <a href="uyarilar.php">Uyarı merkezini aç</a> · <a href="kar-hedefleri.php">Kâr hedefleri</a></div><?php endif; ?>
  <?php if($tariffState!==null): ?>
  <section class="card" style="margin:12px 0" aria-labelledby="tariff-status">
    <h2 id="tariff-status">Kargo tarifesi durumu</h2>
    <p class="hint"><?php echo h(['operator_reference'=>'Bugün için yönetici tarafından eklenmiş tarihli tarife mevcut; resmî doğrulama değildir.','document_reference'=>'5 Ekim 2026 standart kargo PDF referansı yüklü. Sonraki değişiklikler otomatik doğrulanmadı; barem ayrı tarifedir.','secondary_partial'=>'Bugün için yalnız sınırlı ikincil kaynak tahmini var.','conflict'=>'Tarife tarihleri çakışıyor; belirsiz fiyatlar kullanılmaz.','missing'=>'Bugün için geçerli tarife bulunamadı; eksik kargo fiyatı sıfır kabul edilmez.'][$tariffState['state']]); ?></p>
    <?php if($tariffState['state']==='document_reference'): ?><p class="hint"><?= $tariffState['secondary_barem_available']?'Barem için ikincil kaynaklı standart ücret tahmini mevcut; avantajlı tutar ayrı senaryodur.':'Barem için güncel tarih kapsamı doğrulanmadı; uygun kayıtların faturası beklenir.' ?></p><?php endif; ?>
    <?php if($tariffState['state']==='missing'&&$tariffState['last_expired_through']!==null): ?><p class="hint">Son süresi dolan tarife: <?=h($tariffState['last_expired_through'])?></p><?php endif; ?>
    <a href="raporlar.php?r=cargo_effective">Kargo tahminleri ve faturalar</a>
  </section>
  <?php endif; ?>
  <?php if($returnOverview!==null): ?>
  <section class="card" style="margin:12px 0" aria-labelledby="returns-overview">
    <h2 id="returns-overview">İadeler ve stok değer kaybı</h2>
    <div class="overview-grid">
      <div><span>Kabul edilmiş</span><strong><?=$returnOverview['accepted']?></strong></div>
      <div><span>Otomatik satışa uygun</span><strong><?=$returnOverview['assumed']?></strong></div>
      <div><span>Satılamaz işaretli</span><strong><?=$returnOverview['unusable']?></strong></div>
      <div><span>Stok değer kaybı (kapsam içi)</span><strong><?=$returnOverview['loss']===null?'—':tl($returnOverview['loss'])?></strong></div>
    </div>
    <p class="hint">Son güncelleme tarihine göre. <?=$returnOverview['unknown']?> kalem hesaplanamadı; normal iadeler fiziksel teslim doğrulaması olmadan satışa uygun varsayılır. Bu ayrı stok raporu tekrar düşülmez; eşleşen kapalı paketlerin zararında zaten dikkate alınır.</p>
    <a href="iade-kontrol.php">Yalnız satılamaz ürünleri işaretle</a> · <a href="raporlar.php?r=claims">İade raporu</a>
  </section>
  <?php endif; ?>
  <?php if($expenseEvidence!==null): ?>
  <div class="card table-card" style="margin:12px 0">
    <h2>Dönemde kaydedilen gerçek finans hareketleri</h2>
    <p class="hint">İşlem tarihine göre; aşağıdaki tutarlar sipariş tarihi bazlı tahmini kârdan tekrar düşülmez. Stopaj vergi avansı/nakit kesintisidir. Fatura KDV niteliği ve siparişe dağılımı ayrıca doğrulanmalıdır.</p>
    <table><tr><th>Hareket</th><th>Borç</th><th>Alacak / iptal</th><th>Gözlemlenen net kesinti</th><th>Kapsam</th></tr>
    <?php foreach(['service'=>'Platform hizmet bedeli','withholding'=>'E-ticaret stopajı','cargo'=>'Kargo faturaları','other_invoice'=>'Diğer hizmet faturaları','other_adjustment'=>'Diğer düzeltme / iade belgeleri'] as $key=>$label):$g=$expenseEvidence['groups'][$key]; ?>
      <tr><td><?=h($label)?></td><td><?=$g['count']?tl($g['debt']/10000.0):'—'?></td><td><?=$g['count']?tl($g['credit']/10000.0):'—'?></td><td><?=$g['observed_net']===null?'—':tl($g['observed_net'])?></td><td><?= $g['coverage_complete']?'Aralık sorgulandı':'Eksik / doğrulanmadı' ?> (<?=$g['count']?> kayıt, <?=$g['excluded']?> hariç)</td></tr>
    <?php endforeach; ?>
    </table>
    <p><a href="raporlar.php?r=period_finance&amp;days=<?=in_array($days,[7,15,30],true)?$days:7?>">Dönem finans hareketleri</a></p>
  </div>
  <?php endif; ?>
  <?php if ($profitGaps): ?>
    <section class="card table-card" style="margin:12px 0" aria-labelledby="profit-coverage">
      <h2 id="profit-coverage">Kâr hesabı kapsamı ve eksik kanıtlar</h2>
      <p class="hint"><?= $maliyetliSiparis ?> / <?= $siparis ?> paket için tahmini hesap yapılabildi. Eksik paketler sıfır kâr veya zarar olarak kabul edilmez.</p>
      <table><thead><tr><th scope="col">Hesaplanamama nedeni</th><th scope="col">Paket</th><th scope="col">İlgili ciro</th></tr></thead><tbody>
      <?php foreach($profitGaps as $reason=>$gap): ?>
        <tr><td><?= h($reason) ?></td><td><?= $gap['count'] ?></td><td><?= tl($gap['sale']) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
      <p><a href="urunler.php">Ürün maliyetleri</a> · <a href="raporlar.php?r=order_finance">Finansal eşleştirme</a> · <a href="kargo-kontrol.php">Kargo kontrolü</a></p>
    </section>
  <?php endif; ?>

  <div class="card table-card" style="margin:16px 0">
    <h2>Kâr Performansı (<?= h($aralikLabel) ?>)</h2>
    <div style="max-width:720px;margin-top:8px">
      <?php
      $maxW = max(1.0, $funnel['ciro']);
      $funnelRows = [
        ['Ciro', $funnel['ciro']],
        ['Kargo ücreti düşülmüş tutar', $funnel['kargoSonrasi']],
        ['Pazaryeri masrafı düşülmüş tutar', $funnel['pzSonrasi']],
        ['Vergi düşülmüş tutar', $funnel['vergiSonrasi']],
        ['Ürün Maliyeti Düşülmüş Tutar (Kâr)', $funnel['kar']],
      ];
      foreach ($funnelRows as $row):
        $pct = min(100.0,max(0.0, $row[1] / $maxW * 100));
      ?>
        <div class="funnel-row">
          <div class="funnel-label"><?= $row[0] ?></div>
          <div style="flex:1;background:var(--border);border-radius:6px;height:22px;position:relative">
            <div style="position:absolute;left:0;top:0;bottom:0;border-radius:6px;background:var(--accent);width:<?= $pct ?>%"></div>
          </div>
          <div class="funnel-value"><?= tl($row[1]) ?></div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="card table-card" style="margin:16px 0">
    <h2>Masraf Kalemleri</h2>
    <table>
      <tr><td>Ürün Maliyeti</td><td class="tar"><?= tl($urunMaliyeti) ?></td></tr>
      <tr><td>Komisyon</td><td class="tar"><?= tl($komisyon) ?></td></tr>
      <tr><td>Kargo Ücreti</td><td class="tar"><?= tl($kargo) ?></td></tr>
      <tr><td>Tahmini Hizmet Bedeli</td><td class="tar"><?= tl($hizmet) ?></td></tr>
      <tr><td>Tahmini Stopaj Kesintisi</td><td class="tar"><?= tl($stopaj) ?></td></tr>
      <tr><td>Net KDV</td><td class="tar"><?= tl($netKdv) ?></td></tr>
      <tr><td>Reklam Harcaması</td><td class="tar">— <span class="hint">(mutabakat yok)</span></td></tr>
      <tr><td>Ceza</td><td class="tar">— <span class="hint">(doğrulanmadı)</span></td></tr>
      <tr><td>Erken Ödeme Kesintisi</td><td class="tar">— <span class="hint">(doğrulanmadı)</span></td></tr>
      <tr><td>Diğer Faturalar</td><td class="tar">— <span class="hint">(doğrulanmadı)</span></td></tr>
    </table>
  </div>

  <div class="card table-card" style="margin:16px 0">
    <h2>Metrikler</h2>
    <table>
      <tr><th></th><th class="tar">Değer</th></tr>
      <tr><td>Sipariş sayısı</td><td class="tar"><?= $siparis ?></td></tr>
      <tr><td>Maliyet girilen sipariş</td><td class="tar"><?= $maliyetliSiparis ?></td></tr>
      <tr><td>Satılan ürün adedi</td><td class="tar"><?= $urunAdet ?></td></tr>
      <tr><td>Sipariş başına ortalama satış</td><td class="tar"><?= $siparis > 0 ? tl($ciro / $siparis) : tl(0) ?></td></tr>
      <tr><td>Ortalama komisyon oranı</td><td class="tar">%<?= number_format($ortKomisyon, 1, ',', '.') ?></td></tr>
      <tr><td>Maliyet girilen ürün (<?= $toplamUrun ?> üründen)</td><td class="tar"><?= $maliyetGirilen ?></td></tr>
    </table>
  </div>

  </div></details>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
