<?php
namespace AFW;

defined('ABSPATH') || exit;

final class Admin {
    private const PAGE = 'afw-analytics';

    public static function hooks(): void {
        add_action('admin_menu',static function () {
            add_submenu_page('woocommerce','Analytics for WooCommerce','Google és Meta','manage_options',self::PAGE,[self::class,'page']);
        });
        add_action('admin_post_afw_report',[self::class,'report']);
        add_action('admin_post_afw_update',[self::class,'save']);
        add_action('woocommerce_admin_order_data_after_order_details',[self::class,'order']);
        add_action('admin_notices',static function () {
            if (conflict() && current_user_can('manage_options')) {
                echo '<div class="notice notice-warning"><p>Analytics for WooCommerce szünetel, mert a PixelYourSite aktív. Az átállás előtt ellenőrizd a mérési beállításokat.</p></div>';
            }
        });
    }

    private static function fields(): array {
        return [
            'ga'=>['GA4 mérési azonosító','G-XXXXXXXXXX','/^G-[A-Z0-9]{4,24}$/D'],
            'pixel'=>['Meta Pixel azonosító','123456789012345','/^[0-9]{5,25}$/D'],
            'ads'=>['Google Ads azonosító','AW-123456789','/^AW-[0-9]{5,20}$/D'],
            'label'=>['Ads vásárlási címke','Opcionális','/^[a-zA-Z0-9_-]{1,100}$/D'],
        ];
    }

    private static function switches(): array {
        return [
            'mp'=>'GA4 vásárlások és visszatérítések küldése a szerverről (AFW_GA_SECRET)',
            'capi'=>'Meta Conversions API a böngészős vásárlás mellett (AFW_META_TOKEN)',
            'enhanced'=>'Google Ads Enhanced Conversions a normalizált e-mail SHA-256 lenyomatával',
            'hold'=>'A fizetésre váró „on-hold” rendeléseket is tekintse vásárlásnak',
            'profit'=>'A termékek árrésének küldése gross_profit néven a GA4 szerveres vásárlással',
        ];
    }

