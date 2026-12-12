/**
 * SalesDesk — Admin → Communications (0064): the invite form's "Add another" and "Remove".
 * Rows are copies of the <template>; the form never has more rows than today's invites left (data-comms-max).
 * Without JavaScript the form has one row and still works.
 */
(function () {
  'use strict';
  var form = document.querySelector('[data-comms-form]');
  if (!form) { return; }
  var list = form.querySelector('[data-comms-rows]');
  var tpl = form.querySelector('[data-comms-template]');
  var addBtn = form.querySelector('[data-comms-add]');
  var count = form.querySelector('[data-comms-count]');
  var submit = form.querySelector('[data-comms-submit] span');
  var max = parseInt(form.getAttribute('data-comms-max'), 10) || 1;

  function rows() { return list.querySelectorAll('[data-comms-row]'); }

  function refresh() {
    var all = rows();
    for (var i = 0; i < all.length; i++) {
      var n = i + 1;
      all[i].querySelector('[data-comms-num]').textContent = String(n);
      var fields = all[i].querySelectorAll('input');
      for (var j = 0; j < fields.length; j++) {
        var label = fields[j].parentNode.querySelector('label');
        var id = fields[j].id.replace(/\d+$/, '') + n;
        fields[j].id = id;
        if (label) { label.setAttribute('for', id); }
      }
      all[i].querySelector('[data-comms-remove]').hidden = all.length === 1;
    }
    addBtn.hidden = all.length >= max;
    count.textContent = all.length >= max
      ? (max === 1 ? 'That’s the last invite left today.' : 'That’s all ' + max + ' invites left today.')
      : (max - all.length) + ' more can go today.';
    if (submit) { submit.textContent = all.length === 1 ? 'Send invite' : 'Send ' + all.length + ' invites'; }
  }

  addBtn.addEventListener('click', function () {
    if (rows().length >= max) { return; }
    var row = tpl.content.firstElementChild.cloneNode(true);
    list.appendChild(row);
    refresh();
    row.querySelector('input').focus();
  });

  list.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-comms-remove]');
    if (!btn || rows().length === 1) { return; }
    var row = btn.closest('[data-comms-row]');
    var prev = row.previousElementSibling || row.nextElementSibling;
    row.remove();
    refresh();
    if (prev) { prev.querySelector('input').focus(); }
  });

  refresh();
}());
