<?php
namespace AFW;

defined('ABSPATH') || exit;

final class Events {
    public static function item(\WC_Product $product, int $qty = 1, ?float $price = null): array {
        $variation = $product->is_type('variation');
        $parent = $variation ? wc_get_product($product->get_parent_id()) : $product;
        $item = [
            'item_id'=>(string) $product->get_id(),
            'item_name'=>wp_strip_all_tags(($parent ?: $product)->get_name()),
            'price'=>round($price ?? (float) wc_get_price_excluding_tax($product), 6),
            'quantity'=>$qty,
        ];
        if ($variation) {
            $item['item_variant'] = wp_strip_all_tags(wc_get_formatted_variation($product, true, false, false));
        }
        return $item + self::taxonomy(($parent ?: $product)->get_id());
    }

    private static array $taxonomy = [];

    // Category path (item_category … item_category5) and brand chosen like XML Feeds for WooCommerce,
    // so GA4 item reports group products the same way as the feed's product_type and brand.
    public static function taxonomy(int $id): array {
        if (!isset(self::$taxonomy[$id])) {
            $item = [];
            foreach (array_slice(self::category_path($id),0,5) as $level=>$name) {
                $item[$level ? 'item_category'.($level+1) : 'item_category'] = $name;
            }
            $brand = self::brand($id);
            if ($brand !== '') {
                $item['item_brand'] = $brand;
            }
            self::$taxonomy[$id] = (array) apply_filters('afw_item_taxonomy',$item,$id);
        }
        return self::$taxonomy[$id];
    }

    private static function plain(string $text,int $max = 100): string {
        $text = html_entity_decode(html_entity_decode($text,ENT_QUOTES|ENT_HTML5,'UTF-8'),ENT_QUOTES|ENT_HTML5,'UTF-8');
        $text = trim((string) preg_replace('/\s+/u',' ',str_replace("\xC2\xA0",' ',wp_strip_all_tags($text))));
        return mb_substr($text,0,$max,'UTF-8');
    }

    // Mirrors the exporter: SEO primary category when eligible, otherwise mapped categories first,
    // then the deepest. "Never primary" flags and, with the exporter active, express categories are skipped.
    private static function category_path(int $id): array {
        $terms = get_the_terms($id,'product_cat');
        if (!is_array($terms) || !$terms) {
            return [];
        }
        $map = (array) get_option('xfw_category_map',[]);
        $express = [];
        if (function_exists('xfw_slug_matches_express')) {
            $xfw = (array) get_option('xfw_settings',[]) + ['exclude_express_from_primary'=>true,'express_slugs'=>'azonnal,expressz,raktar'];
            if (!empty($xfw['exclude_express_from_primary'])) {
                $express = array_filter(array_map('trim',explode(',',strtolower((string)$xfw['express_slugs']))));
            }
        }
        $chains = $eligible = [];
        foreach ($terms as $term) {
            $chain = array_merge([(int)$term->term_id],array_map('intval',get_ancestors($term->term_id,'product_cat')));
            $chains[(int)$term->term_id] = $chain;
            $flagged = (bool) array_filter($chain,static fn($tid)=>!empty($map[$tid]['x']));
            if (!$flagged && !($express && xfw_slug_matches_express([(string)$term->slug],$express))) {
                $eligible[] = (int)$term->term_id;
            }
        }
        $eligible = $eligible ?: array_keys($chains);
        $primary = 0;
        if (class_exists('\WPSEO_Primary_Term')) {
            $primary = (int)(new \WPSEO_Primary_Term('product_cat',$id))->get_primary_term();
        }
        if ($primary <= 0) {
            $primary = (int) get_post_meta($id,'rank_math_primary_product_cat',true);
        }
        $chosen = in_array($primary,$eligible,true) ? $primary : 0;
        if (!$chosen) {
            $best = null;
            foreach ($eligible as $tid) {
                $mapped = (bool) array_filter($chains[$tid],static fn($t)=>
                    preg_replace('/\D+/','',(string)($map[$t]['g'] ?? '')) !== '' || trim((string)($map[$t]['a'] ?? '')) !== '');
                $score = [$mapped ? 1 : 0,count($chains[$tid])];
                if ($best === null || $score > $best) {
                    $best = $score;
                    $chosen = $tid;
                }
            }
        }
        $path = [];
        foreach (array_reverse($chains[$chosen]) as $tid) {
            $term = get_term($tid,'product_cat');
            if ($term instanceof \WP_Term && ($name = self::plain($term->name)) !== '') {
                $path[] = $name;
            }
        }
        return $path;
    }

    private static function brand(int $id): string {
        foreach (['product_brand','pa_marka','pa_gyarto','pa_brand','pwb-brand','yith_product_brand'] as $taxonomy) {
            if (taxonomy_exists($taxonomy)) {
                $terms = get_the_terms($id,$taxonomy);
                if (is_array($terms) && $terms && ($brand = self::plain($terms[0]->name,70)) !== '') {
                    return $brand;
                }
            }
        }
        return '';
    }

