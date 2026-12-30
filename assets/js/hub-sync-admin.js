(function () {
  'use strict';

  function initPreview(container) {
    const checkboxes = Array.from(container.querySelectorAll('[data-fcn-hub-row-check]:not(:disabled)'));
    const toggleAll = container.querySelector('[data-fcn-hub-toggle-all]');
    const selectAllBtn = container.querySelector('[data-fcn-hub-select-all]');
    const selectNoneBtn = container.querySelector('[data-fcn-hub-select-none]');
    const countEl = container.querySelector('[data-fcn-hub-selected-count]');

    function updateState() {
      const checkedCount = checkboxes.filter(function (cb) {
        return cb.checked;
      }).length;

      if (countEl) {
        countEl.textContent = checkedCount + ' / ' + checkboxes.length + ' selected';
      }

      if (toggleAll) {
        toggleAll.disabled = checkboxes.length === 0;
        toggleAll.checked = checkboxes.length > 0 && checkedCount === checkboxes.length;
        toggleAll.indeterminate = checkedCount > 0 && checkedCount < checkboxes.length;
      }
    }

    function setAll(state) {
      checkboxes.forEach(function (cb) {
        cb.checked = state;
      });
      updateState();
    }

    if (toggleAll) {
      toggleAll.addEventListener('change', function () {
        setAll(toggleAll.checked);
      });
    }

    if (selectAllBtn) {
      selectAllBtn.addEventListener('click', function () {
        setAll(true);
      });
    }

    if (selectNoneBtn) {
      selectNoneBtn.addEventListener('click', function () {
        setAll(false);
      });
    }

    checkboxes.forEach(function (cb) {
      cb.addEventListener('change', updateState);
    });

    updateState();
  }

  function initUidControls() {
    const unlockBoxes = document.querySelectorAll('[data-fcn-dl-uid-unlock]');

    unlockBoxes.forEach(function (checkbox) {
      const wrap = checkbox.closest('[data-fcn-dl-uid-wrap]');
      const input = wrap ? wrap.querySelector('[data-fcn-dl-uid-input]') : null;

      if (!input) {
        return;
      }

      function syncReadonly() {
        input.readOnly = !checkbox.checked;
      }

      checkbox.addEventListener('change', syncReadonly);
      syncReadonly();
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-fcn-hub-preview]').forEach(initPreview);
    initUidControls();
  });
})();
