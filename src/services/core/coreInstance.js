import { __, sprintf } from '@wordpress/i18n';
import { isEmailOrUrl } from '../../utils/validation';
class TranslateSenseCore {
    constructor() {
        this.providers = new Map();
        this.pageEditors = new Map();
        this.sourceStrings = new Map();
        this.translatedStrings = new Map();
        this.activeControllers = new Set();
        this.defaultProvider = '';
        this.enabledProviders = ['chrome_ai', 'google_translate', 'openai', 'gemini', 'deepseek', 'claude'];

        this.registerProviders();
        this.registerEditors();
        // Initialize enabled providers from localized data if available
        this.syncEnabledProviders();
    }

    registerProviders() {
        if (window.TranslateSenseProviders && typeof window.TranslateSenseProviders.register === 'function') {
            window.TranslateSenseProviders.register(this);
        }
    }

    registerEditors() {
        if (window.TranslateSensePageEditors && typeof window.TranslateSensePageEditors.register === 'function') {
            window.TranslateSensePageEditors.register(this);
        }
    }

    /**
     * Generate MD5 hash for a string and widget/block name using SparkMD5 or internal fallback.
     * 
     * @param {string} widgetOrBlockName Block name or Elementor widget type
     * @param {string} stringValue Source string value
     * @returns {string} 32-character hexadecimal MD5 hash
     */
    generateHash(widgetOrBlockName = '', stringValue = '') {
        const payload = (widgetOrBlockName ? String(widgetOrBlockName).trim() : '') + '_' + (stringValue !== undefined ? String(stringValue) : '');
        if (typeof window !== 'undefined' && window.SparkMD5 && typeof window.SparkMD5.hash === 'function') {
            return window.SparkMD5.hash(payload);
        }
        console.error("SparkMD5 is not loaded");
    }

    /**
     * Save a source string with ID and source value.
     * 
     * @param {string} id Unique identifier or field name
     * @param {string} sourceValue Raw source string text
     * @param {string} [widgetOrBlockName=''] Block name, widget name, or module name
     * @returns {Object} Saved source string record { id, source, widget_id, hash, timestamp }
     */
    saveSourceString(id, sourceValue, widgetOrBlockName = '') {
        const widget = widgetOrBlockName || id || 'generic';
        const hash = this.generateHash(widget, sourceValue);

        const entry = {
            id: id || hash,
            source: sourceValue !== undefined ? String(sourceValue) : '',
            widget_id: widget,
            hash: hash,
            timestamp: Date.now(),
        };

        this.sourceStrings.set(hash, entry);
        if (id && id !== hash) {
            this.sourceStrings.set(id, entry);
        }

        return entry;
    }

    /**
     * Save a translated string with ID, source value, translated value, and provider.
     * 
     * @param {string} id Unique identifier or field name
     * @param {string} sourceValue Raw source string text
     * @param {string} translatedValue Translated string text
     * @param {string} [provider='default'] Translation provider ID (e.g. 'openai', 'gemini', 'chrome_ai')
     * @param {string} [widgetOrBlockName=''] Block name, widget name, or module name
     * @returns {Object} Saved translated string record
     */
    saveTranslatedString(id, sourceValue, filterValue, translatedValue, provider = 'default', widgetOrBlockName = '') {
        const widget = widgetOrBlockName || id || 'generic';
        const hash = this.generateHash(widget, filterValue);

        const entry = {
            id: id || hash,
            source: sourceValue !== undefined ? String(sourceValue) : '',
            filterValue: filterValue !== undefined ? String(filterValue) : '',
            translated: translatedValue !== undefined ? String(translatedValue) : '',
            provider: provider || 'default',
            widget_id: widget,
            hash: hash,
            timestamp: Date.now(),
        };

        // Save by provider-specific composite key and generic hash
        this.translatedStrings.set(`${hash}_${provider}`, entry);
        this.translatedStrings.set(hash, entry);

        return entry;
    }

    /**
     * Get all registered source and translated strings.
     * 
     * @returns {{ source: Array<Object>, translated: Array<Object>, all: Array<Object> }}
     */
    getAllStrings() {
        const sourceList = Array.from(new Set(this.sourceStrings.values()));
        const translatedList = Array.from(new Set(this.translatedStrings.values()));

        // Composite list linking source with available translations
        const all = sourceList.map((src) => {
            const trans = this.getTranslatedString(src.id, src.source, null, src.widget_id);
            const translatedText =
                trans && typeof trans === 'object'
                    ? (trans.translate || '')
                    : (typeof trans === 'string' ? trans : '');
            return {
                ...src,
                translated: translatedText,
            };
        });

        return {
            source: sourceList,
            translated: translatedList,
            all: all,
        };
    }

