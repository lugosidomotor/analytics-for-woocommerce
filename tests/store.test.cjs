const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const src = fs.readFileSync(__dirname+'/../assets/store.js','utf8');
const item = {item_id:'60031',price:249000,quantity:1};
const basket = {value:249000,items:[item],currency:'HUF'};
function setup(overrides={}, grants={}, result={}, env={}) {
  const calls = [], handlers = {}, scripts = [], previews = [], fetches = [], jquery = {};
  const root = {
    afwConfig:{mode:'live',ga:'G-TEST123456',ads:'AW-1234567',pixel:'123456789',currency:'HUF',endpoint:'/?wc-ajax=afw_events',...overrides},
    crypto:require("node:crypto").webcrypto,addEventListener:(name,fn)=>{handlers[name]=fn;},
    afwConsent:grants, dispatchEvent:e=>previews.push(e.detail),
    fbq:(...args)=>calls.push(args), jQuery:()=>({on(name,fn){ jquery[name]=fn; return this; }})
  };
  const doc = {
    referrer:'https://example.test/?ignore=1',head:{appendChild:s=>scripts.push(s.src)},
    createElement:()=>({}),querySelectorAll:sel=>sel==='[data-afw-item]' ? env.nodes||[] : [],querySelector:()=>null,addEventListener:(name,fn)=>{
      const previous=handlers[name];
      handlers[name]=previous ? event=>{previous(event);return fn(event);} : fn;
    }
  };
  const jar = env.jar || new Map();
  Object.defineProperty(doc,'cookie',{
    get:()=>[...jar].map(pair=>pair.join('=')).join('; '),
    set:line=>{
      const [pair,...options]=line.split('; ');
      const [key,...value]=pair.split('=');
      if (options.includes('Max-Age=0')) jar.delete(key);
      else jar.set(key,value.join('='));
    }
  });
  vm.runInNewContext(src,{window:root,document:doc,jQuery:root.jQuery,
    CustomEvent:class {constructor(k,v){this.detail=v.detail;}},URL,URLSearchParams,clearTimeout,setTimeout:env.timer||setTimeout,
    location:new URL(env.url||'https://store.test/checkout/order-received/1/?key=local-only'),
    fetch:async (url,args)=>{fetches.push([url,args]);if(env.fetch) return env.fetch(url,args);return {ok:true,json:async()=>typeof result==='function'?result():result};}
  });
  const commands = ()=>(root.dataLayer||[]).map(x=>Array.from(x));
  return {calls,scripts,previews,fetches,handlers,jquery,doc,commands,
    consent:detail=>handlers['afw:consent']({detail})};
}
const both = {analytics:true, marketing:true};
const receipt = {purchase:{ga:true,meta:true,ads:true,data:{...basket,transaction_id:'1'},eventId:'stable',
  userData:{sha256_email_address:'abc',address:{sha256_first_name:'f',sha256_last_name:'l',postal_code:'1051',country:'HU'}},
  adsCart:{items:[{id:'60031',quantity:1,price:255000}],discount:6000},newCustomer:false}};
