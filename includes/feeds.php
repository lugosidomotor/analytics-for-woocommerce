<?php
namespace AFW;

defined('ABSPATH') || exit;

final class Feeds {
    private static function offers(bool $catalog): \Generator {
        global $wpdb;
        if ($catalog) {
            $page = 1;
            do {
                $products = wc_get_products(['status'=>'publish','limit'=>100,'page'=>$page++,'orderby'=>'ID','order'=>'ASC']);
                foreach ($products as $product) {
                    if ($product->is_type('variable')) {
                        foreach ($product->get_children() as $id) {
                            yield wc_get_product($id);
                        }
                    } elseif ($product->is_type('simple')) {
                        yield $product;
                    }
                }
            } while (count($products) === 100);
            return;
        }
        $ids = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT order_id FROM '.Queue::table().' WHERE mode=%s ORDER BY order_id DESC LIMIT 100',settings()['mode']));
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if ($order instanceof \WC_Order) {
                foreach ($order->get_items() as $line) {
                    yield $line->get_product();
                }
            }
        }
    }

    public static function check(bool $catalog): void {
        $items = ['google'=>[],'facebook'=>[]];
        foreach (self::offers($catalog) as $p) {
            if (!$p || !$p->is_type(['variation','simple']) || $p->get_status() !== 'publish' || !$p->is_purchasable()) {
                continue;
            }
            if ($p->is_type('variation') && get_post_status($p->get_parent_id()) !== 'publish') {
                continue;
            }
            $id = $p->get_id();
            if ($p->is_in_stock() || $p->backorders_allowed()) {
                $items['google'][$id] = $p->get_parent_id();
            }
            if ($p->is_in_stock() && !$p->is_on_backorder(1)) {
                $items['facebook'][$id] = $p->get_parent_id();
            }
        }
        $dir = wp_get_upload_dir()['basedir'].'/xml-feeds/';
        $files = apply_filters('afw_feed_files',['google'=>$dir.'google.xml','facebook'=>$dir.'facebook.xml']);
        $summary = [];
        foreach ($items as $name=>$offers) {
            $summary[$name] = ($catalog ? 'Katalógus' : 'Rendelések').' · '.self::scan($files[$name] ?? '',$offers);
        }
        update_option('afw_check',$summary,false);
    }

    private static function scan(string $file,array $offers): string {
        $error = 'A helyi XML nem érhető el vagy az XMLReader hiányzik.';
        if (!class_exists('\XMLReader') || !path_is_absolute($file) || str_contains($file,'://')
            || !is_file($file) || !is_readable($file) || strtolower(pathinfo($file,PATHINFO_EXTENSION)) !== 'xml') {
            return $error;
        }
        $reader = new \XMLReader();
        if (!@$reader->open($file,null,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) {
            return $error;
        }
        $missing = $offers;
        $groups = [];
        $count = 0;
        $complete = false;
        $inside = false;
        while ($reader->read()) {
            if ($reader->nodeType === \XMLReader::DOC_TYPE) {
                $complete = false;
                break;
            }
            if ($reader->nodeType === \XMLReader::ELEMENT && $reader->localName === 'item') {
                $inside = true;
                $id = $group = '';
            } elseif ($inside && $reader->nodeType === \XMLReader::ELEMENT && $reader->namespaceURI === 'http://base.google.com/ns/1.0') {
                if ($reader->localName === 'id') {
                    $id = trim($reader->readString());
                } elseif ($reader->localName === 'item_group_id') {
                    $group = trim($reader->readString());
                }
            } elseif ($inside && $reader->nodeType === \XMLReader::END_ELEMENT && $reader->localName === 'item') {
                $inside = false;
                if ($id !== '') {
                    ++$count;
                    unset($missing[$id]);
                    if (!empty($offers[$id]) && (string)$offers[$id] !== $group) {
                        $groups[$id] = true;
                    }
                }
            } elseif ($reader->nodeType === \XMLReader::END_ELEMENT && $reader->localName === 'rss') {
                $complete = true;
            }
        }
        $reader->close();
        return !$complete || !$count ? 'Hiányos XML.' :
            sprintf('%d ajánlat · %d ellenőrzött termék · %d hiányzó ID. %s · %d hibás csoportazonosító. %s',
                $count,count($offers),count($missing),implode(', ',array_slice(array_keys($missing),0,30)),
                count($groups),implode(', ',array_slice(array_keys($groups),0,30)));
    }
}
