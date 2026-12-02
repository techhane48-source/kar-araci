<?php
declare(strict_types=1);
$dir=sys_get_temp_dir().'/karfiyat-returns-'.bin2hex(random_bytes(8));mkdir($dir,0700);define('DB_PATH',$dir.'/test.sqlite');
register_shutdown_function(static function()use($dir){foreach(glob($dir.'/*')as$f)unlink($f);rmdir($dir);});
require_once __DIR__.'/../includes/functions.php';
$db=db();$now=time();$p=['marketplace'=>'trendyol','order_number'=>'O1','package_number'=>'P1','currency_code'=>'TRY','country_code'=>'TR','order_date'=>$now-86400,'lines'=>[['line_id'=>'L1','barcode'=>'001','quantity'=>2,'cost_snapshot'=>50]]];
$c=['claim_id'=>'C1','item_id'=>'I1','order_number'=>'O1','outbound_package'=>'P1','return_package'=>'R1','line_id'=>'L1','barcode'=>'001','product_name'=>'Perde','status'=>'Accepted','reason'=>'','platform_reason'=>'','auto_accepted'=>null,'seller_accepted'=>null,'created_ms'=>$now*1000-1000,'modified_ms'=>$now*1000];
$db->prepare("INSERT INTO orders(user_id,marketplace,order_number,package_number,status,total_price,order_date,lines,currency_code,country_code) VALUES(?,?,?,?,?,?,?,?,?,?)")->execute([1,'trendyol','O1','P1','Delivered',200,$p['order_date'],json_encode($p['lines']),'TRY','TR']);
persist_claims($db,1,[$c]);$t=[];
$auto=return_inventory_evidence($c,$p,1,null);
$t['default accepted return no manual inspection']=$auto['inventory_loss']===0.0&&$auto['recovery']===50.0&&$auto['assumed']&&$auto['ready'];
$t['unaccepted not assumed']=return_inventory_evidence(array_replace($c,['status'=>'WaitingInAction']),$p,1,null)['inventory_loss']===null;
$t['missing cost not assumed']=return_inventory_evidence($c,null,1,null)['inventory_loss']===null;
$t['automatic default no persisted inspection']=(int)$db->query('SELECT COUNT(*) FROM return_inventory_checks')->fetchColumn()===0;
return_inventory_save($db,1,'I1','resellable','');$saved=$db->query("SELECT * FROM return_inventory_checks")->fetch();
$t['resellable zero inventory impairment']=return_inventory_evidence($c,$p,1,$saved)['inventory_loss']===0.0;
return_inventory_save($db,1,'I1','partial','20,00');$saved=$db->query("SELECT * FROM return_inventory_checks")->fetch();
$t['partial recovery loss']=return_inventory_evidence($c,$p,1,$saved)['inventory_loss']===30.0;
$t['legacy group identity unverified']=return_inventory_evidence($c,$p,1,array_replace($saved,['group_line_id'=>null]))['inventory_loss']===null;
$t['wrong item identity withheld']=return_inventory_evidence($c,$p,1,array_replace($saved,['item_id'=>'OTHER']))['inventory_loss']===null;
$t['batch lookup scoped']=count(return_inventory_checks($db,1,[$c,$c]))===1&&return_inventory_checks($db,2,[$c])===[];
$t['group identity captured']=$saved['group_line_id']==='';
$grouped=$c;$grouped['group_line_id']='L1';
$t['group identity change with same timestamp blocked']=return_inventory_evidence($grouped,$p,1,$saved)['inventory_loss']===null;
$db->exec("UPDATE return_inventory_checks SET group_line_id=NULL WHERE user_id=1 AND item_id='I1'");
return_inventory_save($db,1,'I1','partial','20,00');
$t['legacy inspection explicitly refreshed']=return_inventory_evidence($c,$p,1,return_inventory_checks($db,1,[$c])['I1'])['inventory_loss']===30.0;
$t['overclaim blocks loss']=return_inventory_evidence($c,$p,3,$saved)['inventory_loss']===null;
$t['changed claim blocks loss']=return_inventory_evidence(array_replace($c,['modified_ms'=>$c['modified_ms']+1]),$p,1,$saved)['inventory_loss']===null;
$changed=$p;$changed['lines'][0]['cost_snapshot']=51;$t['changed cost blocks loss']=return_inventory_evidence($c,$changed,1,$saved)['inventory_loss']===null;
try{return_inventory_save($db,2,'I1','unusable','');$t['tenant isolation']=false;}catch(InvalidArgumentException $e){$t['tenant isolation']=true;}
try{return_inventory_save($db,1,'I1','partial','55');$t['invalid recovery rejected']=false;}catch(InvalidArgumentException $e){$t['invalid recovery rejected']=true;}
return_inventory_save($db,1,'I1','unusable','');$exception=return_inventory_checks($db,1,[$c])['I1'];
$period=return_inventory_period($db,1,$now-3600,$now+1);
$t['period includes exception once']=$period['unusable']===1&&$period['loss']===50.0;
$t['unsellable exception full cost']=return_inventory_evidence($c,$p,1,$exception)['inventory_loss']===50.0&&!return_inventory_evidence($c,$p,1,$exception)['assumed'];
$t['unsellable exception survives ordinary refresh']=return_inventory_evidence(array_replace($c,['modified_ms'=>$c['modified_ms']+1]),$changed,1,$exception)['inventory_loss']===51.0;
return_inventory_clear($db,2,'I1');
$t['other tenant cannot clear exception']=isset(return_inventory_checks($db,1,[$c])['I1']);
return_inventory_clear($db,1,'I1');
$t['clear restores automatic default']=return_inventory_checks($db,1,[$c])===[]&&return_inventory_evidence($c,$p,1,null)['assumed'];
persist_claims($db,1,[array_replace($c,['item_id'=>'I2']),array_replace($c,['item_id'=>'I3'])]);
try{return_inventory_save($db,1,'I1','unusable','');$t['all accepted units checked']=false;}catch(InvalidArgumentException $e){$t['all accepted units checked']=true;}
$group=$c;$group['group_line_id']='L1';$group['line_id']='UNIT1';$group['item_id']='I4';
$p['lines'][0]['discount_details']=[['lineItemId'=>'UNIT1'],['lineItemId'=>'UNIT2']];
$t['group identity inventory match']=return_inventory_evidence($group,$p,1,null)['cost']===50.0;
persist_claims($db,1,[$group,array_replace($group,['item_id'=>'I5','line_id'=>'UNIT2'])]);
$counts=return_accepted_counts($db,1,[$group]);
$t['group count includes ambiguous legacy rows conservatively']=$counts[return_inventory_key($group)]===5;
$other=array_replace($group,['item_id'=>'I6','group_line_id'=>'L2','line_id'=>'UNIT3']);persist_claims($db,1,[$other]);
$counts=return_accepted_counts($db,1,[$group,$other,$c]);
$t['same barcode distinct groups not merged']=$counts[return_inventory_key($group)]===5&&$counts[return_inventory_key($other)]===4;
// Legacy claims intentionally count all groups of the same barcode; their keys must remain separate.
$t['legacy key remains separate and conservative']=count($counts)===3&&$counts[return_inventory_key($c)]===6;
$closed=array_replace($p,['status'=>'Returned','lines'=>[['line_id'=>'L1','barcode'=>'001','quantity'=>1,'cost_snapshot'=>50]]]);
$baseRaw=['sellerId'=>123,'affiliate'=>'TRENDYOLTR','country'=>'TR','orderNumber'=>'O1','shipmentPackageId'=>'P1','barcode'=>'001'];
$rows=[];
foreach([['S','Sale',100,0,20,80],['R','Return',0,100,20,80]] as [$id,$type,$credit,$debt,$comm,$rev])$rows[]=['external_id'=>$id,'order_number'=>'O1','shipment_package_id'=>'P1','query_type'=>$type,'raw_json'=>json_encode($baseRaw+['id'=>$id,'credit'=>$credit,'debt'=>$debt,'commissionAmount'=>$comm,'sellerRevenue'=>$rev])];
$freight=[];foreach([['A','Gönderi Kargo Bedeli',60],['B','İade Kargo Bedeli',40]] as [$parcel,$type,$amount])$freight[]=['invoice_serial'=>'F','parcel_id'=>$parcel,'order_number'=>'O1','shipment_type'=>$type,'amount'=>$amount,'invoice_basis'=>'gross','invoice_raw'=>json_encode(['id'=>'F','sellerId'=>123,'affiliate'=>'TRENDYOLTR','country'=>'TR'])];
$a=closed_package_loss($closed,[$closed],$rows,$freight,[$c],[return_inventory_key($c)=>1],[],'123');
$t['closed full return known gross freight once']=$a['loss']===100.0&&$a['inventory']===0.0&&$a['settlement_loss']===0.0&&$a['assumed']&&$a['pending'];
$a=closed_package_loss($closed,[$closed],$rows,$freight,[$c],[return_inventory_key($c)=>1],['I1'=>$exception],'123');
$t['closed unusable adds inventory loss once']=$a['loss']===150.0;
$a=closed_package_loss(array_replace($closed,['status'=>'Cancelled']),[$closed],[],[],[],[],[],'123');
$t['cancel without evidence operational zero estimate']=$a['loss']===0.0&&$a['pending']&&$a['assumed'];
$a=closed_package_loss($closed,[$closed],[],[],[],[],[],'123');
$t['return without evidence unknown']=$a['loss']===null;
$t['multi package no allocation']=closed_package_loss($closed,[$closed,$closed],$rows,$freight,[$c],[return_inventory_key($c)=>1],[],'123')['loss']===null;
$bad=$freight;$bad[0]['invoice_basis']=null;
$t['unknown cargo basis not counted']=closed_package_loss($closed,[$closed],$rows,$bad,[$c],[return_inventory_key($c)=>1],[],'123')['cargo']===null;
$t['unmatched refund not counted']=closed_package_loss($closed,[$closed],[$rows[0]],$freight,[$c],[return_inventory_key($c)=>1],[],'123')['settlement_loss']===null;
$estimate=array_replace($closed,['cargo_first_estimate'=>60,'cargo_first_estimate_json'=>json_encode(['amount'=>60])]);
$a=closed_package_loss($estimate,[$estimate],[],[],[],[],[],'123',[]);
$t['return no invoice round trip estimate']=$a['loss']===120.0&&$a['estimated_cargo']&&$a['inventory']===0.0;
$a=closed_package_loss($estimate,[$estimate],[],[$freight[1]],[],[],[],'123',[]);
$t['one actual leg replaces only that leg']=$a['loss']===100.0&&$a['outbound']===60.0&&$a['return_cargo']===40.0;
$a=closed_package_loss($closed,[$closed],[],$freight,[],[],[],'123',[]);
$t['actual freight both legs without claims']=$a['loss']===100.0&&!$a['estimated_cargo'];
$delivered=array_replace($closed,['status'=>'Delivered']);
$t['full accepted return even if status delivered']=closed_full_claim($delivered,[$c]);
$t['partial claim does not reverse whole sale']=!closed_full_claim(array_replace($delivered,['lines'=>[['line_id'=>'L1','barcode'=>'001','quantity'=>2]]]),[$c]);
$t['duplicate returned unit not accepted']=!closed_full_claim($delivered,[$c,array_replace($c,['item_id'=>'I9'])]);
$noCost=$closed;unset($noCost['lines'][0]['cost_snapshot']);
$t['normal return needs no cost if not impaired']=closed_package_loss($noCost,[$noCost],[],$freight,[$c],[return_inventory_key($c)=>1],[],'123')['loss']===100.0;
$t['explicit exception needs cost']=closed_package_loss($noCost,[$noCost],[],$freight,[$c],[return_inventory_key($c)=>1],['I1'=>$exception],'123')['loss']===null;
$cancelled=array_replace($closed,['status'=>'Cancelled']);$second=array_replace($cancelled,['package_number'=>'P2']);
$t['all cancelled split no evidence provisional zero']=closed_package_loss($cancelled,[$cancelled,$second],[],[],[],[],[],'123')['loss']===0.0;
$t['split with actual charges still no allocation']=closed_package_loss($cancelled,[$cancelled,$second],[],$freight,[],[],[],'123')['loss']===null;
$t['mixed status split no zero assumption']=closed_package_loss($cancelled,[$cancelled,array_replace($second,['status'=>'Delivered'])],[],[],[],[],[],'123')['loss']===null;
$partial=array_replace($delivered,['total_price'=>230,'lines'=>[
 ['line_id'=>'L1','barcode'=>'001','quantity'=>2,'price'=>80,'commission_rate'=>20,'vat_rate'=>20,'cost_snapshot'=>50,'cost_vat_snapshot'=>20,'discount_details'=>[['lineItemId'=>'U1','lineItemPrice'=>70],['lineItemId'=>'U2','lineItemPrice'=>90]]],
 ['line_id'=>'L2','barcode'=>'002','quantity'=>1,'price'=>70,'commission_rate'=>20,'vat_rate'=>20,'cost_snapshot'=>30,'cost_vat_snapshot'=>20]
]]);
$unit=array_replace($c,['line_id'=>'U1','group_line_id'=>'L1']);
$counts=[return_inventory_key($unit)=>1];
$a=partial_package_estimate($partial,[$partial],[],$freight,[$unit],$counts,[],'123',[]);
$t['partial return exact discounted unit removed']=$a['total_price']===160.0&&$a['lines'][0]['quantity']===1&&$a['lines'][0]['discount_details'][0]['lineItemId']==='U2'&&$a['cargo_override']===100.0&&$a['partial_inventory_loss']===0.0;
$prod=['001'=>['cost'=>50,'kdv'=>20,'rate'=>20],'002'=>['cost'=>30,'kdv'=>20,'rate'=>20]];
$pr=calc_order_profit($a,$prod);$t['remaining sale commission and freight once']=$pr['ok']&&$pr['commission']===32.0&&$pr['cargo']===100.0&&$pr['cost']===80.0;
$noFreight=partial_package_estimate($partial,[$partial],[],[],[$unit],$counts,[],'123',[]);
$t['confirmed return reduces sales while freight is pending']=$noFreight['total_price']===160.0&&$noFreight['original_total_price']===230.0&&!isset($noFreight['partial_sale_unverified'])&&!calc_order_profit($noFreight,$prod)['ok'];
$subsidized=$partial;
$subsidized['lines'][0]['discount_details'][0]['lineItemTyDiscount']=11.0;
$a=partial_package_estimate($subsidized,[$subsidized],[],$freight,[$unit],$counts,[],'123',[]);
$t['verified net item amount adjusts sales when platform subsidy blocks profit']=$a['total_price']===160.0&&!isset($a['partial_sale_unverified'])&&!calc_order_profit($a,$prod)['ok'];
$subsidized['lines'][0]['platform_discount']=11.0;
$subsidized['lines'][0]['discount_details']=[];
$a=partial_package_estimate($subsidized,[$subsidized],[],$freight,[$unit],$counts,[],'123',[]);
$t['discounted returned unit without a unit price remains unverified']=$a['total_price']===230&&$a['partial_sale_unverified']===true;
$badCheck=array_replace($exception,['line_id'=>'U1','group_line_id'=>'L1']);
$a=partial_package_estimate($partial,[$partial],[],$freight,[$unit],$counts,['I1'=>$badCheck],'123',[]);
$damaged=calc_order_profit($a,$prod);$t['partial damaged unit cost only once']=$damaged['ok']&&$damaged['cost']===130.0&&abs($damaged['profit']-$pr['profit']+50)<0.001;
$cancelPart=$partial;$cancelPart['lines'][1]['status']='Cancelled';$cancelPart['cargo_override']=60;$cancelPart['total_price']=160;
$a=partial_package_estimate($cancelPart,[$cancelPart],[],[],[],[],[],'123',[]);
$t['already net partial cancel not double deducted']=$a['total_price']===160.0&&count($a['lines'])===1&&$a['cargo_override']===60;
$t['partial cancel originally gross also supported']=partial_package_estimate(array_replace($cancelPart,['total_price'=>230]),[$cancelPart],[],[],[],[],[],'123',[])['total_price']===160.0;
$t['partial duplicate claim rejected']=isset(partial_package_estimate($partial,[$partial],[],$freight,[$unit,array_replace($unit,['item_id'=>'I2'])],$counts,[],'123',[])['partial_error']);
$t['partial different unit discount not guessed']=isset(partial_package_estimate($partial,[$partial],[],$freight,[array_replace($unit,['line_id'=>'L1'])],$counts,[],'123',[])['partial_error']);
$db->exec("INSERT INTO integration_bindings(user_id,marketplace,seller_id,stage) VALUES(1,'trendyol','123',1)");
$splitA = array_replace($delivered, ['order_number' => 'SPLIT', 'package_number' => 'SPLIT-A', 'total_price' => 100, 'lines' => [
    ['line_id' => 'SPLIT-LINE', 'barcode' => '001', 'quantity' => 1, 'price' => 100],
]]);
$splitB = array_replace($splitA, ['package_number' => 'SPLIT-B']);
$insertSplit = $db->prepare("INSERT INTO orders(user_id,marketplace,order_number,package_number,status,total_price,order_date,lines,currency_code,country_code) VALUES(1,'trendyol',?,?,?,?,?,?,'TRY','TR')");
foreach ([$splitA, $splitB] as $package) {
    $insertSplit->execute(['SPLIT', $package['package_number'], 'Delivered', 100, $now, json_encode($package['lines'])]);
}
$splitAccepted = array_replace($c, ['claim_id' => 'SPLIT-C', 'item_id' => 'SPLIT-I', 'order_number' => 'SPLIT', 'outbound_package' => 'SPLIT-A', 'line_id' => 'SPLIT-LINE']);
$withdrawn = array_replace($splitAccepted, ['claim_id' => 'SPLIT-WC', 'item_id' => 'SPLIT-WI', 'status' => 'Cancelled']);
persist_claims($db, 1, [$splitAccepted, $withdrawn]);
[$returnedPackage, $retainedPackage] = closed_package_loss_overlay($db, 1, [$splitA, $splitB]);
$t['verified fully returned split package excluded without allocating shared costs'] =
    isset($returnedPackage['closed_loss']) && $returnedPackage['closed_loss']['loss']===null && !isset($retainedPackage['closed_loss']);
foreach($t as $n=>$ok)echo ($ok?'PASS':'FAIL')." $n\n";exit(in_array(false,$t,true)?1:0);