test('no trackers or receipt request before a choice',()=>{
  const t=setup({page:'receipt'});
  assert.equal(t.scripts.length+t.fetches.length+t.commands().length+t.calls.length,0);
});
test('Consent Mode default precedes config, revoke blocks subsequent events',()=>{
  const t=setup({page:'product',variable:true,product:{...item,item_id:'55270'}},{analytics:true});
  assert.equal(t.commands()[0][2].analytics_storage,'denied');
  assert.equal(t.commands().find(a=>a[1]==='update')[2].analytics_storage,'granted');
  assert.equal(t.commands().find(a=>a[1]==='update')[2].ad_storage,'denied');
  assert.equal(t.scripts.length,1);
  assert.equal(t.calls.length,0);
  t.consent(both); t.consent(both);
  t.jquery.found_variation(null,{afw_item:item});
  t.jquery.found_variation(null,{afw_item:item});
  assert.equal(t.commands().filter(a=>a[1]==='view_item' && a[2].items[0].item_id==='60031').length,1);
  assert.equal(t.calls.filter(a=>a[2]==='ViewContent' && a[3].content_ids[0]==='60031').length,1);
  assert.equal(t.calls.filter(a=>a[2]==='PageView').length,1);
  t.consent({});
  const count=t.calls.length+t.commands().length;
  t.jquery.found_variation(null,{afw_item:{...item,item_id:'60034'}});
  assert.equal(t.calls.length+t.commands().length,count);
});
test('purchase uses distinct Ads conversion and Meta identity',async()=>{
  const feed={aw_merchant_id:98765,aw_feed_country:'HU',aw_feed_language:'HU'};
  const t=setup({page:'receipt',label:'checkout',feed},both,receipt);
  await new Promise(setImmediate);
  assert.equal(t.fetches.length,1);
  assert.equal(t.calls.find(a=>a[2]==='Purchase')[4].eventID,'stable');
  const purchases=t.commands().filter(a=>a[1]==='purchase');
  assert.deepEqual([...purchases.map(a=>a[2].send_to)],['G-TEST123456','AW-1234567/checkout']);
  const ads=purchases[1][2];
  assert.deepEqual(JSON.parse(JSON.stringify({items:ads.items,discount:ads.discount,new_customer:ads.new_customer,value:ads.value,transaction_id:ads.transaction_id,
    merchant:ads.aw_merchant_id,country:ads.aw_feed_country,language:ads.aw_feed_language})),
    {items:[{id:'60031',quantity:1,price:255000}],discount:6000,new_customer:false,value:249000,transaction_id:'1',merchant:98765,country:'HU',language:'HU'});
  assert.ok(!('items' in purchases[0][2]) || purchases[0][2].items[0].item_id==='60031');
  const order=t.commands().map(a=>a[1]==='user_data' ? (a[2] ? 'set' : 'clear') : a[1]==='purchase' ? a[2].send_to : null).filter(Boolean);
  assert.deepEqual([...order],['G-TEST123456','set','AW-1234567/checkout','clear']);
  assert.equal(t.commands().find(a=>a[1]==='user_data')[2].address.postal_code,'1051');
  assert.ok(!JSON.stringify(t.commands()).includes('local-only'));
});
test('GA4 keeps net revenue and separate gross metric alongside a gross Meta conversion',async()=>{
  const gross={purchase:{...receipt.purchase,data:{...basket,gross_items_value:316230,transaction_id:'1'},
    metaValue:316230}};
  const t=setup({page:'receipt',label:'checkout'},both,gross);
  await new Promise(setImmediate);
  const ga=t.commands().find(a=>a[1]==='purchase'&&a[2].send_to==='G-TEST123456')[2];
  const meta=t.calls.find(a=>a[2]==='Purchase')[3];
  assert.equal(ga.value,249000);
  assert.equal(ga.gross_items_value,316230);
  assert.equal(ga.items[0].price,249000);
  assert.equal(meta.value,316230);
  assert.equal(meta.contents[0].item_price,249000);
});
test('Ads purchase without cart data or customer history stays a plain conversion',async()=>{
  const plain={purchase:{...receipt.purchase,adsCart:[],newCustomer:undefined,userData:undefined}};
  const t=setup({page:'receipt',label:'checkout',feed:{aw_feed_country:'HU'}},both,plain);
  await new Promise(setImmediate);
  const ads=t.commands().find(a=>a[1]==='purchase'&&a[2].send_to.includes('/'))[2];
  assert.ok(!('items' in ads) && !('new_customer' in ads) && !('aw_feed_country' in ads));
  assert.equal(t.commands().filter(a=>a[1]==='user_data').length,0);
});
test('test mode previews without loading vendor scripts',async()=>{
  const t=setup({mode:'test',page:'receipt',label:'demo'},both,receipt);
  await new Promise(setImmediate);
  assert.equal(t.scripts.length+t.calls.length+t.commands().length,0);
  assert.deepEqual(t.previews.map(x=>x.name),['page_view','page_view','PageView','purchase','Purchase','conversion']);
});
test('only submit selected payment and shipping once per method',()=>{
  const t=setup({page:'checkout',cart:basket},both);
  for(const name of ['shipping_method[0]','payment_method','payment_method']){
    t.handlers.change({target:{name,value:'pickup',checked:true}});
  }
  for(const name of ['begin_checkout','add_payment_info','add_shipping_info']) {
    assert.equal(t.commands().filter(a=>a[1]===name).length,1);
  }
});
test('Woo Blocks response needs grants at mutation and dispatch',async()=>{
  const t=setup({},both,{events:[{name:'add_to_cart',consent:{analytics:true,marketing:false},data:basket}]});
  await t.handlers['wc-blocks_added_to_cart']();
  assert.equal(t.commands().find(a=>a[1]==='add_to_cart')[2].value,249000);
  assert.equal(t.calls.filter(a=>a[2]==='AddToCart').length,0);
});
test('CookieYes grants can change after the page opens',async()=>{
  const t=setup();
  t.doc.cookie='cookieyes-consent=consent:yes,action:yes,analytics:yes,advertisement:no';
  t.handlers.cookieyes_consent_update();
  await new Promise(r=>setTimeout(r,10));
  assert.equal(t.scripts.length,1);
  assert.equal(t.calls.length,0);
});

