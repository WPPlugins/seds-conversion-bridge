/* global WPCB_CONFIG, jQuery */
/* SEDS Conversion Bridge v2.1.0 — Universal GA4 dataLayer, GTM, Meta Pixel & Server-Side CAPI */
(function (window, document, $) {
  'use strict';

  var cfg = window.WPCB_CONFIG || {};
  var ready = false, pixelReady = false, gtmReady = false;
  var sent = {}, registered = false;
  window.dataLayer = window.dataLayer || [];

  function uuid() {
    if (window.crypto && window.crypto.randomUUID) {
      return window.crypto.randomUUID();
    }
    return 't' + Date.now().toString(36) + Math.random().toString(36).slice(2, 16);
  }

  function eid(prefix) {
    return 'wpcb_' + String(prefix || 'evt').replace(/[^a-zA-Z0-9_-]/g, '') + '_' + uuid().replace(/[^a-zA-Z0-9_-]/g, '');
  }

  function copy(o) {
    return JSON.parse(JSON.stringify(o || {}));
  }

  function readCookie(name) {
    var escaped = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    var match = document.cookie.match(new RegExp('(?:^|; )' + escaped + '=([^;]*)'));
    return match ? decodeURIComponent(match[1]) : '';
  }

  function writeCookie(name, value, days) {
    var maxAge = (days || 90) * 24 * 60 * 60;
    var secure = window.location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = name + '=' + encodeURIComponent(value) + '; Max-Age=' + maxAge + '; Path=/; SameSite=Lax' + secure;
  }

  function readStorage(key) {
    try { return window.localStorage ? (window.localStorage.getItem(key) || '') : ''; } catch (_e) { return ''; }
  }

  function writeStorage(key, value) {
    try { if (window.localStorage) window.localStorage.setItem(key, value); } catch (_e) { /* ignore */ }
  }

  function validStoredFbc(val) {
    if (!val || !/^fb\.[0-9]+\.([0-9]+)\.[A-Za-z0-9._-]{6,200}$/.test(val)) return '';
    var parts = val.split('.');
    var ts = Number(parts[2]) || 0;
    return (ts > 0 && (Date.now() - ts) < 90 * 24 * 60 * 60 * 1000) ? val : '';
  }

  function ensureVisitorCookies() {
    try {
      if (cfg.captureFbclid) {
        var params = new URLSearchParams(window.location.search);
        var fbclid = params.get('fbclid');
        var curFbc = readCookie('_fbc');
        if (fbclid && /^[A-Za-z0-9._-]{6,200}$/.test(fbclid)) {
          if (!curFbc || curFbc.slice(-(fbclid.length + 1)) !== '.' + fbclid) {
            var freshFbc = 'fb.1.' + Date.now() + '.' + fbclid;
            writeCookie('_fbc', freshFbc, 90);
            writeStorage('wpcb_fbc', freshFbc);
          } else {
            writeStorage('wpcb_fbc', curFbc);
          }
        } else if (!curFbc) {
          var storedFbc = validStoredFbc(readStorage('wpcb_fbc'));
          if (storedFbc) writeCookie('_fbc', storedFbc, 90);
        } else {
          writeStorage('wpcb_fbc', curFbc);
        }
      }
      if (!readCookie('_fbp')) {
        var rand = String(Math.floor(1000000000 + Math.random() * 9000000000));
        writeCookie('_fbp', 'fb.1.' + Date.now() + '.' + rand, 90);
      }
      var curVid = readCookie('_wpcb_vid');
      if (!curVid) {
        var storedVid = readStorage('wpcb_vid');
        var vid = /^[A-Za-z0-9_-]{12,64}$/.test(storedVid) ? storedVid : uuid().replace(/[^a-zA-Z0-9_-]/g, '').slice(0, 48);
        if (vid.length >= 12) {
          writeCookie('_wpcb_vid', vid, 365);
          writeStorage('wpcb_vid', vid);
        }
      } else {
        writeStorage('wpcb_vid', curVid);
      }
    } catch (_e) { /* ignore */ }
  }

  function getPixelIds() {
    if (Array.isArray(cfg.pixelIds) && cfg.pixelIds.length) {
      return cfg.pixelIds.map(String).filter(Boolean);
    }
    return cfg.pixelId ? [String(cfg.pixelId)] : [];
  }

  function isProduct(x) {
    return x && x.item_id != null;
  }

  function cleanItem(item) {
    if (!item) return null;
    var i = copy(item);
    i.quantity = Math.max(1, Number(i.quantity) || 1);
    i.price = Math.max(0, Number(i.price) || 0);
    return i;
  }

  function formatId(rawId, sku) {
    var prefix = String(cfg.productIdPrefix || '');
    if (cfg.useSku && sku) return prefix + String(sku);
    return prefix + String(rawId);
  }

  function payload(items, value, opts) {
    var it = (items || []).map(cleanItem).filter(isProduct);
    var val = typeof value === 'number' && isFinite(value)
      ? value
      : it.reduce(function (sum, i) { return sum + i.price * i.quantity; }, 0);
    var out = {
      currency: cfg.currency || 'USD',
      value: Math.round(val * 100) / 100,
      items: it
    };
    if (opts) {
      Object.keys(opts).forEach(function (k) { out[k] = opts[k]; });
    }
    return out;
  }

  function pixelLoad() {
    var ids = getPixelIds();
    if (pixelReady || !cfg.metaBrowser || !ids.length) return;
    pixelReady = true;
    if (!window.fbq) {
      var f = window.fbq = function () {
        if (f.callMethod) f.callMethod.apply(f, arguments);
        else f.queue.push(arguments);
      };
      if (!window._fbq) window._fbq = f;
      f.push = f;
      f.loaded = true;
      f.version = '2.0';
      f.queue = [];
      var js = document.createElement('script');
      js.async = true;
      js.src = 'https://connect.facebook.net/en_US/fbevents.js';
      document.head.appendChild(js);
    }
    var am = (cfg.advancedMatching && typeof cfg.advancedMatching === 'object' && Object.keys(cfg.advancedMatching).length)
      ? cfg.advancedMatching
      : null;
    ids.forEach(function (id) {
      if (am) window.fbq('init', id, am);
      else window.fbq('init', id);
    });
  }

  function gtmLoad() {
    if (gtmReady || !cfg.gtmId) return;
    gtmReady = true;
    window.dataLayer.push({ 'gtm.start': new Date().getTime(), event: 'gtm.js' });
    var j = document.createElement('script');
    j.async = true;
    j.src = 'https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent(cfg.gtmId);
    document.head.appendChild(j);
  }

  function fbSend(name, data, id) {
    var ids = getPixelIds();
    if (!cfg.metaBrowser || !ids.length || !window.fbq) return;

    var meta = {};
    if (name === 'PageView') {
      meta = {};
    } else if (name === 'Search') {
      meta = { search_string: String((data && data.search_term) || '') };
    } else if (name === 'Lead') {
      meta = {
        content_name: String((data && data.lead_label) || 'Lead'),
        currency: (data && data.currency) || cfg.currency || 'USD',
        value: Number(data && data.value) || 0
      };
    } else if (name === 'ViewContent' && data && data.content_name && !(data.items && data.items.length)) {
      meta = {
        content_type: 'article',
        content_ids: data.content_id ? [String(data.content_id)] : [],
        content_name: String(data.content_name)
      };
    } else {
      var items = (data && data.items) || [];
      meta = {
        content_ids: items.map(function (x) { return String(x.item_id); }),
        content_type: 'product',
        contents: items.map(function (x) {
          return {
            id: String(x.item_id),
            quantity: Number(x.quantity) || 1,
            item_price: Number(x.price) || 0
          };
        }),
        value: Number(data && data.value) || 0,
        currency: (data && data.currency) || cfg.currency || 'USD',
        num_items: items.reduce(function (s, x) { return s + (Number(x.quantity) || 1); }, 0)
      };
      if (data && data.transaction_id) {
        meta.order_id = String(data.transaction_id);
      }
    }

    if (ids.length === 1) {
      window.fbq('track', name, meta, { eventID: id });
    } else {
      ids.forEach(function (pixelId) {
        window.fbq('trackSingle', pixelId, name, meta, { eventID: id });
      });
    }
  }

  function serverSend(name, id, extra) {
    if (name !== 'PageView' && name !== 'ViewContent' && name !== 'Search') return;
    var allowed = (name === 'PageView') ? cfg.metaCapi : cfg.metaServerFunnel;
    if (!allowed || !cfg.restUrl || !window.fetch) return;

    var body = {
      event_name: name,
      event_id: id,
      page_url: window.location.href,
      fbp: readCookie('_fbp'),
      fbc: readCookie('_fbc') || validStoredFbc(readStorage('wpcb_fbc')),
      vid: readCookie('_wpcb_vid') || readStorage('wpcb_vid')
    };
    if (extra) {
      if (extra.productId) body.product_id = Number(extra.productId) || 0;
      if (extra.searchTerm) body.search_term = String(extra.searchTerm);
      if (extra.contentId) body.content_id = Number(extra.contentId) || 0;
    }

    window.fetch(String(cfg.restUrl), {
      method: 'POST',
      credentials: 'same-origin',
      keepalive: true,
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).catch(function () { /* never disrupt customer UX */ });
  }

  function emit(gaName, data, metaName, id, serverExtra) {
    id = id || eid(gaName);
    if (sent[id]) return id;
    sent[id] = true;
    data = copy(data);

    // Clear prior ecommerce object before every new ecommerce event (GA4 spec).
    if (data && data.items) {
      window.dataLayer.push({ ecommerce: null });
      window.dataLayer.push({
        event: gaName,
        ecommerce: data,
        wpcb_event_id: id,
        wpcb_meta_event_name: metaName || ''
      });
    } else {
      var dlObj = copy(data);
      dlObj.event = gaName;
      dlObj.wpcb_event_id = id;
      dlObj.wpcb_meta_event_name = metaName || '';
      window.dataLayer.push(dlObj);
    }

    if (metaName) {
      fbSend(metaName, data, id);
      if (metaName === 'ViewContent' || metaName === 'Search') {
        serverSend(metaName, id, serverExtra || {});
      }
    }
    return id;
  }

  function emitPageView() {
    var id = eid('page');
    window.dataLayer.push({
      event: 'wpcb_page_view',
      page_location: window.location.href,
      page_title: document.title || '',
      wpcb_event_id: id,
      wpcb_meta_event_name: 'PageView'
    });
    fbSend('PageView', {}, id);
    serverSend('PageView', id, {});
  }

  function initialContext() {
    if (registered) return;
    registered = true;
    var c = cfg.context || {};

    if (c.type === 'product' && c.product) {
      var item = cleanItem(c.product);
      var pid = item.wp_product_id || item.nb_product_id || 0;
      emit('view_item', payload([item]), 'ViewContent', null, { productId: pid, quantity: 1 });
    } else if (c.type === 'checkout' && c.ecommerce && (c.ecommerce.items || []).length) {
      var items = c.ecommerce.items || [];
      emit('begin_checkout', payload(items, Number(c.ecommerce.value)), 'InitiateCheckout', c.event_id ? String(c.event_id) : null, {});
    } else if (c.type === 'cart' && c.ecommerce) {
      emit('view_cart', payload(c.ecommerce.items || [], Number(c.ecommerce.value)), '', null, {});
    } else if (c.type === 'search') {
      var term = String(c.term || '');
      emit('search', { search_term: term }, 'Search', null, { searchTerm: term });
    } else if (c.type === 'listing') {
      window.dataLayer.push({
        event: 'view_item_list',
        item_list_name: String(c.list_name || '')
      });
    } else if (c.type === 'content' && c.content && cfg.trackPostView) {
      emit('view_content', {
        content_id: c.content.content_id,
        content_name: c.content.content_name,
        content_type: c.content.content_type
      }, 'ViewContent', null, {
        contentId: c.content.content_id,
        contentName: c.content.content_name
      });
    } else if (c.type === 'purchase' && c.ecommerce && c.event_id) {
      var o = c.ecommerce;
      emit('purchase', payload(o.items || [], Number(o.value), {
        transaction_id: o.transaction_id,
        shipping: o.shipping,
        tax: o.tax,
        coupon: o.coupon || ''
      }), 'Purchase', String(c.event_id), {});
    }

    (cfg.pendingCart || []).forEach(function (p) {
      if (!p || !p.item) return;
      var pid = p.item.wp_product_id || p.item.nb_product_id || 0;
      emit('add_to_cart', payload([p.item]), 'AddToCart', p.eventId || null, {
        productId: pid,
        quantity: p.item.quantity || 1
      });
    });
  }

  // Classic WooCommerce DOM helpers (compatible with Storefront, Astra, Kadence, Flatsome, WoodMart, Elementor, etc.)
  function qtyOf(button) {
    var form = button && button.closest ? button.closest('form') : null;
    if (form) {
      var q = form.querySelector('input.qty, input[name="quantity"]');
      if (q) return Math.max(1, Number(q.value) || 1);
    }
    return Math.max(1, Number(button && (button.getAttribute('data-quantity') || button.value)) || 1);
  }

  function productFrom(button) {
    if (!button) return 0;
    var form = button.closest ? button.closest('form') : null;
    var varInput = form && form.querySelector('input[name="variation_id"]');
    var variation = varInput ? Number(varInput.value) : 0;
    var base = Number(
      button.getAttribute('data-product_id') ||
      (form && form.querySelector('[name="add-to-cart"]') && form.querySelector('[name="add-to-cart"]').value)
    ) || 0;
    return variation || base;
  }

  function cardDetails(button) {
    var card = button && button.closest
      ? button.closest('li.product, .product, .wc-block-grid__product, .wd-product, .product-grid-item, .product-small')
      : null;
    if (!card) return { name: '', price: 0, sku: '' };
    var title = card.querySelector('.woocommerce-loop-product__title, .wc-block-grid__product-title, .wd-entities-title a, .product-title a, h2, h3');
    var priceEl = card.querySelector('.price ins .woocommerce-Price-amount, .price ins bdi, .price .woocommerce-Price-amount, .price bdi');
    if (!priceEl) {
      var list = card.querySelectorAll('.price bdi, .price .amount');
      priceEl = list.length ? list[list.length - 1] : null;
    }
    var text = priceEl ? (priceEl.textContent || '').replace(/[^\d.,]/g, '') : '0';
    if (/,\d{1,2}$/.test(text)) {
      text = text.replace(/\./g, '').replace(',', '.');
    } else {
      text = text.replace(/,/g, '');
    }
    return {
      name: title ? title.textContent.trim() : '',
      price: Number(text) || 0,
      sku: button.getAttribute('data-product_sku') || ''
    };
  }

  function parseAtcFragment(fragments) {
    if (!fragments || typeof fragments !== 'object') return null;
    var html = fragments['span.wpcb-atc-meta'];
    if (!html || typeof html !== 'string') return null;
    try {
      var div = document.createElement('div');
      div.innerHTML = html;
      var span = div.querySelector('[data-wpcb-atc]');
      if (!span) return null;
      return JSON.parse(span.getAttribute('data-wpcb-atc') || 'null');
    } catch (_e) {
      return null;
    }
  }

  function addFromButton(button, fragments) {
    var serverAtc = parseAtcFragment(fragments);
    var serverId = serverAtc && serverAtc.eventId ? String(serverAtc.eventId) : null;
    if (!button && serverAtc && serverAtc.item) {
      emit('add_to_cart', payload([serverAtc.item]), 'AddToCart', serverId, {});
      return;
    }
    if (!button) return;
    var id = productFrom(button);
    var quantity = qtyOf(button);
    if (!id) return;

    var form = button.closest ? button.closest('form') : null;
    var context = cfg.context || {};
    var details = cardDetails(button);
    var ctxPid = context.product ? Number(context.product.wp_product_id || context.product.nb_product_id || 0) : 0;

    var item = (context.product && (ctxPid === id || ctxPid === Number(button.getAttribute('data-product_id'))))
      ? copy(context.product)
      : {
          item_id: formatId(id, details.sku),
          item_name: button.getAttribute('data-product_name') || details.name,
          price: details.price,
          quantity: quantity,
          wp_product_id: id
        };

    if (form && form.__wpcbVariation) {
      var v = form.__wpcbVariation;
      item.wp_product_id = Number(v.variation_id) || id;
      item.item_id = formatId(item.wp_product_id, v.sku);
      item.price = Number(v.display_price) || Number(item.price) || 0;
      var attrs = v.attributes || {};
      item.item_variant = Object.keys(attrs).sort().map(function (k) { return attrs[k]; }).join(' / ');
    }
    item.quantity = quantity;

    emit('add_to_cart', payload([item]), 'AddToCart', serverId, {});
  }

  // WooCommerce Blocks (Store API) fetch interceptor for Block Cart, Block Checkout & All-Products Blocks.
  function installWooBlocksInterceptor() {
    if (!cfg.wooActive || !window.fetch || window.__wpcbFetchWrapped) return;
    window.__wpcbFetchWrapped = true;
    var origFetch = window.fetch;

    window.fetch = function (input, init) {
      var url = typeof input === 'string' ? input : (input && input.url ? input.url : '');
      var method = ((init && init.method) || (input && input.method) || 'GET').toUpperCase();
      var reqBody = init && typeof init.body === 'string' ? init.body : '';
      var apiEventId = null;

      if (method === 'POST' && url && url.indexOf('/wc/store/') !== -1 && url.indexOf('/checkout') !== -1) {
        apiEventId = eid('add_payment_info');
        init = init || {};
        if (init.headers && typeof init.headers.append === 'function') {
          init.headers.append('X-WPCB-API-Event-Id', apiEventId);
        } else {
          var nextHeaders = copy(init.headers || {});
          nextHeaders['X-WPCB-API-Event-Id'] = apiEventId;
          init.headers = nextHeaders;
        }
      }

      var promise = origFetch.call(this, input, init);
      if (method !== 'POST' || !url || url.indexOf('/wc/store/') === -1) {
        return promise;
      }

      promise.then(function (res) {
        if (!res || !res.ok) return;
        var serverAtcId = res.headers ? res.headers.get('X-WPCB-Event-Id') : null;
        var clone = res.clone();
        clone.json().then(function (json) {
          if (!json || typeof json !== 'object') return;
          if (url.indexOf('/cart/add-item') !== -1) {
            var parsedReq = {};
            try { parsedReq = reqBody ? JSON.parse(reqBody) : {}; } catch (_e) {}
            var targetId = Number(parsedReq.id) || 0;
            var addedQty = Math.max(1, Number(parsedReq.quantity) || 1);
            var matched = null;
            if (Array.isArray(json.items)) {
              for (var i = json.items.length - 1; i >= 0; i--) {
                if (!targetId || Number(json.items[i].id) === targetId) {
                  matched = json.items[i];
                  break;
                }
              }
            }
            if (matched) {
              var minor = (matched.prices && matched.prices.currency_minor_unit != null) ? Number(matched.prices.currency_minor_unit) : 2;
              var divisor = Math.pow(10, minor);
              var unitPrice = matched.prices && matched.prices.price ? (Number(matched.prices.price) / divisor) : 0;
              var blockItem = {
                item_id: formatId(matched.id, matched.sku),
                item_name: matched.name || '',
                price: unitPrice,
                quantity: addedQty,
                wp_product_id: Number(matched.id) || targetId
              };
              emit('add_to_cart', payload([blockItem]), 'AddToCart', serverAtcId || null, {});
            }
          } else if (url.indexOf('/cart/remove-item') !== -1) {
            var parsedRemove = {};
            try { parsedRemove = reqBody ? JSON.parse(reqBody) : {}; } catch (_e2) {}
            emit('remove_from_cart', payload([{
              item_id: String(parsedRemove.key || 'item'),
              item_name: 'Cart item',
              price: 0,
              quantity: 1
            }]), '', null, {});
          } else if (url.indexOf('/checkout') !== -1 && Array.isArray(json.items)) {
            var ctx = cfg.context || {};
            if (ctx.ecommerce && Array.isArray(ctx.ecommerce.items) && ctx.ecommerce.items.length) {
              emit('add_payment_info', payload(ctx.ecommerce.items, Number(ctx.ecommerce.value)), 'AddPaymentInfo', apiEventId, {});
            }
          }
        }).catch(function () {});
      }).catch(function () {});

      return promise;
    };
  }

  function injectHiddenInput(form, name, val) {
    if (!form || !form.querySelector) return;
    var input = form.querySelector('input[name="' + name + '"]');
    if (!input) {
      input = document.createElement('input');
      input.type = 'hidden';
      input.name = name;
      form.appendChild(input);
    }
    input.value = val;
  }

  // Universal Lead tracking (major WordPress form plugins + custom selectors).
  function emitLead(label, id) {
    id = id || eid('lead');
    emit('generate_lead', {
      currency: cfg.currency || 'USD',
      value: 0,
      lead_label: String(label || 'Form Submission')
    }, 'Lead', id, {});
  }

  function installLeadTracking() {
    if (cfg.trackFormsLead) {
      document.addEventListener('submit', function (e) {
        var form = e.target;
        if (form && form.matches && form.matches('.wpcf7-form, .wpforms-form, .elementor-form, .frm-fluent-form, .gform_wrapper form')) {
          var lid = eid('lead');
          form.__wpcbLeadId = lid;
          injectHiddenInput(form, 'wpcb_lead_eid', lid);
        }
      }, true);

      document.addEventListener('wpcf7mailsent', function (e) {
        var f = e && e.target;
        emitLead('CF7 #' + ((e && e.detail && e.detail.contactFormId) || 'form'), f && f.__wpcbLeadId);
      });
      document.addEventListener('wpformsAjaxSubmitSuccess', function (e) {
        var f = e && e.target;
        var formId = f && f.getAttribute ? f.getAttribute('data-formid') : 'wpforms';
        emitLead('WPForms #' + formId, f && f.__wpcbLeadId);
      });
      if ($ && $.fn) {
        $(document).on('submit_success', '.elementor-form', function () {
          emitLead('Elementor Form', this.__wpcbLeadId);
        });
        $(document).on('fluentform_submission_success', function (_e, data) {
          var f = data && data.form && data.form[0];
          emitLead('Fluent Form', f && f.__wpcbLeadId);
        });
        $(document).on('gform_confirmation_loaded', function (_e, formId) {
          emitLead('Gravity Form #' + (formId || 'form'));
        });
        $(document).on('nfFormSubmitResponse', function () {
          emitLead('Ninja Form');
        });
      }
    }

    var selectors = String(cfg.leadSelectors || '').trim();
    if (selectors) {
      document.addEventListener('click', function (e) {
        var target = e.target && e.target.closest ? e.target.closest(selectors) : null;
        if (target && target.tagName !== 'FORM') {
          var label = (target.getAttribute('data-lead-label') || target.textContent || target.getAttribute('href') || 'CTA Click').trim().slice(0, 80);
          emitLead(label);
        }
      });
      document.addEventListener('submit', function (e) {
        var form = e.target && e.target.matches && e.target.matches(selectors) ? e.target : null;
        if (form) {
          emitLead(form.getAttribute('data-lead-label') || form.getAttribute('id') || 'Custom Form', form.__wpcbLeadId);
        }
      });
    }
  }

  function installWooClassicHooks() {
    if (!cfg.wooActive || !$ || !$.fn) return;

    $(document.body).on('found_variation', 'form.variations_form', function (_event, variation) {
      this.__wpcbVariation = variation;
    });
    $(document.body).on('reset_data hide_variation', 'form.variations_form', function () {
      this.__wpcbVariation = null;
    });
    $(document.body).on('added_to_cart', function (_event, fragments, _hash, $button) {
      addFromButton($button && $button.length ? $button[0] : null, fragments);
    });

    var lastRemoved = null;
    $(document.body).on('click', '.woocommerce-cart-form a.remove, .widget_shopping_cart a.remove', function () {
      lastRemoved = {
        id: Number(this.getAttribute('data-product_id')) || 0,
        name: this.getAttribute('aria-label') || '',
        qty: 1
      };
    });
    $(document.body).on('removed_from_cart', function () {
      if (!lastRemoved || !lastRemoved.id) return;
      emit('remove_from_cart', payload([{
        item_id: formatId(lastRemoved.id, ''),
        item_name: lastRemoved.name,
        price: 0,
        quantity: lastRemoved.qty,
        wp_product_id: lastRemoved.id
      }]), '', null, {});
      lastRemoved = null;
    });

    var paymentSent = false;
    $(document.body).on('checkout_place_order', function () {
      if (paymentSent) return true;
      paymentSent = true;
      var apiId = eid('add_payment_info');
      var form = document.querySelector('form.checkout');
      injectHiddenInput(form, 'wpcb_api_event_id', apiId);
      var c = cfg.context || {};
      if (c.type === 'checkout' && c.ecommerce && (c.ecommerce.items || []).length) {
        emit('add_payment_info', payload(c.ecommerce.items, Number(c.ecommerce.value)), 'AddPaymentInfo', apiId, {});
      }
      return true;
    });
  }

  function activate() {
    if (ready) return;
    ready = true;
    ensureVisitorCookies();
    pixelLoad();
    gtmLoad();
    emitPageView();
    initialContext();
    installWooBlocksInterceptor();
    installWooClassicHooks();
    installLeadTracking();
  }

  window.WPConversionBridge = {
    pushCustomEvent: function (name, data, metaEventName) {
      if (!/^[a-zA-Z][a-zA-Z0-9_]{0,60}$/.test(name)) return false;
      var id = eid(name);
      var dlObj = { event: name, wpcb_data: copy(data || {}), wpcb_event_id: id };
      window.dataLayer.push(dlObj);
      if (metaEventName && cfg.metaBrowser && window.fbq) {
        getPixelIds().forEach(function (pid) {
          window.fbq('trackSingleCustom', pid, String(metaEventName), copy(data || {}), { eventID: id });
        });
      }
      return id;
    },
    trackLead: function (label) {
      emitLead(label || 'Manual Lead');
    },
    debug: function () {
      return {
        pixelIds: getPixelIds(),
        metaBrowserEnabled: !!cfg.metaBrowser,
        metaCapiEnabled: !!cfg.metaCapi,
        gtmId: cfg.gtmId || '',
        fbqLoaded: !!(window.fbq && window.fbq.callMethod),
        fbp: readCookie('_fbp'),
        fbc: readCookie('_fbc'),
        vid: readCookie('_wpcb_vid'),
        advancedMatchingKeys: cfg.advancedMatching ? Object.keys(cfg.advancedMatching) : [],
        dataLayerEvents: (window.dataLayer || []).filter(function (x) { return x && x.event; }).map(function (x) { return x.event; })
      };
    }
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', activate);
  } else {
    activate();
  }
})(window, document, window.jQuery);
