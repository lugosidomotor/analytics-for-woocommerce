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
check_afw($r['email']===hash('sha256','testname@gmail.com') && !str_contains(json_encode($requests),'@'),'normalized matching, no raw email');
$refund = wc_create_refund(['order_id'=>$id,'amount'=>1200,'refund_payment'=>false]);
check_afw(!is_wp_error($refund),'refund created');
Orders::refund($id,$refund->get_id());
Queue::drain();
check_afw(count($requests)===3 && $requests[2]['events'][0]['params']['value']==1200,'partial refund once');
$o->update_status('cancelled');
Queue::drain();
check_afw(count($requests)===4 && $requests[3]['events'][0]['params']['value']==39800,'cancel remainder');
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
$dir = wp_get_upload_dir()['basedir'].'/xml-feeds';
wp_mkdir_p($dir);
file_put_contents($dir.'/google.xml','<rss xmlns:g="http://base.google.com/ns/1.0"><channel><item><g:id>'.$p->get_id().'</g:id></item></channel></rss>');
Admin::check_feed();
check_afw(str_contains(get_option('afw_check')['google'],'1 hiányzó ID. '.$v->get_id()),'missing variant in local XML');
echo 'HPOS='.(int)\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled().PHP_EOL;
echo 'Simple='.$p->get_id().PHP_EOL;
echo 'Parent='.$parent->get_id().PHP_EOL;
echo 'Variation='.$v->get_id().PHP_EOL;