    /** 
    * Get all translated strings
    */
    getTranslatedStrings() {
        return new Map(this.translatedStrings);
    }

    /**
     * Get translated string by ID, source value, and optional provider.
     * 
     * @param {string} id Unique identifier or field name
     * @param {string} [sourceValue=''] Source string value
     * @param {string} [provider=null] Specific provider ID or null for latest
     * @param {string} [widgetOrBlockName=''] Block name, widget name, or module name
     * @returns {string} Translated string content or empty string if not found
     */
    getTranslatedString(id, sourceValue = '', provider = null, widgetOrBlockName = '') {
        const widget = widgetOrBlockName || id || '';

        const hash = this.generateHash(widget, sourceValue);
        const lookupKey = provider ? `${hash}_${provider}` : hash;

        // 1. Check by provider-specific key or generic hash
        if (this.translatedStrings.has(lookupKey)) {
            return {
                source: sourceValue,
                translate: this.translatedStrings.get(lookupKey).translated
            };
        }

        let filterValue;

        for (const [, data] of this.translatedStrings) {
            if (data.filterValue && data.source === sourceValue && (!provider || data.provider === provider)) {
                filterValue = data.filterValue;
                break;
            }
        }

        if (filterValue) {
            const filterHash = this.generateHash(widget, filterValue);
            const filterLookupKey = provider ? `${filterHash}_${provider}` : filterHash;

            if (this.translatedStrings.has(filterLookupKey)) {
                const entry = this.translatedStrings.get(filterLookupKey);
                return {
                    source: sourceValue,
                    translate: sourceValue.replace(entry.filterValue, entry.translated)
                };
            }
        }

        return '';
    }

    /**
     * Get source string record by ID or hash.
     * 
     * @param {string} id
     * @param {string} [sourceValue='']
     * @param {string} [widgetOrBlockName='']
     * @returns {Object|null}
     */
    getSourceString(id, sourceValue = '', widgetOrBlockName = '') {
        const widget = widgetOrBlockName || id || '';
        const hash = this.generateHash(widget, sourceValue);
        return this.sourceStrings.get(hash) || this.sourceStrings.get(id) || null;
    }

    /**
     * Sync enabled providers from localized WordPress global configurations.
     */
    syncEnabledProviders() {
        const config = window.TranslateSenseEditorData || window.TranslateSenseBulkData || {};
        if (config.enabledProviders && Object.keys(config.enabledProviders).length > 0) {
            this.enabledProviders = Object.keys(config.enabledProviders);
        }
        if (config.defaultProvider) {
            this.defaultProvider = config.defaultProvider;
        }
    }

    /**
     * Register a translation provider.
     * 
     * @param {string} id Unique provider ID (e.g. 'chrome_ai', 'openai', 'gemini')
     * @param {Object} options Configuration options
     * @param {string} options.title Display name
     * @param {string} options.icon Emoji or Dashicon icon identifier
     * @param {string} [options.category='ai'] Category: 'ai' | 'browser' | 'free'
     * @param {Function} [options.checkAvailability] Validation function returning { available: boolean, reason?: string, noticeType?: 'warning'|'error'|'info' }
     * @param {Function} [options.isLanguageSupported] Language support checker (sourceLang, targetLang) -> boolean
     * @param {Function} options.translate Translation function: translate({ items, sourceLang, targetLang, postId, signal }, onProgressCallback) -> Promise<Array>
     */
    registerProvider(id, options) {
        if (!id || typeof id !== 'string') {
            console.error('[TranslateSense] Invalid provider ID:', id);
            return;
        }

        if (!options || typeof options.translate !== 'function') {
            console.error(`[TranslateSense] Provider "${id}" must provide a translate() function.`);
            return;
        }

        const providerData = {
            id,
            title: options.title || id,
            logo: options.logo || '',
            browserType: options.browserType || '',
            category: options.category || 'ai',
            checkAvailability: typeof options.checkAvailability === 'function' ? options.checkAvailability : () => ({ available: true }),
            isLanguageSupported: typeof options.isLanguageSupported === 'function' ? options.isLanguageSupported : () => true,
            translate: options.translate,
            destroy: typeof options.destroy === 'function' ? options.destroy : () => { },
            docUrl: options.docUrl || '',
        };

        this.providers.set(id, providerData);
    }

