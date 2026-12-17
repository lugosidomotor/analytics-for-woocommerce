/* global jQuery */
(() => {
  'use strict';
  const c = window.afwConfig;
  if (!c || window.afwLoaded) return;
  window.afwLoaded = true;
  const test = c.mode === 'test';
  const sent = new Set();
  const live = {analytics:false, marketing:false};
  let googleLoaded = false, metaLoaded = false, busy = false, again = false;
  const read = name => {
    const raw = document.cookie.split(/;\s*/).find(s => s.startsWith(name+'='));
    try { return raw ? decodeURIComponent(raw.substring(name.length+1)) : ''; } catch { return ''; }
  };
  const cookieYes = () => {
    const pairs = Object.fromEntries(read('cookieyes-consent').split(',').map(p => p.trim().split(':')));
    const yes = pairs.action === 'yes' && pairs.consent === 'yes';
    return {analytics:yes && pairs.analytics === 'yes', marketing:yes && pairs.advertisement === 'yes'};
  };
  const load = src => {
    const script = document.createElement('script');
    script.src = src;
    script.async = true;
    document.head.appendChild(script);
  };
  const page = location.origin + location.pathname;
  const utm = ['utm_id','utm_source','utm_campaign','utm_medium','utm_term','utm_content',
    'utm_source_platform','utm_creative_format','utm_marketing_tactic'];
  const clicks = ['gclid','gbraid','wbraid','dclid','gad_source','gad_campaignid','fbclid'];
  const landingTime = Date.now();
  function campaignParams() {
    const safe = new URLSearchParams();
    if (c.page === 'receipt') return safe;
    const params = new URLSearchParams(location.search);
    for (const key of [...utm,...clicks]) {
      const analytic = utm.includes(key);
      if (!(analytic ? live.analytics : live.marketing)) continue;
      const val = params.get(key);
      const valid = analytic ? /^[\p{L}\p{N} _.:~|/()+,-]{1,160}$/u : /^[a-zA-Z0-9_.~-]{1,512}$/;
      if (val && valid.test(val) && !/wc_order_/i.test(val)) {
        safe.set(key,val);
      }
    }
    return safe;
  }
  // Google also reads two non-campaign parameters from the page address: the site search
  // term for search reports and srsltid for organic Shopping. Neither becomes a campaign cookie.
  function pageParams() {
    const safe = campaignParams();
    if (c.page === 'receipt') return safe;
    const params = new URLSearchParams(location.search);
    const term = params.get('s');
    if (live.analytics && term && term.length <= 100 && !/[\u0000-\u001f@]|wc_order_/i.test(term)
      && (term.match(/\d/g) || []).length < 7) {
      safe.set('s',term);
    }
    const listing = params.get('srsltid');
    if (live.marketing && listing && /^[a-zA-Z0-9_.~-]{1,512}$/.test(listing)) safe.set('srsltid',listing);
    return safe;
  }
  const preview = (channel, name, data, eventId = '') => {
    if (test) window.dispatchEvent(new CustomEvent('afw:preview',{detail:{channel,name,data,eventId}}));
  };
  const tag = function () { if (!test) window.dataLayer.push(arguments); };
  const flags = grant => ({
    analytics_storage:grant.analytics?'granted':'denied',
    ad_storage:grant.marketing?'granted':'denied',
    ad_user_data:grant.marketing?'granted':'denied',
    ad_personalization:grant.marketing?'granted':'denied'
  });
  const targets = () => [
    live.analytics && c.ga, live.marketing && c.ads
  ].filter(Boolean);
  function configure(old) {
    if (!test && (c.ga || c.ads)) {
      if (!googleLoaded && targets().length) {
        window.dataLayer = window.dataLayer || [];
        tag('consent','default',flags({}));
        tag('js',new Date());
        load('https://www.googletagmanager.com/gtag/js?id='+encodeURIComponent(targets()[0]));
        googleLoaded = true;
      }
      if (googleLoaded) {
        const query = pageParams().toString();
        tag('set',{page_location:page+(query?'?'+query:''),page_referrer:document.referrer.split(/[?#]/)[0]});
        tag('consent','update',flags(live));
        if (live.analytics && !old.analytics && c.ga) {
          tag('config',c.ga,{send_page_view:false});
          for (const field of ['client_id','session_id']) {
            tag('get',c.ga,field,value=>{
              if (!live.analytics || !value) return;
              const valid = field === 'client_id' ? /^\d{1,20}\.\d{1,20}$/ : /^\d{1,12}$/;
              if (valid.test(value)) write('afw_'+field,String(value),1800);
            });
          }
        }
        if (live.marketing && !old.marketing && c.ads) tag('config',c.ads,{send_page_view:false,...(c.enhanced ? {allow_enhanced_conversions:true} : {})});
      }
    }
    if (!test && c.pixel && live.marketing && !metaLoaded) {
      if (!window.fbq) {
        const f = function () { f.callMethod ? f.callMethod.apply(f,arguments) : f.queue.push(arguments); };
        f.queue = []; f.push = f; f.loaded = true; f.version = '2.0';
        window.fbq = window._fbq = f;
        load('https://connect.facebook.net/en_US/fbevents.js');
      }
      window.fbq('consent','grant');
      window.fbq('set','autoConfig',false,c.pixel);
      window.fbq('init',c.pixel);
      metaLoaded = true;
    } else if (metaLoaded && old.marketing !== live.marketing) {
      window.fbq('consent', live.marketing ? 'grant':'revoke');
    }
  }
  const funnel = c.funnel?.url ? c.funnel : null;
  let viewProof = funnel?.view, checkoutProof = funnel?.checkout;
  let pending = [], timer = null, visitor = '';
  const sessionCookie = 'afw_meta_sid';
  function uuid() {
    const crypto = window.crypto;
    if (crypto?.randomUUID) return crypto.randomUUID();
    if (!crypto?.getRandomValues) return '';
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes,v=>v.toString(16).padStart(2,'0')).join('');
    return hex.replace(/^(.{8})(.{4})(.{4})(.{4})(.+)$/,'$1-$2-$3-$4-$5');
  }
  async function postMeta(fields) {
    const url = new URL(funnel.url,location.href);
    if (url.origin !== location.origin) return;
    const response = await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',
      keepalive:true,referrerPolicy:'origin',headers:{'X-AFW-Request':'1'},
      body:new URLSearchParams({...fields,mode:c.mode})});
    if (response.status >= 500) throw new Error('Temporary error');
  }
  function metaConsent() {
    if (!funnel || !c.pixel) return;
    const sid = read(sessionCookie);
    if (live.marketing) {
      visitor = /^[a-f0-9-]{36}$/i.test(sid) ? sid : uuid();
      if (visitor) write(sessionCookie,visitor,3600);
      return;
    }
    visitor = '';
    pending = [];
    if (timer !== null) clearTimeout(timer);
    timer = null;
    if (sid) {
      postMeta({revoke:sid}).catch(()=>{});
      write(sessionCookie,'',0);
    }
  }
  function flush() {
    if (timer !== null) clearTimeout(timer);
    timer = null;
    const events = pending;
    pending = [];
    const sid = visitor;
    if (!events.length || !live.marketing || !sid || read(sessionCookie) !== sid) return;
    const batch = JSON.stringify(events);
    // Retrying the identical request is safe: the UUID is also the database key.
    postMeta({batch}).catch(()=>setTimeout(()=>{
      if (live.marketing && sid === visitor && read(sessionCookie) === sid) postMeta({batch}).catch(()=>{});
    },1500));
  }
  function mirror(name) {
    if (!funnel || !visitor || !live.marketing || read(sessionCookie) !== visitor) return '';
    const proof = {PageView:funnel.page,ViewContent:viewProof,InitiateCheckout:checkoutProof,AddPaymentInfo:checkoutProof}[name];
    if (!proof || proof.length > 36000) return '';
    const id = uuid();
    if (!id) return '';
    if (pending.length && (pending.length >= 10 || JSON.stringify(pending).length+proof.length > 38000)) flush();
    pending.push({name,id,proof});
    if (timer === null) timer = setTimeout(flush,650);
    return id;
  }
  if (funnel) {
    window.addEventListener('pagehide',flush);
    document.addEventListener('visibilitychange',()=>{ if (document.visibilityState === 'hidden') flush(); });
  }
  const names = {page_view:'PageView',view_item:'ViewContent',add_to_cart:'AddToCart',
    begin_checkout:'InitiateCheckout',add_payment_info:'AddPaymentInfo',purchase:'Purchase'};
  function emit(name, data = {}, scope = live, unique = '', eventId = '', adsItems = data.items, metaValue = data.value) {
    const use = (channel) => {
      if (!unique) return true;
      const key = channel+':'+name+':'+unique;
      if (sent.has(key)) return false;
      sent.add(key);
      return true;
    };
    if (c.ga && live.analytics && scope.analytics && use('ga')) {
      preview('ga',name,data);
      tag('event',name,{...data,send_to:c.ga});
    }
    if (!live.marketing || !scope.marketing) return;
    const items = data.items || [];
    if (!data.group && c.ads && name !== 'purchase' && ['view_item','view_item_list','add_to_cart'].includes(name) && adsItems?.length && use('ads')) {
      const fields = {send_to:c.ads,items:adsItems.map(i=>({id:i.item_id,google_business_vertical:'retail'}))};
      if (data.value != null) Object.assign(fields,{value:data.value,currency:data.currency});
      preview('ads',name,fields);
      tag('event',name,fields);
    }
    if (c.ads && name === 'page_view' && use('ads')) {
      preview('ads',name,{send_to:c.ads});
      tag('event',name,{send_to:c.ads});
    }
    if (!c.pixel || !names[name] || !use('meta')) return;
    const meta = {};
    if (items.length) {
      meta.content_type = data.group ? 'product_group' : 'product';
      meta.content_ids = items.map(i=>i.item_id);
      meta.contents = items.map(i=>({id:i.item_id,quantity:i.quantity,item_price:i.price}));
    }
    if (data.value != null) Object.assign(meta,{value:metaValue,currency:data.currency});
    if (data.transaction_id) meta.order_id = data.transaction_id;
    if (!eventId && name !== 'add_to_cart' && name !== 'purchase') eventId = mirror(names[name]);
    preview('meta',names[name],meta,eventId);
    if (!test) window.fbq('trackSingle',c.pixel,names[name],meta,eventId ? {eventID:eventId} : {});
  }
  function purchase(p) {
    if (!p?.data) return;
    emit('purchase',p.data,{analytics:!!p.ga,marketing:!!p.meta},'order',p.eventId,undefined,p.metaValue);
    if (live.marketing && c.ads && p.ads && c.label) {
      // Google Ads reads cart data (items, discount, feed target) and new_customer from a purchase event.
      const data = {send_to:c.ads+'/'+c.label,value:p.adsValue ?? p.data.value,currency:p.data.currency,transaction_id:p.data.transaction_id};
      if (typeof p.newCustomer === 'boolean') data.new_customer = p.newCustomer;
      if (p.adsCart?.items?.length) Object.assign(data,{items:p.adsCart.items,discount:p.adsCart.discount},c.feed || {});
      if (p.userData) tag('set','user_data',p.userData);
      preview('ads','conversion',data);
      tag('event','purchase',data);
      if (p.userData) tag('set','user_data',null);
    }
  }
  async function request(body) {
    const url = new URL(c.endpoint,location.href);
    if (url.origin !== location.origin) return {};
    const response = await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',referrerPolicy:'origin',
      headers:{'X-AFW-Request':'1'},body:new URLSearchParams({...body,mode:c.mode})});
    if (response.status >= 500 || response.status === 429) throw new Error('Temporary error');
    if (!response.ok) return {};
    return response.json();
  }
  async function cartEvents() {
    if (!targets().length && !(live.marketing && c.pixel)) return;
    if (busy) { again = true; return; }
    busy = true;
    try {
      const result = await request({});
      for (const e of result.events || []) emit(e.name,e.data,e.consent,e.eventId || '',e.eventId || '');
    } catch { /* No effect on checkout. */ }
    finally {
      busy = false;
      if (again) { again = false; if (read('afw_cart_changed')) cartEvents(); }
    }
  }
  const single = item => ({items:[item],currency:c.currency,value:item.price*item.quantity});
  let product = c.product;
  function showProduct() {
    if (product) emit('view_item',{...single(product),group:!!c.variable && product === c.product},live,product.item_id);
  }
  function listItems() {
    if (!live.analytics && !live.marketing) return;
    const nodes = [...document.querySelectorAll('[data-afw-item]')];
    const items = nodes.map((node,index)=>({...JSON.parse(node.dataset.afwItem),index,item_list_name:c.list}))
      .filter(item=>!sent.has('list:'+Number(live.analytics)+Number(live.marketing)+':'+item.item_id));
    for (let i=0; i<items.length; i+=100) {
      const batch = items.slice(i,i+100);
      for (const item of batch) sent.add('list:'+Number(live.analytics)+Number(live.marketing)+':'+item.item_id);
      const offers = batch.filter(item=>!nodes[item.index].dataset.afwGroup);
      emit('view_item_list',{items:batch,item_list_name:c.list},live,batch.map(v=>v.item_id).join(','),'',offers);
    }
  }
  if (window.MutationObserver && document.body) {
    const observer = new window.MutationObserver(changes=>{
      if (changes.some(change=>[...change.addedNodes].some(node=>
        node.dataset?.afwItem || node.querySelector?.('[data-afw-item]')))) listItems();
    });
    observer.observe(document.body,{childList:true,subtree:true});
  }
  document.addEventListener('click',e=>{
    const card = e.target.closest?.('li.product,.product-small,.wc-block-product,.wc-block-grid__product,.wp-block-post.product,.elementor-widget-wc-archive-products .product,.e-loop-item');
    const node = card?.dataset?.afwItem ? card : card?.querySelector('[data-afw-item]');
    if (node && e.target.closest('a') && !e.target.closest('.add_to_cart_button')) {
      emit('select_item',{items:[JSON.parse(node.dataset.afwItem)],item_list_name:c.list});
    }
  },true);
  let refreshing = null, refreshId = 0;
  function refreshCart() {
    if (c.page !== 'checkout' || (!live.analytics && !live.marketing)) return;
    const id = ++refreshId;
    refreshing = request({cart:'1'}).then(result=>{
      if (id === refreshId && result.cart) {
        c.cart = result.cart;
        checkoutProof = result.checkoutProof;
      }
    }).catch(()=>{}).finally(()=>{ if (id === refreshId) refreshing = null; });
    return refreshing;
  }
  if (c.page === 'checkout' && window.wp?.data?.subscribe) {
    let last;
    window.wp.data.subscribe(()=>{
      const cart = window.wp.data.select('wc/store/cart')?.getCartData?.();
      if (!cart?.totals) return;
      const key = JSON.stringify([cart.totals.total_items,cart.totals.total_discount,cart.coupons]);
      if (last !== undefined && last !== key) refreshCart();
      last = key;
    });
  }
  async function checkoutStep(input) {
    if (c.page !== 'checkout' || !input || !input.checked) return;
    const name = input.name || '';
    if (typeof input.value !== 'string') return;
    const method = input.value.substring(0,80);
    if (!/^[\w.:-]+$/.test(method)) return;
    if (!name.startsWith('shipping_method') && !name.startsWith('radio-control-') && name !== 'payment_method' && !name.includes('payment-method')) return;
    while (refreshing) await refreshing;
    if (!input.checked || !c.cart?.items.length) return;
    const unique = method+':'+JSON.stringify(c.cart);
    if (name.startsWith('shipping_method') || name.startsWith('radio-control-') && name.includes('package')) {
      emit('add_shipping_info',{...c.cart,shipping_tier:method},live,unique);
    } else if (name === 'payment_method' || name.includes('payment-method')) {
      emit('add_payment_info',{...c.cart,payment_type:method},live,unique);
    }
  }
  document.addEventListener('change',e=>checkoutStep(e.target),true);
  function checkoutSubmit() {
    document.querySelectorAll('input[type=radio]:checked').forEach(checkoutStep);
    const hidden = document.querySelector('input[type=hidden][name^="shipping_method"]');
    if (hidden) checkoutStep({name:hidden.name,value:hidden.value,checked:true});
  }
  document.addEventListener('submit',checkoutSubmit,true);
  document.addEventListener('click',e=>{
    if (e.target.closest?.('.wc-block-components-checkout-place-order-button,#place_order')) checkoutSubmit();
  },true);
  if (window.jQuery) {
    jQuery(document.body).on('added_to_cart removed_from_cart updated_wc_div',cartEvents)
      .on('updated_checkout updated_cart_totals applied_coupon_in_checkout removed_coupon_in_checkout applied_coupon removed_coupon',refreshCart)
      .on('found_variation',(_e,v)=>{
        if (c.product && v.afw_item) { product = v.afw_item; viewProof = v.afw_view; showProduct(); }
      }).on('reset_data',()=>{ product = c.product; viewProof = funnel?.view; });
  }
  for (const event of ['wc-blocks_added_to_cart','wc-blocks_removed_from_cart']) {
    document.addEventListener(event,cartEvents);
  }
  function write(name,value,seconds) {
    if (!seconds && !read(name)) return;
    document.cookie = name+'='+encodeURIComponent(value)+'; Path=/; SameSite=Lax; Max-Age='+seconds+
      (location.protocol==='https:'?'; Secure':'');
  }
  function campaigns() {
    if (test) return;
    const params = campaignParams();
    for (const keys of [utm,clicks]) {
      const allowed = keys === utm ? live.analytics : live.marketing;
      const fresh = keys.some(k=>params.has(k));
      if (allowed && !fresh && !params.toString()) continue;
      const first = !keys.some(k=>read('afw_first_'+k));
      for (const key of keys) {
        const val = params.get(key) || '';
        if (key === 'fbclid' && (!val || read('afw_fbclid') !== val || !read('afw_fbtime'))) {
          write('afw_fbtime',val ? String(landingTime) : '',val ? 2592000 : 0);
        }
        write('afw_'+key,val,val ? 2592000 : 0);
        if (!allowed || first) write('afw_first_'+key,val,val ? 2592000 : 0);
      }
      if (keys === utm) write('afw_utm_time',fresh ? String(landingTime) : '',fresh ? 1800 : 0);
    }
    if (!live.analytics) {
      write('afw_client_id','',0);
      write('afw_session_id','',0);
    }
  }
  let receiptVersion = 0;
  async function pollReceipt(key,version,attempt=0) {
    if (version !== receiptVersion) return;
    const delays = [3000,6000,12000,24000];
    try {
      const {purchase:p} = await request({key});
      if (!p?.pending) { purchase(p); return; }
    } catch { /* Retry temporary connectivity errors within the same budget. */ }
    if (version === receiptVersion && attempt < delays.length) {
      setTimeout(()=>pollReceipt(key,version,attempt+1),delays[attempt]);
    }
  }
  function update(grants) {
    const old = {...live};
    live.analytics = grants?.analytics === true;
    live.marketing = grants?.marketing === true;
    const changed = live.analytics !== old.analytics || live.marketing !== old.marketing;
    if (changed) receiptVersion++;
    metaConsent();
    configure(old);
    campaigns();
    if ((!live.analytics || !c.ga) && (!live.marketing || (!c.pixel && !c.ads))) return;
    emit('page_view',{},live,'page');
    listItems();
    showProduct();
    if (c.cart?.items.length) emit(c.page === 'cart'?'view_cart':'begin_checkout',c.cart,live,'cart');
    if (read('afw_cart_changed')) cartEvents();
    if (c.page === 'receipt' && changed) {
      const key = new URLSearchParams(location.search).get('key');
      if (key) pollReceipt(key,receiptVersion);
    }
  }
  document.addEventListener('cookieyes_consent_update',()=>setTimeout(()=>update(cookieYes()),0));
  document.addEventListener('afw:consent',e=>update(e.detail));
  update(window.afwConsent || cookieYes());
})();