    public static function cart_item(array $line, ?int $quantity = null): array {
        $qty = (int) $line['quantity'];
        $unit = $qty && isset($line['line_total']) ? (float) $line['line_total'] / $qty : null;
        return self::item($line['data'], $quantity ?? $qty, $unit);
    }

    public static function basket(array $items, string $currency = ''): array {
        $value = 0;
        foreach ($items as $item) {
            $value += $item['price'] * $item['quantity'];
        }
        return ['currency'=>$currency ?: get_woocommerce_currency(), 'value'=>round($value, wc_get_price_decimals()), 'items'=>array_values($items)];
    }

    // Use immutable line totals after discounts, even for deleted products.
    public static function order(\WC_Order $order, ?\WC_Order_Refund $refund = null): array {
        return $refund ? self::reversal($order,$refund->get_id()) : self::lines($order) + self::purchase_details($order);
    }

    // Order amounts without items and purchase-only fields, the base of every reversal.
    public static function totals(\WC_Order $order): array {
        $left = self::lines($order);
        unset($left['items'],$left['coupon']);
        return $left;
    }

    private static function lines(\WC_Order $order, ?\WC_Order_Refund $refund = null): array {
        $source = $refund ?: $order;
        $amount = 0;
        $items = [];
        foreach ($source->get_items() as $line) {
            $amount += abs((float)$line->get_total());
            $qty = abs((int) $line->get_quantity());
            if (!$qty) {
                continue;
            }
            $price = abs((float) $line->get_total()) / $qty;
            $item = [
                'item_id'=>(string) ($line->get_variation_id() ?: $line->get_product_id()),
                'item_name'=>wp_strip_all_tags($line->get_name()),
                'quantity'=>$qty, 'price'=>round($price, 6),
            ];
            $product = $line->get_product();
            if ($product && $product->is_type('variation')) {
                $item['item_variant'] = wp_strip_all_tags(wc_get_formatted_variation($product, true, false, false));
            }
            $discount = abs((float) $line->get_subtotal()) / $qty - $price;
            if (!$refund && $discount > 0) {
                $item['discount'] = round($discount, 6);
            }
            $items[] = $item + self::taxonomy((int)$line->get_product_id());
        }
        $data = self::basket($items, $order->get_currency());
        $data['value'] = round($amount,wc_get_price_decimals());
        $fees = (float)array_sum(array_map(static fn($fee)=>$fee->get_total(),$source->get_fees()));
        if ($fees) {
            $data['fee_value'] = round($refund ? -$fees : $fees,wc_get_price_decimals());
        }
        $data['transaction_id'] = (string) $order->get_id();
        $data['shipping'] = abs((float) $source->get_shipping_total());
        $data['tax'] = abs((float) $source->get_total_tax());
        if ($refund && !$items) {
            unset($data['items']);
        }
        if (!$refund && $order->get_coupon_codes()) {
            $data['coupon'] = implode(',', $order->get_coupon_codes());
        }
        return $data;
    }

    // Purchase-only parameters. GA4 needs them registered as custom dimensions, except the
    // aw_* cart data fields, which Google Ads reads from GA4-imported purchases.
    private static function purchase_details(\WC_Order $order): array {
        $details = [];
        // Same identifiers as add_shipping_info and add_payment_info at checkout.
        $shipping = array_map(static function ($line) {
            $instance = (string)$line->get_instance_id();
            return $line->get_method_id().($instance !== '' && $instance !== '0' ? ':'.$instance : '');
        },$order->get_shipping_methods());
        if ($shipping) {
            $details['shipping_tier'] = substr(implode(',',$shipping),0,100);
        }
        if ($order->get_payment_method() !== '') {
            $details['payment_type'] = substr($order->get_payment_method(),0,100);
        }
        $ctx = $order->get_meta('_afw_context');
        if (is_bool($ctx['new_customer'] ?? null)) {
            $details['customer_type'] = $ctx['new_customer'] ? 'new' : 'returning';
        }
        return $details + feed_target(true);
    }

    private static function basis(\WC_Order $order,string $channel): string {
        $ctx = $order->get_meta('_afw_context');
        return $ctx[$channel.'_value'] ?? (!empty($ctx[$channel.'_gross']) ? 'total' : 'net');
    }

    // Conversions with cart data: unit price before order-level discounts, excluding tax and shipping,
    // and the whole discount separately, so price × quantity − discount equals the net merchandise value.
    // Google's spec asks for tax-free prices even when the conversion value is gross, so with a gross
    // Ads value the cart revenue stays net by design. Unit prices keep cents to avoid drift on HUF.
    public static function cart_data(\WC_Order $order): array {
        $precision = max(2,wc_get_price_decimals());
        $items = [];
        $discount = 0;
        foreach ($order->get_items() as $line) {
            $qty = abs((int)$line->get_quantity());
            if (!$qty) {
                continue;
            }
            $subtotal = (float)$line->get_subtotal();
            $discount += max(0,$subtotal-(float)$line->get_total());
            $items[] = ['id'=>(string)($line->get_variation_id() ?: $line->get_product_id()),'quantity'=>$qty,'price'=>round($subtotal/$qty,$precision)];
        }
        return $items ? ['items'=>$items,'discount'=>round($discount,$precision)] : [];
    }

