/**
 * TranslateSense - Google Translate Widget Provider.
 *
 * Registers "google_translate" on window.TranslateSenseCore following the same
 * interface as ai-translate.js and chrome-built-translate.js.
 */
(function (window, document) {
  'use strict';

  const STRING_MODAL_ID = 'ts-string-hidden-container';

  const __ =
    window.wp && window.wp.i18n && typeof window.wp.i18n.__ === 'function'
      ? window.wp.i18n.__
      : function (text) { return text; };

  const sprintf =
    window.wp && window.wp.i18n && typeof window.wp.i18n.sprintf === 'function'
      ? window.wp.i18n.sprintf
      : function (fmt) {
        const values = Array.prototype.slice.call(arguments, 1);
        let idx = 0;
        return String(fmt).replace(/%s/g, function () {
          return values[idx] !== undefined ? String(values[idx++]) : '';
        });
      };

  const TranslateSenseGoogleLanguageHelper =
    window.TranslateSenseGoogleLanguages || {
      formatCode: function (code) { return code ? String(code).trim() : ''; },
      isSupported: function () { return true; }
    };

  const getAllLang = window.TranslateSenseGoogleLanguages ? window.TranslateSenseGoogleLanguages.getAllLang() : [];

  function createAbortError(message) {
    const error = new Error(message || __('Translation cancelled by user.', 'translatesense'));
    error.name = 'AbortError';
    return error;
  }

  function isAbortError(error) {
    return Boolean(error && error.name === 'AbortError');
  }

  function normalizePostId(postId) {
    if (postId === null || postId === undefined) {
      return '';
    }
    const str = String(postId).trim();
    return /^[1-9]\d*$/.test(str) ? str : '';
  }

  function clearGoogleTranslateCookies() {
    const hostname = window.location && window.location.hostname ? window.location.hostname : '';
    const base = 'googtrans=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
    document.cookie = base;
    if (hostname && hostname.indexOf('.') !== -1) {
      document.cookie = base + '; domain=.' + hostname;
      document.cookie = base + '; domain=' + hostname;
    }
  }

  function getProviderLogo(id) {
    const data = window.TranslateSenseEditorData || window.TranslateSenseBulkData || {};
    const base = data.pluginUrl || '';
    return base ? `${base}assets/img/providers/${id}.png` : '';
  }

  function waitForElement(selector, timeout, signal) {
    return new Promise(function (resolve, reject) {
      if (signal && signal.aborted) {
        reject(createAbortError());
        return;
      }

      const existing = document.querySelector(selector);
      if (existing) {
        resolve(existing);
        return;
      }

      let timer = null;
      const observer = new MutationObserver(function () {
        const element = document.querySelector(selector);
        if (element) {
          cleanup();
          resolve(element);
        }
      });

      function onAbort() {
        cleanup();
        reject(createAbortError());
      }

      function cleanup() {
        observer.disconnect();
        if (timer) window.clearTimeout(timer);
        if (signal) signal.removeEventListener('abort', onAbort);
      }

      timer = window.setTimeout(function () {
        cleanup();
        resolve(null);
      }, timeout || 15000);

      observer.observe(document.documentElement, { childList: true, subtree: true });

      if (signal) {
        signal.addEventListener('abort', onAbort, { once: true });
      }
    });
  }

  function isOffline() {
    return typeof navigator !== 'undefined' && navigator.onLine === false;
  }

  function buildGoogleTranslateReasonHtml(reasonType, message) {
    const safeMsg = String(message || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');

    if (reasonType === 'offline') {
      return (
        '<p><strong>' + safeMsg + '</strong></p>' +
        '<ul>' +
        '<li>' + __('Check your internet or Wi-Fi connection and try again.', 'translatesense') + '</li>' +
        '<li>' + __('Google Translate loads an external browser widget and cannot work offline.', 'translatesense') + '</li>' +
        '<li>' + __('<strong>Alternative:</strong> Switch to Chrome Built-in AI if your browser supports on-device translation.', 'translatesense') + '</li>' +
        '</ul>'
      );
    }

    return (
      '<p><strong>' + safeMsg + '</strong></p>' +
      '<ul>' +
      '<li>' + __('Check that your browser has an active internet connection and can reach <code>translate.google.com</code>.', 'translatesense') + '</li>' +
      '<li>' + __('Disable ad blockers, privacy extensions, or firewall rules that may block the Google Translate script.', 'translatesense') + '</li>' +
      '<li>' + __('Refresh this page and open the translation modal again.', 'translatesense') + '</li>' +
      '<li>' + __('<strong>Alternative:</strong> Select another available provider such as OpenAI, Gemini AI, or Chrome Built-in AI.', 'translatesense') + '</li>' +
      '</ul>'
    );
  }

  function waitForGoogleApi(timeout, signal) {
    return new Promise(function (resolve, reject) {
      if (signal && signal.aborted) {
        reject(createAbortError());
        return;
      }

      if (isOffline()) {
        reject(new Error(__('No internet connection detected. Google Translate requires an active internet connection.', 'translatesense')));
        return;
      }

      if (
        window.google &&
        window.google.translate &&
        typeof window.google.translate.TranslateElement === 'function'
      ) {
        resolve(true);
        return;
      }

      const started = Date.now();
      let timer = null;

      function cleanup() {
        if (timer) window.clearInterval(timer);
        if (signal) signal.removeEventListener('abort', onAbort);
      }

      function onAbort() {
        cleanup();
        reject(createAbortError());
      }

      timer = window.setInterval(function () {
        if (isOffline()) {
          cleanup();
          reject(new Error(__('No internet connection detected. Google Translate requires an active internet connection.', 'translatesense')));
          return;
        }

        if (
          window.google &&
          window.google.translate &&
          typeof window.google.translate.TranslateElement === 'function'
        ) {
          cleanup();
          resolve(true);
          return;
        }

        if (Date.now() - started >= (timeout || 15000)) {
          cleanup();
          reject(new Error(__('Google Translate widget did not load. Make sure its script is enqueued on this screen.', 'translatesense')));
        }
      }, 100);

      if (signal) {
        signal.addEventListener('abort', onAbort, { once: true });
      }
    });
  }

  async function checkGoogleTranslateAvailability(sourceLang, targetLang) {
    if (isOffline()) {
      const offlineReason = __('No internet connection detected. Google Translate requires an active internet connection.', 'translatesense');
      return {
        available: false,
        reason: offlineReason,
        reasonHTML: buildGoogleTranslateReasonHtml('offline', offlineReason),
        noticeType: 'error'
      };
    }

    if (sourceLang && !TranslateSenseGoogleLanguageHelper.isSupported(sourceLang)) {
      return {
        available: false,
        reason: sprintf(
          /* translators: %s: Source language code. */
          __('Source language (%s) is not supported by Google Translate.', 'translatesense'),
          String(sourceLang).toUpperCase()
        ),
        noticeType: 'warning'
      };
    }

    if (targetLang && !TranslateSenseGoogleLanguageHelper.isSupported(targetLang)) {
      return {
        available: false,
        reason: sprintf(
          /* translators: %s: Target language code. */
          __('Target language (%s) is not supported by Google Translate.', 'translatesense'),
          String(targetLang).toUpperCase()
        ),
        noticeType: 'warning'
      };
    }

    try {
      await waitForGoogleApi(3000);
    } catch (err) {
      const reasonType = isOffline() ? 'offline' : 'api_unavailable';
      const apiReason =
        (err && err.message) ||
        __('Google Translate widget did not load. Make sure its script is enqueued on this screen.', 'translatesense');
      return {
        available: false,
        reason: apiReason,
        reasonHTML: buildGoogleTranslateReasonHtml(reasonType, apiReason),
        noticeType: 'error'
      };
    }

    return { available: true };
  }

  function GoogleTranslateWidgetProvider(core) {
    this.core = core;
    this.widgetId = 'ts-google-translate-widget';
    this.widgetInitialized = false;
    this.widgetPageLang = '';
    this.modal = null;
    this.activeObserver = null;
    this.runToken = 0;
    this._translateQueue = Promise.resolve();
  }

  GoogleTranslateWidgetProvider.prototype.prepareCellContent = function (cell, sourceText) {
    let textNodes = 0;

    if (this.core && typeof this.core.translateTextPreservingHtml === 'function') {
      const prepared = this.core.translateTextPreservingHtml(sourceText);
      if (prepared && prepared.childNodes) {
        Array.from(prepared.childNodes).forEach(function (node) {
          if (node.nodeType === Node.TEXT_NODE && node.textContent.trim() !== '') {
            textNodes += 1;
          }
          cell.appendChild(node);
        });

        cell.setAttribute('data-text-nodes', textNodes);
        return;
      }
    }

    if (textNodes === 0) {
      textNodes = Array.from(cell.childNodes).filter(n => n.nodeType === Node.TEXT_NODE && n.textContent.trim() !== '').length;
    }

    cell.textContent = sourceText;
  };

  GoogleTranslateWidgetProvider.prototype.getModalForPost = function (postId) {
    const normalizedPostId = normalizePostId(postId);
    if (!normalizedPostId) {
      throw new Error(__('A valid post ID is required for Google Translate.', 'translatesense'));
    }

    if (typeof window.TranslateSenseStringModal !== 'function') {
      throw new Error(__('String modal helper is not available.', 'translatesense'));
    }

    if (this.modal && this.modal.postId !== normalizedPostId) {
      this.modal.destroy_string_modal(false);
      this.modal = null;
    }

    if (!this.modal) {
      this.modal = new window.TranslateSenseStringModal({
        id: STRING_MODAL_ID,
        postId: normalizedPostId
      });
    }

    return this.modal;
  };

  GoogleTranslateWidgetProvider.prototype.ensureWidget = async function (sourceLang, signal) {
    await waitForGoogleApi(15000, signal);

    let widgetContainer = document.getElementById(this.widgetId);

    if (this.widgetInitialized && this.widgetPageLang && this.widgetPageLang !== sourceLang) {
      if (widgetContainer && widgetContainer.parentNode) {
        widgetContainer.parentNode.removeChild(widgetContainer);
      }
      widgetContainer = null;
      this.widgetInitialized = false;
      this.widgetPageLang = '';
    }

    if (!widgetContainer) {
      widgetContainer = document.createElement('div');
      widgetContainer.id = this.widgetId;
      widgetContainer.className = 'notranslate';
      widgetContainer.setAttribute('translate', 'no');
      widgetContainer.setAttribute('aria-hidden', 'true');
      widgetContainer.style.cssText = 'position:fixed;left:-9999px;top:0;opacity:0;pointer-events:none;';

      (document.body || document.documentElement).appendChild(widgetContainer);
      this.widgetInitialized = false;
    }

    if (!this.widgetInitialized) {
      new window.google.translate.TranslateElement(
        {
          pageLanguage: sourceLang,
          autoDisplay: false
        },
        this.widgetId
      );
      this.widgetInitialized = true;
      this.widgetPageLang = sourceLang;

      document.documentElement.classList.add('notranslate');
      document.documentElement.setAttribute('translate', 'no');

      document.body.classList.add('notranslate');
      document.body.classList.add('ts-google-translate-active');
      document.body.setAttribute('translate', 'no');
    }

    const languageSelect = await waitForElement(
      `#${this.widgetId} .goog-te-combo`,
      15000,
      signal
    );

    const options = await waitForElement(
      `#${this.widgetId} .goog-te-combo option`,
      15000,
      signal
    );

    if (!languageSelect || !options) {
      throw new Error(__('Google Translate language selector was not created.', 'translatesense'));
    }

    return languageSelect;
  };


  GoogleTranslateWidgetProvider.prototype.selectLanguage = async function (languageSelect, targetLang, sourceLang = 'en', depth = 0) {
    const formattedTarget = TranslateSenseGoogleLanguageHelper.formatCode(targetLang);

    if (!TranslateSenseGoogleLanguageHelper.isSupported(formattedTarget, languageSelect)) {
      throw new Error(
        sprintf(
          /* translators: %s: Target language code. */
          __('Language "%s" is not available in the Google Translate widget.', 'translatesense'),
          targetLang
        )
      );
    }

    const findOption = () => Array.from(languageSelect.options).find(option =>
      option.value.toLowerCase() === formattedTarget.toLowerCase() ||
      option.value.toLowerCase() === String(targetLang).toLowerCase()
    );

    let matchedOption = findOption();

    // Handle source and target language conflicts.
    if ([targetLang, formattedTarget].includes(sourceLang) && !matchedOption) {
      const tempSource = TranslateSenseGoogleLanguageHelper.getAllLang()
        .find(item => item !== sourceLang);

      if (tempSource) {
        await this.selectLanguage(languageSelect, tempSource, sourceLang);

        await new Promise(resolve => setTimeout(resolve, 2000));

        matchedOption = findOption();
      }
    }

    if (!matchedOption) {
      throw new Error(
        sprintf(
          /* translators: %s: Target language code. */
          __('Google Translate does not expose the requested language option: %s', 'translatesense'),
          formattedTarget
        )
      );
    }

    languageSelect.value = matchedOption.value;

    // Wait until the change event has been processed.
    await new Promise((resolve, reject) => {
      languageSelect.addEventListener('change', async (e) => {
        try {
          await new Promise(resolve => setTimeout(resolve, 2000));

          if (e.target.value !== matchedOption.value) {
            if (depth >= 5) {
              throw new Error(
                __('Google Translate language selector could not be set.', 'translatesense')
              );
            }

            await this.selectLanguage(
              languageSelect,
              targetLang,
              sourceLang,
              depth + 1
            );
          }

          resolve();
        } catch (error) {
          reject(error);
        }
      }, { once: true });

      languageSelect.dispatchEvent(
        new Event('change', { bubbles: true })
      );
    });
  };


  GoogleTranslateWidgetProvider.prototype.restoreLanguage = function (languageSelect) {
    if (!languageSelect || !languageSelect.isConnected) {
      return;
    }

    // Google Translate omits pageLanguage from .goog-te-combo and restores via banner or empty option.
    const bannerFrames = document.querySelectorAll('.goog-te-banner-frame, iframe.skiptranslate');
    bannerFrames.forEach(function (frame) {
      try {
        const doc = frame.contentDocument || (frame.contentWindow && frame.contentWindow.document);
        const restoreBtn = doc ? doc.querySelector('a[id$=".restore"], button[id$=".restore"]') : null;
        if (restoreBtn && typeof restoreBtn.click === 'function') {
          restoreBtn.click();
        }
      } catch (e) {
        // Cross-origin frame access is safely ignored.
      }
    });

    if (languageSelect.value !== '') {
      languageSelect.value = '';
      languageSelect.dispatchEvent(new Event('change', { bubbles: true }));
    }
  };

  GoogleTranslateWidgetProvider.prototype._executeTranslate = async function (args, onProgressCallback) {
    args = args || {};
    const rawItems = Array.isArray(args.items) ? args.items : [];
    const targetLang = args.targetLang;
    const sourceLang = TranslateSenseGoogleLanguageHelper.formatCode(args.sourceLang || 'en') || 'en';
    const formattedTargetLang = TranslateSenseGoogleLanguageHelper.formatCode(targetLang) || 'en';

    const signal = args.signal || null;
    const destroyModal = args.destroyModal || false;
    const destroyWidget = args.destroyWidget || false;

    if (signal && signal.aborted) {
      throw createAbortError();
    }

    if (!rawItems.length) {
      return [];
    }

    if (!targetLang) {
      throw new Error(__('A target language is required.', 'translatesense'));
    }

    const availability = await checkGoogleTranslateAvailability(sourceLang, targetLang);
    if (!availability.available) {
      throw new Error(availability.reason);
    }

    const modal = this.getModalForPost(args.postId);
    const modalExist = modal.getModalElement();

    const wrapper = modal.ensure();
    if (!wrapper) {
      throw new Error(__('Could not initialize translation string modal.', 'translatesense'));
    }

    const seenHashes = new Set();
    const uniqueItems = [];

    if (!modalExist) {
      rawItems.forEach(function (item) {
        item = item || {};
        const hash = String(item.hash || item.id || '').trim();
        if (!hash || seenHashes.has(hash)) {
          return;
        }
        seenHashes.add(hash);
        uniqueItems.push(item);
      });

      if (!uniqueItems.length) {
        return [];
      }
    }

    const runToken = ++this.runToken;
    let languageSelect = null;

    try {
      if (!modalExist) {
        modal.appendStrings(
          uniqueItems,
          this.prepareCellContent.bind(this)
        );
      }

      languageSelect = await this.ensureWidget(sourceLang, signal);

      if (runToken !== this.runToken || (signal && signal.aborted)) {
        throw createAbortError();
      }

      await this.selectLanguage(languageSelect, targetLang, sourceLang);

      await modal.scrollToBottom();

      const unTranslatedString = [];

      await modal.startCellTranslation(rawItems, onProgressCallback, (sourceLang === targetLang || sourceLang === formattedTargetLang), unTranslatedString);

      if (unTranslatedString.length > 0) {

        if (languageSelect) {
          this.restoreLanguage(languageSelect);
        }
        if (this.modal) {
          this.modal.resetScroll();
        }

        await modal.addPlaceholderInCells(
          unTranslatedString,
          this.prepareCellContent.bind(this)
        );

        languageSelect = await this.ensureWidget(sourceLang, signal);

        await this.selectLanguage(languageSelect, targetLang, sourceLang);

        await modal.scrollToBottom();

        await modal.translatePlaceholderCells(
          unTranslatedString,
          onProgressCallback,
          (sourceLang === targetLang || sourceLang === formattedTargetLang),
          this.prepareCellContent.bind(this)
        );
      }
    } catch (error) {
      if (isAbortError(error) || (signal && signal.aborted)) {
        throw isAbortError(error) ? error : createAbortError();
      }
      throw error;
    } finally {
      if (languageSelect) {
        this.restoreLanguage(languageSelect);
      }

      this.destroy(destroyModal, destroyWidget);

      if (this.modal) {
        this.modal.resetScroll();
      }
    }
  };


  GoogleTranslateWidgetProvider.prototype.translate = function (args, onProgressCallback) {
    const run = () => this._executeTranslate(args, onProgressCallback);
    const next = this._translateQueue.then(run, run);
    this._translateQueue = next.catch(function () { });
    return next;
  };

  GoogleTranslateWidgetProvider.prototype.destroy = function (destroyModal = true, destroyWidget = true) {

    if (!destroyModal && !destroyWidget) return;

    this.runToken += 1;

    if (this.activeObserver) {
      this.activeObserver.disconnect();
      this.activeObserver = null;
    }

    const hadWidget = Boolean(this.widgetInitialized || document.getElementById(this.widgetId));

    if (destroyModal) {
      if (this.modal) {
        this.modal.destroy_string_modal(false);
        this.modal = null;
      } else if (typeof window.destroy_string_modal === 'function') {
        window.destroy_string_modal(false);
      }
    }

    if (!destroyWidget) return;

    const widgetContainer = document.getElementById(this.widgetId);
    if (widgetContainer && widgetContainer.parentNode) {
      widgetContainer.parentNode.removeChild(widgetContainer);
    }

    if (hadWidget) {
      document
        .querySelectorAll('#goog-gt-tt, .goog-te-banner-frame, iframe.skiptranslate, .VIpgJd-ZVi9od-ORHb-OEVmcd')
        .forEach(function (node) {
          if (node && node.parentNode) {
            node.parentNode.removeChild(node);
          }
        });

      if (document.body && document.body.style && document.body.style.top) {
        document.body.style.top = '';
      }

      clearGoogleTranslateCookies();

      this.widgetInitialized = false;
      this.widgetPageLang = '';

      document.documentElement.classList.remove('notranslate');
      document.documentElement.removeAttribute('translate');

      document.body.classList.remove('notranslate');
      document.body.removeAttribute('translate');
      document.body.removeAttribute('ts-google-translate-active');
    }
  };

  function registerGoogleTranslateWidgetProvider(core) {
    if (!core || typeof core.registerProvider !== 'function') {
      return false;
    }

    const provider = new GoogleTranslateWidgetProvider(core);

    core.registerProvider('google_translate', {
      title: __('Google Translate', 'translatesense'),
      logo: getProviderLogo('google_translate'),
      category: 'external',

      checkAvailability: function (sourceLang, targetLang) {
        return checkGoogleTranslateAvailability(sourceLang, targetLang);
      },

      isLanguageSupported: function (sourceLang, targetLang) {
        return (
          TranslateSenseGoogleLanguageHelper.isSupported(sourceLang) &&
          TranslateSenseGoogleLanguageHelper.isSupported(targetLang)
        );
      },

      translate: function (args, onProgressCallback) {
        return provider.translate(args, onProgressCallback);
      },

      destroy: function () {
        provider.destroy();
      }
    });

    return true;
  }

  window.TranslateSenseGoogleTranslate = {
    register: registerGoogleTranslateWidgetProvider
  };
})(window, document);
