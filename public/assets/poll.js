/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : poll.js
 *  Description : تحديث المحادثة التلقائي وتفاعل اللوحة
 *  Version     : 2.1.0
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
(function () {
  'use strict';

  // قائمة الجوال الجانبية
  var toggle = document.getElementById('menuToggle');
  var nav = document.getElementById('sideNav');
  if (toggle && nav) {
    toggle.addEventListener('click', function () {
      nav.classList.toggle('open');
    });
  }

  // إرسال الرد باختصار Ctrl+Enter
  document.querySelectorAll('textarea').forEach(function (ta) {
    ta.addEventListener('keydown', function (e) {
      if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && ta.form) {
        ta.form.submit();
      }
    });
  });

  // استطلاع رد المساعد الذكي في الخلفية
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