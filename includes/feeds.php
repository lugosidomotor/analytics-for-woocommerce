<?php
namespace AFW;

defined('ABSPATH') || exit;

final class Feeds {
    // Mirrors the export rules of XML Feeds for WooCommerce, including its stock settings.
    // Other exporters can adjust them with the afw_feed_rules filter.
    public static function rules(): array {
        $xfw = (array) get_option('xfw_settings',[]);
        $rules = (array) apply_filters('afw_feed_rules',[
            'backorder'=>array_key_exists('include_backorder',$xfw) ? !empty($xfw['include_backorder']) : true,
            'outofstock'=>!empty($xfw['include_outofstock']),
            'image'=>true,
        ]);
        return ['backorder'=>!empty($rules['backorder']),'outofstock'=>!empty($rules['outofstock']),'image'=>!empty($rules['image'])];
    }

    // Exportable simple products and variations as id => [parent, modified], read with a single
    // query instead of loading thousands of product objects on a live store.
    public static function offers(?array $only = null): array {
        global $wpdb;
        $filter = '';
        if ($only !== null) {
            $only = array_values(array_unique(array_filter(array_map('absint',$only))));
            if (!$only) {
                return [];
            }
            $filter = ' AND o.ID IN ('.implode(',',$only).')';
        }
        $term = static fn(string $object,string $taxonomy,string $condition) => "EXISTS (SELECT 1 FROM {$wpdb->term_relationships} tr
            JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id=tr.term_taxonomy_id JOIN {$wpdb->terms} t ON t.term_id=tt.term_id
            WHERE tr.object_id=$object AND tt.taxonomy='$taxonomy' AND $condition)";
        // Catalog visibility "hidden" means both exclusion terms. A product without a type term is simple.
        $hidden = static fn(string $object) => $term($object,'product_visibility',"t.slug='exclude-from-catalog'").' AND '.
            $term($object,'product_visibility',"t.slug='exclude-from-search'");
        // get_post_meta() returns the first row by meta_id; imported stores can carry duplicates.
        $meta = static fn(string $object,string $key) => "(SELECT meta_value FROM {$wpdb->postmeta}
            WHERE post_id=$object AND meta_key='$key' ORDER BY meta_id LIMIT 1)";
        $rows = $wpdb->get_results("SELECT o.ID id,o.post_type type,o.post_parent parent,o.post_modified_gmt own_modified,
                p.post_modified_gmt parent_modified,".$meta('o.ID','_stock_status').' stock,'.$meta('o.ID','_price').' price,'.
                $meta('o.ID','_thumbnail_id').' own_image,'.$meta('o.post_parent','_thumbnail_id')." parent_image
            FROM {$wpdb->posts} o
            LEFT JOIN {$wpdb->posts} p ON p.ID=o.post_parent AND o.post_type='product_variation'
            WHERE o.post_status='publish'$filter AND (
                (o.post_type='product' AND o.post_password='' AND NOT ".$term('o.ID','product_type',"t.slug<>'simple'").'
                    AND NOT ('.$hidden('o.ID').")) OR
                (o.post_type='product_variation' AND p.post_type='product' AND p.post_status='publish' AND p.post_password=''
                    AND ".$term('p.ID','product_type',"t.slug='variable'").' AND NOT ('.$hidden('p.ID').')))
            ORDER BY o.ID');
        $rules = self::rules();
        $stock = array_merge(['instock'],$rules['backorder'] ? ['onbackorder'] : [],$rules['outofstock'] ? ['outofstock'] : []);
        $offers = $images = [];
        foreach ($rows as $row) {
            // Like the exporter: in-stock and backorder offers need a positive active price.
            $status = $row->stock ?: 'instock';
            if (!in_array($status,$stock,true) || !is_numeric($row->price) || (float)$row->price <= 0) {
                continue;
            }
            $variation = $row->type === 'product_variation';
            // The exporter falls back to the parent image only when the variation has none.
            $image = (int)$row->own_image > 0 ? (int)$row->own_image : ($variation ? (int)$row->parent_image : 0);
            $offers[(int)$row->id] = [
                'parent'=>$variation ? (int)$row->parent : 0,
                'modified'=>max(self::gmt($row->own_modified),self::gmt($row->parent_modified)),
                'image'=>$image,
            ];
            $images[$image] = true;
        }
        if ($rules['image']) {
            $found = [];
            foreach (array_chunk(array_filter(array_keys($images)),1000) as $chunk) {
                // The exporter takes wp_get_attachment_image_url(), which answers for any image attachment,
                // trashed ones included, and for nothing else.
                $found += array_flip($wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type='attachment' AND post_mime_type LIKE 'image/%' AND ID IN (".implode(',',$chunk).')'));
            }
            $offers = array_filter($offers,static fn($offer)=>isset($found[$offer['image']]));
        }
        return array_map(static fn($offer)=>['parent'=>$offer['parent'],'modified'=>$offer['modified']],$offers);
    }

    private static function gmt(?string $date): int {
        return $date && $date !== '0000-00-00 00:00:00' ? (int)strtotime($date.' UTC') : 0;
    }

    private static function ordered(): array {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT order_id FROM '.Queue::table().' WHERE mode=%s ORDER BY order_id DESC LIMIT 100',settings()['mode']));
        $products = [];
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if ($order instanceof \WC_Order) {
                foreach ($order->get_items() as $line) {
                    $products[] = $line->get_variation_id() ?: $line->get_product_id();
                }
            }
        }
        return $products;
    }

    public static function check(bool $catalog): array {
        $offers = self::offers($catalog ? null : self::ordered());
        $dir = wp_get_upload_dir()['basedir'].'/xml-feeds/';
        $files = apply_filters('afw_feed_files',['google'=>$dir.'google.xml','facebook'=>$dir.'facebook.xml']);
        $results = $summary = [];
        foreach (['google','facebook'] as $name) {
            $results[$name] = self::scan($files[$name] ?? '',$offers);
            $summary[$name] = ($catalog ? 'Katalógus' : 'Rendelések').' · '.self::describe($results[$name],count($offers));
        }
        update_option('afw_check',$summary,false);
        return $results;
    }

    private static function describe(?array $result,int $checked): string {
        if ($result === null) {
            return 'A helyi XML nem érhető el vagy az XMLReader hiányzik.';
        }
        if (!$result['complete'] || !$result['count']) {
            return 'Hiányos XML.';
        }
        $text = sprintf('%d ajánlat · %d ellenőrzött termék · %d hiányzó ID. %s · %d hibás csoportazonosító. %s',
            $result['count'],$checked,count($result['missing']),implode(', ',array_slice($result['missing'],0,30)),
            count($result['groups']),implode(', ',array_slice($result['groups'],0,30)));
        if ($result['built']) {
            $text .= sprintf(' · %d tétel a feed készítése (%s) óta módosult, ezek nem számítanak hiányzónak. %s',
                count($result['changed']),wp_date('Y-m-d H:i',$result['built']),implode(', ',array_slice($result['changed'],0,30)));
        }
        return $text;
    }

    private static function scan(string $file,array $offers): ?array {
        if (!class_exists('\XMLReader') || !path_is_absolute($file) || str_contains($file,'://')
            || !is_file($file) || !is_readable($file) || strtolower(pathinfo($file,PATHINFO_EXTENSION)) !== 'xml') {
            return null;
        }
        $reader = new \XMLReader();
        if (!@$reader->open($file,null,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) {
            return null;
        }
        $seen = $groups = [];
        $count = $built = 0;
        $complete = $inside = false;
        while ($reader->read()) {
            if ($reader->nodeType === \XMLReader::DOC_TYPE) {
                $complete = false;
                break;
            }
            if ($reader->nodeType === \XMLReader::ELEMENT && $reader->localName === 'item') {
                $inside = true;
                $id = $group = '';
            } elseif (!$inside && $reader->nodeType === \XMLReader::ELEMENT && $reader->localName === 'lastBuildDate' && !$reader->namespaceURI) {
                $built = (int)strtotime(trim($reader->readString()));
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
                    $seen[$id] = true;
                    if (!empty($offers[$id]['parent']) && (string)$offers[$id]['parent'] !== $group) {
                        $groups[] = $id;
                    }
                }
            } elseif ($reader->nodeType === \XMLReader::END_ELEMENT && $reader->localName === 'rss') {
                $complete = true;
            }
        }
        $reader->close();
        $missing = $changed = [];
        foreach ($offers as $id=>$offer) {
            if (isset($seen[(string)$id])) {
                continue;
            }
            // A product changed after the daily export is not an exporter error yet.
            if ($built && $offer['modified'] > $built) {
                $changed[] = (string)$id;
            } else {
                $missing[] = (string)$id;
            }
        }
        return ['complete'=>$complete,'count'=>$count,'built'=>$built,'missing'=>$missing,'groups'=>$groups,'changed'=>$changed];
    }
}
