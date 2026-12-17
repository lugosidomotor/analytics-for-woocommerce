<?php
// Execute only on the disposable, network-isolated test store with WP-CLI.
use AFW\{Admin,Events,Orders,Queue,Storefront};

if (!defined('WP_CLI') || !WP_CLI || home_url() !== 'http://localhost' || !WP_HTTP_BLOCK_EXTERNAL || AFW_GA_SECRET !== 'test-only') {
    throw new Exception('Disposable test stack required.');
}
function check_afw($condition,$name) {
    if (!$condition) {
        throw new RuntimeException('FAIL '.$name);
    }
    echo 'ok '.$name.PHP_EOL;
}
add_filter('pre_wp_mail','__return_true');
global $wpdb;
$table = Queue::table();
$wpdb->query("DELETE FROM $table");
$requests = [];
add_filter('pre_http_request', static function ($response,$args,$url) use (&$requests) {
    if (str_starts_with($url,'https://www.google-analytics.com/') || str_starts_with($url,'https://graph.facebook.com/')) {
        $requests[] = json_decode($args['body'], true);
        return ['response'=>['code'=>200],'body'=>'{"events_received":1}'];
    }
    return new WP_Error('disabled');
},99,3);
$s = ['mode'=>'test','ga'=>'G-TEST123456','pixel'=>'123456789','ads'=>'AW-1234567','label'=>'testlabel','enhanced'=>true,'mp'=>true,'capi'=>true];
update_option('afw_settings',$s,false);
check_afw(!AFW\consent()['analytics'] && !AFW\consent()['marketing'],'default denial');
$parent = new WC_Product_Variable();
$parent->set_name('Classic');
$attr = new WC_Product_Attribute();
$attr->set_name('meret');
$attr->set_options(['120','140']);
$attr->set_variation(true);
$parent->set_attributes([$attr]);
$parent->save();
$v = new WC_Product_Variation();
$v->set_attributes(['meret'=>'120']);
$v->set_parent_id($parent->get_id());
$v->set_regular_price('20000');
$v->save();
$p = new WC_Product_Simple();
$p->set_name('Chair');
$p->set_regular_price('3000');
$p->save();
$make = static function () use ($v,$p) {
    $o = wc_create_order();
    $o->set_billing_email('Test.Name@gmail.com');
    $o->add_product($v,2,['subtotal'=>40000,'total'=>38000]);
    $o->add_product($p,1);
    $ship = new WC_Order_Item_Shipping();
    $ship->set_method_id('flat_rate');
    $ship->set_total(2600);
    $o->add_item($ship);
    $o->calculate_totals(false);
    $o->save();
    do_action('woocommerce_checkout_order_created',$o);
    return $o;
};
$o = $make();
$o->update_status('processing');
check_afw(!$wpdb->get_var("SELECT COUNT(*) FROM $table"),'unconsented order ignored');
$_COOKIE['cookieyes-consent']='consent:yes,action:yes,analytics:yes,advertisement:yes';
$_COOKIE['_ga']='GA1.1.123.456';
$_COOKIE['_ga_TEST123456']='GS2.1.s12345$o1';
$_COOKIE['afw_gclid']='SyntheticClick';
$o = $make();
$id = $o->get_id();
$ctx = $o->get_meta('_afw_context');
check_afw($ctx['cid']==='123.456' && $ctx['sid']===12345 && $ctx['campaign']['gclid']==='SyntheticClick','attribution');
$e = Events::order($o);
check_afw($e['items'][0]['item_id']===(string)$v->get_id() && $e['items'][0]['price']==19000 && $e['items'][0]['discount']==1000 && $e['items'][1]['item_id']===(string)$p->get_id(),'variation and simple product, discounted unit price');
check_afw($e['value']==41000 && $e['shipping']==2600 && $e['currency']==='HUF','shipping excluded');
$o->update_status('on-hold');
check_afw(!Queue::exists($id,'ga','purchase'),'on-hold excluded by default');
$o->update_status('processing');
$o->update_status('completed');
Orders::changed($id);
check_afw((int)$wpdb->get_var("SELECT COUNT(*) FROM $table WHERE order_id=$id")===2,'duplicate callbacks');
$r = Storefront::receipt($o,AFW\consent());
check_afw(!isset($r['ga']) && isset($r['meta'],$r['ads']) && !isset($r['email']),'GA server only, Meta and Ads browser, no hash in test');
check_afw(!Storefront::receipt($o,AFW\consent()),'receipt reload');
Queue::drain();
check_afw(!$requests && Queue::exists($id,'ga','purchase')==='test','test never sends');
$s['mode']='live';
update_option('afw_settings',$s,false);
check_afw(!Storefront::receipt($o,AFW\consent()),'test orders never replay live');
$o = $make();
$id = $o->get_id();
$o->update_status('processing');
Queue::drain();
$r = Storefront::receipt($o,AFW\consent());
check_afw(count($requests)===2 && $requests[0]['events'][0]['name']==='purchase' && $requests[0]['events'][0]['params']['transaction_id']===(string)$id,'mocked MP purchase');
check_afw($requests[1]['data'][0]['event_id']===$r['eventId'] && $requests[1]['data'][0]['custom_data']['content_ids'][0]===(string)$v->get_id(),'shared Meta event ID and catalog ID');
check_afw($r['userData']===['sha256_email_address'=>hash('sha256','testname@gmail.com')] && !str_contains(json_encode($requests),'@'),'normalized matching, no raw email');
check_afw($r['adsCart']['discount']==2000 && count($r['adsCart']['items'])===2 && $r['adsCart']['items'][0]['id']===(string)$v->get_id()
    && $r['adsCart']['items'][0]['price']==20000 && $r['adsCart']['items'][0]['quantity']===2 && $r['newCustomer']===false,'Ads cart data before discount and returning customer');
