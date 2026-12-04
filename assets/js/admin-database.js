/**
 * SalesDesk — Admin → Database tool (app/admin/database.php)
 *
 * Moved out of the page's inline <script> blocks and onclick="" / oninput="" attributes for the strict
 * Content-Security-Policy (Dec 2026 speed audit, P3). Same behaviour, wired by data attributes:
 *   #tbl-search                          filter the table list
 *   [data-confirm-title|body|url]        confirm sheet, then go to the URL (truncate, drop, delete row)
 *   [data-close-modal="id"]              close a sheet (or click its backdrop)
 *   [data-modify-col|type|default|null]  open "Modify column"
 *   td[contenteditable] + [data-save-row] edit cells in place, then save the row (?action=ajax_save_cell)
 *   [data-add-col-row] / [data-remove-col-row]  create-table column rows (from <template id="col-row-tpl">)
 */
(function () {
  'use strict';

  function $(id) { return document.getElementById(id); }
  function open(id) { var m = $(id); if (m) m.classList.add('open'); }
  function close(id) { var m = $(id); if (m) m.classList.remove('open'); }

  var search = $('tbl-search');
  if (search) {
    search.addEventListener('input', function () {
      var q = search.value.toLowerCase();
      document.querySelectorAll('.table-item').forEach(function (a) {
        a.classList.toggle('is-filtered', a.textContent.toLowerCase().indexOf(q) === -1);
      });
    });
  }

  ['modal-confirm', 'modal-modify'].forEach(function (id) {
    var m = $(id);
    if (m) m.addEventListener('click', function (e) { if (e.target === m) close(id); });
  });

  document.addEventListener('click', function (e) {
    var t;
    if ((t = e.target.closest('[data-confirm-url]'))) {
      $('modal-title').textContent = t.getAttribute('data-confirm-title') || 'Confirm Action';
      $('modal-body').textContent = t.getAttribute('data-confirm-body') || '';
      $('modal-confirm-btn').href = t.getAttribute('data-confirm-url');
      open('modal-confirm');
      return;
    }
    if ((t = e.target.closest('[data-close-modal]'))) { close(t.getAttribute('data-close-modal')); return; }
    if ((t = e.target.closest('[data-modify-col]'))) {
      var col = t.getAttribute('data-modify-col'), type = (t.getAttribute('data-modify-type') || '').toUpperCase();
      $('mod_old_col').value = col;
      $('mod_new_col').value = col;
      $('mod_col_default').value = t.getAttribute('data-modify-default') || '';
      $('mod_col_null').checked = t.getAttribute('data-modify-null') === 'YES';
      var sel = $('mod_col_type');
      for (var i = 0; i < sel.options.length; i++) {
        if (type.indexOf(sel.options[i].value.toUpperCase()) === 0) { sel.selectedIndex = i; break; }
      }
      open('modal-modify');
      return;
    }
    if ((t = e.target.closest('[data-save-row]'))) { saveRow(t); return; }
    if ((t = e.target.closest('[data-remove-col-row]'))) { var row = t.closest('.col-edit-row'); if (row) row.remove(); return; }
    if (e.target.closest('[data-add-col-row]')) {
      var tpl = $('col-row-tpl'), rows = $('col-rows');
      if (tpl && rows) rows.appendChild(tpl.content.cloneNode(true));
    }
  });

  // Editing a cell shows its row's Save button.
  document.addEventListener('focusin', function (e) {
    var td = e.target.closest && e.target.closest('td[contenteditable]');
    if (!td) return;
    var btn = td.closest('tr').querySelector('.save-row-btn');
    if (btn) btn.classList.add('is-shown');
  });

  function saveRow(btn) {
    var row = btn.closest('tr');
    var table = btn.getAttribute('data-table'), pkCol = btn.getAttribute('data-pk-col'), pkVal = btn.getAttribute('data-pk-val');
    var saves = [];
    row.querySelectorAll('td[data-col]').forEach(function (td) {
      saves.push(fetch('?action=ajax_save_cell', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ table: table, col: td.dataset.col, pk_col: pkCol, pk_val: pkVal, value: td.textContent })
      }));
    });
    Promise.all(saves).then(function () {
      btn.textContent = '✓ Saved';
      btn.classList.add('is-saved');
      setTimeout(function () {
        btn.classList.remove('is-shown', 'is-saved');
        btn.textContent = 'Save';
      }, 1800);
    });
  }
})();
