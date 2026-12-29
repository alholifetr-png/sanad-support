/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : widget-app.js
 *  Description : تطبيق المحادثة داخل الودجت
 *  Version     : 3.0.8
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
(function () {
  'use strict';

  var log = document.getElementById('log');
  var form = document.getElementById('form');
  var subjectEl = document.getElementById('subject');
  var textEl = document.getElementById('text');
  var fileEl = document.getElementById('file');
  var sendBtn = document.getElementById('sendBtn');
  var newBtn = document.getElementById('newBtn');
  var listBtn = document.getElementById('listBtn');
  var confirmBox = document.getElementById('confirmBox');

  var origins = (document.body.dataset.origins || '').split(/\s+/).filter(Boolean);
  var allowGuests = document.body.dataset.guests === '1';

  var token = '';
  var currentTicket = 0;
  var pollTimer = null;
  var initialized = false;

  function api(route, opts) {
    opts = opts || {};
    var headers = Object.assign({}, opts.headers || {});
    if (token) headers.Authorization = 'Bearer ' + token;
    return fetch('api.php?r=' + route, Object.assign({}, opts, { headers: headers })).then(function (r) {
      return r.json().then(function (d) {
        if (!r.ok) throw new Error(d.error || 'خطأ في الاتصال');
        return d;
      });
    });
  }

  function showNote(msg) {
    log.textContent = '';
    var p = document.createElement('p');
    p.className = 'note';
    p.textContent = msg;
    log.appendChild(p);
  }

  function downloadAttachment(id, name) {
    fetch('api.php?r=attachment&id=' + encodeURIComponent(id), {
      headers: { Authorization: 'Bearer ' + token }
    })
      .then(function (r) { if (!r.ok) throw new Error(); return r.blob(); })
      .then(function (blob) {
        var u = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = u;
        a.download = name || 'attachment';
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(u); }, 5000);
      })
      .catch(function () { alert('تعذر تنزيل المرفق.'); });
  }

  function renderConfirmations(list) {
    confirmBox.textContent = '';
    if (!list || !list.length) {
      confirmBox.hidden = true;
      return;
    }
    confirmBox.hidden = false;
    list.forEach(function (c) {
      var wrap = document.createElement('div');
      wrap.className = 'confirm-item';
      var p = document.createElement('p');
      p.textContent = 'تأكيد مطلوب: ' + c.description;
      wrap.appendChild(p);

      var ul = document.createElement('ul');
      Object.keys(c.args || {}).forEach(function (k) {
        var li = document.createElement('li');
        li.textContent = k + ': ' + c.args[k];
        ul.appendChild(li);
      });
      if (ul.children.length) wrap.appendChild(ul);

      var btns = document.createElement('div');
      btns.className = 'confirm-btns';

      var yes = document.createElement('button');
      yes.type = 'button';
      yes.className = 'btn-yes';
      yes.textContent = 'نعم، نفّذ';
      yes.addEventListener('click', function () { sendDecision(c.id, 'yes'); });

      var no = document.createElement('button');
      no.type = 'button';
      no.className = 'btn-no';
      no.textContent = 'رفض';
      no.addEventListener('click', function () { sendDecision(c.id, 'no'); });

      btns.appendChild(yes);
      btns.appendChild(no);
      wrap.appendChild(btns);
      confirmBox.appendChild(wrap);
    });
  }

  function sendDecision(cid, answer) {
    confirmBox.hidden = true;
    api('confirm&id=' + currentTicket, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ cid: cid, answer: answer })
    }).then(renderTicket).catch(function (e) { alert(e.message); });
  }

  function renderTicket(t) {
    currentTicket = t.id;
    subjectEl.hidden = true;
    subjectEl.required = false;
    form.hidden = t.status === 'closed';
    newBtn.hidden = false;
    listBtn.hidden = false;

    log.textContent = '';
    var who = { customer: 'أنت', ai: 'المساعد الذكي', agent: 'الدعم الفني' };
    (t.messages || []).forEach(function (m) {
      var art = document.createElement('article');
      art.className = 'msg ' + m.from;
      var sm = document.createElement('small');
      sm.textContent = (who[m.from] || m.from) + ' · ' + m.created_at;
      var p = document.createElement('p');
      p.textContent = m.body;
      art.appendChild(sm);
      art.appendChild(p);

      (m.attachments || []).forEach(function (att) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'att-link';
        btn.textContent = '📎 ' + att.name;
        btn.addEventListener('click', function () { downloadAttachment(att.id, att.name); });
        art.appendChild(btn);
      });
      log.appendChild(art);
    });

    if (t.pending) {
      var typing = document.createElement('p');
      typing.className = 'note';
      typing.textContent = '⏳ المساعد الذكي يكتب الرد…';
      log.appendChild(typing);
      schedulePoll();
    }
    if (t.status === 'closed') {
      var closedNote = document.createElement('p');
      closedNote.className = 'note';
      closedNote.textContent = 'هذه التذكرة مغلقة.';
      log.appendChild(closedNote);
    }
    renderConfirmations(t.confirmations || []);
    log.scrollTop = log.scrollHeight;
  }

  function schedulePoll() {
    clearTimeout(pollTimer);
    pollTimer = setTimeout(function () {
      if (!currentTicket) return;
      api('ticket&id=' + currentTicket).then(renderTicket).catch(function () {});
    }, 2500);
  }

  function startNewTicket() {
    clearTimeout(pollTimer);
    currentTicket = 0;
    confirmBox.hidden = true;
    subjectEl.hidden = false;
    subjectEl.required = true;
    subjectEl.value = '';
    form.hidden = false;
    newBtn.hidden = true;
    listBtn.hidden = false;
    showNote('ابدأ محادثة جديدة مع فريق الدعم والمساعد الذكي.');
  }

  function loadTickets() {
    clearTimeout(pollTimer);
    confirmBox.hidden = true;
    api('tickets').then(function (d) {
      var list = d.tickets || [];
      if (!list.length) {
        startNewTicket();
        return;
      }
      if (currentTicket === 0 && list[0].status !== 'closed') {
        return api('ticket&id=' + list[0].id).then(renderTicket);
      }
      currentTicket = 0;
      form.hidden = true;
      newBtn.hidden = false;
      listBtn.hidden = true;
      log.textContent = '';

      var wrap = document.createElement('div');
      wrap.className = 'ticket-list';
      list.forEach(function (t) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'ticket-item';
        var st = document.createElement('strong');
        st.textContent = '#' + t.id + ' — ' + t.subject;
        var sm = document.createElement('small');
        sm.textContent = t.status + ' · ' + t.updated_at;
        b.appendChild(st);
        b.appendChild(sm);
        b.addEventListener('click', function () {
          api('ticket&id=' + t.id).then(renderTicket).catch(function (e) { showNote(e.message); });
        });
        wrap.appendChild(b);
      });
      log.appendChild(wrap);
    }).catch(function (e) { showNote(e.message); });
  }

  function initSession(identity, name) {
    if (initialized) return;
    initialized = true;
    if (!identity && !allowGuests) {
      showNote('الرجاء تسجيل الدخول أولاً لاستخدام الدعم.');
      return;
    }
    // الزائر يستعيد محادثته بعد تحديث الصفحة (صالحة 24 ساعة)
    if (!identity) {
      try {
        var saved = JSON.parse(localStorage.getItem('sanad-guest-' + (document.body.dataset.tenant || '')) || 'null');
        if (saved && saved.exp > Date.now()) {
          token = saved.token;
          loadTickets();
          return;
        }
      } catch (e) {}
    }
    api('session', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ identity: identity || '', name: name || '', tenant: document.body.dataset.tenant || '' })
    }).then(function (d) {
      token = d.token;
      if (d.is_guest) {
        try { localStorage.setItem('sanad-guest-' + (document.body.dataset.tenant || ''), JSON.stringify({ token: token, exp: Date.now() + (d.expires_in - 60) * 1000 })); } catch (e) {}
      }
      loadTickets();
    }).catch(function (e) {
      showNote('تعذر بدء الجلسة: ' + e.message);
    });
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var body = textEl.value.trim();
    if (!body) return;
    sendBtn.disabled = true;

    var hasFiles = fileEl.files && fileEl.files.length > 0;
    var reqOpts;
    if (hasFiles) {
      var fd = new FormData();
      if (!currentTicket) fd.append('subject', subjectEl.value.trim() || 'استفسار');
      fd.append('body', body);
      for (var i = 0; i < fileEl.files.length; i++) fd.append('files[]', fileEl.files[i]);
      reqOpts = { method: 'POST', body: fd };
    } else {
      var payload = currentTicket
        ? { body: body }
        : { subject: subjectEl.value.trim() || 'استفسار', body: body };
      reqOpts = {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      };
    }

    var route = currentTicket ? 'reply&id=' + currentTicket : 'tickets';
    api(route, reqOpts).then(function (t) {
      textEl.value = '';
      fileEl.value = '';
      renderTicket(t);
    }).catch(function (err) {
      alert(err.message);
    }).finally(function () {
      sendBtn.disabled = false;
    });
  });

  newBtn.addEventListener('click', startNewTicket);
  listBtn.addEventListener('click', function () {
    currentTicket = -1;
    loadTickets();
  });

  window.addEventListener('message', function (ev) {
    if (origins.indexOf(ev.origin) === -1) return;
    if (ev.data && ev.data.type === 'sanad:init') {
      initSession(ev.data.identity || '', ev.data.name || '');
    }
  });

  origins.forEach(function (o) {
    try { window.parent.postMessage({ type: 'sanad:ready' }, o); } catch (e) {}
  });
})();