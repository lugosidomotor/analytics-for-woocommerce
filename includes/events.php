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
        $cats = get_the_terms(($parent ?: $product)->get_id(), 'product_cat');
        if (is_array($cats) && $cats) {
            $item['item_category'] = $cats[0]->name;
        }
        return $item;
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
        $source = $refund ?: $order;
        $items = [];
        foreach ($source->get_items() as $line) {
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
            $items[] = $item;
        }
        $data = self::basket($items, $order->get_currency());
        $data['transaction_id'] = (string) $order->get_id();
        $data['shipping'] = abs((float) $source->get_shipping_total());
        $data['tax'] = abs((float) $source->get_total_tax());
        if ($refund && !$items) {
            unset($data['items']);
            $data['value'] = max(0, round((float) $refund->get_amount() - $data['tax'] - $data['shipping'], wc_get_price_decimals()));
        }
        if (!$refund && $order->get_coupon_codes()) {
            $data['coupon'] = implode(',', $order->get_coupon_codes());
        }
        return $data;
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
