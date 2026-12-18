/**
 * TranslateSense - hidden DOM staging container used by the Google Translate widget.
 *
 * Exposes window.TranslateSenseStringModal and window.destroy_string_modal.
 *
 * Stages strings in an off-flow, scrollable, viewport-resident container marked
 * for translation while isolating surrounding page/admin UI elements so Google
 * Translate only translates the staged strings.
 */
(function (window, document) {
  'use strict';

  let activeModalInstance = null;

  function toSafeText(value) {
    return value === null || value === undefined ? '' : String(value);
  }

  function normalizeModalId(id) {
    const clean = toSafeText(id).trim().replace(/^#/, '');
    return clean;
  }

  function normalizePostId(postId) {
    if (postId === null || postId === undefined) {
      return '';
    }
    const str = String(postId).trim();
    return /^[1-9]\d*$/.test(str) ? str : '';
  }

  function escapeSelectorValue(value) {
    const str = toSafeText(value);
    if (window.CSS && typeof window.CSS.escape === 'function') {
      return window.CSS.escape(str);
    }
    return str.replace(/([ #;?%&,.+*~':"!^$[\]()=>|/\\@])/g, '\\$1');
  }

  function buildCellId(modalId, hash) {
    const safeHash = toSafeText(hash).replace(/[^a-zA-Z0-9_-]/g, '_');
    return `${modalId}-cell-${safeHash}`;
  }

  function shouldSkipUntranslatedString(text) {
    if (typeof text !== 'string' || !text.trim()) {
      return true;
    }

    text = text.trim();

    // Strings containing hyphens are considered normal.
    if (text.includes('-')) {
      return true;
    }

    // Skip strings containing only numbers and common numeric symbols.
    if (/^[\p{N}\s.,+()%]*$/u.test(text)) {
      return true;
    }

    return false;
  }

  function TranslateSenseStringModal(options) {
    options = options || {};

    this.id = normalizeModalId(options.id);
    this.postId = normalizePostId(options.postId);
    this.rowClass = options.rowClass || 'ts-trans-cell';
    this.cellClass = options.cellClass || 'ts-trans-text';
    this.placeholderPrefix = 'ZXQPH_928374_QXZ';
    this.wrapper = null;
    this.rows = new Map();
    this.states = new Map();
    this.protectedElements = new Map();
    this.bodyObserver = null;
  }

  TranslateSenseStringModal.prototype.getModalSelector = function () {
    if (!this.postId) {
      return '';
    }
    return `#${escapeSelectorValue(this.id)}[data-post-id="${escapeSelectorValue(this.postId)}"]`;
  };

  TranslateSenseStringModal.prototype.getModalElement = function () {
    const selector = this.getModalSelector();

    if (!selector) {
      return null;
    }

    return document.querySelector(selector);
  };

  TranslateSenseStringModal.prototype.ensure = function () {
    if (!this.postId || !document.body) {
      return null;
    }

    let wrapper = this.getModalElement();

    if (wrapper) {
      this.wrapper = wrapper;
      activeModalInstance = this;
      return wrapper;
    }

    // Remove any existing modal belonging to another post before creating a new one.
    const existingById = document.querySelectorAll(`#${escapeSelectorValue(this.id)}`);
    if (existingById.length > 0) {
      existingById.forEach(function (node) {
        if (node && node.parentNode) {
          node.parentNode.removeChild(node);
        }
      });
      this.rows.clear();
      this.states.clear();
    }

    wrapper = document.createElement('div');
    wrapper.id = this.id;
    wrapper.setAttribute('data-post-id', this.postId);
    wrapper.className = 'translate';
    wrapper.setAttribute('translate', 'yes');
    wrapper.setAttribute('aria-hidden', 'true');

    document.body.appendChild(wrapper);

    this.wrapper = wrapper;
    activeModalInstance = this;

    return wrapper;
  };

  TranslateSenseStringModal.prototype.appendStrings = function (items, prepareCell) {
    const wrapper = this.ensure();

    if (!wrapper) {
      return [];
    }

    const fragment = document.createDocumentFragment();
    const staged = [];

    (Array.isArray(items) ? items : []).forEach((item) => {
      item = item || {};
      const hash = toSafeText(item.hash || item.id).trim();
      if (!hash || this.rows.has(hash)) {
        return;
      }

      const sourceText = toSafeText(item.content || item.source || '');

      const row = document.createElement('div');
      row.className = this.rowClass;

      const cell = document.createElement('div');
      cell.id = buildCellId(this.id, hash);
      cell.className = this.cellClass + ' translate';
      cell.dataset.stringId = hash;
      cell.setAttribute('translate', 'yes');

      this.updateCellText(hash, sourceText, cell, prepareCell);

      row.appendChild(cell);
      fragment.appendChild(row);
      this.rows.set(hash, cell);
      this.states.set(hash, {
        hash: hash,
        source: sourceText,
        translated: '',
        status: 'pending',
        targetLang: '',
        translations: {}
      });
      staged.push({ hash: hash, cell: cell, item: item });
    });

    if (fragment.childNodes.length > 0) {
      wrapper.appendChild(fragment);
    }

    return staged;
  };

  TranslateSenseStringModal.prototype.startCellTranslation = async function (items, onProgressCallback, unTranslatedString) {
    for (const item of items) {
      this.scrollToCell(item.hash);

      const sourceText = item.content || item.source || '';

      const translatedText = await this._updateTranslatedString(item.hash, sourceText, 0);

      const result = {
        hash: item.hash || '',
        source: sourceText,
        status: 'Local AI Completed',
        translated: sourceText
      };

      if (translatedText && '' !== translatedText && translatedText !== sourceText) {
        result.translated = translatedText;
        onProgressCallback(result);
      } else if (shouldSkipUntranslatedString(sourceText) || ('' === translatedText.trim() && '' === sourceText.trim())) {
        onProgressCallback(result);
      } else {
        unTranslatedString.push(item);
      }
    }
  }

  TranslateSenseStringModal.prototype.addPlaceholderInCells = async function (items, prepareCell) {
    const modal = this.getModalElement();

    if (!modal) {
      return;
    }

    for (const item of items) {
      const hash = toSafeText(item.hash || item.id).trim();

      if (!hash) {
        return;
      }

      const sourceText = item.content || item.source || '';

      this.updateCellText(hash, this.placeholderPrefix + ' : ' + sourceText, null, prepareCell);
    }
  }

  TranslateSenseStringModal.prototype.translatePlaceholderCells = async function (items, onProgressCallback, prepareCell) {
    for (const item of items) {
      this.scrollToCell(item.hash);

      const placeholderText = this.placeholderPrefix + ' : ';

      const sourceText = item.content || item.source || '';

      const translatedText = await this._updateTranslatedString(item.hash, placeholderText + sourceText, 0);

      const result = {
        hash: item.hash || '',
        source: sourceText,
        status: 'Local AI Completed',
        translated: sourceText
      };


      if (translatedText && '' !== translatedText && translatedText !== sourceText && translatedText.includes(this.placeholderPrefix)) {
        let updatedText = translatedText.replace(this.placeholderPrefix + ' : ', '');
        updatedText = translatedText.replace(this.placeholderPrefix + ' :', '');

        if (!updatedText.includes(this.placeholderText)) {
          result.translated = updatedText;
        }

        onProgressCallback(result);
      } else {
        onProgressCallback(result);
      }

      this.updateCellText(item.hash, sourceText, null, prepareCell);
    }
  }


  TranslateSenseStringModal.prototype._updateTranslatedString = async function (hash, sourceText, depth = 0) {
    const cellEle = this.getModalElement().querySelector(
      `div.${this.cellClass}[data-string-id="${hash}"]`
    );

    if (!cellEle || depth > 2) {
      return cellEle.innerText;
    }

    const textNodeCount = parseInt(cellEle.getAttribute('data-text-nodes')) || 0;

    if (cellEle.innerText === sourceText && !cellEle.querySelector('font[dir][style]')) {
      await new Promise((resolve) => {
        let completed = false;

        const observer = new MutationObserver(() => {
          if (cellEle.innerText !== sourceText && cellEle.querySelectorAll('font[dir][style]').length >= textNodeCount) {
            depth = 4;
            cleanup();
            resolve();
          }
        });

        const timeout = setTimeout(() => {
          cleanup();
          resolve();
        }, 2000);

        const cleanup = () => {
          if (completed) {
            return;
          }

          completed = true;
          observer.disconnect();
          clearTimeout(timeout);
        };

        observer.observe(cellEle, {
          childList: true,
          characterData: true,
          subtree: true
        });
      });

      return await this._updateTranslatedString(hash, sourceText, depth + 1);
    } else {
      return cellEle.innerText;
    }
  };

  TranslateSenseStringModal.prototype.getCell = function (hash) {
    const wrapper = this.getModalElement();
    if (!wrapper) {
      return null;
    }

    const safeHash = toSafeText(hash).trim();
    if (!safeHash) {
      return null;
    }

    const cached = this.rows.get(safeHash);
    if (cached && wrapper.contains(cached)) {
      return cached;
    }

    const found = wrapper.querySelector(`[data-string-id="${escapeSelectorValue(safeHash)}"].${this.cellClass}`);
    if (found) {
      this.rows.set(safeHash, found);
    }
    return found || null;
  };

  TranslateSenseStringModal.prototype.updateCellText = function (hash, text, ele = null, prepareCell = null) {
    if (!ele) {
      ele = this.getCell(hash);
    }

    ele.innerHTML = '';

    if (prepareCell && typeof prepareCell === 'function') {
      prepareCell(ele, text);
    } else {
      ele.innerText = text;
    }
  }

  TranslateSenseStringModal.prototype.scrollToCell = function (Hash) {
    if (typeof Hash !== 'string') {
      return;
    }

    const wrapper = this.getModalElement();
    if (!wrapper) {
      return false;
    }

    const cell = this.getCell(Hash);

    if (!cell || !wrapper.contains(cell)) {
      return false;
    }

    const wrapperRect = wrapper.getBoundingClientRect();
    const cellRect = cell.getBoundingClientRect();
    const nextScrollTop = Math.max(0, wrapper.scrollTop + (cellRect.top - wrapperRect.top));
    wrapper.scrollTop = nextScrollTop;

    return true;
  };

  TranslateSenseStringModal.prototype.scrollToBottom = async function () {
    const wrapper = this.getModalElement();

    if (!wrapper) {
      return;
    }

    wrapper.scrollTop = 0;

    const wrapperHeight = wrapper.clientHeight;
    const wrapperScrollHeight = wrapper.scrollHeight;

    if (!wrapper || !wrapperScrollHeight || wrapperHeight <= 0 || wrapperScrollHeight <= 0 || wrapperHeight >= wrapperScrollHeight) {
      return;
    }

    const scrollStep = (wrapperHeight / (wrapperScrollHeight + (wrapperHeight / 2)));
    const scrollLimit = wrapperScrollHeight - wrapperHeight;

    for (let i = 0; i <= 1; i += scrollStep) {
      const maxScroll = Math.min(scrollLimit, wrapperScrollHeight * i);
      wrapper.scrollTop = maxScroll;

      if (maxScroll === scrollLimit) {
        break;
      }

      await new Promise(resolve => setTimeout(resolve, 150));
    }

    return true;
  }

  TranslateSenseStringModal.prototype.resetScroll = function () {
    const wrapper = this.getModalElement();
    if (wrapper) {
      wrapper.scrollTop = 0;
    }
  };

  TranslateSenseStringModal.prototype.destroy_string_modal = function (preserveModal) {
    // Strict boolean check: preserve modal unless explicitly passed false.
    if (preserveModal !== false) {
      return false;
    }

    const modalEl = this.getModalElement() || this.wrapper;
    if (modalEl && modalEl.parentNode) {
      modalEl.parentNode.removeChild(modalEl);
    }

    document.querySelectorAll(`#${escapeSelectorValue(this.id)}`).forEach(function (node) {
      if (node && node.parentNode) {
        node.parentNode.removeChild(node);
      }
    });

    this.wrapper = null;
    this.rows.clear();
    this.states.clear();

    if (activeModalInstance === this) {
      activeModalInstance = null;
    }

    return true;
  };

  window.TranslateSenseStringModal = TranslateSenseStringModal;
})(window, document);
