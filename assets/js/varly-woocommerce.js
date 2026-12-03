/**
 * Varly for WordPress, with WooCommerce.
 *
 * 1. Linking orders to visits. On the shop's pages and the cart this keeps the visitor and session
 *    ID in two first-party cookies (_varly_vid, _varly_sid)
 *    for the plugin to save with the order. Only while Varly.ids() gives them, which means with
 *    consent (and never in privacy mode). When it gives nothing (no or withdrawn consent, a visit
 *    left out), the cookies are removed, so a later order isn't linked to the earlier visit.
 *
 *    No timer: the IDs are stored at the moments that matter. When the script loads, the moment the
 *    snippet starts or stops measuring (so right after a visitor accepts or declines in the cookie
 *    banner, also when they go straight to the checkout), when a product is added to the cart, and
 *    when the visitor leaves the page.
 *
 * 2. Add-to-cart events. Each time a product is added to the cart (product page, shop page, blocks),
 *    it sends Varly.track('add_to_cart'), which Varly offers as a goal for A/B tests and funnels. The
 *    snippet itself decides whether anything is sent (consent, tracking on).
 */
;(() => {
  var w = window
  var d = document

  // --- 1. Linking orders to visits ---------------------------------------------------------

  var secure = w.location.protocol === 'https:' ? '; Secure' : ''

  function setCookie(name, value, maxAge) {
    d.cookie =
      name +
      '=' +
      encodeURIComponent(value) +
      '; path=/' +
      (maxAge === null ? '' : '; max-age=' + maxAge) +
      '; SameSite=Lax' +
      secure
  }

  function hasCookie(name) {
    return (' ' + d.cookie).indexOf(' ' + name + '=') !== -1
  }

  function sync() {
    var api = w.Varly && typeof w.Varly.ids === 'function' ? w.Varly : null
    if (!api) {
      // The snippet isn't there (yet): nothing is known, so nothing changes.
      return
    }
    var ids = null
    var state = null
    try {
      // Privacy mode (anonymous in A/B tests without consent): never a cookie. The checkout passes
      // the anonymous ID on without one (see varly-checkout.js).
      state = typeof api.state === 'function' ? api.state() : null
      if (!state || !state.privacy) {
        ids = api.ids()
      }
    } catch (e) {}
    if (ids && ids.visitorId && ids.sessionId) {
      setCookie('_varly_vid', ids.visitorId, 31536000)
      setCookie('_varly_sid', ids.sessionId, null)
    } else if (hasCookie('_varly_vid') || hasCookie('_varly_sid')) {
      setCookie('_varly_vid', '', 0)
      setCookie('_varly_sid', '', 0)
    }
  }

  // The snippet sets window.__varlyStarted when it starts measuring (true), takes part anonymously
  // (false) or stops after a "no" (false). Watching that one property tells us the moment the IDs
  // appear or go, without checking on a timer.
  var started = w.__varlyStarted
  try {
    Object.defineProperty(w, '__varlyStarted', {
      configurable: true,
      enumerable: true,
      get: () => started,
      set: (value) => {
        started = value
        sync()
      },
    })
  } catch (e) {}

  // The visitor's choice passed on by this plugin (WP Consent API and cookie banner plugins): the
  // snippet handles the same event, so look right after it.
  w.addEventListener('varly:consent', () => {
    setTimeout(sync, 0)
  })
  // Leaving the page, for example to the cart or the checkout.
  w.addEventListener('pagehide', sync)

  sync()

  // --- 2. Add-to-cart events -----------------------------------------------------------------

  // One add can raise more than one event (themes and blocks pass it on to each other): count once.
  var lastAdd = 0

  function addedToCart(productId, quantity) {
    // An order may follow soon: make sure the visit is stored.
    sync()
    var now = Date.now()
    if (now - lastAdd < 1000) {
      return
    }
    lastAdd = now
    if (!w.Varly || typeof w.Varly.track !== 'function') {
      return
    }
    var props = {}
    if (productId) {
      props.product_id = String(productId).slice(0, 40)
    }
    var qty = parseInt(quantity, 10)
    if (qty > 0) {
      props.quantity = qty
    }
    try {
      w.Varly.track('add_to_cart', props)
    } catch (e) {}
  }

  // Shop and category pages, and themes that add to the cart without reloading (jQuery event).
  if (w.jQuery) {
    w.jQuery(d.body).on('added_to_cart', (event, fragments, hash, button) => {
      var el = button && button.length ? button[0] : null
      addedToCart(el ? el.getAttribute('data-product_id') : '', el ? el.getAttribute('data-quantity') : '')
    })
  }

  // Product blocks and the mini-cart block.
  d.body.addEventListener('wc-blocks_added_to_cart', () => {
    addedToCart('', '')
  })

  // The product page form, when it reloads the page to add the product.
  w.addEventListener('submit', (event) => {
    var form = event.target
    if (event.defaultPrevented || !form || typeof form.matches !== 'function' || !form.matches('form.cart')) {
      return
    }
    var idField = form.querySelector('[name="add-to-cart"]')
    var qtyField = form.querySelector('[name="quantity"]')
    addedToCart(idField ? idField.value : '', qtyField ? qtyField.value : '')
  })
})()
