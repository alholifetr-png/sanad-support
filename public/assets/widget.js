/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : widget.js
 *  Description : سكربت تضمين الودجت في مواقع العملاء
 *  Version     : 3.0.7
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
(function () {
  'use strict';

  var script = document.currentScript || document.querySelector('script[src*="widget.js"]');
  if (!script) return;

  var srcUrl;
  try {
    srcUrl = new URL(script.src, window.location.href);
  } catch (e) {
    return;
  }

  var baseOrigin = srcUrl.origin;
  var basePath = srcUrl.pathname.replace(/\/assets\/widget\.js.*$/i, '');
  var tenant = (script.getAttribute('data-tenant') || '').replace(/[^a-z0-9_-]/gi, '');
  var widgetUrl = baseOrigin + basePath + '/widget.php' + (tenant ? '?t=' + tenant : '');
  var identity = script.getAttribute('data-identity') || '';
  var guestName = script.getAttribute('data-name') || '';

  var box = document.createElement('div');
  Object.assign(box.style, {
    position: 'fixed',
    bottom: '84px',
    left: '20px',
    width: 'min(370px, calc(100vw - 24px))',
    height: 'min(540px, calc(100vh - 110px))',
    borderRadius: '14px',
    overflow: 'hidden',
    boxShadow: '0 12px 36px rgba(15,23,42,.22)',
    border: '1px solid #d9e0ee',
    background: '#fff',
    zIndex: '2147483000',
    display: 'none'
  });

  var iframe = document.createElement('iframe');
  iframe.src = widgetUrl;
  iframe.title = 'مركز الدعم';
  iframe.setAttribute('allow', 'clipboard-write');
  Object.assign(iframe.style, {
    width: '100%',
    height: '100%',
    border: '0',
    display: 'block'
  });
  box.appendChild(iframe);

  var btn = document.createElement('button');
  btn.type = 'button';
  btn.setAttribute('aria-label', 'فتح محادثة الدعم الفني');
  btn.textContent = '💬 الدعم الفني';
  Object.assign(btn.style, {
    position: 'fixed',
    bottom: '20px',
    left: '20px',
    background: '#0f6e68',
    color: '#fff',
    border: '0',
    borderRadius: '999px',
    padding: '12px 20px',
    font: '600 14px/1.2 system-ui, Tahoma, sans-serif',
    cursor: 'pointer',
    boxShadow: '0 6px 20px rgba(15,110,104,.35)',
    zIndex: '2147483001'
  });

  var open = false;
  btn.addEventListener('click', function () {
    open = !open;
    box.style.display = open ? 'block' : 'none';
    btn.textContent = open ? '✕ إغلاق' : '💬 الدعم الفني';
  });

  window.addEventListener('message', function (ev) {
    if (ev.origin !== baseOrigin || ev.source !== iframe.contentWindow) return;
    if (ev.data && ev.data.type === 'sanad:ready') {
      iframe.contentWindow.postMessage(
        { type: 'sanad:init', identity: identity, name: guestName },
        baseOrigin
      );
    }
  });

  function mount() {
    if (box.parentNode) return;
    document.body.appendChild(box);
    document.body.appendChild(btn);
  }
  document.addEventListener('DOMContentLoaded', mount);
  if (document.readyState !== 'loading' && document.body) mount();
})();