    /**
     * Enable a provider by ID.
     * @param {string} id
     */
    enableProvider(id) {
        if (!this.enabledProviders.includes(id)) {
            this.enabledProviders.push(id);
        }
    }

    /**
     * Disable a provider by ID.
     * @param {string} id
     */
    disableProvider(id) {
        this.enabledProviders = this.enabledProviders.filter((p) => p !== id);
    }

    /**
     * Check if a provider is enabled in plugin settings.
     * @param {string} id
     * @returns {boolean}
     */
    isProviderEnabled(id) {
        return this.enabledProviders.includes(id);
    }

    /**
     * Get all registered providers.
     * 
     * @param {boolean} [onlyActive=false] If true, returns only providers enabled in settings
     * @returns {Array<Object>}
     */
    getProviders(onlyActive = false) {
        this.syncEnabledProviders();
        const all = Array.from(this.providers.values());
        if (!onlyActive) {
            return all;
        }
        return all.filter((provider) => this.isProviderEnabled(provider.id));
    }

    /**
     * Get a specific provider by ID.
     * @param {string} id
     * @returns {Object|null}
     */
    getProvider(id) {
        return this.providers.get(id) || null;
    }

    /**
     * Check if a provider is registered.
     * @param {string} id
     * @returns {boolean}
     */
    hasProvider(id) {
        return this.providers.has(id);
    }

    /**
     * Validate a provider for the given language pair and environment.
     * 
     * @param {string} providerId
     * @param {string} [sourceLang='en']
     * @param {string} [targetLang='es']
     * @param {boolean} [bypassCache=false]
     * @returns {Promise<{ available: boolean, reason?: string, noticeType?: string }>}
     */
    async validateProvider(providerId, sourceLang = 'en', targetLang = 'es', bypassCache = false) {
        const provider = this.getProvider(providerId);
        if (!provider) {
            return { available: false, reason: sprintf( /* translators: %s: Provider id. */ __('Provider "%s" is not registered.', 'translatesense'), providerId), noticeType: 'error' };
        }

        if (!this.isProviderEnabled(providerId)) {
            return { available: false, reason: sprintf( /* translators: %s: Title. */ __('Provider "%s" is disabled in settings.', 'translatesense'), provider.title), noticeType: 'warning' };
        }

        // Check language support definition
        if (typeof provider.checkAvailability === 'function') {
            const supported = await provider.checkAvailability(sourceLang, targetLang);

            if (supported.available === false) {
                return {
                    available: false,
                    reason: supported.reason || sprintf( /* translators: 1: Source language code, 2: Target language code, 3: AI provider name. */ __('Language pair (%1$s → %2$s) is not supported by %3$s.', 'translatesense'), sourceLang.toUpperCase(), targetLang.toUpperCase(), provider.title),
                    reasonHTML: supported.reasonHTML || false,
                    reasonTitle: supported.reasonTitle || false,
                    actionHtml: supported.actionHtml || false,
                    noticeType: 'warning',
                };
            }
        }

        // Run provider-specific availability check (e.g. browser on-device AI check, API key presence)
        try {
            const check = await provider.checkAvailability(sourceLang, targetLang, bypassCache);
            return check || { available: true };
        } catch (err) {
            return { available: false, reason: err.message || __('Provider availability check failed.', 'translatesense'), noticeType: 'error' };
        }
    }

    /**
     * Create an AbortController for tracking active requests.
     * @returns {AbortController}
     */
    createAbortController() {
        const controller = new AbortController();
        this.activeControllers.add(controller);
        return controller;
    }

    /**
     * Remove an AbortController from active set.
     * @param {AbortController} controller
     */
    releaseAbortController(controller) {
        this.activeControllers.delete(controller);
    }

    /**
     * Abort all active translation requests across providers.
     * @param {string} [reason='Translation cancelled by user']
     */
    abortAll(reason = 'Translation cancelled by user') {
        this.activeControllers.forEach((controller) => {
            try {
                if (!controller.signal.aborted) {
                    controller.abort(reason);
                }
            } catch (e) {
                console.warn('[TranslateSense] Error aborting controller:', e);
            }
        });
        this.activeControllers.clear();
    }

