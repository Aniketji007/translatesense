/**
 * TranslateSense - hidden DOM staging container used by the Google Translate widget.
 *
 * Exposes window.TranslateSenseStringModal.
 *
 * Temporarily stages strings in an off-flow, viewport-resident container marked
 * for translation while isolating surrounding page/admin UI elements so Google
 * Translate only translates the staged strings.
 */
(function (window, document) {
  'use strict';

  function toSafeText(value) {
    return value === null || value === undefined ? '' : String(value);
  }

  function TranslateSenseStringModal(options) {
    options = options || {};

    this.id = options.id || 'ts-review-table-tbody';
    this.rowClass = options.rowClass || 'ts-trans-cell-wrap';
    this.cellClass = options.cellClass || 'ts-trans-text';
    this.wrapper = null;
    this.rows = new Map();
    this.protectedElements = [];
  }

  TranslateSenseStringModal.prototype.protectPageDom = function (wrapper) {
    if (!document.body || this.protectedElements.length > 0) {
      return;
    }

    const children = Array.from(document.body.children || []);
    children.forEach((child) => {
      if (!child || child === wrapper) {
        return;
      }

      const hadNoTranslateClass = child.classList.contains('notranslate');
      const hadTranslateAttr = child.hasAttribute('translate');
      const prevTranslateAttr = hadTranslateAttr ? child.getAttribute('translate') : null;

      if (!hadNoTranslateClass) {
        child.classList.add('notranslate');
      }
      child.setAttribute('translate', 'no');

      this.protectedElements.push({
        element: child,
        hadNoTranslateClass: hadNoTranslateClass,
        hadTranslateAttr: hadTranslateAttr,
        prevTranslateAttr: prevTranslateAttr
      });
    });
  };

  TranslateSenseStringModal.prototype.restorePageDom = function () {
    this.protectedElements.forEach(function (entry) {
      const el = entry.element;
      if (!el || !el.isConnected) {
        return;
      }

      if (!entry.hadNoTranslateClass) {
        el.classList.remove('notranslate');
      }

      if (entry.hadTranslateAttr) {
        el.setAttribute('translate', entry.prevTranslateAttr);
      } else {
        el.removeAttribute('translate');
      }
    });

    this.protectedElements = [];
  };

  TranslateSenseStringModal.prototype.ensure = function () {
    let wrapper = document.getElementById(this.id);

    if (!wrapper && document.body) {
      wrapper = document.createElement('div');
      wrapper.id = this.id;
      wrapper.className = 'translate';
      wrapper.setAttribute('translate', 'yes');
      wrapper.setAttribute('aria-hidden', 'true');
      wrapper.style.cssText = [
        'position:fixed',
        'left:0',
        'top:0',
        'width:100%',
        'height:1px',
        'overflow:hidden',
        'opacity:0',
        'pointer-events:none',
        'z-index:-1'
      ].join(';');

      document.body.appendChild(wrapper);
    }

    this.wrapper = wrapper;
    if (wrapper) {
      this.protectPageDom(wrapper);
    }

    return wrapper;
  };

  TranslateSenseStringModal.prototype.appendStrings = function (items, sourceLang, prepareCell) {
    const wrapper = this.ensure();
    if (!wrapper) {
      return [];
    }

    const fragment = document.createDocumentFragment();
    const staged = [];

    (Array.isArray(items) ? items : []).forEach((item) => {
      item = item || {};
      const hash = toSafeText(item.hash || item.id);
      if (!hash || this.rows.has(hash)) {
        return;
      }

      const row = document.createElement('div');
      row.className = this.rowClass;
      row.dataset.id = hash;

      const cell = document.createElement('div');
      cell.className = this.cellClass + ' translate';
      cell.dataset.id = hash;
      cell.setAttribute('translate', 'yes');
      if (sourceLang) {
        cell.setAttribute('lang', toSafeText(sourceLang));
      }

      if (typeof prepareCell === 'function') {
        prepareCell(cell, item);
      } else {
        cell.textContent = toSafeText(item.content || item.source || '');
      }

      row.appendChild(cell);
      fragment.appendChild(row);
      this.rows.set(hash, cell);
      staged.push({ hash: hash, cell: cell, item: item });
    });

    if (fragment.childNodes.length > 0) {
      wrapper.appendChild(fragment);
    }

    return staged;
  };

  TranslateSenseStringModal.prototype.getCell = function (hash) {
    return this.rows.get(toSafeText(hash)) || null;
  };

  TranslateSenseStringModal.prototype.destroy = function () {
    this.restorePageDom();

    if (this.wrapper && this.wrapper.parentNode) {
      this.wrapper.parentNode.removeChild(this.wrapper);
    }

    this.wrapper = null;
    this.rows.clear();
  };

  window.TranslateSenseStringModal = TranslateSenseStringModal;
})(window, document);
