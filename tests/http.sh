#!/usr/bin/env bash
# End-to-end smoke test against the isolated HTTP server, never a public domain.
set -euo pipefail
cd "$(dirname "$0")"
./stack.sh wp eval '
if (home_url() !== "http://localhost" || !WP_HTTP_BLOCK_EXTERNAL || AFW_GA_SECRET !== "test-only" || \AFW\settings()["mode"] !== "test") {
    throw new Exception("Test store required.");
}
add_filter("pre_wp_mail","__return_true");
$_COOKIE["cookieyes-consent"]="consent:yes,action:yes,analytics:yes,advertisement:yes";
$p = new WC_Product_Simple();
$p->set_name("HTTP test");
$p->set_regular_price("3900");
$p->save();
$o = wc_create_order();
$o->add_product($p,1);
$o->calculate_totals();
$o->save();
\AFW\Orders::capture($o);
$o->update_status("processing");
file_put_contents("/tmp/afw-url",$o->get_checkout_order_received_url());
file_put_contents("/tmp/afw-product",$p->get_id());
file_put_contents("/tmp/afw-key",$o->get_order_key());
update_option("afw_settings",["capi"=>true,"capi_funnel"=>true]+\AFW\settings());'
./stack.sh dc exec -T wp sh -se <<'SH'
cd /tmp
cookie='cookieyes-consent=consent:yes,action:yes,analytics:yes,advertisement:yes'
api='http://localhost/?wc-ajax=afw_events'
curl -fsS -b "$cookie" -c jar "http://localhost/?add-to-cart=$(cat afw-product)" -o home
curl -fsS -X POST -H 'X-AFW-Request: 1' -H 'Origin: http://localhost' -b "$cookie" -b jar -c jar "$api" >cart
grep -q '"name":"add_to_cart"' cart
grep -q '"value":3900' cart
curl -fsS -X POST -H 'X-AFW-Request: 1' -b "$cookie" -b jar "$api" | grep -q '"events":\[\]'
echo 'ok Cart mutation delivered once'
php -r '
$cart=json_decode(file_get_contents("cart"),true);
$id=$cart["events"][0]["eventId"] ?? "";
if (!preg_match("/^[a-f0-9-]{36}$/D",$id)) exit(2);
file_put_contents("cart-id",$id);
if (!preg_match("/window\\.afwConfig=(.+?);\\s*$/m",file_get_contents("home"),$m)) exit(3);
$config=json_decode($m[1],true,512,JSON_THROW_ON_ERROR);
file_put_contents("batch",json_encode([["name"=>"PageView","id"=>"1f2c127a-4939-4478-a90a-31b7bffa8501","proof"=>$config["funnel"]["page"]]]));
'
relay='http://localhost/?wc-ajax=afw_meta'
code=$(curl -sS -X POST -H 'X-AFW-Request: 1' -H 'Origin: https://unrelated.invalid' -b "$cookie" -b jar -d 'mode=test' --data-urlencode 'batch@batch' "$relay" -o /dev/null -w '%{http_code}')
test "$code" = 403
code=$(curl -sS -X POST -H 'X-AFW-Request: 1' -H 'Origin: http://localhost' -b jar -d 'mode=test' --data-urlencode 'batch@batch' "$relay" -o /dev/null -w '%{http_code}')
test "$code" = 403
echo 'ok Meta relay rejects unrelated origin and missing consent'
for n in 1 2 3; do
    curl -fsS -X POST -H 'X-AFW-Request: 1' -H 'Origin: http://localhost' -b "$cookie" -b jar -d 'mode=test' --data-urlencode 'batch@batch' "$relay" -o "batch-result-$n" &
done
wait
for n in 1 2 3; do grep -q '^\[\]$' "batch-result-$n"; done
curl -fsS -X POST -H 'X-AFW-Request: 1' -b "$cookie" -b jar -d 'cart=1&mode=test' "$api" | grep -q '"value":3900'
echo 'ok Fresh checkout snapshot'
code=$(curl -sS -X POST -H 'X-AFW-Request: 1' -b "$cookie" -d 'mode=live' --data-urlencode 'key@afw-key' "$api" -o /dev/null -w '%{http_code}')
test "$code" = 403
echo 'ok Cached mode mismatch rejected'
curl -fsSL "$(cat afw-url)" -o thankyou
grep -q '"page":"receipt"' thankyou
code=$(curl -sS -X POST -H 'X-AFW-Request: 1' -H 'Origin: https://unrelated.invalid' -b "$cookie" --data-urlencode 'key@afw-key' "$api" -o /dev/null -w '%{http_code}')
test "$code" = 403
echo 'ok Denied unrelated origin'
for n in 1 2 3 4; do
    curl -fsS -X POST -H 'X-AFW-Request: 1' -H 'Origin: http://localhost' -b "$cookie" --data-urlencode 'key@afw-key' "$api" >"afw-result-$n" &
done
wait
php -r '
$hits = 0;
foreach (range(1,4) as $i) {
    $data = json_decode(file_get_contents("afw-result-$i"), true, 512, JSON_THROW_ON_ERROR);
    $p = $data["purchase"];
    if ($p && (empty($p["ga"]) || empty($p["ads"]) || empty($p["meta"]) || $p["data"]["value"] != 3900)) exit(2);
    if ($p) ++$hits;
}
if ($hits !== 1) exit(3);
echo "ok One complete purchase from four concurrent HTTP requests\n";
'
SH

./stack.sh wp eval '
global $wpdb;
$table=\AFW\MetaQueue::table();
$id=file_get_contents("/tmp/cart-id");
$names=$wpdb->get_col($wpdb->prepare("SELECT name FROM $table WHERE event_id IN (%s,%s) AND state=%s ORDER BY name",$id,"1f2c127a-4939-4478-a90a-31b7bffa8501","test"));
if ($names!==["AddToCart","PageView"]) throw new Exception("Meta event pairing failed");
echo "ok Cart hook and three parallel page relays stored once each\n";'
./stack.sh dc exec -T wp sh -ec 'cd /tmp; sid=$(grep afw_meta_sid jar | cut -f7); curl -fsS -X POST -H "X-AFW-Request: 1" -H "Origin: http://localhost" -d "revoke=$sid" "http://localhost/?wc-ajax=afw_meta" -o /dev/null'
./stack.sh wp eval '
global $wpdb;
$table=\AFW\MetaQueue::table();
if ($wpdb->get_var("SELECT COUNT(*) FROM $table")) throw new Exception("Pending Meta events after withdrawal");
echo "ok Meta consent withdrawal without marketing permission\n";
update_option("afw_settings",["capi"=>false,"capi_funnel"=>false]+\AFW\settings());'