$params = $requests[0]['events'][0]['params'];
check_afw($params['shipping_tier']==='flat_rate' && $params['customer_type']==='returning' && $params['aw_feed_country']===AFW\feed_target()['aw_feed_country']
    && $params['aw_feed_label']===$params['aw_feed_country'] && !isset($params['payment_type']),'purchase details and GA4 cart data target');
$refund = wc_create_refund(['order_id'=>$id,'amount'=>1200,'refund_payment'=>false]);
check_afw(!is_wp_error($refund),'refund created');
Orders::refund($id,$refund->get_id());
Queue::drain();
$partial = $requests[2]['events'][0]['params'];
$expected = round(1200*41000/43600,wc_get_price_decimals());
check_afw(count($requests)===3 && $partial['value']==$expected && $partial['shipping']==round(1200-$expected,wc_get_price_decimals()),'manual partial refund once, excluding shipping');
$o->update_status('cancelled');
Queue::drain();
check_afw(count($requests)===3,'cancel grace period');
$wpdb->query("UPDATE $table SET due=0 WHERE kind='cancel'");
Queue::drain();
check_afw(count($requests)===4 && $requests[3]['events'][0]['params']['value']==round(41000-$expected,wc_get_price_decimals()),'cancel remainder');
$purchaseOnly = array_flip(['shipping_tier','payment_type','customer_type','aw_feed_country','aw_feed_label']);
check_afw(!array_intersect_key($partial,$purchaseOnly) && !array_intersect_key($requests[3]['events'][0]['params'],$purchaseOnly),'refunds and cancellations carry no purchase-only fields');
$_COOKIE['cookieyes-consent']='consent:yes,action:yes,analytics:yes,advertisement:no';
$o = $make();
$o->update_status('processing');
$force = static fn()=>['response'=>['code'=>429]];
add_filter('pre_http_request',$force,110);
Queue::drain();
check_afw(Queue::exists($o->get_id(),'ga','purchase')==='pending' && !Queue::exists($o->get_id(),'meta','purchase') && !Storefront::receipt($o,AFW\consent()),'analytics only and rate limit retry');
remove_filter('pre_http_request',$force,110);
$wpdb->query("UPDATE $table SET due=0 WHERE state='pending'");
Queue::drain();
check_afw(Queue::exists($o->get_id(),'ga','purchase')==='sent' && end($requests)['consent']['ad_user_data']==='DENIED','recovery and consent');
$s['mode']='test';
$s['mp']=$s['capi']=false;
update_option('afw_settings',$s,false);
$_COOKIE['cookieyes-consent']='consent:yes,action:yes,analytics:yes,advertisement:yes';
$o = $make();
$o->update_status('processing');
$r = Storefront::receipt($o,AFW\consent());
check_afw(isset($r['ga'],$r['meta'],$r['ads']) && !Storefront::receipt($o, AFW\consent()),'browser-only once');
wp_set_current_user(1);
ob_start();
Admin::page();
$html=ob_get_clean();
check_afw(str_contains($html,'AFW_GA_SECRET') && !str_contains($html,'test-only'),'admin contains no token');
$image = wp_insert_attachment(['post_title'=>'Feed image','post_mime_type'=>'image/jpeg','post_status'=>'inherit'],'feed.jpg');
$parent->set_image_id($image);
$parent->save();
$p->set_image_id($image);
$p->save();
$dir = wp_get_upload_dir()['basedir'].'/xml-feeds';
wp_mkdir_p($dir);
file_put_contents($dir.'/google.xml','<rss xmlns:g="http://base.google.com/ns/1.0"><channel><item><g:id>'.$p->get_id().'</g:id></item></channel></rss>');
Admin::check_feed();
check_afw(str_contains(get_option('afw_check')['google'],'1 hiányzó ID. '.$v->get_id()),'missing variant in local XML');
$marker = Storefront::block_list('<li class="wc-block-product post-'.$parent->get_id().' product"></li>');
check_afw(str_contains($marker,'data-afw-group') && str_contains($marker,'data-afw-item'),'block parent marker');
$excluded = apply_filters('rocket_delay_js_exclusions',['other']);
check_afw(in_array('window.afwConfig',$excluded,true) && in_array('/analytics-for-woocommerce/assets/store.js',$excluded,true),'WP Rocket exclusions');
$xml = '<rss xmlns:g="http://base.google.com/ns/1.0"><channel><item><g:item_group_id>999999</g:item_group_id><g:id>'.$v->get_id().'</g:id></item></channel></rss>';
file_put_contents($dir.'/alt.xml',$xml);
$custom = static fn($paths)=>['facebook'=>$dir.'/alt.xml']+$paths;
add_filter('afw_feed_files',$custom);
Admin::check_feed(true);
check_afw(str_contains(get_option('afw_check')['facebook'],'1 hibás csoportazonosító. '.$v->get_id()),'catalog parent mismatch');
$v->set_stock_status('outofstock');
$v->save();
Admin::check_feed();
check_afw(str_contains(get_option('afw_check')['facebook'],'0 hibás csoportazonosító.'),'out of stock variant excluded');
$v->set_stock_status('instock');
$v->save();
remove_filter('afw_feed_files',$custom);