test('campaign allowlist preserves attribution and excludes secrets, even on receipt',()=>{
  const url='https://store.test/?utm_source=google&utm_campaign=A%7CB%2FC%2B%28X%29%2C&gclid=AdClick&email=test@example.com&key=secret&utm_term=wc_order_abc#token';
  const page=t=>t.commands().find(a=>a[0]==='set')[1].page_location;
  const t=setup({enhanced:true},both,{}, {url});
  assert.equal(page(t),'https://store.test/?utm_source=google&utm_campaign=A%7CB%2FC%2B%28X%29%2C&gclid=AdClick');
  assert.equal(page(setup({}, {analytics:true},{},{url})).includes('gclid'),false);
  assert.equal(page(setup({page:'receipt'},both,{},{url})),'https://store.test/');
  assert.equal(t.commands().find(a=>a[0]==='config'&&a[1].startsWith('AW-'))[2].allow_enhanced_conversions,true);
  assert.equal(t.commands().filter(a=>a[1]==='page_view'&&a[2].send_to.startsWith('AW-')).length,1);
});
test('site search and Google listing parameters reach GA without becoming campaign cookies',()=>{
  const page=t=>t.commands().find(a=>a[0]==='set')[1].page_location;
  const jar=new Map();
  const search=setup({},both,{}, {jar,url:'https://store.test/?s=k%C3%A1rpitos+kanap%C3%A9&post_type=product&srsltid=AfmBOox1'});
  assert.equal(page(search),'https://store.test/?s=k%C3%A1rpitos+kanap%C3%A9&srsltid=AfmBOox1');
  assert.equal(jar.size,0);
  assert.equal(page(setup({},{analytics:true},{},{url:'https://store.test/?s=sofa&srsltid=AfmBOox1'})),'https://store.test/?s=sofa');
  for (const term of ['me@example.com','06301234567','wc_order_abc']) {
    assert.equal(page(setup({},both,{},{url:'https://store.test/?s='+encodeURIComponent(term)})),'https://store.test/');
  }
  assert.equal(page(setup({page:'receipt'},both,{},{url:'https://store.test/?s=sofa'})),'https://store.test/');
});
test('Google Ads parameters without gclid still count as the last ad click',()=>{
  const jar=new Map();
  setup({},both,{}, {jar,url:'https://store.test/?utm_source=newsletter&utm_medium=email'});
  const t=setup({},both,{}, {jar,url:'https://store.test/?gad_source=1&gad_campaignid=123456'});
  assert.equal(t.commands().find(a=>a[0]==='set')[1].page_location,'https://store.test/?gad_source=1&gad_campaignid=123456');
  assert.equal(jar.get('afw_gad_campaignid'),'123456');
  assert.ok(!jar.has('afw_utm_source')&&jar.get('afw_first_utm_source')==='newsletter');
});
test('new campaign replaces the complete last touch, preserves first, clears on revoke',()=>{
  const jar = new Map(), id='f'.repeat(370);
  setup({},both,{}, {jar,url:'https://store.test/?utm_source=facebook&utm_campaign=x&fbclid='+id});
  assert.equal(jar.get('afw_fbclid'),id);
  assert.match(jar.get('afw_fbtime'),/^\d{13}$/);
  const t=setup({},both,{}, {jar,url:'https://store.test/?utm_source=newsletter&utm_medium=email'});
  assert.equal(jar.get('afw_utm_source'),'newsletter');
  assert.equal(jar.get('afw_first_utm_campaign'),'x');
  assert.ok(!jar.has('afw_utm_campaign')&&!jar.has('afw_fbclid'));
  t.consent({});
  assert.equal(jar.size,0);
});
test('Ads only gets matching offers, GA keeps parents and Block clicks',()=>{
  const nodes=[{dataset:{afwGroup:'1',afwItem:'{"item_id":"parent"}'}},{dataset:{afwItem:JSON.stringify(item)}}];
  const t=setup({},both,{},{nodes});
  const lists=t.commands().filter(a=>a[1]==='view_item_list');
  assert.equal(lists[0][2].items.length,2);
  assert.equal(lists[1][2].items.length,1);
  assert.equal(lists[1][2].items[0].id,'60031');
  t.handlers.click({target:{closest:sel=>sel.includes('wc-block-product')?nodes[0]:sel==='a'}});
  assert.equal(t.commands().find(a=>a[1]==='select_item')[2].items[0].item_id,'parent');
  const group=setup({},both,{},{nodes:nodes.slice(0,1)});
  assert.equal(group.commands().filter(a=>a[1]==='view_item_list').length,1);
});
test('gateway retries are bounded, stop after success or consent withdrawal',async()=>{
  for (const mode of ['success','timeout','revoke']) {
    const timers=[];
    const timer=fn=>timers.push(fn);
    let count=0;
    const t=setup({page:'receipt',label:'ok'},both,()=>++count===3&&mode==='success'?receipt:{purchase:{pending:true}},{timer});
    await new Promise(setImmediate);
    if(mode==='revoke') t.consent({});
    while (timers.length && count<8) await timers.shift()();
    assert.equal(count,{success:3,timeout:5,revoke:1}[mode]);
    assert.equal(t.commands().filter(a=>a[1]==='purchase'&&a[2].send_to==='AW-1234567/ok').length,Number(mode==='success'));
  }
});
test('checkout step waits for updated coupon amount',async()=>{
  const t=setup({page:'checkout',cart:basket},both,{cart:{...basket,value:1000}});
  t.jquery[Object.keys(t.jquery).find(k=>k.includes('updated_checkout'))]();
  await t.handlers.change({target:{name:'payment_method',value:'cash',checked:true}});
  assert.equal(t.commands().find(a=>a[1]==='add_payment_info')[2].value,1000);
});

