/**
 * Varly for WordPress: passes the visitor's choice in the site's cookie banner on to the Varly
 * snippet (Varly.consent). Varly never shows a banner of its own.
 *
 * The plugin prints this script in the <head>, before the snippet, so a returning visitor's stored
 * choice is known the moment the snippet starts: no waiting for the banner's own script, and no
 * flicker in an A/B test. It only reads; it never writes a cookie or changes the banner.
 *
 * window.varlyConsentBridge.tools lists what is active on this site (set by the plugin):
 * - complianz: Complianz, the cookie for the category "statistics".
 * - cookieyes: CookieYes, the category "analytics" in its consent cookie.
 * - cookielawinfo: CookieYes with its older banner (before version 3): the cookie
 *              "viewed_cookie_policy" says whether the visitor chose, and
 *              "cookielawinfo-checkbox-analytics" what they chose for the category "analytics".
 * - borlabs:   Borlabs Cookie, a service with the ID "varly" (through Borlabs' own JavaScript API).
 * - wpconsent: the WP Consent API, the category "statistics". Only when a banner works through it
 *              (it sets a consent type, or has stored a choice): without one, the API says
 *              "allowed" for everything, and Varly should then follow its own consent setting.
 *
 * The snippet uses this when the site's consent banner setting in Varly is "Detect automatically"
 * (and the banner gives no Google Consent Mode choice) or "Other (custom code)".
 */
;(() => {
  var w = window
  var d = document
  var config = w.varlyConsentBridge || {}
  var tools = config.tools || []

  function cookie(name) {
    var parts = ('; ' + d.cookie).split('; ' + name + '=')
    return parts.length > 1 ? decodeURIComponent(parts[1].split(';')[0]) : null
  }

  // Each reader gives true (allowed), false (declined) or null (no choice yet).
  var readers = {
    complianz: () => {
      var value = cookie((config.complianz || 'cmplz_') + 'statistics')
      if (value === 'allow' || value === 'deny') {
        return value === 'allow'
      }
      // No stored choice: allowed only where Complianz itself asks no consent (opt-out regions).
      return w.complianz && w.complianz.consenttype === 'optout' ? true : null
    },
    cookieyes: () => {
      var value = cookie('cookieyes-consent')
      if (!value) {
        return null
      }
      if (/(^|,)analytics:yes(,|$)/.test(value)) {
        return true
      }
      // "action:yes": the visitor chose. Before that, "analytics:no" only means "not yet".
      return /(^|,)action:yes(,|$)/.test(value) ? false : null
    },
    cookielawinfo: () => {
      var viewed = cookie('viewed_cookie_policy')
      if (viewed !== 'yes' && viewed !== 'no') {
        return null
      }
      // "Reject" stores "no". After "Accept" the category counts; a site without that category
      // has only the one answer.
      return viewed === 'yes' && cookie('cookielawinfo-checkbox-analytics') !== 'no'
    },
    borlabs: () => {
      var consents = w.BorlabsCookie && w.BorlabsCookie.Consents
      return consents && typeof consents.hasConsent === 'function'
        ? consents.hasConsent('varly') === true
        : null
    },
    wpconsent: () => {
      var value = null
      if (typeof w.wp_has_consent === 'function' && (w.wp_consent_type || w.wp_fallback_consent_type)) {
        return w.wp_has_consent('statistics') === true
      }
      // The API's own script hasn't loaded yet: the choice a banner stored through it.
      value = cookie((config.wpconsent || 'wp_consent') + '_statistics')
      return value === 'allow' || value === 'deny' ? value === 'allow' : null
    },
  }

  function tell(granted) {
    if (w.Varly && typeof w.Varly.consent === 'function') {
      w.Varly.consent(granted)
      return
    }
    // The snippet is still loading: it reads this value when it starts.
    w.__varlyConsent = granted
    try {
      w.dispatchEvent(new CustomEvent('varly:consent', { detail: { granted: granted } }))
    } catch (e) {}
  }

  function sync() {
    var granted = null
    var i = 0
    for (i = 0; i < tools.length && granted === null; i++) {
      try {
        granted = readers[tools[i]] ? readers[tools[i]]() : null
      } catch (e) {}
    }
    if (granted !== null && w.__varlyConsent !== granted) {
      tell(granted)
    }
  }

  // Some banners raise their event just before they store the choice: look now and right after.
  function changed() {
    sync()
    setTimeout(sync, 0)
    // The older CookieYes banner stores the choice a moment after the click.
    if (tools.indexOf('cookielawinfo') > -1) {
      setTimeout(sync, 400)
    }
  }

  var events = {
    complianz: ['cmplz_status_change', 'cmplz_fire_categories', 'cmplz_revoke'],
    cookieyes: ['cookieyes_consent_update'],
    // The older CookieYes banner raises no event: look after every click (the banner's buttons).
    cookielawinfo: ['click'],
    borlabs: ['borlabs-cookie-consent-saved', 'borlabs-cookie-after-init'],
    wpconsent: ['wp_listen_for_consent_change', 'wp_consent_type_defined'],
  }
  tools.forEach((tool) => {
    ;(events[tool] || []).forEach((name) => {
      // Complianz, CookieYes and the WP Consent API raise their events on document, Borlabs on window.
      ;(tool === 'borlabs' ? w : d).addEventListener(name, changed)
    })
  })
  // The banner's own script has loaded by now (opt-out regions, Borlabs, the WP Consent API).
  d.addEventListener('DOMContentLoaded', sync)
  w.addEventListener('load', sync)
  sync()
})()
