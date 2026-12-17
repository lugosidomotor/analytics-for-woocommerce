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
            if (conflict() && settings()['mode'] === 'live' && current_user_can('manage_options')) {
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
            'merchant'=>['Merchant Center azonosító','Csak több Merchant Center-fiók esetén','/^[0-9]{3,20}$/D'],
            'feed_country'=>['Feed országa','Alapból a bolt országa, például HU','/^[A-Z]{2}$/D'],
            'feed_language'=>['Feed nyelve','Alapból a webhely nyelve, például HU','/^[A-Z]{2}$/D'],
            'feed_label'=>['Merchant Center feedcímke (GA4-hez)','Alapból a feed országa','/^[A-Z0-9_-]{1,20}$/D'],
        ];
    }

    private static function switches(): array {
        return [
            'mp'=>'GA4 vásárlások és visszatérítések küldése a szerverről (AFW_GA_SECRET)',
            'capi'=>'Meta Conversions API a böngészős vásárlás mellett (AFW_META_TOKEN)',
            'capi_funnel'=>'A vásárlás előtti öt Meta-eseményt is küldje el szerverről (CAPI és marketingengedély szükséges)',
            'enhanced'=>'Google Ads Enhanced Conversions a normalizált e-mail SHA-256 lenyomatával',
            'enhanced_details'=>'Google Ads kiegészítő adatok az e-mail mellett (név és telefon SHA-256 lenyomata, irányítószám és ország eredeti formában)',
            'hold'=>'A fizetésre váró „on-hold” rendeléseket is tekintse vásárlásnak',
            'matching'=>'Meta CAPI bővített egyeztetés a telefon, név, település, irányítószám, ország és ügyfélazonosító SHA-256 lenyomatával',
            'purge'=>'A bővítmény törlésekor a beállítások, mérési napló és rendelési mérési adatok végleges törlése',
            'profit'=>'A termékek árrésének küldése gross_profit néven a GA4 szerveres vásárlással',
        ];
    }

    private static function values(): array {
        return ['ga_value'=>'GA4 kiegészítő bruttó riportmező','ads_value'=>'Google Ads közvetlen vásárlás értéke','meta_value'=>'Meta vásárlás értéke'];
    }

    // Only these settings reach the cached HTML through window.afwConfig.
    private const FRONTEND = ['mode','ga','pixel','ads','label','enhanced','capi','capi_funnel','merchant','feed_country','feed_language'];

    public static function save(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Nincs jogosultság.', '',403);
        }
        check_admin_referer('afw_update');
        global $wpdb;
        $redirect = admin_url('admin.php?page='.self::PAGE.'&saved=1');
        if (!empty($_POST['retry'])) {
            $wpdb->query($wpdb->prepare("UPDATE ".Queue::table()." SET state='pending',attempts=0,due=%d WHERE id=%d AND state='failed' AND mode=%s",time(),absint($_POST['retry']),settings()['mode']));
            Queue::wake();
        } elseif (isset($_POST['check_feed'])) {
            self::check_feed($_POST['check_feed'] === 'catalog');
        } elseif (isset($_POST['validate_ga'])) {
            update_option('afw_validation',self::validate_ga(),false);
        } elseif (isset($_POST['wake'])) {
            Queue::wake();
        } else {
            $mode = sanitize_key($_POST['mode'] ?? '');
            if (!in_array($mode,['off','test','live'],true)) {
                wp_die('Érvénytelen üzemmód.');
            }
            $new = ['mode'=>$mode];
            foreach (self::fields() as $key=>[$label,,$pattern]) {
                $v = trim(sanitize_text_field(wp_unslash($_POST[$key] ?? '')));
                if (in_array($key,['feed_country','feed_language','feed_label'],true)) {
                    $v = strtoupper($v);
                }
                if ($v !== '' && !preg_match($pattern,$v)) {
                    wp_die(esc_html('Hibás mező – '.$label));
                }
                $new[$key] = $v;
            }
            foreach (self::switches() as $key=>$label) {
                $new[$key] = !empty($_POST[$key]);
            }
            foreach (self::values() as $key=>$label) {
                $basis = sanitize_key($_POST[$key] ?? 'net');
                if (!isset(value_bases()[$basis])) {
                    wp_die(esc_html('Hibás mező – '.$label));
                }
                $new[$key] = $basis;
            }
            if ($new['enhanced_details'] && !$new['enhanced']) {
                wp_die('A kiegészítő Ads-adatokhoz engedélyezd a Google Ads Enhanced Conversions funkciót is.');
            }
            if ($new['capi_funnel'] && (!$new['capi'] || !$new['pixel'])) {
                wp_die('A további Meta-eseményekhez Pixel azonosító és bekapcsolt Meta Conversions API szükséges.');
            }
            if ($mode === 'live') {
                if ($new['enhanced_details'] && !$new['enhanced']) {
                wp_die('A kiegészítő Ads-adatokhoz engedélyezd a Google Ads Enhanced Conversions funkciót is.');
            }
            if ($new['capi_funnel'] && !function_exists('sodium_crypto_secretbox')) {
                    wp_die('A Meta-események átmeneti tárolásához a PHP Sodium bővítmény szükséges.');
                }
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
            $old = settings();
            if (update_option('afw_settings',$new,false)) {
                delete_option('afw_validation');
                $redirect = add_query_arg('cache',self::apply_frontend($old,settings()),$redirect);
            }
        }
        wp_safe_redirect($redirect);
        exit;
    }

    // Purging every page refills the caches from the origin, so only purge when cached HTML changes.
    public static function apply_frontend(array $old,array $new): string {
        foreach (self::FRONTEND as $key) {
            if (($old[$key] ?? null) !== ($new[$key] ?? null)) {
                return implode(',',purge_page_cache()) ?: 'manual';
            }
        }
        return 'unchanged';
    }

    private static function cache_notice(string $done): string {
        if ($done === 'unchanged') {
            return 'A módosítás nem érinti a gyorsítótárazott oldalakat.';
        }
        $steps = array_flip(explode(',',$done));
        $parts = array_intersect_key(['rocket'=>'WP Rocket','cdn'=>'CDN-ürítés kérése (Cloudflare-bővítmény vagy saját afw_purge_page_cache művelet)'],$steps);
        $idle = isset($steps['cloudflare-idle'])
            ? ' A Cloudflare-bővítmény nem ürít, mert az APO és a bővítmény saját gyorsítótára ki van kapcsolva, vagy nincs API-kulcs. Ha a HTML a CDN-en is tárolódik, ürítsd kézzel.'
            : '';
        if (!$parts) {
            return ($idle ?: 'Nem található automatikus gyorsítótár-ürítés.').' A régi oldalak a korábbi beállítást hordozzák, ezért ürítsd a lap- és CDN-gyorsítótárat.';
        }
        $text = 'Gyorsítótár-ürítés elindítva · '.implode(', ',$parts).'.'.$idle;
        return isset($parts['cdn']) || $idle ? $text : $text.' A CDN-gyorsítótárat ürítsd kézzel, ha a HTML-t ott is tárolod.';
    }

    public static function check_feed(bool $catalog = false): array {
        return Feeds::check($catalog);
    }

    private static function validate_ga(): string {
        if (!active() || settings()['mode'] !== 'live' || !destination('ga') || !secret('ga')) {
            return 'Az ellenőrzéshez aktív éles mód, GA4 azonosító és kulcs szükséges.';
        }
        $url = 'https://www.google-analytics.com/debug/mp/collect?measurement_id='.rawurlencode(destination('ga')).'&api_secret='.rawurlencode(secret('ga'));
        $response = wp_safe_remote_post($url,[
            'timeout'=>8,'redirection'=>0,'headers'=>['Content-Type'=>'application/json'],
            'body'=>wp_json_encode(['client_id'=>'100.100','validation_behavior'=>'ENFORCE_RECOMMENDATIONS',
                'events'=>[['name'=>'purchase','params'=>['transaction_id'=>'afw-validation','currency'=>'HUF','value'=>1,
                    'items'=>[['item_id'=>'test','price'=>1,'quantity'=>1]]]]]]),
        ]);
        $messages = json_decode(wp_remote_retrieve_body($response),true)['validationMessages'] ?? null;
        if (wp_remote_retrieve_response_code($response) !== 200 || !is_array($messages)) {
            return 'Nem érkezett érvényes ellenőrzési válasz.';
        }
        return $messages ? 'Jelzett formai hibák száma · '.count($messages) : 'A minta formátuma megfelelő. A kulcs érvényességét ez a próba nem igazolja.';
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
            $states = Queue::states(array_map(static fn($o)=>$o->get_id(),$orders));
            foreach ($orders as $order) {
                $id = $order->get_id();
                $context = $order->get_meta('_afw_context');
                if (($context['mode'] ?? '') !== settings()['mode']) {
                    continue;
                }
                $data = Events::order($order);
                $line = [
                    $id,$order->get_date_created()?->date('Y-m-d H:i:s') ?? '',$order->get_status(),$order->get_currency(),
                    $data['value'],$data['shipping'],$data['tax'],$order->get_total_refunded(),
                    settings()['profit'] ? Events::margin($order) : '',
                    $states[$id]['ga_purchase'] ?? $states[$id]['ga_browser'] ?? '',
                    $states[$id]['meta_purchase'] ?? '',$states[$id]['meta_browser'] ?? '',$states[$id]['ads_browser'] ?? '',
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
        $issues = isset($_GET['issues']);
        $filter = $issues ? " AND state IN ('failed','review')" : '';
        $page = max(1,absint($_GET['afw_page'] ?? 1));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE mode=%s $filter ORDER BY id DESC LIMIT 41 OFFSET %d",$s['mode'],40*($page-1)));
        $more = count($rows)>40;
        $rows = array_slice($rows,0,40);
        $overdue = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE mode=%s AND state IN ('pending','working') AND due<%d",$s['mode'],time()-600));
        if ($overdue) {
            // A lost worker (fatal error, timeout, deleted action) must not wait for the next order.
            Queue::wake();
        }
        $last = (int)get_option('afw_last_run',0);
        $log = admin_url('admin.php?page='.self::PAGE);
        $counts = $wpdb->get_results($wpdb->prepare("SELECT state,COUNT(*) n FROM $table WHERE created>=%d AND mode=%s GROUP BY state",time()-30*DAY_IN_SECONDS,$s['mode']),OBJECT_K);
        $url = admin_url('admin-post.php');
        wp_enqueue_style('afw-admin',plugins_url('assets/admin.css',FILE),[],VERSION);
        ?>
        <div class="wrap afw">
        <h1>Google és Meta</h1>
        <p>Az elmúlt 30 nap eseményei · <?php echo esc_html(conflict() && $s['mode']==='live' ? 'PixelYourSite miatt szünetel' : ['live'=>'Éles','test'=>'Teszt','off'=>'Kikapcsolva'][$s['mode']]); ?></p>
        <?php if (isset($_GET['saved'])) : ?><div class="notice notice-success is-dismissible"><p>A művelet sikerült.<?php if (isset($_GET['cache'])) { echo ' '.esc_html(self::cache_notice(sanitize_text_field(wp_unslash($_GET['cache'])))); } ?></p></div><?php endif; ?>
        <div class="afw-stats">
        <?php foreach (['rendered'=>'Böngészőnek átadva','test'=>'Szerverteszt','pending'=>'Várakozik','sent'=>'Sikeres HTTP-válasz','failed'=>'Hibás','review'=>'Egyeztetendő'] as $state=>$name) : ?>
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
        <p>Az Ads vásárlási címkéjét hagyd üresen, ha csak GA4-importot használsz. Ugyanarra a vásárlásra egy elsődleges licitcélt válassz. A közvetlen Ads-vásárlás kosáradatokkal (tételek, kedvezmény, feed országa és nyelve) és új vásárló jelzéssel megy. A Merchant Center-azonosító csak akkor kell, ha ugyanaz a termék több Merchant Center-fiókban is szerepel.</p>
        <h2>Rendelések</h2>
        <?php foreach (self::switches() as $key=>$label) : ?>
        <label><input type="checkbox" name="<?php echo esc_attr($key); ?>" value="1" <?php checked($s[$key]); ?>> <?php echo esc_html($label); ?></label>
        <?php endforeach; ?>
        <?php foreach (self::values() as $key=>$label) : ?>
        <label><?php echo esc_html($label); ?> <select name="<?php echo esc_attr($key); ?>">
        <?php foreach (value_bases() as $basis=>$title) :
            if ($key === 'ga_value' && $basis === 'net') {
                $title = 'Nincs (csak a szabványos nettó érték)';
            }
        ?>
        <option value="<?php echo esc_attr($basis); ?>" <?php selected($s[$key],$basis); ?>><?php echo esc_html($title); ?></option>
        <?php endforeach; ?></select></label>
        <?php endforeach; ?>
        <p>A GA4 és a belőle importált Ads-konverzió értéke mindig a kedvezménnyel csökkentett nettó termékérték. A választható bruttó mező külön mutató a vásárlásoknál és a jóváírásoknál. A közvetlen Ads-konverzió és a Meta értéke külön állítható. A választás a rendeléskor rögzül.</p>
        <p><?php echo esc_html('GA4 kulcs '.(secret('ga')?'beállítva':'hiányzik').' · Meta token '.(secret('meta')?'beállítva':'hiányzik')); ?></p>
        <button class="button button-primary">Beállítások mentése</button>
        </section></form>
        <form method="post" action="<?php echo esc_url($url); ?>">
        <input type="hidden" name="action" value="afw_update">
        <?php wp_nonce_field('afw_update','_wpnonce',false); ?>
        <section><h2>Küldési sor</h2>
        <?php if ($s['capi_funnel']) : ?>
        <p>Vásárlás előtti Meta-események az elmúlt órában · <?php echo esc_html(MetaQueue::summary()); ?></p>
        <?php endif; ?>
        <p>Legutóbbi feldolgozás · <?php echo esc_html($last ? wp_date('Y-m-d H:i',$last) : 'még nem futott'); ?>. Üres sor esetén nincs ütemezett küldés.</p>
        <?php if ($overdue) : ?><p><strong><?php echo (int)$overdue; ?> esemény legalább 10 perce késik. Ellenőrizd a WP-Cront és az afw_drain feladatot.</strong></p><?php endif; ?>
        <button class="button" name="wake" value="1">Függő küldések ütemezése</button>
        <?php if ($s['mode']==='live' && active() && $s['ga'] && secret('ga')) : ?>
        <button class="button" name="validate_ga" value="1">Minta ellenőrzése a Google validációs végpontján</button>
        <p><?php echo esc_html(get_option('afw_validation','')); ?></p>
        <?php endif; ?></section>
        <section><h2>Termékazonosítók</h2>
        <p>A legutóbbi 100 mért rendelés vagy a teljes exportálható katalógus összevetése a helyi Google és Facebook XML-fájlokkal. A szabályok az XML Feeds exportját követik: készlet és utánrendelés a feed beállítása szerint, pozitív ár, kép, nem rejtett és nem jelszavas termék. A feed elkészülte után módosult tételek külön szerepelnek.</p>
        <?php foreach ((array)get_option('afw_check',[]) as $name=>$summary) : ?>
        <p><?php echo esc_html(ucfirst($name).' · '.$summary); ?></p>
        <?php endforeach; ?>
        <button name="check_feed" value="1" class="button">Utolsó 100 mért rendelés</button>
        <button name="check_feed" value="catalog" class="button">Teljes megvásárolható katalógus és csoportazonosítók</button></section>
        <section><h2>Küldési napló</h2>
        <a class="button" href="<?php echo esc_url($log); ?>">Összes esemény</a>
        <a class="button" href="<?php echo esc_url($log.'&issues=1'); ?>">Hibás és egyeztetendő</a>
        <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=afw_report'),'afw_report')); ?>">30 nap rendelései és mérési állapotai (CSV)</a>
        <p>A böngészőnek átadott adat és a sikeres HTTP-válasz még nem igazolja a hirdetési fiókban megjelent konverziót.</p>
        <table class="widefat striped"><thead><tr><th>Rendelés</th><th>Időpont</th><th>Csatorna</th><th>Esemény</th><th>Állapot</th><th>Kísérlet</th><th>Eredmény</th></tr></thead><tbody>
        <?php foreach ($rows as $row) : ?>
        <tr><td>#<?php echo (int)$row->order_id; ?></td><td><?php echo esc_html(wp_date('m.d. H:i',$row->created)); ?></td>
        <td><?php echo esc_html($row->channel); ?></td><td><?php echo esc_html($row->kind); ?></td><td><?php echo esc_html($row->state); ?></td>
        <td><?php echo (int)$row->attempts; ?></td><td><?php echo esc_html($row->result); ?>
        <?php if ($row->state === 'failed') : ?><button class="button button-small" name="retry" value="<?php echo (int)$row->id; ?>">Újrapróbálás</button><?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
        <?php $base = $log.($issues ? '&issues=1' : '').'&afw_page='; ?>
        <?php if ($page>1) : ?><a href="<?php echo esc_url($base.($page-1)); ?>">Előző</a><?php endif; ?>
        <?php if ($more) : ?><a href="<?php echo esc_url($base.($page+1)); ?>">Következő</a><?php endif; ?>
        </section></form></div>
        <?php
    }
}