const funnel = {url:'/?wc-ajax=afw_meta',page:'signed-page',view:'signed-parent',checkout:'signed-cart'};
const metaBatch = t=>t.fetches.filter(([url])=>url.searchParams.get('wc-ajax')==='afw_meta' )
  .flatMap(([,args])=>JSON.parse(args.body.get('batch')||'[]'));

test('Meta pairs PageView and each variant with matching IDs in a single batch',()=>{
  const t=setup({page:'product',funnel,product:{...item,item_id:'55270'},variable:true},both);
  t.jquery.found_variation(null,{afw_item:item,afw_view:'signed-variant'});
  t.jquery.found_variation(null,{afw_item:item,afw_view:'signed-variant'});
  assert.equal(t.fetches.length,0);
  t.handlers.pagehide();
  t.handlers.pagehide();
  const events=metaBatch(t);
  assert.equal(t.fetches.length,1);
  assert.equal(t.fetches[0][1].keepalive,true);
  assert.deepEqual(events.map(e=>e.proof),['signed-page','signed-parent','signed-variant']);
  assert.deepEqual(events.map(e=>e.id),t.calls.filter(a=>a[0]==='trackSingle').map(a=>a[4].eventID));
  assert.equal(new Set(events.map(e=>e.id)).size,3);
  assert.ok(!t.fetches[0][1].body.toString().includes('local-only'));
});
test('checkout uses current proof and payment details never leave the browser for CAPI',async()=>{
  const t=setup({funnel,page:'checkout',cart:basket},both,{cart:{...basket,value:1000},checkoutProof:'coupon'});
  await t.jquery[Object.keys(t.jquery).find(k=>k.includes('updated_checkout'))]();
  await t.handlers.change({target:{name:'payment_method',value:'gateway',checked:true}});
  t.handlers.pagehide();
  const events=metaBatch(t);
  assert.deepEqual(events.map(e=>e.name),['PageView','InitiateCheckout','AddPaymentInfo']);
  assert.deepEqual(events.map(e=>e.proof),['signed-page','signed-cart','coupon']);
  assert.ok(!JSON.stringify(events).includes('gateway'));
});
test('WooCommerce cart and purchase IDs never enter the browser relay',async()=>{
  const t=setup({funnel,page:'receipt'},both,{...receipt,events:[{
    name:'add_to_cart',consent:both,data:basket,eventId:'woo-cart-id'
  }]});
  await new Promise(setImmediate);
  await t.handlers['wc-blocks_added_to_cart']();
  await t.handlers['wc-blocks_added_to_cart']();
  t.handlers.pagehide();
  assert.equal(t.calls.filter(a=>a[2]==='AddToCart').length,1);
  assert.equal(t.calls.find(a=>a[2]==='AddToCart')[4].eventID,'woo-cart-id');
  assert.equal(t.calls.find(a=>a[2]==='Purchase')[4].eventID,'stable');
  assert.deepEqual(metaBatch(t).map(e=>e.name),['PageView']);
});
test('marketing refusal, withdrawal before flush, and test mode',()=>{
  const jar=new Map();
  const t=setup({funnel},{analytics:true},{},{jar});
  t.handlers.pagehide();
  assert.equal(t.fetches.length,0);
  assert.ok(!jar.has('afw_meta_sid'));
  t.consent(both);
  assert.ok(jar.has('afw_meta_sid'));
  t.consent({});
  t.handlers.pagehide();
  assert.ok(!jar.has('afw_meta_sid'));
  assert.equal(t.fetches.length,1);
  assert.ok(t.fetches[0][1].body.has('revoke'));
  assert.deepEqual(metaBatch(t),[]);
  const preview=setup({mode:'test',funnel},both);
  preview.handlers.pagehide();
  assert.equal(preview.scripts.length+preview.calls.length,0);
  assert.equal(metaBatch(preview)[0].id,preview.previews.find(p=>p.name==='PageView').eventId);
});
test('a temporary relay error retries with identical event IDs',async()=>{
  const timers=[];
  let attempts=0;
  const t=setup({funnel},both,{},{timer:fn=>timers.push(fn),fetch:()=>({status:++attempts===1?503:200})});
  timers.shift()();
  await new Promise(setImmediate);
  timers.shift()();
  const events=metaBatch(t);
  assert.equal(events.length,2);
  assert.equal(events[0].id,events[1].id);
});
