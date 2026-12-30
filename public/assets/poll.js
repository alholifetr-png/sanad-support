/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : poll.js
 *  Description : تحديث المحادثة التلقائي وتفاعل اللوحة ورسم باركود 2FA
 *  Version     : 3.0.8
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
(function () {
  'use strict';

  var toggle = document.getElementById('menuToggle');
  var nav = document.getElementById('sideNav');
  if (toggle && nav) {
    toggle.addEventListener('click', function () {
      nav.classList.toggle('open');
    });
  }

  // رسم باركود المصادقة الثنائية محلياً على Canvas
  var qrBox = document.querySelector('#totpQr, #pairQr');
  if (qrBox && typeof window.qrcode === 'function') {
    var uri = qrBox.getAttribute('data-uri') || '';
    if (uri) {
      var qr = window.qrcode(0, 'M');
      qr.addData(uri);
      qr.make();
      var count = qr.getModuleCount();
      var scale = 5;
      var pad = 16;
      var size = count * scale + pad * 2;
      var canvas = document.createElement('canvas');
      canvas.width = size;
      canvas.height = size;
      var ctx = canvas.getContext('2d');
      ctx.fillStyle = '#ffffff';
      ctx.fillRect(0, 0, size, size);
      ctx.fillStyle = '#000000';
      for (var r = 0; r < count; r++) {
        for (var c = 0; c < count; c++) {
          if (qr.isDark(r, c)) {
            ctx.fillRect(pad + c * scale, pad + r * scale, scale, scale);
          }
        }
      }
      qrBox.appendChild(canvas);
    }
  }

  document.querySelectorAll('textarea').forEach(function (ta) {
    ta.addEventListener('keydown', function (e) {
      if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && ta.form) {
        ta.form.submit();
      }
    });
  });

  var box = document.querySelector('[data-poll]');
  if (!box) return;

  var url = box.getAttribute('data-poll');
  var last = parseInt(box.getAttribute('data-last') || '0', 10);
  var tries = 0;

  function check() {
    if (tries++ > 120) return;
    fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d) return;
        if (d.last > last || !d.pending) {
          window.location.reload();
          return;
        }
        setTimeout(check, 2500);
      })
      .catch(function () {
        setTimeout(check, 4000);
      });
  }

  setTimeout(check, 2000);
})();