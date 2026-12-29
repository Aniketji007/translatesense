import { useState, useCallback, useRef, useEffect } from '@wordpress/element';
import { getEvaluatedProviders } from '../../services/providers/providerService';
import { extractPostStrings, markPostTranslated } from '../services/pageTranslationService';
import { getCoreInstance } from '../../services/core/coreService';
import { parseHideReviewNotice } from '../../services/api/reviewService';
import { isEmailOrUrl } from '../../utils/validation';
import { formatMs } from '../../utils/formatting';

import { __, _n, sprintf } from '@wordpress/i18n';
function isTranslatedStringValid(item) {
  return Boolean(
    item &&
    !item.error &&
    item.status !== 'Failed' &&
    item.status !== 'Pending' &&
    item.translated !== null &&
    item.translated !== undefined &&
    String(item.translated).trim() !== ''
  );
}

function applyTranslationResult(list, result, core, providerId, options = {}) {
  const { saveToCore = false, useCustomFieldPackage = true } = options;
  const isSuccess = Boolean(
    result &&
    (result.isSuccess !== undefined
      ? result.isSuccess
      : (result.status !== 'AI Failed' &&
        result.translated !== null &&
        result.translated !== undefined &&
        String(result.translated).trim() !== ''))
  );

  return list.map((item) => {
    if (item.value === result?.source || (result?.hash && item.hash === result.hash)) {
      if (isSuccess) {
        if (saveToCore && core) {
          let packageName = item.name;
          if (useCustomFieldPackage && packageName && packageName.startsWith('custom_field') && item.key) {
            packageName = `custom_field_${item.key}`;
          }
          core.saveSourceString(packageName, item.value, packageName);
          core.saveTranslatedString(
            packageName,
            item.source,
            item.value,
            result.translated,
            providerId,
            packageName
          );
        }
        return {
          ...item,
          providerTranslated: result.translated,
          translated: result.translated,
          status: result.status || 'Completed',
          error: null,
        };
      }

      const prevValid =
        item.translated !== null && item.translated !== undefined && String(item.translated).trim() !== '';
      return {
        ...item,
        providerTranslated: prevValid ? item.providerTranslated : '',
        translated: prevValid ? item.translated : '',
        status: prevValid ? item.status : 'Failed',
        error: result?.error || __('Translation failed or empty', 'translatesense'),
      };
    }
    return item;
  });
}

function getStringScope(item) {
  const name = String(item?.name || item?.widget_id || '').toLowerCase();
  if (name === 'post_title') return 'title';
  if (name.startsWith('custom_field')) return 'custom_fields';
  return 'content';
}

function getScopeCounts(list) {
  const counts = { title: 0, custom_fields: 0, content: 0, blocks: 0, total: 0 };
  if (!Array.isArray(list)) return counts;
  const blockIndices = new Set();
  list.forEach((item) => {
    const scope = getStringScope(item);
    counts[scope] += 1;
    counts.total += 1;
    if (scope === 'content' && typeof item?.block_index === 'number' && item.block_index >= 0) {
      blockIndices.add(item.block_index);
    }
  });
  counts.blocks = blockIndices.size;
  return counts;
}

