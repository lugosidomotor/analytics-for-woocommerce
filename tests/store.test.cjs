const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const src = fs.readFileSync(__dirname+'/../assets/store.js','utf8');
const item = {item_id:'60031',price:249000,quantity:1};
const basket = {value:249000,items:[item],currency:'HUF'};
function setup(overrides={}, grants={}, result={}) {
  const calls = [], handlers = {}, scripts = [], previews = [], fetches = [], jquery = {};
  const root = {
    afwConfig:{mode:'live',ga:'G-TEST123456',ads:'AW-1234567',pixel:'123456789',currency:'HUF',endpoint:'/?wc-ajax=afw_events',...overrides},
    afwConsent:grants, dispatchEvent:e=>previews.push(e.detail),
    fbq:(...args)=>calls.push(args), jQuery:()=>({on(name,fn){ jquery[name]=fn; return this; }})
  };
  const doc = {
    cookie:'',referrer:'https://example.test/?ignore=1',head:{appendChild:s=>scripts.push(s.src)},
    createElement:()=>({}),querySelectorAll:()=>[],querySelector:()=>null,addEventListener:(name,fn)=>{handlers[name]=fn;}
  };
  vm.runInNewContext(src,{window:root,document:doc,jQuery:root.jQuery,
    CustomEvent:class {constructor(k,v){this.detail=v.detail;}},URL,URLSearchParams,setTimeout,
    location:new URL('https://store.test/checkout/order-received/1/?key=local-only'),
    fetch:async (url,args)=>{fetches.push([url,args]);return {ok:true,json:async()=>result};}
  });
  const commands = ()=>(root.dataLayer||[]).map(x=>Array.from(x));
  return {calls,scripts,previews,fetches,handlers,jquery,doc,commands,
    consent:detail=>handlers['afw:consent']({detail})};
}
const both = {analytics:true, marketing:true};
const receipt = {purchase:{ga:true,meta:true,ads:true,data:{...basket,transaction_id:'1'},eventId:'stable',email:'abc'}};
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
  const t=setup({page:'receipt',label:'checkout'},both,receipt);
  await new Promise(setImmediate);
  assert.equal(t.fetches.length,1);
  assert.equal(t.calls.find(a=>a[2]==='Purchase')[4].eventID,'stable');
  assert.equal(t.commands().find(a=>a[1]==='conversion')[2].send_to,'AW-1234567/checkout');
  assert.equal(t.commands().find(a=>a[1]==='purchase')[2].send_to,'G-TEST123456');
  assert.equal(t.commands().find(a=>a[1]==='user_data')[2].sha256_email_address,'abc');
  assert.ok(!JSON.stringify(t.commands()).includes('local-only'));
});
test('test mode previews without loading vendor scripts',async()=>{
  const t=setup({mode:'test',page:'receipt',label:'demo'},both,receipt);
  await new Promise(setImmediate);
  assert.equal(t.scripts.length+t.calls.length+t.commands().length,0);
  assert.deepEqual(t.previews.map(x=>x.name),['page_view','PageView','purchase','Purchase','conversion']);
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