$simple = static function (string $name,string $price,bool $pictured = true) use ($image) {
    $item = new WC_Product_Simple();
    $item->set_name($name);
    $item->set_regular_price($price);
    if ($pictured) {
        $item->set_image_id($image);
    }
    $item->save();
    return $item;
};
$listed = $simple('Listed','5000');
$hidden = $simple('Hidden','5000');
$hidden->set_catalog_visibility('hidden');
$hidden->save();
$locked = $simple('Locked','5000');
wp_update_post(['ID'=>$locked->get_id(),'post_password'=>'secret']);
$free = $simple('Free','0');
$bare = $simple('No image','5000',false);
$offers = AFW\Feeds::offers([$listed->get_id(),$hidden->get_id(),$locked->get_id(),$free->get_id(),$bare->get_id(),$v->get_id()]);
check_afw(array_keys($offers)===[$v->get_id(),$listed->get_id()] && $offers[$v->get_id()]['parent']===$parent->get_id(),'exporter rules: hidden, password, zero price and imageless products excluded');
$v->set_stock_status('onbackorder');
$v->save();
update_option('xfw_settings',['include_backorder'=>false]);
$without = AFW\Feeds::offers([$v->get_id()]);
delete_option('xfw_settings');
check_afw(!$without && isset(AFW\Feeds::offers([$v->get_id()])[$v->get_id()]),'backorder follows the exporter setting');
$v->set_stock_status('instock');
$v->save();
$before = $wpdb->num_queries;
$catalog = Admin::check_feed(true);
check_afw($wpdb->num_queries-$before < 20 && in_array((string)$listed->get_id(),$catalog['google']['missing'],true)
    && !in_array((string)$hidden->get_id(),$catalog['google']['missing'],true),'catalog check without product objects');
