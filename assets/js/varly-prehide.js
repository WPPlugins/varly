/**
 * Varly for WordPress: "hide before the page is drawn".
 *
 * Printed in the <head>, before the Varly snippet, only when the site owner chose this in Varly
 * (Settings → A/B testing) and a test is running. window.__varlyPH (set by the plugin, see
 * Varly_Prehide) lists the parts of the page that running A/B tests change. This script keeps only
 * those parts invisible from the first moment, only on the pages where the test runs, until the
 * snippet has loaded: at most 1.5 seconds, also when the snippet never loads (the limit is in the
 * CSS itself). It sets no cookie, stores nothing and sends nothing.
 *
 * Generated from Varly's source (packages/capture/src/prehide.ts); varly-prehide.min.js is the same
 * code, minified, and is what the plugin prints.
 */
"use strict";
(() => {
  var UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
  var NUMERIC_RE = /^\d+$/;
  function normalizePageKey(pathname, rules = [], keepLiteral = []) {
    const path = pathname || "/";
    for (const entry of keepLiteral) {
      if (!entry) continue;
      let matches;
      if (entry.endsWith("*")) {
        const base = entry.slice(0, -1).replace(/\/+$/, "");
        matches = base === "" || path === base || path.startsWith(`${base}/`);
      } else matches = path === entry || path === `${entry}/`;
      if (matches) return path.replace(/\/+$/, "") || "/";
    }
    for (const rule of rules) {
      try {
        const re = new RegExp(rule.pattern);
        if (re.test(path)) {
          const replaced = path.replace(re, rule.replace);
          return replaced === "/" ? "/" : replaced.replace(/\/+$/, "") || "/";
        }
      } catch {
      }
    }
    const segments = path.split("/").filter(Boolean);
    if (segments.length === 0) return "/";
    const normalized = segments.map((seg) => {
      if (UUID_RE.test(seg)) return ":uuid";
      if (NUMERIC_RE.test(seg)) return ":id";
      if (seg.length > 10 && seg.includes("-")) return ":slug";
      return seg;
    });
    return "/" + normalized.join("/");
  }

  function deviceType() {
    const ua = navigator.userAgent;
    if (/iPad|Tablet|PlayBook|Silk/i.test(ua) || /Macintosh/.test(ua) && navigator.maxTouchPoints > 1)
      return "tablet";
    if (/Mobi|Android|iPhone|iPod/i.test(ua)) return "mobile";
    return "desktop";
  }

  var PREHIDE_MS = 1500;
  var PREHIDE_KEY = "__varly_ph";
  var PREHIDE_ID = "varly-ph";
  function prehide(w) {
    try {
      const d = w.document;
      const P = w.__varlyPH || {};
      if (w.Varly) return;
      const cp = w.Shopify && w.Shopify.customerPrivacy;
      if (!P.p && (w.__varlyConsent === false || cp && cp.currentVisitorConsent && cp.currentVisitorConsent().analytics === "no"))
        return;
      const ms = P.ms || PREHIDE_MS;
      let L = null;
      try {
        L = JSON.parse(w.localStorage.getItem(PREHIDE_KEY));
      } catch {
      }
      const own = L && L.t && Date.now() - L.d < 864e5 ? L : null;
      const T = own && (!P.t || own.v === P.v) ? own : P;
      const hide = `{animation:varly-ph 1ms ${ms}ms backwards!important}`;
      let css = "";
      let hit = false;
      if (T.t) {
        const key = normalizePageKey(w.location.pathname, T.r, T.l);
        const dev = deviceType();
        for (const row of T.t)
          if ((!row[0] || row[0] === key) && (!row[2] || row[2].indexOf(dev) >= 0)) {
            hit = true;
            if (row[1] && !/[{}<;@\\]/.test(row[1])) css += row[1] + hide;
          }
      }
      if (P.a && hit) css = `html${hide}`;
      if (!css) return;
      const style = d.createElement("style");
      style.id = PREHIDE_ID;
      style.textContent = `@keyframes varly-ph{from{opacity:0}}${css}`;
      d.head.appendChild(style);
      const off = (e) => {
        if (!e || /\/s\/pk_[\w-]+\.js/.test(e.target.src || "")) {
          style.remove();
          d.removeEventListener("load", off, true);
          d.removeEventListener("error", off, true);
        }
      };
      d.addEventListener("load", off, true);
      d.addEventListener("error", off, true);
      w.requestAnimationFrame(() => w.setTimeout(off, ms + 100));
    } catch {
    }
  }

  prehide(window);
})();
