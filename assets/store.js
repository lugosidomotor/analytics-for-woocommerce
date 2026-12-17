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
  const preview = (channel, name, data) => {
    if (test) window.dispatchEvent(new CustomEvent('afw:preview',{detail:{channel,name,data}}));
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
        tag('set',{page_location:page, page_referrer:document.referrer.split(/[?#]/)[0]});
        load('https://www.googletagmanager.com/gtag/js?id='+encodeURIComponent(targets()[0]));
        googleLoaded = true;
      }
      if (googleLoaded) {
        tag('consent','update',flags(live));
        if (live.analytics && !old.analytics && c.ga) tag('config',c.ga,{send_page_view:false});
        if (live.marketing && !old.marketing && c.ads) tag('config',c.ads,{send_page_view:false});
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
  const names = {page_view:'PageView',view_item:'ViewContent',add_to_cart:'AddToCart',
    begin_checkout:'InitiateCheckout',add_payment_info:'AddPaymentInfo',purchase:'Purchase'};
  function emit(name, data = {}, scope = live, unique = '', eventId = '') {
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
    if (!data.group && c.ads && name !== 'purchase' && ['view_item','view_item_list','add_to_cart'].includes(name) && items.length && use('ads')) {
      const fields = {send_to:c.ads,items:items.map(i=>({id:i.item_id,google_business_vertical:'retail'}))};
      if (data.value != null) Object.assign(fields,{value:data.value,currency:data.currency});
      preview('ads',name,fields);
      tag('event',name,fields);
    }
    if (!c.pixel || !names[name] || !use('meta')) return;
    const meta = {};
    if (items.length) {
      meta.content_type = data.group ? 'product_group' : 'product';
      meta.content_ids = items.map(i=>i.item_id);
      meta.contents = items.map(i=>({id:i.item_id,quantity:i.quantity,item_price:i.price}));
    }
    if (data.value != null) Object.assign(meta,{value:data.value,currency:data.currency});
    if (data.transaction_id) meta.order_id = data.transaction_id;
    preview('meta',names[name],meta);
    if (!test) window.fbq('trackSingle',c.pixel,names[name],meta,eventId ? {eventID:eventId} : {});
  }
  function purchase(p) {
    if (!p?.data) return;
    emit('purchase',p.data,{analytics:!!p.ga,marketing:!!p.meta},'order',p.eventId);
    if (live.marketing && c.ads && p.ads && c.label) {
      const data = {send_to:c.ads+'/'+c.label,value:p.data.value,currency:p.data.currency,transaction_id:p.data.transaction_id};
      if (p.email) tag('set','user_data',{sha256_email_address:p.email});
      preview('ads','conversion',data);
      tag('event','conversion',data);
      if (p.email) tag('set','user_data',null);
    }
  }
  async function request(body) {
    const url = new URL(c.endpoint,location.href);
    if (url.origin !== location.origin) return {};
    const response = await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',
      headers:{'X-AFW-Request':'1'},body:new URLSearchParams(body)});
    if (!response.ok) return {};
    return response.json();
  }
  async function cartEvents() {
    if (!targets().length && !(live.marketing && c.pixel)) return;
    if (busy) { again = true; return; }
    busy = true;
    try {
      const result = await request({});
      for (const e of result.events || []) emit(e.name,e.data,e.consent);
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
    const nodes = [...document.querySelectorAll('[data-afw-item]')];
    const items = nodes.map((node,index)=>({...JSON.parse(node.dataset.afwItem),index,item_list_name:c.list}));
    for (let i=0; i<items.length; i+=100) {
      const batch = items.slice(i,i+100);
      emit('view_item_list',{items:batch,item_list_name:c.list},live,batch.map(v=>v.item_id).join(','));
    }
  }
  document.addEventListener('click',e=>{
    const node = e.target.closest?.('li.product,.product-small')?.querySelector('[data-afw-item]');
    if (node && e.target.closest('a') && !e.target.closest('.add_to_cart_button')) {
      emit('select_item',{items:[JSON.parse(node.dataset.afwItem)],item_list_name:c.list});
    }
  },true);
  function checkoutStep(input) {
    if (c.page !== 'checkout' || !input || !input.checked) return;
    const name = input.name || '';
    if (typeof input.value !== 'string') return;
    const method = input.value.substring(0,80);
    if (!/^[\w.:-]+$/.test(method)) return;
    if (name.startsWith('shipping_method') || name.startsWith('radio-control-') && name.includes('package')) {
      emit('add_shipping_info',{...c.cart,shipping_tier:method},live,method);
    } else if (name === 'payment_method' || name.includes('payment-method')) {
      emit('add_payment_info',{...c.cart,payment_type:method},live,method);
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
      .on('found_variation',(_e,v)=>{
        if (c.product && v.afw_item) { product = v.afw_item; showProduct(); }
      }).on('reset_data',()=>{ product = c.product; });
  }
  for (const event of ['wc-blocks_added_to_cart','wc-blocks_removed_from_cart']) {
    document.addEventListener(event,cartEvents);
  }
  function campaigns() {
    if (test) return;
    const params = new URLSearchParams(location.search);
    for (const key of ['utm_source','utm_campaign','utm_medium','utm_term','utm_content','gclid','gbraid','wbraid','fbclid']) {
      const ok = key.startsWith('utm_') ? live.analytics : live.marketing;
      const val = params.get(key);
      if (ok && (!val || !/^[\p{L}\p{N} _.:~-]{1,160}$/u.test(val))) continue;
      if (!ok && !read('afw_'+key) && !read('afw_first_'+key)) continue;
      const ttl = '; Path=/; SameSite=Lax; Max-Age='+(ok?2592000:0)+(location.protocol==='https:'?'; Secure':'');
      const value = ok ? encodeURIComponent(val) : '';
      document.cookie = 'afw_'+key+'='+value+ttl;
      if (!ok || !read('afw_first_'+key)) document.cookie = 'afw_first_'+key+'='+value+ttl;
    }
  }
  function update(grants) {
    const old = {...live};
    live.analytics = grants?.analytics === true;
    live.marketing = grants?.marketing === true;
    configure(old);
    campaigns();
    if ((!live.analytics || !c.ga) && (!live.marketing || (!c.pixel && !c.ads))) return;
    emit('page_view',{},live,'page');
    listItems();
    showProduct();
    if (c.cart?.items.length) emit(c.page === 'cart'?'view_cart':'begin_checkout',c.cart,live,'cart');
    if (read('afw_cart_changed')) cartEvents();
    if (c.page === 'receipt' && (live.analytics !== old.analytics || live.marketing !== old.marketing)) {
      const key = new URLSearchParams(location.search).get('key');
      if (key) request({key}).then(r=>purchase(r.purchase)).catch(()=>{});
    }
  }
  document.addEventListener('cookieyes_consent_update',()=>setTimeout(()=>update(cookieYes()),0));
  document.addEventListener('afw:consent',e=>update(e.detail));
  update(window.afwConsent || cookieYes());
})();
