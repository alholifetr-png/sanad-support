/*
 *  Sanad | سَنَد
 *  --------------------------------------------------------------
 *  File        : assistant.js
 *  Description : المساعد العائم داخل اللوحة
 *  Version     : 3.0.3
 *  Author      : خضر الحليفي — https://alrase.site
 *  Copyright   : © alrase.site — جميع الحقوق محفوظة
 *  ==============================================================
 */
(function () {
  'use strict';
  var root = document.getElementById('assistant');
  if (!root) return;
  var btn = root.querySelector('.as-btn'), panel = root.querySelector('.as-panel');
  var log = root.querySelector('.as-log'), form = root.querySelector('form');
  var input = form.querySelector('input[name=message]'), send = form.querySelector('button');

  function add(cls, text) {
    var p = document.createElement('p');
    p.className = 'as-msg ' + cls;
    p.textContent = text;
    log.appendChild(p);
    log.scrollTop = log.scrollHeight;
    return p;
  }
  function toggle(open) {
    panel.hidden = !open;
    btn.setAttribute('aria-expanded', String(open));
    if (open) input.focus();
  }
  btn.addEventListener('click', function () { toggle(panel.hidden); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !panel.hidden) toggle(false); });

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var text = input.value.trim();
    if (!text || send.disabled) return;
    var data = new FormData(form);
    add('me', text);
    input.value = '';
    send.disabled = true;
    var wait = add('bot', 'يكتب…');
    fetch('?p=assistant', { method: 'POST', body: data, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) { wait.textContent = d.reply || d.error; })
      .catch(function () { wait.textContent = 'تعذر الاتصال. حدّث الصفحة وحاول مجدداً.'; })
      .finally(function () { send.disabled = false; log.scrollTop = log.scrollHeight; });
  });
})();