$built = static fn(int $time)=>'<rss xmlns:g="http://base.google.com/ns/1.0"><channel><lastBuildDate>'.gmdate('D, d M Y H:i:s',$time).' +0000</lastBuildDate><item><g:id>'.$p->get_id().'</g:id></item></channel></rss>';
file_put_contents($dir.'/google.xml',$built(time()-3600));
$recent = Admin::check_feed()['google'];
file_put_contents($dir.'/google.xml',$built(time()+3600));
$stale = Admin::check_feed()['google'];
check_afw($recent['changed']===[(string)$v->get_id()] && !$recent['missing'] && $stale['missing']===[(string)$v->get_id()]
    && str_contains(get_option('afw_check')['google'],'1 hiányzó ID. '.$v->get_id()),'products changed after the feed build are not reported missing');

$s['mode']='live';
$s['mp']=$s['capi']=$s['matching']=$s['meta_gross']=true;
update_option('afw_settings',$s,false);
$_COOKIE['_ga_TEST123456']='GS2.1.o2%24s54321%24g1';
$_COOKIE['afw_utm_source']='email';
$_COOKIE['afw_utm_campaign']='A|B/C (D)+,';
$_COOKIE['afw_utm_time']=(string)(time()*1000);
$_COOKIE['afw_fbtime']=(string)((time()-60)*1000);
$_COOKIE['afw_fbclid']=str_repeat('f',370);
unset($_COOKIE['afw_gclid']);
$requests=[];
$o=$make();
$o->set_billing_first_name('Test');
$o->set_billing_phone('06 30 123 4567');
$o->set_billing_country('HU');
$o->set_customer_id(1);
$o->save();
check_afw(Storefront::receipt($o,AFW\consent())===['pending'=>true],'pending receipt does not claim');
as_unschedule_all_actions('afw_drain',[],'afw');
Queue::drain();
check_afw(!as_has_scheduled_action('afw_drain',[],'afw'),'no recurring idle drain');
$o->update_status('processing');
check_afw(as_has_scheduled_action('afw_drain',[],'afw'),'new purchases wake worker');
Queue::drain();
$ga = $requests[0]['events'];
check_afw($ga[0]['name']==='campaign_details' && $ga[0]['params']['campaign']==='A|B/C (D)+,' && $ga[1]['params']['session_id']===54321,'fresh campaign before purchase and reordered GS2');
check_afw(isset($ga[1]['params']['items'][0]['item_category']),'order category');
$meta=$requests[1]['data'][0];
$user=$meta['user_data'];
check_afw($user['ph'][0]===hash('sha256','36301234567') && $user['fn'][0]===hash('sha256','test') && isset($user['external_id']) && $user['fbc']==='fb.1.'.$_COOKIE['afw_fbtime'].'.'.$_COOKIE['afw_fbclid'],'hashed opt-in Meta matching and click time');
$r=Storefront::receipt($o,AFW\consent());
check_afw($r['metaValue']==43600 && $r['adsValue']==41000 && $meta['custom_data']['value']==43600 && $r['data']['value']==41000,'gross Meta value matches CAPI, GA and Ads stay net');
check_afw(Queue::states([$o->get_id()])[$o->get_id()]['ga_purchase']==='sent','batched report');
$_COOKIE['afw_gclid']='SyntheticClick';
$requests=[];
$o=$make();
$o->update_status('processing');
Queue::drain();
check_afw(count($requests[0]['events'])===1 && $requests[0]['events'][0]['name']==='purchase','auto-tagged click keeps its session attribution');
unset($_COOKIE['afw_gclid']);
$lock = static fn($query)=>str_starts_with($query,'SELECT GET_LOCK') ? 'SELECT NULL' : $query;
add_filter('query',$lock);
$r=Storefront::receipt($o,AFW\consent());
$again=Storefront::receipt($o,AFW\consent());
remove_filter('query',$lock);
check_afw(isset($r['meta'],$r['ads']) && !$again,'receipt without lock support claims once');

