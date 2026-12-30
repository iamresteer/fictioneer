(function () {
  'use strict';

  function fallbackCopy(text) {
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.className = 'fcn-dl-copy-buffer';
    textarea.setAttribute('readonly', '');
    textarea.setAttribute('aria-hidden', 'true');
    document.body.appendChild(textarea);

    let ok = false;

    try {
      textarea.select();
      textarea.setSelectionRange(0, textarea.value.length);
      ok = document.execCommand('copy');
    } catch (err) {
      ok = false;
    } finally {
      textarea.remove();
    }

    return ok;
  }

  function showStatus(statusEl, message) {
    if (!statusEl) {
      return;
    }

    statusEl.textContent = message;

    if (statusEl._fcnClearTimer) {
      clearTimeout(statusEl._fcnClearTimer);
    }

    statusEl._fcnClearTimer = setTimeout(function () {
      statusEl.textContent = '';
    }, 2200);
  }

  function handleCopyClick(button) {
    const wrap = button.closest('[data-fcn-dl-copy-wrap]');

    if (!wrap) {
      return;
    }

    const input = wrap.querySelector('[data-fcn-dl-copy-source]');
    const status = wrap.querySelector('[data-fcn-dl-copy-status]');
    const config = window.fcnDownloadsHqAdmin || {};
    const copiedText = config.copiedText || 'Copied!';
    const failedText = config.copyFailedText || 'Press Ctrl+C to copy';

    if (!input || !input.value) {
      return;
    }

    const text = input.value;

    input.focus();
    input.select();

    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      navigator.clipboard.writeText(text).then(
        function () {
          showStatus(status, copiedText);
        },
        function () {
          showStatus(status, fallbackCopy(text) ? copiedText : failedText);
        }
      );

      return;
    }

    showStatus(status, fallbackCopy(text) ? copiedText : failedText);
  }

  document.addEventListener('click', function (event) {
    const button = event.target.closest('[data-fcn-dl-copy]');

    if (button) {
      handleCopyClick(button);
    }
  });
})();
