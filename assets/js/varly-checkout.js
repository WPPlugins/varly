/**
 * Varly for WordPress, with WooCommerce: the checkout page.
 *
 * The Varly snippet runs here too, unless the site leaves the checkout out. Either way, this script
 * hands the visit over with the order, when the page loads and again when the visitor places it:
 *
 * 1. Privacy mode (a setting of the site in Varly, off by default). Visitors who haven't accepted
 *    cookies take part in A/B tests anonymously: a random ID in the browser's local storage
 *    (_varly_anon), no cookie. This script puts that ID in the checkout request itself: a hidden
 *    field in the classic checkout, extension data in the block checkout. No cookie is written.
 *    Only for a visitor who is in a running test, and never when the browser sends Do Not Track or
 *    Global Privacy Control, when the visitor accepted cookies (then the cookies of the plugin
 *    count), or when this browser is left out of Varly's measurements.
 *
 * 2. If the Varly snippet is on this page (the default), the visitor and session ID in
 *    the plugin's two cookies follow Varly.ids(), as on other pages.
 */
;(() => {
  var w = window
  var d = document

  var FIELD = 'varly_anon'
  // As the snippet: an anonymous ID is used for 13 months at most.
  var MAX_AGE_MS = 395 * 24 * 60 * 60 * 1000
  var secure = w.location.protocol === 'https:' ? '; Secure' : ''
  /** Did this script give the block checkout an ID? Only then is there something to take back. */
  var given = false

  function hasCookie(name) {
    return (' ' + d.cookie).indexOf(' ' + name + '=') !== -1
  }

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

  /** Do Not Track or Global Privacy Control: never anonymous. */
  function optedOut() {
    var nav = w.navigator || {}
    return nav.globalPrivacyControl === true || nav.doNotTrack === '1' || w.doNotTrack === '1'
  }

  /** The anonymous ID of a visitor in privacy mode who is in a running test, or ''. Only reads. */
  function anonymousId() {
    var record = null
    var now = Date.now()
    try {
      // A visitor who accepted has Varly's cookies; the plugin's own cookies then say which visit.
      if (optedOut() || hasCookie('_varly_id') || hasCookie('_varly_vid')) {
        return ''
      }
      if (w.localStorage.getItem('varly_excluded') === '1') {
        return ''
      }
      record = JSON.parse(w.localStorage.getItem('_varly_anon') || 'null')
      if (
        record &&
        typeof record.id === 'string' &&
        /^[A-Za-z0-9_-]{8,64}$/.test(record.id) &&
        typeof record.t === 'number' &&
        record.t <= now &&
        now - record.t < MAX_AGE_MS &&
        Array.isArray(record.x) &&
        record.x.length > 0
      ) {
        return record.id
      }
    } catch (e) {}
    return ''
  }

  function handOver() {
    // 2. The snippet on this page after all: the cookies follow Varly.ids().
    var api = w.Varly && typeof w.Varly.ids === 'function' ? w.Varly : null
    var ids = null
    // 1. Privacy mode: the anonymous ID in the checkout request.
    var id = anonymousId()
    var form = d.querySelector('form.checkout')
    var field = form ? form.querySelector('[name="' + FIELD + '"]') : null
    var blocks = w.wc && w.wc.wcBlocksData
    var actions = null
    var set = null

    if (api) {
      try {
        ids = api.ids()
      } catch (e) {}
      if (ids && ids.visitorId && ids.sessionId) {
        setCookie('_varly_vid', ids.visitorId, 31536000)
        setCookie('_varly_sid', ids.sessionId, null)
      } else if (hasCookie('_varly_vid') || hasCookie('_varly_sid')) {
        setCookie('_varly_vid', '', 0)
        setCookie('_varly_sid', '', 0)
      }
    }

    // Classic checkout: a hidden field in the checkout form.
    if (form && id && !field) {
      field = d.createElement('input')
      field.type = 'hidden'
      field.name = FIELD
      form.appendChild(field)
    }
    if (field) {
      field.value = id
    }
    // Block checkout: extension data of the checkout request.
    try {
      actions = blocks && w.wp && w.wp.data ? w.wp.data.dispatch(blocks.CHECKOUT_STORE_KEY) : null
      set = actions && (actions.setExtensionData || actions.__internalSetExtensionData)
      if (set && (id || given)) {
        set('varly', { anon: id }, true)
        given = id !== ''
      }
    } catch (e) {}
  }

  // Placing the order: the classic checkout submits its form, the block checkout has a button.
  d.addEventListener('submit', handOver, true)
  d.addEventListener(
    'click',
    (event) => {
      var target = event.target
      if (
        target &&
        typeof target.closest === 'function' &&
        target.closest('.wc-block-components-checkout-place-order-button, #place_order')
      ) {
        handOver()
      }
    },
    true,
  )
  // The checkout page has loaded (the block checkout builds its form after the page arrives).
  if (d.readyState !== 'complete') {
    w.addEventListener('load', handOver)
  }
  handOver()
})()