$o=wc_create_order();
$o->add_product($p,1,['total'=>100000,'subtotal'=>100000]);
foreach ($o->get_items() as $line) {
    $line->set_taxes(['total'=>[1=>27000],'subtotal'=>[1=>27000]]);
}
$ship=new WC_Order_Item_Shipping();
$ship->set_total(2600);
$o->add_item($ship);
$o->set_cart_tax(27000);
$o->set_total(129600);
$o->save();
$net=Events::order($o);
$value=static function (array $ctx) use ($o,$net) {
    $o->update_meta_data('_afw_context',$ctx);
    $o->save_meta_data();
    return [Events::conversion_value($o,$net,'ads'),Events::conversion_value($o,$net,'meta')];
};
check_afw($value(['ads_value'=>'items','meta_value'=>'total'])===[127000.0,129600.0] && $value([])===[100000.0,100000.0]
    && $value(['meta_gross'=>true])[1]===129600.0,'items, total and net value bases, 1.0.1 gross flag');
update_option('afw_settings',['mode'=>'test','ads_gross'=>true],false);
$legacy=AFW\settings();
update_option('afw_settings',$s,false);
check_afw($legacy['ads_value']==='total' && $legacy['meta_value']==='net' && !isset($legacy['ads_gross']),'1.0.1 gross switch migrates');

$tag = uniqid();
$term = static fn(string $name,int $parent = 0,string $taxonomy = 'product_cat')=>(int)wp_insert_term($name,$taxonomy,['parent'=>$parent])['term_id'];
$root = $term('Bútor '.$tag);
$mid = $term('Kanapék '.$tag,$root);
$leaf = $term('Sarokkanapék '.$tag,$mid);
$sale = $term('Akció '.$tag);
$brand = taxonomy_exists('product_brand') ? $term('Márka '.$tag,0,'product_brand') : 0;
$categorized = static function () use ($leaf,$sale,$brand) {
    $item = new WC_Product_Simple();
    $item->set_name('Categorized');
    $item->set_regular_price('5000');
    $item->set_category_ids([$leaf,$sale]);
    $item->save();
    if ($brand) {
        wp_set_object_terms($item->get_id(),[$brand],'product_brand');
    }
    return $item;
};
$deep = Events::item($categorized());
check_afw($deep['item_category']==='Bútor '.$tag && $deep['item_category2']==='Kanapék '.$tag && $deep['item_category3']==='Sarokkanapék '.$tag
    && (!$brand || $deep['item_brand']==='Márka '.$tag),'deepest category path and brand like the feed');
update_option('xfw_category_map',[$mid=>['x'=>true]]);
$flagged = Events::item($categorized());
update_option('xfw_category_map',[$sale=>['g'=>'123']]);
$mapped = Events::item($categorized());
delete_option('xfw_category_map');
$chosen = $categorized();
update_post_meta($chosen->get_id(),'rank_math_primary_product_cat',$sale);
$primary = Events::item(wc_get_product($chosen->get_id()));
check_afw($flagged['item_category']==='Akció '.$tag && !isset($flagged['item_category2']) && $mapped['item_category']==='Akció '.$tag
    && $primary['item_category']==='Akció '.$tag,'never-primary flag, mapped category and SEO primary category');

