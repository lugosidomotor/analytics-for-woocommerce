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
        return self::categorize($item,($parent ?: $product)->get_id());
    }

    private static function categorize(array $item,int $id): array {
        $cats = get_the_terms($id, 'product_cat');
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
        return $refund ? self::reversal($order,$refund->get_id()) : self::lines($order);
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
            $items[] = self::categorize($item,(int)$line->get_product_id());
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

    // The basis is fixed at checkout. Orders captured by 1.0.1 carry a gross flag instead.
    public static function conversion_value(\WC_Order $order,array $data,string $channel): float {
        $ctx = $order->get_meta('_afw_context');
        $basis = $ctx[$channel.'_value'] ?? (!empty($ctx[$channel.'_gross']) ? 'total' : 'net');
        if ($basis === 'total') {
            return (float)$order->get_total();
        }
        if ($basis === 'items') {
            $gross = 0;
            foreach ($order->get_items() as $line) {
                $gross += (float)$line->get_total() + (float)$line->get_total_tax();
            }
            return round($gross,wc_get_price_decimals());
        }
        return (float)$data['value'];
    }

    // Woo stores manual amount-only credits as a gross payment with no tax breakdown.
    // Allocate against the outstanding components in creation order, including rounding.
    public static function reversal(\WC_Order $order,int $id): array {
        $left = self::lines($order);
        unset($left['items'],$left['coupon']);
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
