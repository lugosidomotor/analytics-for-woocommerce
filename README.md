# Analytics for WooCommerce

Önálló WordPress-bővítmény GA4, Google Ads és Meta méréshez. Magyar adminfelület, CookieYes-integráció, WooCommerce HPOS és hagyományos rendeléstárolás. **Az első indítás tesztmódban történik.** A csomag sem üzletspecifikus azonosítót, sem hozzáférési kulcsot nem tartalmaz.

## Beállítás és átállás

1. Telepítsd az [1.0.0 kiadáshoz](https://github.com/lugosidomotor/analytics-for-woocommerce/releases/tag/v1.0.0) csatolt ZIP-et a WordPress Bővítmények → Új bővítmény hozzáadása → Bővítmény feltöltése menüben. WooCommerce 8.5+, WordPress 6.5+, PHP 8.1+ szükséges.
2. A **WooCommerce → Google és Meta** oldalon add meg a meglévő GA4 mérési azonosítót és a Meta Pixel numerikus azonosítóját. Opcionálisan add meg a Google Ads AW-azonosítót és a vásárlási konverzió címkéjét. Ha Adsben már a GA4-import az elsődleges vásárlási cél, a közvetlen címkét hagyd üresen vagy csak másodlagos célként használd.
3. A beállításokat először a webshop tesztpéldányán próbáld ki. Amíg a PixelYourSite aktív, az új bővítmény saját mérése és a várakozó küldések szünetelnek. Az önálló teszthez kapcsold ki ott a PixelYourSite-ot és az esetleges korábbi kiegészítőjét. Ellenőrizd a sablonban, GTM-ben és más bővítményekben található címkéket is. A Barion külön integráció.
4. Állítsd be a CookieYes kategóriáit. Hozzájárulás nélkül nincs külső címkebetöltés. A nyilvános lapok gyorsítótárazhatók. A kosár, pénztár, köszönőoldal és a wc-ajax kérések maradjanak a megosztott gyorsítótáron kívül. A címkék átállításakor ürítsd a WordPress és CDN gyorsítótárát.
5. Ellenőrizd az alábbi próbákat. Valós külső beküldést elkülönített GA4-tulajdonnal és tesztpixellel tudsz próbálni az Éles üzemmódban. A tesztmódban felvett rendeléseket élesre váltáskor nem küldi újra a rendszer.
6. Az éles átálláskor egyszerre egy integráció kezelje a vásárlási eseményt. Visszaállításkor először kapcsold ki ezt a bővítményt, utána engedélyezd a régi mérést és ürítsd a gyorsítótárat. A kikapcsolás megőrzi a korábbi küldési naplót.

## Szerveroldali küldés

A GA4 Measurement Protocol és a Meta Conversions API opcionális. A megfelelő kapcsolókat az adminban találod. A kulcsokat a wp-config.php fájlban, a WordPress betöltése előtt definiáld. A példa környezeti változókból olvas.

```php
define('AFW_GA_SECRET', (string) getenv('AFW_GA_SECRET'));
define('AFW_META_TOKEN', (string) getenv('AFW_META_TOKEN'));
```

A beállítási oldal csak a kulcs jelenlétét jelzi. A GA4 API-kulcs a Google kérés URL-jében szerepel, ezért HTTP-hibakereső és proxynaplókban maszkolni kell. Az ütemezéshez a WooCommerce Action Scheduler és működő WP-Cron vagy rendszeres szerveres cron szükséges. A WooCommerce → Állapot → Ütemezett műveletek alatt keresd az `afw_drain` műveletet.

| Cél | Böngésző | Szerver |
|---|---|---|
| GA4 | Oldal, terméklista, termékkattintás, változat, kosár, pénztár, szállítás, fizetés | Bekapcsolt Measurement Protocol mellett a vásárlás és visszatérítés kizárólag innen megy. Enélkül a vásárlás a köszönőoldalon indul. |
| Google Ads | Dinamikus remarketing, külön címkével vásárlás, külön engedéllyel e-mail-alapú Enhanced Conversions | Automatikus Ads-konverziókorrekció nincs. A visszavonáshoz a rendelési exportot és az Ads saját korrekciós folyamatát használd. |
| Meta | PageView, ViewContent, AddToCart, InitiateCheckout, AddPaymentInfo, Purchase | A CAPI Purchase a böngészős vásárlással közös eseményazonosítót használ. |

### Mérés és egyeztetés

- A termékazonosító a megvett WooCommerce-változat ID-ja, egyszerű terméknél a termék ID-ja. A változat kiválasztása előtt a csoportazonosító látható. A rendelésnél a kedvezménnyel csökkentett nettó tételösszeget használjuk. Az adó és a szállítás külön mező. A Meta és az Ads értéke is ezt a nettó termékértéket követi. Átálláskor ezt jelöld a korábbi bruttó jelentésekben.
- A rendelés feldolgozás alatt vagy teljesítve állapotban számít vásárlásnak. Az on-hold külön kapcsolható. Utánvétnél a feldolgozás alatt állapot még nem igazol pénzbeérkezést. Ha csak később válik jogosulttá a rendelés, a böngészős konverzióhoz újbóli oldalmegnyitás kell. A szerveres GA4 és CAPI a státuszváltáskor böngésző nélkül is sorba áll.
- A GA4 refund eseményt részleges és teljes WooCommerce-visszatérítés, valamint a megmaradt értékre lemondás vagy sikertelen státusz is kiválthatja. Az összeg szerinti, tétel nélküli visszatérítésnél csak a WooCommerce-ben külön rögzített adó és szállítás vonható le. A Meta hirdetési értéket külön ellenőrizd.
- Az eseménynapló egyedi adatbáziskulccsal védi az ismétlődő rendelési és visszatérítési eseményeket. A munka percenként fut. Átmeneti hibánál növekvő várakozással legfeljebb 7 automatikus kísérlet történik. Ha a fogadó rendszertől nem érkezik válasz, a tényleges beérkezés bizonytalan lehet. Kézi újraküldés előtt egyeztesd a tranzakciót.
- A `rendered` állapot a böngészőnek átadott adatot, a `sent` sikeres API-választ jelent. A GA4 Measurement Protocol 2xx válasza hibás eseménynél is előfordulhat. Az eredményt a célfiókokban is ellenőrizni kell. A köszönőoldal frissítése nem pótolja a böngészőben letiltott kéréseket.
- Az admin 30 napos CSV-je a bővítmény által felvett, legalább egy kategóriára engedélyezett rendelésekhez tartalmaz egyeztetési adatokat. A visszatérítés oszlopa a WooCommerce teljes visszatérített összege. A választható bruttó árrésmező a nettó termékérték mínusz a rögzített beszerzési költség, visszatérítés előtt. Ha a költség hiányzik vagy nulla, az érték kimarad. Egyedi beszerzési költség a `afw_line_cost` szűrővel adható meg teljes tételre. A GA4 szerveres vásárlásban `gross_profit` egyéni paraméterként érkezik. A POAS számításához kampányköltség is kell.
- A Feedek ellenőrzése az utolsó 100 mért rendelésből ellenőrzi a termékazonosítókat a helyi `uploads/xml-feeds/google.xml` és `facebook.xml` állományokban. PHP XMLReader szükséges. A Merchant Center aktív adatforrását külön kell ellenőrizni.

## Hozzájárulás és adatkezelés

Az alapértelmezett integráció a CookieYes `cookieyes-consent` jelét olvassa. Az analitika és a hirdetés külön engedélyezhető. A Google Consent Mode v2 négy mezője alapból tiltott. A releváns hozzájárulás után indulnak a címkék. A böngészőben a visszavonás leállítja a további bővítményes eseményeket.

Más hozzájárulás-kezelőnél a szerveres `afw_consent` szűrőben és a böngészős `window.afwConsent` objektumban azonos, valós logikai értékeket adj vissza az `analytics` és `marketing` kulcsokon. Változáskor küldj `afw:consent` DOM-eseményt ugyanezekkel a mezőkkel a detail objektumban. Ismeretlen állapot esetén mindkettő legyen hamis.

A szerveres esemény a checkoutkor rögzített engedélyből indul ki. Ha van központi visszavonási nyilvántartás, kösd be az `afw_order_allowed` szűrőt, amely a logikai döntés, a rendelés és a csatorna paramétereit kapja. Későbbi böngészős visszavonás önmagában nem törli a régi rendelés engedélyét.

A bővítmény az engedélyezett első és legutóbbi kampányparamétereket, kattintási azonosítókat legfeljebb 30 napos első féltől származó sütikbe menti. A rendelés `_afw_context` mezőjében megmarad a hozzájárulás, a hozzá tartozó attribúció és a mérési azonosítók. CAPI esetén a megfelelő engedéllyel az e-mail SHA-256 lenyomata, a rendelés IP-címe és böngészőazonosítója is átadásra kerülhet. A bővítmény a WooCommerce rendelésanonimizálásakor törli a kontextust és a kapcsolódó naplót. A mérés bevezetése előtt ellenőrizd a tájékoztatót, a megőrzési időket és az engedélykategóriákat.

## Próbarendelés

Tesztmódban a böngésző konzoljában az alábbi figyelővel láthatod az új eseményeket.

```js
window.addEventListener('afw:preview', e => console.log(e.detail))
```

1. Elutasítás után ellenőrizd a hálózati kéréseket. A csak analitikai engedély nem indíthat Meta- vagy Ads-eseményt.
2. Válassz az alapárnál drágább változatot. A termékoldal, kosár és pénztár azonosítóit hasonlítsd össze az XML-lel. Az értékeket nettó összeggel egyeztesd.
3. Egy változatos és egy egyszerű termékkel adj le tesztrendelést. A köszönőoldal újratöltésekor ne jöjjön létre második vásárlás. Egy új rendelés kapjon új azonosítót.
4. A szerveres kapcsolók mellett külön ellenőrizd a köszönőoldal nélkül feldolgozott rendelést, majd a részleges és teljes visszatérítést.
5. Az elkülönített mérési célokon használd a Google Tag Assistant, a GA4 és a Meta Test Events felületeket. Ellenőrizd a hirdetési célok elsődlegességét.

## Fejlesztés

A JS-teszthez Node 20+, az integrációhoz Docker Compose, helyi WooCommerce-könyvtár és a WordPress CLI konténerkép szükséges. A teszt saját, hálózatilag elszigetelt adatbázist használ. A tesztfájlok soha ne kerüljenek az éles áruházba. Az integrációs teszt törli a tesztpéldány mérési táblájának sorait.

```sh
node --test tests/store.test.cjs
export WC_PATH=/absolute/path/to/woocommerce
tests/stack.sh up
tests/stack.sh wp plugin activate analytics-for-woocommerce
tests/stack.sh wp eval-file wp-content/plugins/analytics-for-woocommerce/tests/integration.php
tests/http.sh
tests/stack.sh down
scripts/build.sh
```

A ZIP a dist mappába kerül. A GitHub Actions minden pushnál PHP-szintaxist és JS-teszteket ellenőriz, majd telepítőcsomagot készít.

[GA4 e-kereskedelmi események](https://developers.google.com/analytics/devguides/collection/ga4/ecommerce) · [Measurement Protocol](https://developers.google.com/analytics/devguides/collection/protocol/ga4/reference) · [Meta deduplikáció](https://developers.facebook.com/docs/marketing-api/conversions-api/deduplicate-pixel-and-server-events/) · [Google Consent Mode](https://developers.google.com/tag-platform/security/guides/consent) · [Google Ads Enhanced Conversions](https://support.google.com/google-ads/answer/13258081)

GPL-2.0-or-later.