$email = 'new.'.$tag.'@example.com';
$fresh = wc_create_order();
$fresh->set_billing_email($email);
$fresh->add_product($p,1);
$fresh->set_payment_method('cod');
$fresh->calculate_totals(false);
$fresh->save();
$isNew = Orders::new_customer($fresh);
$fresh->update_status('processing');
$repeat = wc_create_order();
$repeat->set_billing_email(strtoupper($email));
$repeat->add_product($p,1);
$repeat->save();
$anonymous = wc_create_order();
check_afw($isNew===true && Orders::new_customer($repeat)===false && Orders::new_customer($anonymous)===null,'new customer by paid order history');
check_afw(Events::order($fresh)['payment_type']==='cod','payment type on purchase');
$person = wc_create_order();
$person->set_billing_email('Jo.Do+promo@GoogleMail.com');
$person->set_billing_first_name(' Éva ');
$person->set_billing_last_name('Kovács-Nagy');
$person->set_billing_postcode(' 1051 ');
$person->set_billing_country('HU');
$person->set_billing_phone('06 30 123 4567');
$phoneOnly = wc_create_order();
$phoneOnly->set_billing_phone('+36 30 123 4567');
check_afw(Orders::google_user_data($person)===['sha256_email_address'=>hash('sha256','jodo@googlemail.com'),
    'address'=>['sha256_first_name'=>hash('sha256','éva'),'sha256_last_name'=>hash('sha256','kovács-nagy'),'postal_code'=>'1051','country'=>'HU'],
    'sha256_phone_number'=>hash('sha256','+36301234567')] && Orders::google_user_data($phoneOnly)===[],'Google enhanced conversion normalization');
check_afw(in_array('afw_purge_page_cache',apply_filters('cloudflare_purge_everything_actions',[]),true),'Cloudflare plugin purges with the page cache');
$purged=0;
$listener=static function () use (&$purged) { ++$purged; };
check_afw(Admin::apply_frontend(['mode'=>'live'],['mode'=>'live','mp'=>true,'ads_value'=>'items'])==='unchanged'
    && Admin::apply_frontend(['mode'=>'test'],['mode'=>'live'])==='manual','purge only when cached HTML changes');
add_action('afw_purge_page_cache',$listener);
check_afw(Admin::apply_frontend(['ga'=>'G-A1234'],['ga'=>'G-B1234'])==='cdn' && $purged===1,'CDN purge on a frontend change');
remove_action('afw_purge_page_cache',$listener);
$wpdb->insert($table,['order_id'=>999999,'channel'=>'ga','kind'=>'purchase','source_id'=>0,'mode'=>AFW\settings()['mode'],
    'destination'=>'G-TEST123456','state'=>'pending','attempts'=>0,'due'=>time(),'created'=>time()]);
$failures = [
    'action_scheduler_unexpected_shutdown'=>['type'=>E_ERROR,'message'=>'Allowed memory size exhausted','file'=>__FILE__,'line'=>1],
    'action_scheduler_failed_action'=>300,
];
foreach ($failures as $hook=>$detail) {
    as_unschedule_all_actions('afw_drain',[],'afw');
    $lost=as_schedule_single_action(time()+7200,'afw_drain',[],'afw');
    ActionScheduler::store()->mark_failure($lost);
    check_afw(!as_has_scheduled_action('afw_drain',[],'afw'),'lost worker setup '.$hook);
    do_action($hook,$lost,$detail);
    check_afw(as_has_scheduled_action('afw_drain',[],'afw'),'worker rescheduled after '.$hook);
}
as_unschedule_all_actions('afw_drain',[],'afw');
Queue::cleanup();
check_afw(as_has_scheduled_action('afw_drain',[],'afw'),'daily cleanup reschedules open work');
$wpdb->delete($table,['order_id'=>999999]);
unset($_COOKIE['afw_utm_time']);
$_COOKIE['cookieyes-consent']='consent:yes,action:yes,analytics:yes,advertisement:no';
$_COOKIE['_ga_TEST123456']='GS1.1.9876.2';
$o=$make();
check_afw($o->get_meta('_afw_context')['sid']===9876,'legacy GS1');
$o->update_status('processing');
$o->update_status('failed');
Queue::drain();
check_afw(Queue::exists($o->get_id(),'ga','purchase')==='skipped','reversed before send');
$o->update_status('processing');
Queue::drain();
check_afw(Queue::exists($o->get_id(),'ga','purchase')==='sent','successful retry restores purchase');
$o->update_status('cancelled');
$o->update_status('processing');
$wpdb->query("UPDATE $table SET due=0 WHERE state='pending'");
Queue::drain();
check_afw(Queue::exists($o->get_id(),'ga','cancel')==='skipped','transient cancellation suppressed');
$s['ga']='G-OTHER123';
update_option('afw_settings',$s,false);
$refund=wc_create_refund(['order_id'=>$o->get_id(),'amount'=>1200,'refund_payment'=>false]);
Queue::drain();
check_afw(Queue::exists($o->get_id(),'ga','refund',$refund->get_id())==='failed','refund pinned to purchase property');
$s['ga']='G-TEST123456';
update_option('afw_settings',$s,false);
$o->update_status('cancelled');
$wpdb->query("UPDATE $table SET due=0 WHERE state='pending'");
Queue::drain();
check_afw(end($requests)['events'][0]['params']['value']==41000,'failed refund not deducted from cancellation');
$o->update_status('processing');
check_afw(Queue::exists($o->get_id(),'ga','cancel')==='review','manual reconciliation after sent cancellation');

