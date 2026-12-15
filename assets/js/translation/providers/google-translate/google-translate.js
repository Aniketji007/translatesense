/**
 * TranslateSense - Google Translate Widget Provider.
 *
 * Registers "google_translate" on window.TranslateSenseCore following the same
 * interface as ai-translate.js and chrome-built-translate.js.
 */
(function (window, document) {
  'use strict';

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

  function createAbortError(message) {
    const error = new Error(message || __('Translation cancelled by user.', 'translatesense'));
    error.name = 'AbortError';
    return error;
  }

  function isAbortError(error) {
    return Boolean(error && error.name === 'AbortError');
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

  function waitForGoogleApi(timeout, signal) {
    return new Promise(function (resolve, reject) {
      if (signal && signal.aborted) {
        reject(createAbortError());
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

  function checkGoogleTranslateAvailability(sourceLang, targetLang) {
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

    return { available: true };
  }

  function GoogleTranslateWidgetProvider(core) {
    this.core = core;
    this.widgetInitialized = false;
    this.activeObserver = null;
    this.activeTimers = new Set();
  }

  GoogleTranslateWidgetProvider.prototype.addTimer = function (id) {
    this.activeTimers.add(id);
    return id;
  };

  GoogleTranslateWidgetProvider.prototype.clearTimers = function () {
    this.activeTimers.forEach(function (id) {
      window.clearTimeout(id);
    });
    this.activeTimers.clear();
  };

  GoogleTranslateWidgetProvider.prototype.prepareCellContent = function (cell, item) {
    const sourceText = String(item.content || item.source || '');

    if (this.core && typeof this.core.translateTextPreservingHtml === 'function') {
      const prepared = this.core.translateTextPreservingHtml(sourceText);
      if (prepared && prepared.childNodes) {
        Array.from(prepared.childNodes).forEach(function (node) {
          const clone = node.cloneNode(true);
          if (clone.nodeType === 1 && clone.classList && clone.classList.contains('no-translate')) {
            clone.classList.add('notranslate');
            clone.setAttribute('translate', 'no');
          }
          cell.appendChild(clone);
        });
        return;
      }
    }

    cell.textContent = sourceText;
  };

  GoogleTranslateWidgetProvider.prototype.ensureWidget = async function (sourceLang, signal) {
    await waitForGoogleApi(15000, signal);

    let widgetContainer = document.getElementById(this.widgetId);
    if (!widgetContainer) {
      widgetContainer = document.createElement('div');
      widgetContainer.id = this.widgetId;
      widgetContainer.className = 'notranslate';
      widgetContainer.setAttribute('translate', 'no');
      widgetContainer.setAttribute('aria-hidden', 'true');
      widgetContainer.style.cssText = 'position:fixed;left:-9999px;top:0;opacity:0;pointer-events:none;';
      (document.body || document.documentElement).appendChild(widgetContainer);
    }

    if (!this.widgetInitialized) {
      new window.google.translate.TranslateElement(
        {
          pageLanguage: TranslateSenseGoogleLanguageHelper.formatCode(sourceLang || 'en') || 'en',
          autoDisplay: false
        },
        this.widgetId
      );
      this.widgetInitialized = true;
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

  GoogleTranslateWidgetProvider.prototype.selectLanguage = function (languageSelect, targetLang) {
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

    const matchedOption = Array.from(languageSelect.options).find(function (option) {
      return option.value.toLowerCase() === formattedTarget.toLowerCase() || option.value.toLowerCase() === targetLang.toLowerCase();
    });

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
    languageSelect.dispatchEvent(new Event('change', { bubbles: true }));
  };

  GoogleTranslateWidgetProvider.prototype.waitAndCollectTranslations = function (entries, options, onProgressCallback) {
    const wrapper = this.modal.ensure();
    const signal = options.signal || null;
    const totalTimeout = options.timeout || 15000;
    const settleDelay = options.settleDelay || 150;
    const idleTimeout = options.idleTimeout || 1200;

    return new Promise((resolve, reject) => {
      if (signal && signal.aborted) {
        reject(createAbortError());
        return;
      }

      const pending = new Map();
      const results = [];
      let finished = false;
      let hasAnyMutation = false;
      let maxTimer = null;
      let idleTimer = null;
      const cellTimers = new Map();

      entries.forEach(function (entry) {
        pending.set(entry.hash, entry);
      });

      const emitEntry = (entry) => {
        if (!pending.has(entry.hash)) {
          return;
        }
        pending.delete(entry.hash);

        const existingCellTimer = cellTimers.get(entry.hash);
        if (existingCellTimer) {
          window.clearTimeout(existingCellTimer);
          cellTimers.delete(entry.hash);
        }

        const rawText = String(entry.cell.textContent || '');
        const hasTranslatedText = rawText.trim() !== '';

        const result = {
          hash: entry.hash,
          source: entry.source,
          translated: hasTranslatedText ? rawText : entry.source,
          status: hasTranslatedText ? 'Google Translate Completed' : 'Failed'
        };

        if (!hasTranslatedText) {
          result.error = __('No translated text was found for this string.', 'translatesense');
        }

        results.push(result);
        if (typeof onProgressCallback === 'function') {
          onProgressCallback(result);
        }

        if (pending.size === 0) {
          finalize();
        }
      };

      const cleanup = () => {
        if (this.activeObserver) {
          this.activeObserver.disconnect();
          this.activeObserver = null;
        }
        if (maxTimer) window.clearTimeout(maxTimer);
        if (idleTimer) window.clearTimeout(idleTimer);
        cellTimers.forEach(function (id) { window.clearTimeout(id); });
        cellTimers.clear();
        if (signal) signal.removeEventListener('abort', onAbort);
      };

      const finalize = () => {
        if (finished) return;
        finished = true;
        cleanup();

        Array.from(pending.values()).forEach(emitEntry);
        resolve(results);
      };

      const onAbort = () => {
        if (finished) return;
        finished = true;
        cleanup();
        reject(createAbortError());
      };

      const scheduleIdleFinalize = () => {
        if (idleTimer) window.clearTimeout(idleTimer);
        idleTimer = this.addTimer(
          window.setTimeout(finalize, hasAnyMutation ? idleTimeout : Math.min(totalTimeout, 3000))
        );
      };

      const checkPendingCells = () => {
        pending.forEach((entry) => {
          const currentText = String(entry.cell.textContent || '').trim();
          const hasGoogleFontNode = Boolean(entry.cell.querySelector('font'));
          const textChanged = currentText !== '' && currentText !== entry.source.trim();

          if (hasGoogleFontNode || textChanged) {
            hasAnyMutation = true;
            if (cellTimers.has(entry.hash)) {
              window.clearTimeout(cellTimers.get(entry.hash));
            }
            const timerId = this.addTimer(
              window.setTimeout(function () {
                emitEntry(entry);
              }, settleDelay)
            );
            cellTimers.set(entry.hash, timerId);
          }
        });

        scheduleIdleFinalize();
      };

      if (wrapper) {
        this.activeObserver = new MutationObserver(checkPendingCells);
        this.activeObserver.observe(wrapper, {
          childList: true,
          subtree: true,
          characterData: true
        });
      }

      maxTimer = this.addTimer(window.setTimeout(finalize, totalTimeout));

      if (signal) {
        signal.addEventListener('abort', onAbort, { once: true });
      }

      scheduleIdleFinalize();
    });
  };

  GoogleTranslateWidgetProvider.prototype.translate = async function (args, onProgressCallback) {
    args = args || {};
    this.widgetId = 'ts-google-translate-widget';
    this.modal = new window.TranslateSenseStringModal({
      id: '#ts-review-table-tbody',
      postId: args.postId
    });

    const items = Array.isArray(args.items) ? args.items : [];
    const sourceLang = args.sourceLang || 'en';
    const targetLang = args.targetLang;
    const signal = args.signal || null;

    if (signal && signal.aborted) {
      throw createAbortError();
    }

    if (!items.length) {
      return [];
    }

    if (!targetLang) {
      throw new Error(__('A target language is required.', 'translatesense'));
    }

    const availability = checkGoogleTranslateAvailability(sourceLang, targetLang);
    if (!availability.available) {
      throw new Error(availability.reason);
    }

    // Start from a clean widget/modal state so every translation run triggers reliably.
    this.destroy();

    try {
      const stagedEntries = this.modal.appendStrings(
        items,
        sourceLang,
        this.prepareCellContent.bind(this)
      );

      if (!stagedEntries.length) {
        return [];
      }

      const entries = stagedEntries.map(function (entry) {
        return {
          hash: entry.hash,
          cell: entry.cell,
          source: String(entry.item.content || entry.item.source || '')
        };
      });

      const languageSelect = await this.ensureWidget(sourceLang, signal);

      const collectionPromise = this.waitAndCollectTranslations(
        entries,
        { signal: signal },
        onProgressCallback
      );

      this.selectLanguage(languageSelect, targetLang);

      return await collectionPromise;
    } catch (error) {
      if (isAbortError(error) || (signal && signal.aborted)) {
        throw isAbortError(error) ? error : createAbortError();
      }

      throw error;
    } finally {
      // Auto-trigger cleanup once content translation finishes or aborts.
      this.destroy();
    }
  };

  GoogleTranslateWidgetProvider.prototype.destroy = function () {
    if (this.activeObserver) {
      this.activeObserver.disconnect();
      this.activeObserver = null;
    }
    this.clearTimers();
    this.modal.destroy();

    const widgetContainer = document.getElementById(this.widgetId);
    if (widgetContainer && widgetContainer.parentNode) {
      widgetContainer.parentNode.removeChild(widgetContainer);
    }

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
    });

    return true;
  }

  window.TranslateSenseGoogleTranslate = {
    register: registerGoogleTranslateWidgetProvider
  };
})(window, document);