    /**
     * Destroy registered provider resources when parent translation modals close.
     *
     */
    destroy() {
        const allProviders = Array.from(this.providers.values());
        for (const provider of allProviders) {
            if (provider && provider.id) {
                const providerData = this.getProvider(provider.id);
                if (providerData && typeof providerData.destroy === 'function') {
                    try {
                        providerData.destroy();
                    } catch (err) {
                        console.warn(`[TranslateSense] Error destroying provider "${provider}":`, err);
                    }
                }
            }
        }
    }

    /**
     * Mask inline URLs, email addresses, and protocols with unique protected placeholder tokens.
     * Prevents translation engines from translating or corrupting links embedded inside text.
     * 
     * @param {string} text Plain text segment.
     * @returns {{ maskedText: string, tokenMap: Object }}
     */
    static maskUrlsAndEmails(text) {
        if (!text || typeof text !== 'string') {
            return { maskedText: text || '', tokenMap: {} };
        }

        const tokenMap = {};
        let counter = 0;

        const maskedText = text.replace(
            new RegExp(
                [
                    /data:image\/[a-z0-9.+-]+(?:;[^,\s<>"'`]*?)?,[^\s<>"'`]*/,
                    /https?:\/\/[^\s<>"'`]+/,
                    /ftp:\/\/[^\s<>"'`]+/,
                    /www\.[a-zA-Z0-9-]+\.[a-zA-Z]{2,}[^\s<>"'`]*/,
                    /[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/,
                    /mailto:[^\s<>"'`]+/,
                    /tel:\+?[0-9\s-]{6,}/
                ].map(regex => regex.source).join('|'),
                'gi'
            ),
            (match) => {
                let cleanMatch = match;
                let trailingPunctuation = '';

                // Preserve sentence punctuation outside the token.
                while (cleanMatch.length > 0 && /[.,;:!?)\]]$/.test(cleanMatch)) {
                    trailingPunctuation = cleanMatch.slice(-1) + trailingPunctuation;
                    cleanMatch = cleanMatch.slice(0, -1);
                }

                if (!cleanMatch) return match;

                const token = `_@__TS_LINK_${counter++}__@_`;
                tokenMap[token] = cleanMatch;

                return token + trailingPunctuation;
            }
        );

        return { maskedText, tokenMap };
    }


    /**
     * Detect whether a string is likely a PHP date/time format.
     *
     * Only use this for Polylang string translation.
     *
     * @param {string} value String to check.
     * @returns {boolean}
     */
    isPhpDateFormat(value) {

        if (typeof value !== 'string' || !value.trim()) {
            return false;
        }

        const format = value.trim();

        // PHP date format characters.
        const tokens = new Set(
            'dDjlNSwzWFmMntLoYyaABgGhHisueIOPTZcrU'.split('')
        );

        let tokenCount = 0;
        let hasDateToken = false;
        let hasTimeToken = false;

        const dateTokens = new Set('dDjlNSwzWFmMntLoY');
        const timeTokens = new Set('aABgGhHisueIOPTZ');

        for (let i = 0; i < format.length; i++) {

            const char = format[i];

            // PHP escape character: next character is literal.
            if (char === '\\') {
                i++;
                continue;
            }

            if (tokens.has(char)) {

                tokenCount++;

                if (dateTokens.has(char)) {
                    hasDateToken = true;
                }

                if (timeTokens.has(char)) {
                    hasTimeToken = true;
                }

            } else if (/[a-zA-Z]/.test(char)) {

                // Unknown alphabetic character means this is
                // probably normal text, not a date format.
                return false;
            }
        }

        // Require at least two recognized format tokens.
        if (tokenCount < 2) {
            return false;
        }

        return hasDateToken || hasTimeToken;
    }


    /**
     * Helper: Translate text preserving exact HTML tags, structure, inline URLs/emails,
     * and Polylang-specific placeholders and special characters.
     *
     * @param {string} sourceText Source string.
     * @returns {Promise<string|HTMLElement>} Translated content with protected elements.
     */
    translateTextPreservingHtml(sourceText) {

        if (!sourceText || typeof sourceText !== 'string' || sourceText.trim() === '') {
            return sourceText || '';
        }

        const isPolylangStrings = window.TranslateSenseBulkData?.type === 'pll_strings';

        // Match HTML tags, HTML comments, code blocks and WordPress shortcodes.
        const tagRegex = /(<code\b[^>]*>[\s\S]*?<\/code\s*>|<!--[\s\S]*?-->|<[^>]+>|\[(?:[^\[\]]*)\])/gi;

        const parts = sourceText.split(tagRegex);
        const tempEle = document.createElement('div');

        // Polylang-specific protected tokens.
        // Do not include ordinary punctuation or normal words here.
        const pllTokenRegex = /(?:%%|%(?:\d+\$)?[-+#0 ']*\d*(?:\.\d+)?[bcdeEfFgGosuxX]|%\d*\$?[@])|\{\{[\s\S]*?\}\}|\$\{[\s\S]*?\}|\{[a-zA-Z_][\w.-]*\}|&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]+);|\\(?:[nrtbfv\\'"`]|u[0-9a-fA-F]{4}|x[0-9a-fA-F]{2})/gi;

        for (let i = 0; i < parts.length; i++) {

            const part = parts[i];
            const cleanText = part.trim();

            if (
                window.TranslateSenseBulkData?.type === 'pll_strings' &&
                this.isPhpDateFormat(cleanText)
            ) {
                this.appendNoTranslateSpanEle(part, tempEle);
                continue;
            }

            if (!part || !cleanText) {
                this.appendNoTranslateSpanEle(part, tempEle);
                continue;
            }

            // Preserve HTML tags, comments and shortcodes.
            if (
                (part.startsWith('<') && part.endsWith('>')) ||
                (part.startsWith('[') && part.endsWith(']'))
            ) {
                this.appendNoTranslateSpanEle(part, tempEle);
                continue;
            }

            // Preserve leading and trailing whitespace.
            const leadingMatch = part.match(/^\s*/);
            const trailingMatch = part.match(/\s*$/);

            const leadingSpace = leadingMatch ? leadingMatch[0] : '';
            const trailingSpace = trailingMatch ? trailingMatch[0] : '';

            if (isEmailOrUrl(cleanText)) {
                this.appendNoTranslateSpanEle(leadingSpace, tempEle);
                this.appendNoTranslateSpanEle(cleanText, tempEle);
                this.appendNoTranslateSpanEle(trailingSpace, tempEle);
                continue;
            }

            // Mask inline URLs and email addresses.
            const { maskedText, tokenMap } =
                TranslateSenseCore.maskUrlsAndEmails(cleanText);

            this.appendNoTranslateSpanEle(leadingSpace, tempEle);

            // Preserve existing URL/email tokens and additionally protect
            // Polylang placeholders when processing Polylang strings.
            if (
                maskedText.includes('_@__TS_LINK_') ||
                (isPolylangStrings && pllTokenRegex.test(maskedText))
            ) {
                // Reset regex state before splitting.
                pllTokenRegex.lastIndex = 0;

                const combinedRegex = isPolylangStrings ? /(_@__TS_LINK_\d+__@_|%%|%(?:\d+\$)?[-+#0 ']*\d*(?:\.\d+)?[bcdeEfFgGosuxX]|%\d*\$?[@]|\{\{[\s\S]*?\}\}|\$\{[\s\S]*?\}|\{[a-zA-Z_][\w.-]*\}|&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]+);|\\(?:[nrtbfv\\'"`]|u[0-9a-fA-F]{4}|x[0-9a-fA-F]{2}))/gi : /(_@__TS_LINK_\d+__@_)/gi;

                const textParts = maskedText.split(combinedRegex);

                for (const textPart of textParts) {

                    if (!textPart) {
                        continue;
                    }

                    // Restore and preserve URL/email tokens.
                    if (
                        Object.prototype.hasOwnProperty.call(tokenMap, textPart)
                    ) {
                        this.appendNoTranslateSpanEle(
                            tokenMap[textPart],
                            tempEle
                        );
                        continue;
                    }

                    // Preserve Polylang-specific placeholders.
                    if (
                        isPolylangStrings &&
                        combinedRegex.test(textPart) &&
                        !textPart.startsWith('_@__TS_LINK_')
                    ) {
                        combinedRegex.lastIndex = 0;

                        this.appendNoTranslateSpanEle(textPart, tempEle);
                        continue;
                    }

                    combinedRegex.lastIndex = 0;

                    // Preserve whitespace inside individual text segments.
                    const textLeading = textPart.match(/^\s*/);
                    const textTrailing = textPart.match(/\s*$/);

                    const textLeadingSpace = textLeading ? textLeading[0] : '';
                    const textTrailingSpace = textTrailing ? textTrailing[0] : '';

                    this.appendNoTranslateSpanEle(textLeadingSpace, tempEle);

                    const actualText = textPart.slice(
                        textLeadingSpace.length,
                        textPart.length - textTrailingSpace.length
                    );

                    if (actualText) {
                        tempEle.appendChild(
                            document.createTextNode(actualText)
                        );
                    }

                    this.appendNoTranslateSpanEle(textTrailingSpace, tempEle);
                }

            } else {
                tempEle.appendChild(document.createTextNode(maskedText));
            }

            this.appendNoTranslateSpanEle(trailingSpace, tempEle);
        }

        return tempEle;
    }

    appendNoTranslateSpanEle(content, ele = null) {
        const wrapEle = this.createNoTranslateEle(content);

        if (!wrapEle) {
            return;
        }

        ele.appendChild(wrapEle);
    }

    createNoTranslateEle(content) {
        if (undefined === content || null === content || content === '') {
            return false;
        }

        const span = document.createElement('span');
        span.className = 'notranslate'
        span.textContent = content

        return span;
    }

    /**
     * Execute translation using the registered provider.
     * 
     * @param {string} providerId Provider ID to use
     * @param {Object} params Parameters object { items, sourceLang, targetLang, postId, signal }
     *        items is an array of { hash, content/source, widget_id, field }
     * @param {Function} [onProgressCallback] Callback invoked on translation: callback({ hash, source, translated, status, error })
     * @returns {Promise<Array<Object>>} Resolves with array of { hash, source, translated, status, error }
     */
    async translate(providerId, params, onProgressCallback) {
        if (params && params.signal && params.signal.aborted) {
            const abortErr = new Error('Translation cancelled by user');
            abortErr.name = 'AbortError';
            throw abortErr;
        }

        const provider = this.getProvider(providerId);
        if (!provider) {
            const err = new Error(`Translation provider "${providerId}" is not registered.`);
            console.error(err.message);
            throw err;
        }

        const safeCallback = typeof onProgressCallback === 'function' ? onProgressCallback : () => { };

        // Filter out items that are email addresses or URLs
        const translatableItems = [];
        const skippedResults = [];

        (params.items || []).forEach((item) => {
            const text = item.content || item.source || '';
            if (isEmailOrUrl(text)) {
                const res = {
                    hash: item.hash,
                    source: text,
                    translated: text,
                    status: 'Completed',
                };
                skippedResults.push(res);
                safeCallback(res);
            } else {
                translatableItems.push(item);
            }
        });

        if (translatableItems.length === 0) {
            return skippedResults;
        }

        try {
            const results = await provider.translate({ ...params, items: translatableItems }, safeCallback);
            return [...skippedResults, ...(Array.isArray(results) ? results : [])];
        } catch (error) {
            console.error(`[TranslateSense] Error translating with provider "${providerId}":`, error);
            throw error;
        }
    }
    /**
     * Register a Page Editor live updater (e.g. 'gutenberg', 'elementor', 'classic').
     * 
     * @param {string} id Unique editor ID
     * @param {Object} options
     * @param {string} options.title Human readable name
     * @param {Function} options.isActive Function returning boolean if editor is currently loaded
     * @param {Function} options.apply Function (strings, options) to apply translated content live
     */
    registerPageEditor(id, options) {
        if (!id || typeof id !== 'string') {
            console.error('[TranslateSense] Invalid editor ID:', id);
            return;
        }

        if (!options || typeof options.apply !== 'function') {
            console.error(`[TranslateSense] Editor "${id}" must provide an apply() function.`);
            return;
        }

        const editorData = {
            id,
            title: options.title || id,
            isActive: typeof options.isActive === 'function' ? options.isActive : () => false,
            apply: options.apply,
        };

        this.pageEditors.set(id, editorData);
    }

    /**
     * Get registered page editor by ID.
     * @param {string} id
     * @returns {Object|null}
     */
    getPageEditor(id) {
        return this.pageEditors.get(id) || null;
    }

    /**
     * Detect and return the currently active page editor.
     * @returns {Object|null}
     */
    getActivePageEditor() {
        for (const editor of this.pageEditors.values()) {
            try {
                if (editor.isActive()) {
                    return editor;
                }
            } catch (e) {
                console.warn(`[TranslateSense] Error checking isActive for editor "${editor.id}":`, e);
            }
        }
        return null;
    }

    /**
     * Apply translated strings live to the specified or automatically detected page editor.
     * 
     * @param {string} [editorId] Optional specific editor ID ('gutenberg', 'elementor', 'classic')
     * @param {Object} options
     * @param {Array<Object>} options.strings Array of { field, widget_id, source, translated, hash }
     * @returns {Promise<Object>} Status object { success: boolean, editor: string, count: number }
     */
    async applyToPageEditor(editorId, params = {}) {
        const strings = params.strings || [];
        const options = params.options || {};
        const sourcePageData = params.sourcePageData || options.sourcePageData || null;

        if (!Array.isArray(strings) || strings.length === 0) {
            return { success: false, message: __('No strings to apply', 'translatesense') };
        }

        let editor = editorId ? this.getPageEditor(editorId) : null;
        if (!editor || (typeof editor.isActive === 'function' && !editor.isActive())) {
            editor = this.getActivePageEditor();
        }

        if (!editor) {
            console.warn('[TranslateSense] No active page editor matched. Falling back to universal meta updater.');
            if (window.TranslateSenseMetaUpdater) {
                window.TranslateSenseMetaUpdater.apply(strings, { ...options, sourcePageData, core: this });
            }
            return { success: true, editor: 'generic', count: strings.length };
        }

        try {
            await editor.apply(strings, { ...options, sourcePageData, core: this });
            return { success: true, editor: editor.id, count: strings.length };
        } catch (error) {
            console.error(`[TranslateSense] Error applying translation to editor "${editor.id}":`, error);
        }
    }

    /**
     * Fetch comprehensive page content from REST endpoint (/get-page-content).
     * Returns post_title, post_content, post_excerpt, meta fields, etc.
     * 
     * @param {number} postId Post ID to retrieve
     * @param {Array<string>|string} [fields=[]] Optional specific fields filter
     * @returns {Promise<Object>}
     */
    async getPageContent(postId, fields = []) {
        const config = window.TranslateSenseEditorData || window.TranslateSenseBulkData || {};
        const restUrl = config.restUrl || '/wp-json/translatesense/v1/';
        const nonce = config.nonce || '';
        const id = postId || config.postId || 0;

        if (!id) {
            console.error('Missing post ID for getPageContent');
        }

        this.pageContentCache = this.pageContentCache || new Map();
        const fieldsStr = Array.isArray(fields) ? fields.join(',') : (fields || '');
        const cacheKey = `${id}_${fieldsStr}`;

        if (this.pageContentCache.has(cacheKey)) {
            return this.pageContentCache.get(cacheKey);
        }

        let url = restUrl + 'get-page-content?post_id=' + encodeURIComponent(id);
        if (fieldsStr) {
            url += '&fields=' + encodeURIComponent(fieldsStr);
        }

        const response = await fetch(url, {
            method: 'GET',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': nonce,
            },
        });

        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        const data = await response.json();
        this.pageContentCache.set(cacheKey, data);
        return data;
    }

    /**
     * Fetch block configuration rules parsed from editor-xml-config REST endpoint.
     */
    async getEditorConfig(editor = null, cache) {

        if (!editor) {
            return;
        }

        this.editorConfigCache = this.editorConfigCache || new Map();

        if (cache) {
            return cache;
        }

        if (this.editorConfigCache.has(editor)) {
            return this.editorConfigCache.get(editor);
        }

        const config = window.TranslateSenseEditorData || window.TranslateSenseBulkData || {};
        const restUrl = config.restUrl || '/wp-json/translatesense/v1/';
        const nonce = config.nonce || '';

        try {
            const response = await fetch(restUrl + 'editor-xml-config?editor=' + editor, {
                method: 'GET',
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce,
                },
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const data = await response.json();
            if (data && data.rules) {
                this.editorConfigCache.set(editor, data.rules);
                return data.rules;
            }
        } catch (err) {
            console.warn('[TranslateSense] Could not fetch /editor-xml-config?editor=' + editor + ':', err);
        }

        return {};
    }
}

export default TranslateSenseCore;