$o=wc_create_order();
$o->add_product($p,1,['total'=>100000,'subtotal'=>100000]);
$o->set_cart_tax(27000);
$o->set_total(127000);
$o->save();
$partial=wc_create_refund(['order_id'=>$o->get_id(),'amount'=>12700,'refund_payment'=>false]);
$credit=Events::order(wc_get_order($o->get_id()),$partial);
check_afw($credit['value']==10000 && $credit['tax']==2700,'manual partial refund separates VAT');
$final=wc_create_refund(['order_id'=>$o->get_id(),'amount'=>114300,'refund_payment'=>false]);
$credit=Events::order(wc_get_order($o->get_id()),$final);
check_afw($credit['value']==90000 && $credit['tax']==24300,'remaining gross refund exhausts net and VAT');

$o=$make();
$lines=$o->get_items();
$first=reset($lines);
$credit=wc_create_refund(['order_id'=>$o->get_id(),'amount'=>19000,'refund_payment'=>false,
    'line_items'=>[$first->get_id()=>['qty'=>1,'refund_total'=>19000,'refund_tax'=>[]]]]);
$part=Events::order(wc_get_order($o->get_id()),$credit);
check_afw($part['value']==19000 && $part['items'][0]['item_id']===(string)$v->get_id(),'itemized refund preserves variation');
$manual=wc_create_refund(['order_id'=>$o->get_id(),'amount'=>12300,'refund_payment'=>false]);
$split=Events::order(wc_get_order($o->get_id()),$manual);
check_afw($split['value']==11000 && $split['shipping']==1300,'manual refund after itemized uses remaining components');

$o=$make();
$fee=new WC_Order_Item_Fee();
$fee->set_name('COD');
$fee->set_total(1000);
$o->add_item($fee);
$o->calculate_totals(false);
$o->save();
check_afw(Events::order($o)['fee_value']==1000 && Events::order($o)['value']==41000,'fees kept separate');
$o->update_status('processing');
$id=$o->get_id();
$wpdb->query("UPDATE $table SET state='failed' WHERE order_id=$id AND kind='purchase'");
$refund=wc_create_refund(['order_id'=>$id,'amount'=>1500,'refund_payment'=>false]);
Queue::drain();
check_afw(Queue::exists($id,'ga','refund',$refund->get_id())==='skipped','permanent purchase failure does not consume refund retries');
$wpdb->query("UPDATE $table SET state='pending',due=0 WHERE order_id=$id AND kind='purchase'");
Queue::drain();
Queue::drain();
check_afw(Queue::exists($id,'ga','refund',$refund->get_id())==='sent','retry restores dependent refund');
$ctx=$o->get_meta('_afw_context');
$ctx['time']=time()-Queue::RETENTION-100;
$o->update_meta_data('_afw_context',$ctx);
$o->save_meta_data();
$wpdb->query("UPDATE $table SET created=1 WHERE order_id=$id");
Queue::cleanup();
Orders::changed($id);
check_afw(!Queue::exists($id,'ga','purchase') && !wc_get_order($id)->get_meta('_afw_context'),'retention cannot rearm old purchase');

$s['mode']='test';
$s['mp']=$s['capi']=false;
update_option('afw_settings',$s,false);
echo 'HPOS='.(int)\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled().PHP_EOL;
echo 'Simple='.$p->get_id().PHP_EOL;
echo 'Parent='.$parent->get_id().PHP_EOL;
echo 'Variation='.$v->get_id().PHP_EOL;