    public static function save(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Nincs jogosultság.', '',403);
        }
        check_admin_referer('afw_update');
        global $wpdb;
        if (!empty($_POST['retry'])) {
            $wpdb->query($wpdb->prepare("UPDATE ".Queue::table()." SET state='pending',attempts=0,due=%d WHERE id=%d AND state='failed' AND mode=%s",time(),absint($_POST['retry']),settings()['mode']));
        } elseif (isset($_POST['check_feed'])) {
            self::check_feed();
        } else {
            $mode = sanitize_key($_POST['mode'] ?? '');
            if (!in_array($mode,['off','test','live'],true)) {
                wp_die('Érvénytelen üzemmód.');
            }
            $new = ['mode'=>$mode];
            foreach (self::fields() as $key=>[$label,,$pattern]) {
                $v = trim(sanitize_text_field(wp_unslash($_POST[$key] ?? '')));
                if ($v !== '' && !preg_match($pattern,$v)) {
                    wp_die(esc_html('Hibás mező – '.$label));
                }
                $new[$key] = $v;
            }
            foreach (self::switches() as $key=>$label) {
                $new[$key] = !empty($_POST[$key]);
            }
            if ($mode === 'live') {
                if (!$new['ga'] && !$new['pixel'] && !$new['ads']) {
                    wp_die('Éles méréshez legalább egy célazonosító kell.');
                }
                if (($new['mp'] && (!$new['ga'] || !secret('ga'))) || ($new['capi'] && (!$new['pixel'] || !secret('meta')))) {
                    wp_die('Hiányzik a szerveres cél azonosítója vagy a wp-config.php kulcsa.');
                }
                if (($new['label'] && !$new['ads']) || ($new['enhanced'] && !$new['label']) || ($new['profit'] && !$new['mp'])) {
                    wp_die('Ellenőrizd az Ads címkét, illetve az árréshez a GA4 szerveres küldést.');
                }
            }
            update_option('afw_settings',$new,false);
        }
        wp_safe_redirect(admin_url('admin.php?page='.self::PAGE.'&saved=1'));
        exit;
    }

    // Only the two local export files of XML Feeds for WooCommerce are read.
    public static function check_feed(): void {
        global $wpdb;
        $ids = $wpdb->get_col('SELECT DISTINCT order_id FROM '.Queue::table().$wpdb->prepare(' WHERE mode=%s ORDER BY order_id DESC LIMIT 100',settings()['mode']));
        $items = [];
        foreach ($ids as $id) {
            $order = wc_get_order($id);
            if ($order instanceof \WC_Order) {
                foreach ($order->get_items() as $line) {
                    $items[(string) ($line->get_variation_id() ?: $line->get_product_id())] = true;
                }
            }
        }
        $summary = [];
        foreach (['google','facebook'] as $name) {
            $file = wp_get_upload_dir()['basedir'].'/xml-feeds/'.$name.'.xml';
            $summary[$name] = 'A helyi XML nem érhető el vagy az XMLReader hiányzik.';
            if (!class_exists('\XMLReader') || !is_readable($file)) {
                continue;
            }
            $reader = new \XMLReader();
            if (!@$reader->open($file,null,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) {
                continue;
            }
            $missing = $items;
            $count = 0;
            $complete = false;
            while ($reader->read()) {
                if ($reader->nodeType === \XMLReader::ELEMENT && $reader->localName === 'id' && $reader->namespaceURI === 'http://base.google.com/ns/1.0') {
                    unset($missing[trim($reader->readString())]);
                    ++$count;
                }
                if ($reader->nodeType === \XMLReader::END_ELEMENT && $reader->localName === 'rss') {
                    $complete = true;
                }
            }
            $reader->close();
            $summary[$name] = !$complete || !$count ? 'Hiányos XML.' :
                sprintf('%d ajánlat · %d ellenőrzött termék · %d hiányzó ID. %s',$count,count($items),count($missing),implode(', ',array_slice(array_keys($missing),0,30)));
        }
        update_option('afw_check',$summary,false);
    }

    public static function report(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Nincs jogosultság.', '',403);
        }
        check_admin_referer('afw_report');
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="afw-orders-'.gmdate('Y-m-d').'.csv"');
        $fp = fopen('php://output','wb');
        fwrite($fp,"\xEF\xBB\xBF");
        fputcsv($fp,['Rendelés','Dátum','Állapot','Pénznem','Termékérték','Szállítás','Adó','Visszatérítés összesen','Árrés visszatérítés előtt','GA4','Meta szerver','Meta Pixel','Ads','Termékazonosítók'],';','"','');
        $page = 1;
        do {
            $orders = wc_get_orders([
                'type'=>'shop_order','date_created'=>'>='.(time()-30*DAY_IN_SECONDS),
                'limit'=>50,'page'=>$page++,'orderby'=>'ID','order'=>'ASC',
            ]);
            foreach ($orders as $order) {
                $id = $order->get_id();
                $context = $order->get_meta('_afw_context');
                if (($context['mode'] ?? '') !== settings()['mode']) {
                    continue;
                }
                $data = Events::order($order);
                $line = [
                    $id,$order->get_date_created()->date('Y-m-d H:i:s'),$order->get_status(),$order->get_currency(),
                    $data['value'],$data['shipping'],$data['tax'],$order->get_total_refunded(),
                    settings()['profit'] ? Events::margin($order) : '',
                    Queue::exists($id,'ga','purchase') ?: Queue::exists($id,'ga','browser'),
                    Queue::exists($id,'meta','purchase'),Queue::exists($id,'meta','browser'),Queue::exists($id,'ads','browser'),
                    implode(', ',array_column($data['items'],'item_id')),
                ];
                foreach ($line as &$field) {
                    if (is_string($field) && preg_match('/^\s*[=+@-]/',$field)) {
                        $field = "'".$field;
                    }
                }
                unset($field);
                fputcsv($fp,$line,';','"','');
            }
        } while (count($orders) === 50);
        fclose($fp);
        exit;
    }

    public static function order($order): void {
        $ctx = $order->get_meta('_afw_context');
        if (!$ctx || !current_user_can('manage_woocommerce')) {
            return;
        }
        echo '<p class="form-field form-field-wide"><strong>Google és Meta</strong><br>';
        if (!empty($ctx['first']['utm_source'])) {
            echo esc_html('Első forrás · '.$ctx['first']['utm_source']).'<br>';
        }
        if (settings()['profit'] && ($margin = Events::margin($order)) !== null) {
            echo esc_html('Termékárrés visszatérítés előtt · '.$margin.' '.$order->get_currency()).'<br>';
        }
        if ($order->get_user_id() && !empty($ctx['consent']['analytics'])) {
            echo esc_html('Regisztrált vásárló rendelései · '.wc_get_customer_order_count($order->get_user_id())).'<br>';
        }
        foreach (['utm_source','utm_medium','utm_campaign'] as $key) {
            if (isset($ctx['campaign'][$key])) {
                echo esc_html($key.' · '.$ctx['campaign'][$key]).'<br>';
            }
        }
        foreach (['ga','meta','ads'] as $channel) {
            $state = Queue::exists($order->get_id(),$channel,'purchase') ?: Queue::exists($order->get_id(),$channel,'browser');
            if ($state) {
                echo esc_html($channel.' · '.$state).'<br>';
            }
        }
        echo '</p>';
    }

    public static function page(): void {
        global $wpdb;
        $s = settings();
        $table = Queue::table();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE mode=%s ORDER BY id DESC LIMIT 40",$s['mode']));
        $counts = $wpdb->get_results($wpdb->prepare("SELECT state,COUNT(*) n FROM $table WHERE created>=%d AND mode=%s GROUP BY state",time()-30*DAY_IN_SECONDS,$s['mode']),OBJECT_K);
        $url = admin_url('admin-post.php');
        wp_enqueue_style('afw-admin',plugins_url('assets/admin.css',FILE),[],VERSION);
        ?>
        <div class="wrap afw">
        <h1>Google és Meta</h1>
        <p>Az elmúlt 30 nap eseményei · <?php echo esc_html(conflict() ? 'PixelYourSite miatt szünetel' : ['live'=>'Éles','test'=>'Teszt','off'=>'Kikapcsolva'][$s['mode']]); ?></p>
        <?php if (isset($_GET['saved'])) : ?><div class="notice notice-success is-dismissible"><p>A művelet sikerült. Beállításmódosítás után ürítsd a weboldal gyorsítótárát.</p></div><?php endif; ?>
        <div class="afw-stats">
        <?php foreach (['rendered'=>'Böngészőnek átadva','test'=>'Szerverteszt','pending'=>'Várakozik','sent'=>'API elfogadta','failed'=>'Hibás'] as $state=>$name) : ?>
        <div><strong><?php echo (int)($counts[$state]->n ?? 0); ?></strong><?php echo esc_html($name); ?></div>
        <?php endforeach; ?>
        </div>
        <form method="post" action="<?php echo esc_url($url); ?>">
        <input type="hidden" name="action" value="afw_update">
        <?php wp_nonce_field('afw_update'); ?>
        <section><h2>Mérési célok</h2>
        <p>Tesztmódban nincs külső adatküldés. Az analitikai és hirdetési hozzájárulást a CookieYes kezeli.</p>
        <label>Üzemmód <select name="mode">
        <?php foreach (['test'=>'Teszt','off'=>'Kikapcsolva','live'=>'Éles'] as $key=>$title) : ?>
        <option value="<?php echo esc_attr($key); ?>" <?php selected($s['mode'],$key); ?>><?php echo esc_html($title); ?></option>
        <?php endforeach; ?></select></label>
        <?php foreach (self::fields() as $key=>[$label,$sample]) : ?>
        <label><?php echo esc_html($label); ?><input name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($s[$key]); ?>" placeholder="<?php echo esc_attr($sample); ?>"></label>
        <?php endforeach; ?>
        <p>Az Ads vásárlási címkéjét hagyd üresen, ha csak GA4-importot használsz. Ugyanarra a vásárlásra egy elsődleges licitcélt válassz.</p>
        <h2>Rendelések</h2>
        <?php foreach (self::switches() as $key=>$label) : ?>
        <label><input type="checkbox" name="<?php echo esc_attr($key); ?>" value="1" <?php checked($s[$key]); ?>> <?php echo esc_html($label); ?></label>
        <?php endforeach; ?>
        <p><?php echo esc_html('GA4 kulcs '.(secret('ga')?'beállítva':'hiányzik').' · Meta token '.(secret('meta')?'beállítva':'hiányzik')); ?></p>
        <button class="button button-primary">Beállítások mentése</button>
        </section></form>
        <form method="post" action="<?php echo esc_url($url); ?>">
        <input type="hidden" name="action" value="afw_update">
        <?php wp_nonce_field('afw_update','_wpnonce',false); ?>
        <section><h2>Termékazonosítók</h2>
        <p>A legutóbbi 100 mért rendelés összevetése a helyi Google és Facebook XML-fájlokkal.</p>
        <?php foreach ((array)get_option('afw_check',[]) as $name=>$summary) : ?>
        <p><?php echo esc_html(ucfirst($name).' · '.$summary); ?></p>
        <?php endforeach; ?>
        <button name="check_feed" value="1" class="button">Feedek ellenőrzése</button></section>
        <section><h2>Utolsó 40 esemény</h2>
        <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=afw_report'),'afw_report')); ?>">30 nap rendelései és mérési állapotai (CSV)</a>
        <p>A böngészőnek átadott adat és a sikeres HTTP-válasz még nem igazolja a hirdetési fiókban megjelent konverziót.</p>
        <table class="widefat striped"><thead><tr><th>Rendelés</th><th>Időpont</th><th>Csatorna</th><th>Esemény</th><th>Állapot</th><th>Kísérlet</th><th>Eredmény</th></tr></thead><tbody>
        <?php foreach ($rows as $row) : ?>
        <tr><td>#<?php echo (int)$row->order_id; ?></td><td><?php echo esc_html(wp_date('m.d. H:i',$row->created)); ?></td>
        <td><?php echo esc_html($row->channel); ?></td><td><?php echo esc_html($row->kind); ?></td><td><?php echo esc_html($row->state); ?></td>
        <td><?php echo (int)$row->attempts; ?></td><td><?php echo esc_html($row->result); ?>
        <?php if ($row->state === 'failed') : ?><button class="button button-small" name="retry" value="<?php echo (int)$row->id; ?>">Újrapróbálás</button><?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></section></form></div>
        <?php
    }
}