export function usePageTranslation(config = {}) {
  const [isProviderModalOpen, setIsProviderModalOpen] = useState(false);
  const [isReviewModalOpen, setIsReviewModalOpen] = useState(false);
  const [isSourcePromptOpen, setIsSourcePromptOpen] = useState(null);
  const [errorModal, setErrorModal] = useState({ isOpen: false, title: '', message: '', errorObj: null });

  const [providers, setProviders] = useState([]);
  const [selectedProvider, setSelectedProvider] = useState('openai');

  const [extractedStrings, setExtractedStrings] = useState([]);
  const [strings, setStrings] = useState([]);
  const [sourcePageData, setSourcePageData] = useState(null);

  // Failure tracking & retry state
  const [hasAttemptedTranslation, setHasAttemptedTranslation] = useState(false);
  const [isTranslationComplete, setIsTranslationComplete] = useState(false);
  const [isRetrying, setIsRetrying] = useState(false);

  // Progress overlay state
  const [progress, setProgress] = useState({
    isOpen: false,
    percent: 0,
    status: '',
    subText: '',
    isExtracting: false,
  });

  // Stats
  const [translationStats, setTranslationStats] = useState({
    timeTaken: '0.0s',
    timeTakenMs: 0,
    totalChars: 0,
    translatedChars: 0,
    stringCount: 0,
  });

  const [isCustomFieldsSyncEnabled, setIsCustomFieldsSyncEnabled] = useState(
    Boolean(
      config.isCustomFieldsSyncEnabled ||
      (typeof window !== 'undefined' &&
        (window.TranslateSenseEditorData?.isCustomFieldsSyncEnabled ||
          window.TranslateSenseBulkData?.isCustomFieldsSyncEnabled)) ||
      false
    )
  );
  const [skippedCustomFieldsCount, setSkippedCustomFieldsCount] = useState(0);
  const [hideReviewNotice, setHideReviewNotice] = useState(true);
  const hasDismissedReviewRef = useRef(false);

  // Re-translation status & scope counts fetched when opening Provider Modal
  const [retranslateStatus, setRetranslateStatus] = useState({
    loading: false,
    loaded: false,
    error: '',
    hasManifest: false,
    manifestState: '',
    strings: [],
    counts: { title: 0, custom_fields: 0, content: 0, blocks: 0, total: 0 },
  });

  const handleDismissReviewNotice = useCallback(() => {
    hasDismissedReviewRef.current = true;
    setHideReviewNotice(true);
    setSourcePageData((prev) => (prev ? { ...prev, hideReviewNotice: true } : prev));
    const core = getCoreInstance();
    if (core && core.pageContentCache instanceof Map) {
      core.pageContentCache.forEach((cached) => {
        if (cached && typeof cached === 'object') {
          cached.hideReviewNotice = true;
        }
      });
    }
  }, []);

  const lastCompletedProviderRef = useRef('');
  const lastCompletedTargetLangRef = useRef('');
  const modalTimerRef = useRef(null);

  useEffect(() => {
    return () => {
      if (modalTimerRef.current) {
        clearTimeout(modalTimerRef.current);
        modalTimerRef.current = null;
      }
    };
  }, []);

  const targetLang = config.targetLanguage || 'es';
  const sourceLang = config.sourceLanguage || config.defaultLanguage || 'en';
  const sourcePostId = config.sourcePostId || 0;
  const postId = config.postId || 0;
  const editorType = config.editorType || 'classic';
  const isRetranslate = Boolean(config.isRetranslate);

  // Load providers
  const loadProviders = useCallback(async () => {
    try {
      const list = await getEvaluatedProviders(sourceLang, targetLang);
      setProviders(list);

      const defaultProv = config.defaultProvider || '';
      let chosen = list.find((p) => p.isAvailable && p.id === defaultProv)?.id;
      if (!chosen) {
        chosen = list.find((p) => p.isAvailable)?.id || list[0]?.id || 'openai';
      }
      setSelectedProvider(chosen);
    } catch (err) {
      console.warn('[TranslateSense] Could not evaluate providers:', err);
    }
  }, [sourceLang, targetLang, config.defaultProvider]);

  // Check if translation is 100% completed in current session
  const isTranslationCompleted = useCallback(
    (providerId) => {
      const prov = providerId || selectedProvider;
      if (!prov || !Array.isArray(strings) || strings.length === 0) return false;
      if (
        lastCompletedProviderRef.current !== prov ||
        lastCompletedTargetLangRef.current !== targetLang
      ) {
        return false;
      }
      return strings.every((s) => s.translated !== null && s.translated !== undefined && String(s.translated).trim() !== '');
    },
    [selectedProvider, strings, targetLang]
  );

  // Fetch re-translation change status & per-scope counts when Provider Modal opens
  const checkRetranslateStatus = useCallback(async () => {
    if (!isRetranslate || !sourcePostId || !postId) return null;

    setRetranslateStatus((prev) => ({
      ...prev,
      loading: true,
      loaded: false,
      error: '',
    }));

    try {
      const res = await extractPostStrings(sourcePostId, editorType, targetLang, {
        changedOnly: true,
        targetPostId: postId,
      });

      if (res && res.custom_fields_sync_enabled !== undefined) {
        setIsCustomFieldsSyncEnabled(Boolean(res.custom_fields_sync_enabled));
      }
      if (res && res.skipped_custom_fields_count !== undefined) {
        setSkippedCustomFieldsCount(Number(res.skipped_custom_fields_count) || 0);
      }

      const resStrings = Array.isArray(res?.strings) ? res.strings : [];
      const filteredStrings = resStrings.filter((s) => !isEmailOrUrl(s.value || ''));
      const counts = getScopeCounts(filteredStrings);
      const status = {
        loading: false,
        loaded: true,
        error: '',
        hasManifest: Boolean(res?.has_manifest),
        manifestState: res?.manifest_state || '',
        strings: filteredStrings,
        counts,
      };
      setRetranslateStatus(status);
      return status;
    } catch (err) {
      const status = {
        loading: false,
        loaded: true,
        error: err?.message || __('Could not check re-translation status.', 'translatesense'),
        hasManifest: false,
        manifestState: '',
        strings: [],
        counts: { title: 0, custom_fields: 0, content: 0, blocks: 0, total: 0 },
      };
      setRetranslateStatus(status);
      return status;
    }
  }, [isRetranslate, sourcePostId, postId, editorType, targetLang]);

  // Extract strings and run translation
  const extractAndTranslate = useCallback(
    async (chosenProvider) => {
      if (isRetranslate) {
        return;
      }
      const prov = chosenProvider || selectedProvider;
      const core = getCoreInstance();

      setIsReviewModalOpen(true);

      // If translation already complete for this provider and language, open review modal directly
      if (isTranslationCompleted(prov)) {
        setIsTranslationComplete(true);
        return;
      }

      setIsTranslationComplete(false);

      if (!sourcePostId) return;

      setProgress({
        isOpen: false,
        percent: 0,
        status: __('Extracting strings...', 'translatesense'),
        subText: __('Initializing translation...', 'translatesense'),
        isExtracting: true,
      });

      // 1. Fetch sourcePageData if not present
      let pageData = sourcePageData;
      if (!pageData && core && typeof core.getPageContent === 'function') {
        try {
          pageData = await core.getPageContent(sourcePostId);
          setSourcePageData(pageData);
          if (!hasDismissedReviewRef.current) {
            setHideReviewNotice(parseHideReviewNotice(pageData));
          }
        } catch (e) {
          console.warn('[TranslateSense] Could not fetch source page data:', e);
          setHideReviewNotice(true);
        }
      }

      // 2. Fetch extracted strings
      let rawStrings = extractedStrings;
      if (!rawStrings || rawStrings.length === 0) {
        try {
          const res = await extractPostStrings(sourcePostId, editorType, targetLang);
          if (res && res.custom_fields_sync_enabled !== undefined) {
            setIsCustomFieldsSyncEnabled(Boolean(res.custom_fields_sync_enabled));
          }
          if (res && res.skipped_custom_fields_count !== undefined) {
            setSkippedCustomFieldsCount(Number(res.skipped_custom_fields_count) || 0);
          }
          const resStrings = Array.isArray(res.strings) ? res.strings : [];
          const sourceStrings = resStrings.filter((s) => !isEmailOrUrl(s.value || ''));

          rawStrings = [];
          const allowedFields = {};

          sourceStrings.forEach((string) => {
            rawStrings.push(string);

            if (string.name && string.name.startsWith('custom_field')) {
              allowedFields[string.key] = { translate: true, source: string.source, value: string.value, fieldType: string.name };
            }
          });

          if (Object.keys(allowedFields).length > 0) {
            setSourcePageData(prev => { return { ...prev, allowedFields } })
          }

          setExtractedStrings(rawStrings);
        } catch (err) {
          setProgress({ isOpen: false, percent: 0, status: '', subText: '', isExtracting: false });
          setIsReviewModalOpen(false);
          alert(sprintf( /* translators: %s: Error message. */ __('Extraction Error: %s', 'translatesense'), err.message || __('Unknown error', 'translatesense')));
          return;
        }
      }

      // 3. Prepare initial strings array checking Core cache
      const currentStrings = rawStrings.map((s) => {
        let translated = '';
        let status = 'Pending';
        if (core) {
          let packageName = s.name;

          if (packageName && packageName !== '' && packageName.startsWith('custom_field') && s.key) {
            packageName = `custom_field_${s.key}`;
          }

          const cached = core.getTranslatedString(packageName, s.value, null, packageName);
          if (cached && typeof cached === 'object' && cached.translate) {
            translated = cached.translate;
            status = 'Completed';
          } else if (typeof cached === 'string' && cached.trim() !== '') {
            translated = cached;
            status = 'Completed';
          }
        }
        return {
          ...s,
          providerTranslated: s.providerTranslated || translated || '',
          translated,
          status,
        };
      });

      setStrings(currentStrings);

      // Check if all already translated
      const allDone =
        currentStrings.length > 0 &&
        currentStrings.every((s) => s.translated && String(s.translated).trim() !== '');

      if (allDone) {
        lastCompletedProviderRef.current = prov;
        lastCompletedTargetLangRef.current = targetLang;
        setHasAttemptedTranslation(true);
        setIsTranslationComplete(true);
        setProgress({ isOpen: false, percent: 100, status: '', subText: '', isExtracting: false });
        setIsReviewModalOpen(true);
        return;
      }

      // 4. Perform translation batch
      const total = currentStrings.length;
      setProgress({
        isOpen: true,
        percent: 0,
        status: __('Translating strings...', 'translatesense'),
        subText: sprintf( /* translators: %s: Total number of strings. */ __('0 of %s strings translated', 'translatesense'), total),
        isExtracting: false,
      });

      const startTime = performance.now();
      const itemsToTranslate = currentStrings.map((s) => ({
        hash: s.hash,
        widget_id: s.name,
        field: s.key,
        source: s.source || s.value,
        content: s.value,
      }));
      let trackedStrings = currentStrings.map((s) => ({ ...s }));

      try {
        let translateResults = null;
        if (core) {
          translateResults = await core.translate(
            prov,
            {
              items: itemsToTranslate,
              sourceLang: sourceLang || 'en',
              targetLang,
              postId,
              destroyWidget: true,
              destroyModal: true
            },
            (result) => {
              trackedStrings = applyTranslationResult(trackedStrings, result, core, prov, {
                saveToCore: true,
                useCustomFieldPackage: true,
              });

              const completedCountNow = trackedStrings.filter(isTranslatedStringValid).length;
              const percentage = Math.min(100, Math.max(0, Math.round((completedCountNow / total) * 100)));

              setStrings((prevList) =>
                applyTranslationResult(prevList, result, core, prov, {
                  saveToCore: false,
                  useCustomFieldPackage: true,
                })
              );

              setProgress({
                isOpen: true,
                percent: percentage,
                status: sprintf( /* translators: %s: Progress percentage. */ __('Translating strings... (%s%%)', 'translatesense'), percentage),
                subText: sprintf( /* translators: 1: Number of translated strings, 2: Total number of strings. */ __('%1$s of %2$s strings translated', 'translatesense'), completedCountNow, total),
                isExtracting: false,
              });
            }
          );
        }

        const elapsedMs = performance.now() - startTime;
        const totalSourceChars = currentStrings.reduce(
          (sum, s) => sum + String(s.value || '').length,
          0
        );
        const completedItems = trackedStrings.filter(isTranslatedStringValid);
        const completedCount = completedItems.length;
        const failedCount = trackedStrings.length - completedCount;
        const translatedChars = completedItems.reduce(
          (sum, s) => sum + String(s.value || '').length,
          0
        );
        const allSucceeded = Boolean(
          Array.isArray(translateResults) &&
          trackedStrings.length > 0 &&
          failedCount === 0
        );

        setTranslationStats({
          timeTaken: formatMs(elapsedMs),
          timeTakenMs: Math.round(elapsedMs),
          totalChars: totalSourceChars,
          translatedChars,
          stringCount: total,
        });

        if (allSucceeded) {
          setProgress({
            isOpen: true,
            percent: 100,
            status: __('✓ Translation Completed (100%)', 'translatesense'),
            subText: sprintf( /* translators: %s: Total number of strings. */ __('All %s strings translated successfully!', 'translatesense'), total),
            isExtracting: false,
          });
          lastCompletedProviderRef.current = prov;
          lastCompletedTargetLangRef.current = targetLang;
        } else {
          const finalPct = Math.min(100, Math.max(0, Math.round((completedCount / total) * 100)));
          setProgress({
            isOpen: true,
            percent: finalPct,
            status: sprintf( /* translators: %1$s: Completed count, %2$s: Total number of strings. */ __('Translation Completed (%1$s/%2$s)', 'translatesense'), completedCount, total),
            subText: sprintf( /* translators: %1$s: Completed count, %2$s: Failed count. */ __('%1$s translated, %2$s untranslated', 'translatesense'), completedCount, failedCount),
            isExtracting: false,
          });
          lastCompletedProviderRef.current = null;
        }

        setIsTranslationComplete(allSucceeded);
        setHasAttemptedTranslation(true);

        if (modalTimerRef.current) {
          clearTimeout(modalTimerRef.current);
        }
        modalTimerRef.current = setTimeout(() => {
          modalTimerRef.current = null;
          setProgress((p) => ({ ...p, isOpen: false }));
          setIsReviewModalOpen(true);
        }, allSucceeded ? 3000 : 2000);
      } catch (err) {
        setIsTranslationComplete(false);
        setHasAttemptedTranslation(true);
        setProgress((p) => ({ ...p, isOpen: false }));
        setIsReviewModalOpen(true);
        console.error('[TranslateSense] Translation Batch Error:', err);
      }
    },
    [
      selectedProvider,
      isTranslationCompleted,
      sourcePostId,
      sourcePageData,
      extractedStrings,
      editorType,
      targetLang,
      sourceLang,
      postId,
      isRetranslate,
      retranslateStatus,
    ]
  );

  // Re-translate only failed, empty, or missing strings
  const retranslateFailed = useCallback(async () => {
    if (isRetrying) return;

    const prov = selectedProvider;
    if (!['openai', 'gemini', 'deepseek', 'claude'].includes(prov)) return;

    // Collect ONLY untranslated or failed strings
    const failedStrings = strings.filter(
      (s) => s.translated === null || s.translated === undefined || String(s.translated).trim() === ''
    );

    if (failedStrings.length === 0) return;

    setIsRetrying(true);
    setIsTranslationComplete(false);
    const core = getCoreInstance();
    const totalFailed = failedStrings.length;

    setProgress({
      isOpen: true,
      percent: 0,
      status: sprintf(
        /* translators: %s: Number of untranslated strings. */
        _n('Re-translating %s untranslated string...', 'Re-translating %s untranslated strings...', totalFailed, 'translatesense'),
        totalFailed
      ),
      subText: sprintf( /* translators: %1$s: Retried count, %2$s: Total failed count. */ __('%1$s of %2$s retried', 'translatesense'), 0, totalFailed),
      isExtracting: false,
    });

    const itemsToRetry = failedStrings.map((s) => ({
      hash: s.hash,
      widget_id: s.name,
      field: s.key,
      source: s.source || s.value,
      content: s.value,
    }));
    let trackedStrings = strings.map((s) => ({ ...s }));

    try {
      let retriedCount = 0;
      let successfulRetryCount = 0;
      let retryResults = null;

      if (core) {
        retryResults = await core.translate(
          prov,
          {
            items: itemsToRetry,
            sourceLang: sourceLang || 'en',
            targetLang,
            postId,
          },
          (result) => {
            retriedCount++;
            const isSuccess = Boolean(
              result.isSuccess !== undefined
                ? result.isSuccess
                : (result.status !== 'AI Failed' && result.translated !== null && result.translated !== undefined && String(result.translated).trim() !== '')
            );

            if (isSuccess) {
              successfulRetryCount++;
            }

            trackedStrings = applyTranslationResult(trackedStrings, result, core, prov, {
              saveToCore: true,
              useCustomFieldPackage: false,
            });

            setStrings((prevList) =>
              applyTranslationResult(prevList, result, core, prov, {
                saveToCore: false,
                useCustomFieldPackage: false,
              })
            );

            const percentage = Math.min(100, Math.max(0, Math.round((retriedCount / totalFailed) * 100)));
            setProgress((p) => ({
              ...p,
              isOpen: true,
              percent: percentage,
              subText: sprintf( /* translators: %1$s: Retried count, %2$s: Total failed count, %3$s: Succeeded count. */ __('%1$s of %2$s retried (%3$s succeeded)', 'translatesense'), retriedCount, totalFailed, successfulRetryCount),
            }));
          }
        );
      }

      const completedItems = trackedStrings.filter(isTranslatedStringValid);
      const remainingFailed = trackedStrings.length - completedItems.length;
      const allSuccess = Boolean(
        Array.isArray(retryResults) &&
        successfulRetryCount === totalFailed &&
        trackedStrings.length > 0 &&
        remainingFailed === 0
      );

      setTranslationStats((prev) => ({
        ...prev,
        translatedChars: completedItems.reduce((sum, s) => sum + String(s.value || '').length, 0),
      }));

      setProgress({
        isOpen: true,
        percent: 100,
        status: allSuccess ? __('✓ All Strings Translated', 'translatesense') : __('Retry Completed', 'translatesense'),
        subText: sprintf( /* translators: %1$s: Successful retry count, %2$s: Total failed. */ __('%1$s of %2$s strings translated successfully', 'translatesense'), successfulRetryCount, totalFailed),
        isExtracting: false,
      });

      if (allSuccess) {
        lastCompletedProviderRef.current = prov;
        lastCompletedTargetLangRef.current = targetLang;
      }

      setIsTranslationComplete(allSuccess);

      if (modalTimerRef.current) {
        clearTimeout(modalTimerRef.current);
      }
      modalTimerRef.current = setTimeout(() => {
        modalTimerRef.current = null;
        setProgress((p) => ({ ...p, isOpen: false }));
      }, 1800);
    } catch (err) {
      setIsTranslationComplete(false);
      console.error('[TranslateSense] Error during re-translation:', err);
      setProgress((p) => ({
        ...p,
        isOpen: false,
      }));
    } finally {
      setIsRetrying(false);
      setHasAttemptedTranslation(true);
    }
  }, [isRetrying, selectedProvider, strings, sourceLang, targetLang, postId]);

  // Derive visibility of the Re-Translate All button
  const isEligibleProvider = ['openai', 'gemini', 'deepseek', 'claude'].includes(selectedProvider);
  const untranslatedCount = Array.isArray(strings)
    ? strings.filter((s) => s.translated === null || s.translated === undefined || String(s.translated).trim() === '').length
    : 0;

  const showReTranslateAll = Boolean(
    hasAttemptedTranslation &&
    isEligibleProvider &&
    untranslatedCount > 0
  );

  // Apply translations to active editor
  const applyTranslationsToPage = useCallback(async () => {
    const core = getCoreInstance();

    // 1. Sync valid strings to Core
    if (core) {
      strings.forEach((s) => {
        if (s.translated !== null && s.translated !== undefined && String(s.translated).trim() !== '') {
          core.saveSourceString(s.name, s.value, s.name);
          core.saveTranslatedString(s.name, s.source || s.value, s.value, s.translated, selectedProvider, s.name);
        }
      });
    }

    // Apply content/meta strings through the active editor adapter.
    const res = await core.applyToPageEditor(editorType, {
      strings,
      sourcePageData,
      options: {
        provider: selectedProvider,
        sourcePostId,
      },
    });

    setIsReviewModalOpen(false);

    // Complete post translation completion workflow via existing mark-translated route.
    if (postId) {
      const successfulStrings = strings.filter(isTranslatedStringValid);
      const isFullyCompleted = strings.length > 0 && successfulStrings.length === strings.length;
      const totalChars = isFullyCompleted
        ? successfulStrings.reduce((sum, s) => sum + String(s.value || '').length, 0)
        : 0;
      const totalStrs = isFullyCompleted ? successfulStrings.length : 0;

      const inMemoryTranslations = {};
      if (core && typeof core.getTranslatedStrings === 'function') {
        const translatedStrings = core.getTranslatedStrings();
        if (translatedStrings) {
          const items =
            typeof translatedStrings.values === 'function'
              ? Array.from(translatedStrings.values())
              : Object.values(translatedStrings);

          items.forEach((resultItem) => {
            if (
              !resultItem ||
              !resultItem.hash ||
              resultItem.translated === null ||
              resultItem.translated === undefined
            ) {
              return;
            }

            const widgetId = String(resultItem.widget_id || '');
            if (
              widgetId === 'post_title' ||
              widgetId.startsWith('custom_field')
            ) {
              const hashKey = String(resultItem.hash).trim();
              const translatedVal = String(resultItem.translated);
              if (hashKey !== '' && translatedVal.trim() !== '') {
                inMemoryTranslations[resultItem.hash] = resultItem.translated;
              }
            }
          });
        }
      }

      markPostTranslated({
        post_id: postId,
        status: isFullyCompleted ? 'success' : 'incomplete',
        total_characters: totalChars,
        total_strings: totalStrs,
        provider: selectedProvider || 'openai',
        time_take: translationStats.timeTakenMs || 0,
        in_memory_translation: inMemoryTranslations,
      }).catch((err) => console.warn('[TranslateSense] Could not update stats:', err));
    }

    return res;
  }, [strings, selectedProvider, postId, translationStats, editorType, sourcePageData, isRetranslate, sourcePostId]);

  return {
    isProviderModalOpen,
    setIsProviderModalOpen,
    isReviewModalOpen,
    setIsReviewModalOpen,
    isSourcePromptOpen,
    setIsSourcePromptOpen,
    errorModal,
    setErrorModal,
    providers,
    loadProviders,
    selectedProvider,
    setSelectedProvider,
    strings,
    setStrings,
    progress,
    translationStats,
    extractAndTranslate,
    retranslateStatus,
    checkRetranslateStatus,
    retranslateFailed,
    showReTranslateAll,
    isRetrying,
    isTranslationComplete,
    applyTranslationsToPage,
    isTranslationCompleted,
    targetLang,
    sourceLang,
    isCustomFieldsSyncEnabled,
    skippedCustomFieldsCount,
    hideReviewNotice,
    handleDismissReviewNotice,
  };
}