    // Gross over net merchandise of the whole order. Credits and GA4 item prices are scaled with it,
    // which is exact for a single VAT rate and proportional for mixed rates.
    private static function gross_ratio(\WC_Order $order): float {
        $net = $gross = 0;
        foreach ($order->get_items() as $line) {
            $net += (float)$line->get_total();
            $gross += (float)$line->get_total() + (float)$line->get_total_tax();
        }
        return $net > 0 ? $gross/$net : 1.0;
    }

    // A purchase or credit on a value basis. "total" is the order total for a purchase and every
    // allocated component for a credit, which add up to the same amount; "items" is gross merchandise.
    public static function basis_value(\WC_Order $order,array $data,string $basis,bool $credit = false): float {
        $decimals = wc_get_price_decimals();
        if ($basis === 'total') {
            return $credit ? round((float)$data['value']+(float)($data['tax'] ?? 0)+(float)($data['shipping'] ?? 0)+(float)($data['fee_value'] ?? 0),$decimals)
                : (float)$order->get_total();
        }
        if ($basis === 'items') {
            return round((float)$data['value']*self::gross_ratio($order),$decimals);
        }
        return (float)$data['value'];
    }

    // The basis is fixed at checkout. Orders captured by 1.0.1 carry a gross flag instead.
    public static function conversion_value(\WC_Order $order,array $data,string $channel): float {
        return self::basis_value($order,$data,self::basis($order,$channel));
    }

    // GA4 purchase or credit on the order's GA4 basis. Item prices follow the same ratio, so item
    // revenue stays consistent with purchase revenue; tax and shipping remain separate fields.
    public static function for_ga(\WC_Order $order,array $data,bool $credit = false): array {
        $basis = self::basis($order,'ga');
        if ($basis === 'net' || !isset($data['value'])) {
            return $data;
        }
        $ratio = self::gross_ratio($order);
        $data['value'] = self::basis_value($order,$data,$basis,$credit);
        foreach ($data['items'] ?? [] as $index=>$item) {
            $data['items'][$index]['price'] = round($item['price']*$ratio,6);
            if (isset($item['discount'])) {
                $data['items'][$index]['discount'] = round($item['discount']*$ratio,6);
            }
        }
        return $data;
    }

    // Woo stores manual amount-only credits as a gross payment with no tax breakdown.
    // Allocate against the outstanding components in creation order, including rounding.
    public static function reversal(\WC_Order $order,int $id): array {
        $left = self::totals($order);
        $gross = (float)$order->get_total();
        $decimals = wc_get_price_decimals();
        $refunds = $order->get_refunds();
        usort($refunds,static fn($a,$b)=>$a->get_id()<=>$b->get_id());
        foreach ($refunds as $refund) {
            $amount = abs((float)$refund->get_amount());
            $ratio = $gross > 0 ? min(1,$amount/$gross) : 0;
            $part = self::lines($order,$refund);
            $manual = !$refund->get_items(['line_item','shipping','fee','tax']) && !$part['tax'];
            $full = $gross > 0 && round($gross-$amount,$decimals) <= 0;
            foreach (['value','tax','shipping','fee_value'] as $key) {
                if (!isset($left[$key])) {
                    unset($part[$key]);
                    continue;
                }
                $balance = $left[$key];
                $explicit = $part[$key] ?? 0;
                $allocated = $full ? $balance : ($manual ? $balance*$ratio : $explicit);
                $part[$key] = round(max(min(0,$balance),min(max(0,$balance),$allocated)),$decimals);
                $left[$key] = round($balance-$part[$key],$decimals);
                // Mixed manual and itemized credits can exhaust the line balance.
                if ($key === 'value' && $part[$key] != $explicit) {
                    unset($part['items']);
                }
            }
            if ($id === $refund->get_id()) {
                return $part;
            }
            $gross = max(0,round($gross-$amount,$decimals));
        }
        return $id ? [] : $left;
    }

    public static function margin(\WC_Order $order): ?float {
        $profit = 0;
        foreach ($order->get_items() as $line) {
            $cost = apply_filters('afw_line_cost', null, $line, $order);
            if ($cost === null && get_option('woocommerce_feature_cost_of_goods_sold_enabled') === 'yes' && method_exists($line, 'get_cogs_value')) {
                $cost = $line->get_cogs_value();
            }
            if (!is_numeric($cost) || $cost <= 0) {
                return null;
            }
            $profit += (float) $line->get_total() - (float) $cost;
        }
        return round($profit, wc_get_price_decimals());
    }

    public static function meta(array $data): array {
        $result = ['currency'=>$data['currency'], 'value'=>$data['value'], 'order_id'=>$data['transaction_id']];
        if (!empty($data['items'])) {
            $result += [
                'content_type'=>'product', 'content_ids'=>array_column($data['items'], 'item_id'),
                'contents'=>array_map(static fn($v)=>['id'=>$v['item_id'],'quantity'=>$v['quantity'],'item_price'=>$v['price']], $data['items']),
            ];
        }
        return $result;
    }
}
