(function () {
  'use strict';

  function formatBytes(bytes) {
    if (!Number.isFinite(bytes) || bytes <= 0) {
      return '';
    }

    const units = ['B', 'KB', 'MB', 'GB'];
    let value = bytes;
    let index = 0;

    while (value >= 1024 && index < units.length - 1) {
      value /= 1024;
      index += 1;
    }

    return (index === 0 ? Math.round(value) : value.toFixed(2)) + ' ' + units[index];
  }

  function extractExtension(url) {
    if (typeof url !== 'string' || !url) {
      return '';
    }

    const clean = url.split('#')[0].split('?')[0];
    const parts = clean.split('.');

    if (parts.length < 2) {
      return '';
    }

    const ext = parts[parts.length - 1];

    return /^[a-z0-9]{1,8}$/i.test(ext) ? ext.toUpperCase() : '';
  }

  function initContainer(container) {
    const rowsWrap = container.querySelector('[data-fcn-rc-rows]');
    const addButton = container.querySelector('[data-fcn-rc-add]');
    const template = container.querySelector('#fcn-rc-row-template');
    const config = window.fcnResourceCardAdmin || {};
    const maxRows = parseInt(container.getAttribute('data-max-rows') || config.maxRows || '10', 10);

    if (!rowsWrap || !addButton || !template) {
      return;
    }

    let nextIndex = rowsWrap.querySelectorAll('[data-fcn-rc-row]').length;

    function updateAddButtonState() {
      const count = rowsWrap.querySelectorAll('[data-fcn-rc-row]').length;
      addButton.disabled = count >= maxRows;
    }

    function addRow() {
      const count = rowsWrap.querySelectorAll('[data-fcn-rc-row]').length;

      if (count >= maxRows) {
        updateAddButtonState();
        return;
      }

      const index = String(nextIndex);
      nextIndex += 1;

      const fragment = template.content.cloneNode(true);
      const row = fragment.querySelector('[data-fcn-rc-row]');

      if (!row) {
        return;
      }

      row.querySelectorAll('[name], [id], [for]').forEach(function (el) {
        ['name', 'id', 'for'].forEach(function (attr) {
          const val = el.getAttribute(attr);

          if (val && val.indexOf('__INDEX__') !== -1) {
            el.setAttribute(attr, val.replace(/__INDEX__/g, index));
          }
        });
      });

      rowsWrap.appendChild(fragment);
      updateAddButtonState();
    }

    function openMediaPicker(row) {
      if (!window.wp || !window.wp.media) {
        return;
      }

      const frame = window.wp.media({
        title: config.mediaTitle || 'Select Download File',
        button: {
          text: config.mediaButton || 'Use File'
        },
        multiple: false
      });

      frame.on('select', function () {
        const state = frame.state();
        const selection = state ? state.get('selection') : null;
        const selected = selection ? selection.first() : null;

        if (!selected || typeof selected.toJSON !== 'function') {
          return;
        }

        const attachment = selected.toJSON();
        const urlInput = row.querySelector('[data-fcn-rc-field="url"]');
        const labelInput = row.querySelector('[data-fcn-rc-field="label"]');
        const formatInput = row.querySelector('[data-fcn-rc-field="format"]');
        const sizeInput = row.querySelector('[data-fcn-rc-field="size"]');

        if (urlInput && attachment.url) {
          urlInput.value = attachment.url;
        }

        if (labelInput && !labelInput.value.trim() && attachment.title) {
          labelInput.value = attachment.title;
        }

        if (formatInput && !formatInput.value.trim()) {
          const ext = extractExtension(attachment.filename || attachment.url || '');

          if (ext) {
            formatInput.value = ext;
          }
        }

        if (sizeInput && !sizeInput.value.trim()) {
          const readableSize = attachment.filesizeHumanReadable || formatBytes(attachment.filesizeInBytes);

          if (readableSize) {
            sizeInput.value = readableSize;
          }
        }
      });

      frame.open();
    }

    addButton.addEventListener('click', addRow);

    rowsWrap.addEventListener('click', function (event) {
      const removeButton = event.target.closest('[data-fcn-rc-remove]');

      if (removeButton) {
        const row = removeButton.closest('[data-fcn-rc-row]');

        if (row) {
          row.remove();
          updateAddButtonState();
        }

        return;
      }

      const mediaButton = event.target.closest('[data-fcn-rc-media]');

      if (mediaButton) {
        const row = mediaButton.closest('[data-fcn-rc-row]');

        if (row) {
          openMediaPicker(row);
        }
      }
    });

    updateAddButtonState();
  }

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-fcn-rc-container]').forEach(initContainer);
  });
})();
