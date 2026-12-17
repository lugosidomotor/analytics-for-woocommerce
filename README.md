> [!WARNING]
> **Saját WooCommerce-webáruházamhoz készült.** Más boltban élesítés előtt próbáld ki a saját sablonoddal, fizetési módjaiddal, sütikezelőddel és termékfeedjeiddel. Egyedi integrációhoz a [lugosidomotor.hu](https://lugosidomotor.hu) oldalon érsz el.
>
> **Built for my own store.** Test your checkout, consent manager and feeds before going live. For a tailored integration visit [lugosidomotor.hu](https://lugosidomotor.hu).

# Analytics for WooCommerce

Önálló WordPress-bővítmény GA4, Google Ads és Meta méréshez. Magyar adminfelület, CookieYes-integráció, WooCommerce HPOS és hagyományos rendeléstárolás. **Az első indítás tesztmódban történik.** A csomag sem üzletspecifikus azonosítót, sem hozzáférési kulcsot nem tartalmaz.

## Mit változtat az átállás?

A bővítmény a vásárlásnál a kiválasztott változat azonosítóját és a kedvezményekkel csökkentett nettó termékértéket használja. Az ismételt státuszváltás és a köszönőoldal frissítése ellen adatbázisos védelem működik. Külön előfizetés nélkül elérhető a GA4 szerveres vásárlás és visszatérítés, a Meta CAPI a megtekintéstől a vásárlásig, valamint a helyi XML-ek ellenőrzése.

**Az érték alapja megváltozhat.** Ha korábban 27% áfával, szállítás nélkül 127 000 Ft-ot mértél, ugyanarra a kosárra most 100 000 Ft jut. Azonos költés mellett a jelentett ROAS így 21,26%-kal kisebb. A 0,7874-es szorzó csak ennél az összehasonlításnál érvényes. Vegyes adókulcsok, szállítás, díjak vagy eltérő engedélyek esetén a saját rendeléseidből számolj. Jelöld meg a váltás napját, és egyeztetés után dönts a cél-ROAS-ról.

A [GA4 szabványos vásárlási és visszatérítési értéke](https://developers.google.com/analytics/devguides/collection/ga4/reference/events#purchase) a kedvezményekkel csökkentett nettó termékérték. A tételárak is nettók. A GA4-ből importált Ads-konverzió ezt az értéket kapja. Opcionálisan küldhetsz mellé egy bruttó összeget is. A `gross_items_value` csak a termékek bruttó ára, a `gross_order_value` a szállítást és díjakat is tartalmazó végösszeg. A kiválasztott mezőt pénznem típusú eseményszintű egyéni mutatóként regisztráld a GA4-ben. A jóváírás összege a refund eseményben pozitív, ezért a riportban vond le a vásárlásokból.

A közvetlen Ads-konverzió és a Meta külön-külön használhatja a nettó termékértéket, a bruttó termékértéket vagy a bruttó végösszeget. A bruttó termékértéket a bővítmény a tételenként rögzített adóból számolja. A választás a rendeléskor rögzül. A korábbi bruttó kapcsoló frissítéskor továbbra is a teljes végösszeget jelenti.

## Beállítás és átállás

1. Telepítsd az [1.1.0 kiadáshoz](https://github.com/lugosidomotor/analytics-for-woocommerce/releases/tag/v1.1.0) csatolt ZIP-et a WordPress Bővítmények → Új bővítmény hozzáadása → Bővítmény feltöltése menüben. WooCommerce 8.5+, WordPress 6.5+, PHP 8.1+ szükséges.
2. A **WooCommerce → Google és Meta** oldalon add meg a meglévő GA4 mérési azonosítót és a Meta Pixel numerikus azonosítóját. Opcionálisan add meg a Google Ads AW-azonosítót és a vásárlási konverzió címkéjét. Ha Adsben már a GA4-import az elsődleges vásárlási cél, a közvetlen címkét hagyd üresen vagy csak másodlagos célként használd. A kosáradatokhoz a feed országa és nyelve alapból a bolt országa és a webhely nyelve. A Merchant Center-azonosítót csak akkor add meg, ha ugyanaz a termék több Merchant Center-fiókban is szerepel.
3. A beállításokat először a webshop tesztpéldányán próbáld ki. PixelYourSite mellett a tesztmód működik, az éles AFW-küldés szünetel. A PixelYourSite saját küldése ilyenkor tovább működhet. Az önálló hálózati próbához kapcsold ki a többi mérőt a tesztpéldányon. Ellenőrizd a sablonban, GTM-ben és más bővítményekben található címkéket is. A Barion külön integráció.
4. Állítsd be a CookieYes kategóriáit. Hozzájárulás nélkül nincs külső címkebetöltés. A nyilvános lapok gyorsítótárazhatók. A kosár, pénztár, köszönőoldal és a wc-ajax kérések maradjanak a megosztott gyorsítótáron kívül. A gyorsítótárazott HTML a böngészős beállítást (mód, azonosítók, Enhanced Conversions, Meta-események) is tartalmazza. Ha mentéskor ezek közül valami változik, a bővítmény üríti a WP Rocket gyorsítótárát, és elindítja az `afw_purge_page_cache` műveletet. A hivatalos Cloudflare-bővítmény erre teljes zónaürítést végez, ha van API-kulcsa, és az APO vagy a bővítmény saját oldal-gyorsítótára be van kapcsolva. Ha ezek hiányoznak, a mentés utáni üzenet ezt jelzi, és kézi ürítést kér. Más CDN ürítését erre a műveletre kötheted. A mentés utáni üzenet jelzi, mi ürült. Ha nem ürült semmi, a CDN-t kézzel kell üríteni. A csak szerveres beállítások (MP, CAPI, értékalap, egyeztetés) nem indítanak ürítést, mert a teljes ürítés után minden lapot újra az eredeti szerver állít elő. A konfigurációt és a store.js fájlt a bővítmény kizárja a WP Rocket JS-késleltetéséből. Verzióváltáskor ürítsd a lap- és CDN-gyorsítótárat, és ellenőrizd a betöltést interakció nélkül.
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
| Google Ads | Dinamikus remarketing, külön címkével kosáradatos vásárlás új vásárló jelzéssel, külön engedéllyel Enhanced Conversions | Automatikus Ads-konverziókorrekció nincs. A visszavonáshoz a rendelési exportot és az Ads saját korrekciós folyamatát használd. |
| Meta | PageView, ViewContent, AddToCart, InitiateCheckout, AddPaymentInfo, Purchase | A Purchase külön rendelési sorból megy ki. A többi öt esemény szerveres küldése együtt kapcsolható be. |

### Meta a vásárlás előtt

Az 1.1.0 verzióban a WooCommerce → Google és Meta oldalon először add meg a Pixel azonosítót, majd jelöld be a **Meta Conversions API** és **A vásárlás előtti öt Meta-eseményt is küldje el szerverről** kapcsolót. A második alapból ki van kapcsolva, így a frissítés nem bővíti automatikusan az adatküldést. Élesben szükséges az `AFW_META_TOKEN`, a Sodium és a működő Action Scheduler. Ürítsd az oldal- és CDN-gyorsítótárat. A `wc-ajax=afw_meta` végpont maradjon a megosztott gyorsítótáron kívül.

| Esemény | Honnan érkezik a szerveres adat? |
|---|---|
| PageView, ViewContent | A böngésző jelzi a megtekintést. A szerver által aláírt adatok tartalmazzák az oldal címét lekérdezés nélkül, a termék vagy változat azonosítóját és árát. |
| AddToCart | A WooCommerce kosárművelete közvetlenül sorba állítja a kosárba tett mennyiséget. A Pixel ugyanezt az eseményazonosítót kapja a kosár válaszában. |
| InitiateCheckout, AddPaymentInfo | A böngésző jelzi a pénztár megnyitását és a fizetési mód kiválasztását. A szerver a WooCommerce által aláírt kosárértéket és tételeket használja. Fizetési adatot ez a két esemény nem tartalmaz. |
| Purchase | A WooCommerce rendelési állapota indítja a szerveres küldést. Az új böngészős végpont vásárlást vagy kosármódosítást nem fogad el. |

A Pixel és a CAPI közös eseménynevet és [eseményazonosítót](https://developers.facebook.com/docs/marketing-api/conversions-api/deduplicate-pixel-and-server-events/) kap. A böngésző 650 ms alatt gyűjti össze a jelzéseket, és a lap elhagyásakor is megkísérli a továbbítást. Ez jellemzően egy további, saját szerverre menő kérés marketingengedélyes oldalmegtekintésenként. A böngészőt igénylő négy eseményhez működő JavaScript szükséges. A megtekintési adatok aláírása hét napig érvényes, ezért a HTML gyorsítótárának ennél rövidebb lejáratot állíts be.

A vásárlás előtti eseményeket az `afw_meta_drain` háttérfeladat legfeljebb 50-es kötegekben továbbítja. Átmeneti hibánál vagy részleges visszaigazolásnál azonos azonosítókkal legfeljebb hat kísérlet történik. Egy óránál régebbi eseményt nem küld ki. Az admin külön mutatja az utolsó óra állapotait. Tesztmódban csak helyi ellenőrzés és naplózás van, a Meta felé nincs küldés.

A bővítmény marketingengedéllyel egyórás, véletlen `afw_meta_sid` sütit használ. A szerver az IP-címet, böngészőazonosítót és elérhető Meta-sütiket használja az egyeztetéshez. Az új öt eseményhez nem kér be nevet, e-mailt vagy telefont. A várakozó tartalmat a WordPress kulcsaival titkosítva tárolja, végállapotban kiüríti. Az óránkénti takarítás törli a lejárt sorokat, működő WP-Cron szükséges hozzá. A böngészőben jelzett visszavonás törli a helyi köteget, és kéri az adott sütihez tartozó szerveres sorok törlését. A már elküldött kéréseket ez nem vonja vissza. Központi tiltáshoz az `afw_meta_event_allowed` szűrő a döntést, az álnevesített látogatói kulcsot és az esemény nevét kapja.

### Mérés és egyeztetés

- A termékazonosító a megvett WooCommerce-változat ID-ja, egyszerű terméknél a termék ID-ja. A változat kiválasztása előtt a csoportazonosító látható. A rendelésnél a kedvezménnyel csökkentett nettó tételösszeget használjuk. Az adó és a szállítás külön mező. A GA4 értéke a termékek összege, a pozitív és negatív díjak összege külön `fee_value` mező. A változatos szülőtermék nem kerül a közvetlen Ads terméklistájába. A Meta csoportazonosítót kap a változat kiválasztása előtt.
- A kategória (`item_category` … `item_category5`) és a márka (`item_brand`) az XML Feeds for WooCommerce exportjával azonos módon készül:
  - Elsődleges kategória: a Yoast vagy Rank Math elsődleges kategóriája, ha jogosult; egyébként a hozzárendeléssel rendelkező, majd a legmélyebb kategória. A „soha ne legyen elsődleges” jelölés és aktív exportálónál az expressz kategóriák kimaradnak. Az útvonal a gyökértől a levélig tart.
  - Márka: a `product_brand`, `pa_marka`, `pa_gyarto`, `pa_brand`, `pwb-brand`, majd a `yith_product_brand` első értéke.
  - Felülírás: az `afw_item_taxonomy` szűrővel.
- A közvetlen Google Ads-vásárlás [kosáradatos konverzió](https://support.google.com/google-ads/answer/14943675) `purchase` eseményként megy.
  - A tételár kedvezmény, adó és szállítás nélküli egységár, a rendelés teljes kedvezménye külön `discount` mező. Ez bruttó Ads-érték mellett is így marad, mert a Google így írja elő, ezért a kosárbevétel nettó, a konverziós érték bruttó lehet. Az egységár forintnál is legalább két tizedesjegyet tart meg, ami csökkenti a kerekítési eltérést.
  - Tartalmazza a feed országát és nyelvét, valamint opcionálisan az `aw_merchant_id` azonosítót.
  - Ha a Merchant Center-feedben van beszerzési költség (`cost_of_goods_sold`), az Ads termékszintű bruttó profitot is mutat.
  - A GA4-vásárlás ugyanezt a célt `aw_feed_country`, `aw_feed_label` és `aw_feed_language` paraméterként kapja, a GA4-ből importált konverziókhoz. A Merchant Center Next feedcímkéje eltérhet az országkódtól, ezért külön beállítható. Az `afw_feed_target` szűrő az egész célt módosíthatja.
- Új vásárló:
  - Az Ads a közvetlen vásárlásban `new_customer` logikai értéket, a GA4 `customer_type` (`new`/`returning`) paramétert kap.
  - Új vásárló az, akinek az e-mail-címével vagy fiókjával az elmúlt 540 napban nem volt feldolgozás alatti, teljesített vagy visszatérített rendelése. Ha az on-hold rendelés is vásárlásnak számít, az is beleszámít. Az időszak az `afw_new_customer_days` szűrővel módosítható.
  - Az eredmény a rendeléskor rögzül. Azonosító nélküli rendelésnél a mező kimarad.
- A GA4-vásárlás `shipping_tier` (szállítási mód és példány, mint a pénztárban) és `payment_type` (fizetési mód azonosítója) paramétert kap, ugyanazokkal az értékekkel, mint az `add_shipping_info` és az `add_payment_info`. A vásárlói típust, a szállítási és a fizetési módot eseményszintű dimenzióként használhatod. A `fee_value` pénzösszeg, ezért egyéni mutatóként kezelendő. A visszatérítések és a lemondások díjkorrekciót is tartalmazhatnak.
- A rendelés feldolgozás alatt vagy teljesítve állapotban számít vásárlásnak. Az on-hold külön kapcsolható. Utánvétnél a feldolgozás alatt állapot még nem igazol pénzbeérkezést. A nyitott köszönőoldal függő fizetésnél 3, 6, 12 és 24 másodperces várakozásokkal újra ellenőriz. Ha a vevő korábban bezárja, vagy a fizetés később teljesül, a közvetlen Ads-vásárláshoz újra meg kell nyitni az oldalt. A szerveres GA4 és CAPI a státuszváltáskor böngésző nélkül is sorba áll.
- A szerveres GA4 a WooCommerce-visszatérítéseket az eredeti mérési célhoz köti. Tétel nélküli összegnél a fennmaradó nettó értéket, áfát, szállítást és díjakat arányosan osztja fel. Ez becslés. Pontos termék- vagy szállítási korrekcióhoz válassz tételt. Lemondáskor egy óra várakozás után csak a még nem jóváírt rész megy ki. A sikertelen fizetés önmagában nem visszatérítés. Ha egy már visszavont rendelés újra teljesül, a naplóban a `reopened_after_cancel` kézi egyeztetést kér. Adsben és Metán külön kezeld a korrekciót.
- Az `afw_drain` egyszeri művelet a következő esedékes küldéshez igazodik. Üres sor mellett nincs percenkénti futás. Kivétel, fatális hiba vagy időtúllépés után a sor magától újraütemezi magát. Biztonsági hálóként a napi takarítás és a 10 percnél régebben esedékes küldést jelző adminoldal is újraindítja. Átmeneti hibánál növekvő várakozással legfeljebb 7 automatikus kísérlet történik. A GA4-nél 71, a Metánál 167 óra az automatikus küldési ablak. Kézi újraküldés előtt egyeztesd a tranzakciót. Ha megváltozott a mérési azonosító, állítsd vissza az eredetit. A szerveres GA4-hez nincs automatikus böngészős tartalék.
- A `rendered` állapot a böngészőnek átadott adatot, a `sent` sikeres API-választ jelent. A GA4 Measurement Protocol 2xx válasza hibás eseménynél is előfordulhat. Az eredményt a célfiókokban is ellenőrizni kell. A köszönőoldal frissítése nem pótolja a böngészőben letiltott kéréseket.
- Az admin 30 napos CSV-je a bővítmény által felvett, legalább egy kategóriára engedélyezett rendelésekhez tartalmaz egyeztetési adatokat. A visszatérítés oszlopa a WooCommerce teljes visszatérített összege. A választható bruttó árrésmező a nettó termékérték mínusz a rögzített beszerzési költség, visszatérítés előtt. Ha a költség hiányzik vagy nulla, az érték kimarad. Egyedi beszerzési költség a `afw_line_cost` szűrővel adható meg teljes tételre. A GA4 szerveres vásárlásban `gross_profit` egyéni paraméterként érkezik. A POAS számításához kampányköltség is kell.
- Az adminban kézzel indítható ellenőrzés az utolsó 100 mért rendelés vagy a teljes exportálható katalógus egyszerű termékeit és változatait veti össze a helyi `uploads/xml-feeds/google.xml` és `facebook.xml` fájlokkal. A termékadatok lekérdezése nem igényli a teljes katalógus termékobjektumainak betöltését. A képek ellenőrzése külön kötegekben történik. A szabályok az XML Feeds for WooCommerce exportját követik: készleten lévő termék, utánrendelhető és elfogyott termék a feed beállítása (`xfw_settings`) szerint, pozitív aktív ár, saját vagy szülőtermék-kép, nem rejtett és nem jelszóval védett szülőtermék. Képként csak képtípusú csatolmány számít, a lomtárban lévő is, ahogy az exportálónál. Duplikált metaadatnál az első sor dönt, mint a WordPressben. Az expressz kategóriákat az exportáló a hozzárendelt kategória saját slugja alapján zárja ki, a mérés is így tesz, hogy a kettő egyezzen. Más exportálónál az `afw_feed_rules` szűrő (`backorder`, `outofstock`, `image`) módosítja ezeket. A feed `lastBuildDate` időpontja után módosult termékek külön szerepelnek, nem hiányzóként. Mindkét listán ellenőrzi a változatok `g:item_group_id` mezőjét. PHP XMLReader szükséges. Az `afw_feed_files` szűrő a `google` és `facebook` kulcsú helyi XML-útvonalakat módosíthatja. Az aktív kereskedői adatforrást és annak feldolgozását külön ellenőrizd.

## Hozzájárulás és adatkezelés

Az alapértelmezett integráció a CookieYes `cookieyes-consent` jelét olvassa. Az analitika és a hirdetés külön engedélyezhető. A Google Consent Mode v2 négy mezője alapból tiltott. A releváns hozzájárulás után indulnak a címkék. A böngészőben a visszavonás leállítja a további bővítményes eseményeket.

Más hozzájárulás-kezelőnél a szerveres `afw_consent` szűrőben és a böngészős `window.afwConsent` objektumban azonos, valós logikai értékeket adj vissza az `analytics` és `marketing` kulcsokon. Változáskor küldj `afw:consent` DOM-eseményt ugyanezekkel a mezőkkel a detail objektumban. Ismeretlen állapot esetén mindkettő legyen hamis.

A szerveres esemény a checkoutkor rögzített engedélyből indul ki. Ha van központi visszavonási nyilvántartás, kösd be az `afw_order_allowed` szűrőt, amely a logikai döntés, a rendelés és a csatorna paramétereit kapja. Későbbi böngészős visszavonás önmagában nem törli a régi rendelés engedélyét.

A bővítmény az engedélyezett első és legutóbbi kampányparamétereket, kattintási azonosítókat legfeljebb 30 napos első féltől származó sütikbe menti. A rendelés `_afw_context` mezőjében megmarad a hozzájárulás, a hozzá tartozó attribúció és a mérési azonosítók. CAPI esetén a megfelelő engedéllyel az e-mail SHA-256 lenyomata, a rendelés IP-címe és böngészőazonosítója is átadásra kerülhet. A Google Ads Enhanced Conversions marketingengedéllyel a közvetlen Ads-vásárláshoz az e-mail-cím SHA-256 lenyomatát adja át. A „Google Ads kiegészítő adatok” kapcsoló frissítéskor és új telepítésnél is kikapcsolt. Csak akkor adja hozzá a név és telefonszám lenyomatát, illetve az eredeti irányítószámot és országkódot, ha a kapcsoló a rendeléskor és az adatok átadásakor is aktív. Telefonszám csak e-mail vagy teljes cím mellett szerepel. A bővítmény a WooCommerce rendelésanonimizálásakor törli a kontextust és a kapcsolódó naplót. A mérés bevezetése előtt ellenőrizd a tájékoztatót, a megőrzési időket és az engedélykategóriákat.

A Google részére megadott oldalcímbe a támogatott UTM-mezők és a webshopon belüli keresés `s` kifejezése analitikai, a kattintási azonosítók (`gclid`, `gbraid`, `wbraid`, `dclid`, `gad_source`, `gad_campaignid`, `fbclid`) és az organikus Shopping `srsltid` paramétere marketingengedéllyel kerülhetnek be. E-mail-címet, legalább hét számjegyet vagy rendeléskulcsot tartalmazó keresés kimarad. A köszönőoldalon a teljes lekérdezés kimarad. Kampánynevekbe ne írj személyes adatot. A friss UTM-eket a szerver is átadhatja a [campaign_details](https://developers.google.com/analytics/devguides/collection/protocol/ga4/reference/events?client_type=gtag) eseménnyel. Ha a rendeléshez Google-kattintásazonosító és böngészős GA-munkamenet tartozik, ez kimarad, mert az automatikus címkézés már hozzárendelte a munkamenetet, és a kézi kampány felülírná a Google Ads-kattintást. A GA-azonosítók és a friss kampány jelölése legfeljebb 30 percig élő külön sütiket kapnak.

A Meta a szerverről alapbeállításban csak a CAPI bekapcsolásakor kap vásárlást. A külön engedélyezhető bővített egyeztetés SHA-256 lenyomatként továbbíthat telefonszámot, nevet, települést, irányítószámot, országot és regisztrált vásárlói azonosítót. A lenyomat is személyes adat lehet. Bekapcsolás előtt ellenőrizd az adatkezelési feltételeket. Az `afw_meta_api_version` szűrő az alapértelmezett `v26.0` verziót írja felül.

A lezárt mérési napló és kapcsolódó régi kontextusa 180 nap elteltével, napi kötegelt takarítással törlődik. A korábbi rendeléseket a rendszer ezután nem méri újra és automatikus korrekciót sem küld róluk. Napló nélküli rendeléseknél a WooCommerce anonimizálása törli a kontextust. Az eltávolítás alapból megőrzi az adatokat. Az adminban előre választható végleges törlés a bővítmény eltávolításakor.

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

6. Elkülönített éles mérési célon ellenőrizd az UTM-es belépést és valódi hirdetési kattintásnál a `_gcl_aw` sütit a megfelelő engedélyekkel. Nézd meg a GA4 DebugView-ban az oldalcímet, a kampányforrást a feldolgozott riportban és a köszönőoldal URL-jéből a kulcs hiányát a Google-kérésben. A Google [validációs végpontja](https://developers.google.com/analytics/devguides/collection/protocol/ga4/validating-events) csak a minta formátumát ellenőrzi.
7. Mérd meg az átirányításos fizetés visszaérkezése és a rendelés jóváhagyása közötti időt. A terhelés változását azonos forgalmú időszakokra, a Cloudflare és az eredeti szerver naplói alapján hasonlítsd össze. Az összehasonlításba számítsd bele a `wc-ajax=afw_events` és a `wc-ajax=afw_meta` kéréseket is.

8. A további Meta-események kapcsolójával ellenőrizd a termékoldalt, a változatváltást, a kosárba helyezést és a pénztárat. Hasonlítsd össze az `afw:preview` Meta-események azonosítóit a helyi mérési adatokkal. Elkülönített élő tesztpixelen ellenőrizd a böngészős és szerveres eseménypárokat, valamint a deduplikációt a Meta Eseménykezelőben.

## Fejlesztés

A JS-teszthez Node 20+, az integrációhoz Docker Compose, helyi WooCommerce-könyvtár és a WordPress CLI konténerkép szükséges. A teszt saját, hálózatilag elszigetelt adatbázist használ. A tesztfájlok soha ne kerüljenek az éles áruházba. Az integrációs teszt törli a tesztpéldány mérési táblájának sorait.

```sh
node --test tests/store.test.cjs
export WC_PATH=/absolute/path/to/woocommerce
tests/stack.sh up
tests/stack.sh activate
tests/stack.sh wp eval-file wp-content/plugins/analytics-for-woocommerce/tests/integration.php
tests/http.sh
tests/stack.sh down
scripts/build.sh
```

A ZIP a dist mappába kerül. A GitHub Actions PHP 8.1–8.4 szintaxist, JS-teszteket és Dockerben HPOS és hagyományos WooCommerce-integrációt ellenőriz. A csomagolás egyezteti a verziókat. Egyező verziócímke esetén a sikeres ellenőrzések után GitHub-kiadást készít a ZIP-pel.

[GA4 e-kereskedelmi események](https://developers.google.com/analytics/devguides/collection/ga4/ecommerce) · [Measurement Protocol](https://developers.google.com/analytics/devguides/collection/protocol/ga4/reference) · [Meta deduplikáció](https://developers.facebook.com/docs/marketing-api/conversions-api/deduplicate-pixel-and-server-events/) · [Google Consent Mode](https://developers.google.com/tag-platform/security/guides/consent) · [Google Ads Enhanced Conversions](https://support.google.com/google-ads/answer/13258081)

GPL-2.0-or-later.
