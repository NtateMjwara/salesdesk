/**
 * SalesDesk — Auth button loading states (sign in, sign up, reset, verify)
 * Moved out of views/layout-auth.php's inline <script>, Dec 2026. Unchanged behaviour: on every form submit
 * inside .auth-card the submit button shows a spinner and its form's data-loading-label.
 */
(function () {
  'use strict';

  /**
   * Create a spinner element matching .btn-auth-spinner from auth.css §13.
   * @returns {HTMLSpanElement}
   */
  function makeSpinner() {
    var s = document.createElement('span');
    s.className = 'btn-auth-spinner';
    s.setAttribute('aria-hidden', 'true');
    return s;
  }

  /**
   * Put a submit button into loading state.
   *
   * @param {HTMLButtonElement} btn   The button to mutate.
   * @param {string}            label Status text to display alongside spinner.
   * @param {boolean}           ghost True for .btn-auth-ghost style.
   */
  function startLoading(btn, label, ghost) {
    // Freeze current dimensions so the button doesn't resize.
    var rect = btn.getBoundingClientRect();
    btn.style.minWidth  = rect.width  + 'px';
    btn.style.minHeight = rect.height + 'px';

    btn.setAttribute('data-original-html', btn.innerHTML);
    btn.disabled = true;

    // Build: [spinner] [label text]
    var fragment = document.createDocumentFragment();
    fragment.appendChild(makeSpinner());

    var text = document.createElement('span');
    text.textContent = label || 'Processing\u2026';
    fragment.appendChild(text);

    btn.innerHTML = '';
    btn.appendChild(fragment);

    if (ghost) {
      btn.classList.add('btn-auth-ghost--loading');
    } else {
      btn.classList.add('btn-auth--loading');
    }
  }

  /**
   * Attach loading-state logic to all auth forms currently in the DOM.
   * Called once after DOMContentLoaded.
   */
  function initAuthLoadingStates() {
    var card = document.querySelector('.auth-card');
    if (!card) { return; }

    var forms = card.querySelectorAll('form');

    forms.forEach(function (form) {
      form.addEventListener('submit', function (e) {
        // Determine which button triggered this submit.
        // requestSubmit() (used by OTP widget) does not set submitter in all
        // browsers, so we fall back to the first non-disabled submit button.
        var btn = (e.submitter instanceof HTMLButtonElement && e.submitter.type !== 'button')
          ? e.submitter
          : form.querySelector('button[type="submit"]:not(:disabled), button:not([type]):not(:disabled)');

        if (!btn) { return; }

        // Don't start loading on buttons that are explicitly disabled
        // (e.g. desk slug button before availability is confirmed).
        if (btn.disabled) { return; }

        var label  = form.getAttribute('data-loading-label') || 'Processing\u2026';
        var isGhost = btn.classList.contains('btn-auth-ghost');

        startLoading(btn, label, isGhost);
      });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAuthLoadingStates);
  } else {
    // DOMContentLoaded already fired (e.g. script at end of body).
    initAuthLoadingStates();
  }

})();
