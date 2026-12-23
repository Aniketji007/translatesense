/**
 * State and execution hook for Polylang existing string translation.
 * Uses backend-driven retrieval, standardized { strings, languages, meta } data, and Save.
 */

import { useState, useRef, useCallback, useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { getCoreInstance } from '../../services/core/coreService';
import { isBrowserAiProvider } from '../../services/providers/providerService';
import {
  retrievePolylangStrings,
  translateServerStrings,
  savePolylangStrings,
} from '../services/translation';
import { computeTranslationStats } from '../utils/dom';

const SERVER_BATCH_SIZE = 10;

function isAbortError(err) {
  return Boolean(err && err.name === 'AbortError');
}

function isFatalProviderError(err) {
  if (!err) return false;
  const status = Number(err.status || 0);
  const msg = String(err.message || '').toLowerCase();
  return (
    status === 401 ||
    status === 403 ||
    status === 429 ||
    msg.includes('rate limit') ||
    msg.includes('quota') ||
    msg.includes('api key')
  );
}

function getLangName(langSlug, allLanguages) {
  const found = allLanguages.find((l) => l.slug === langSlug);
  return found ? found.name : langSlug.toUpperCase();
}

function buildInitialResults(data, targetLanguages, isMissingOnly) {
  const results = {};
  const pairsByLang = {};
  let pendingCount = 0;

  const stringKeys = Object.keys((data && data.strings) || {});

  targetLanguages.forEach((slug) => {
    pairsByLang[slug] = [];
  });

  stringKeys.forEach((key) => {
    const source = data.strings[key] || '';
    results[key] = {};

    targetLanguages.forEach((slug) => {
      const existingVal =
        data.languages && data.languages[slug] && data.languages[slug][key] !== undefined
          ? String(data.languages[slug][key])
          : '';
      const hasExisting = existingVal.trim() !== '';

      if (isMissingOnly && hasExisting) {
        results[key][slug] = {
          status: 'existing',
          value: existingVal,
          originalValue: existingVal,
          dirty: false,
          saveStatus: '',
          saveError: '',
        };
      } else {
        results[key][slug] = {
          status: 'pending',
          value: existingVal,
          originalValue: existingVal,
          dirty: false,
          saveStatus: '',
          saveError: '',
        };
        pairsByLang[slug].push({ key, source });
        pendingCount += 1;
      }
    });
  });

  return { results, pairsByLang, pendingCount };
}

export function useStringTranslation({ allLanguages = [], defaultLanguage = '' }) {
  const [phase, setPhase] = useState('idle'); // 'idle' | 'select' | 'retrieving' | 'translating' | 'error' | 'summary'
  const [stringData, setStringData] = useState({ strings: {}, languages: {}, meta: {} });
  const [targetLanguages, setTargetLanguages] = useState([]);
  const [activeProvider, setActiveProvider] = useState('');
  const [results, setResults] = useState({});
  const [totalPending, setTotalPending] = useState(0);
  const [currentLangSlug, setCurrentLangSlug] = useState('');
  const [currentString, setCurrentString] = useState('');
  const [statusText, setStatusText] = useState('');
  const [errorMessage, setErrorMessage] = useState('');
  const [retryAttempt, setRetryAttempt] = useState(0);
  const [isSaving, setIsSaving] = useState(false);
  const [feedback, setFeedback] = useState(null); // { type: 'success'|'error'|'info', message: string }
  const [elapsedMs, setElapsedMs] = useState(0);

  const abortRef = useRef(null);
  const resultsRef = useRef({});
  const stringDataRef = useRef({ strings: {}, languages: {}, meta: {} });
  const retrievingRef = useRef(false);
  const runIdRef = useRef(0);
  const runStartRef = useRef(0);

  const stopActiveRun = useCallback(() => {
    runIdRef.current += 1;
    retrievingRef.current = false;
    if (abortRef.current) {
      try {
        if (!abortRef.current.signal.aborted) {
          abortRef.current.abort();
        }
      } catch {
        // Ignore abort errors on cleanup.
      }
      abortRef.current = null;
    }
  }, []);

  useEffect(() => stopActiveRun, [stopActiveRun]);

  const setResultsSynced = useCallback((updater) => {
    setResults((prev) => {
      const next = typeof updater === 'function' ? updater(prev) : updater;
      resultsRef.current = next;
      return next;
    });
  }, []);

  const recordResult = useCallback(
    (stringKey, langSlug, patch) => {
      setResultsSynced((prev) => {
        const current = (prev[stringKey] && prev[stringKey][langSlug]) || {};
        return {
          ...prev,
          [stringKey]: {
            ...(prev[stringKey] || {}),
            [langSlug]: {
              ...current,
              ...patch,
            },
          },
        };
      });
    },
    [setResultsSynced]
  );

  const executePairs = useCallback(
    async (pairsByLang, providerId, pendingTotal, langsOrder) => {
      stopActiveRun();
      const runId = ++runIdRef.current;
      const controller = new AbortController();
      abortRef.current = controller;
      const { signal } = controller;

      const useBrowserAi = isBrowserAiProvider(providerId);
      const core = useBrowserAi ? getCoreInstance() : null;
      const sourceLang = defaultLanguage || 'en';
      runStartRef.current = performance.now();

      let lastError = '';
      let aborted = false;

      setPhase('translating');
      setErrorMessage('');
      setFeedback(null);
      setStatusText(__('Preparing translations...', 'translatesense'));

      for (const langSlug of langsOrder) {
        if (signal.aborted || runId !== runIdRef.current) {
          aborted = true;
          break;
        }

        const langItems = pairsByLang[langSlug] || [];
        if (langItems.length === 0) {
          continue;
        }

        const langName = getLangName(langSlug, allLanguages);
        setCurrentLangSlug(langSlug);
        setStatusText(
          sprintf(
            /* translators: %s: Target language name. */
            __('Translating into %s...', 'translatesense'),
            langName
          )
        );

        if (useBrowserAi) {
          if (!core) {
            const msg = __('Translation engine is not initialized.', 'translatesense');
            lastError = msg;
            langItems.forEach((item) => {
              recordResult(item.key, langSlug, { status: 'failed', error: msg });
            });
            continue;
          }

          const providerItems = langItems.map((item) => ({
            hash: item.key,
            id: item.key,
            content: item.source,
            source: item.source,
            widget_id: 'polylang_string',
          }));

          const completedKeys = new Set();

          try {
            await core.translate(
              providerId,
              {
                items: providerItems,
                sourceLang,
                targetLang: langSlug,
                postId: 1,
                signal,
              },
              (res) => {
                if (signal.aborted || runId !== runIdRef.current) {
                  return;
                }
                const key = res && (res.hash || res.id);
                if (!key) {
                  return;
                }
                completedKeys.add(key);
                setCurrentString(String(res.source || '').slice(0, 100));

                const hasErr = Boolean(res.error) || res.isSuccess === false;
                const val =
                  res.translated !== undefined && res.translated !== null
                    ? String(res.translated)
                    : '';
                if (!hasErr && val.trim() !== '') {
                  recordResult(key, langSlug, {
                    status: 'success',
                    value: val,
                    generatedValue: val,
                    dirty: true,
                    error: '',
                    saveStatus: '',
                    saveError: '',
                  });
                } else {
                  const errText = res.error || __('Translation missing or empty.', 'translatesense');
                  lastError = errText;
                  recordResult(key, langSlug, { status: 'failed', error: errText });
                }
              }
            );

            langItems.forEach((item) => {
              if (!completedKeys.has(item.key)) {
                const errText = __('Translation missing or empty.', 'translatesense');
                lastError = errText;
                recordResult(item.key, langSlug, { status: 'failed', error: errText });
              }
            });
          } catch (err) {
            if (isAbortError(err) || signal.aborted || runId !== runIdRef.current) {
              aborted = true;
              break;
            }
            const errText = err.message || __('Translation failed.', 'translatesense');
            lastError = errText;
            langItems.forEach((item) => {
              if (!completedKeys.has(item.key)) {
                recordResult(item.key, langSlug, { status: 'failed', error: errText });
              }
            });
          }
        } else {
          for (let i = 0; i < langItems.length; i += SERVER_BATCH_SIZE) {
            if (signal.aborted || runId !== runIdRef.current) {
              aborted = true;
              break;
            }

            const chunk = langItems.slice(i, i + SERVER_BATCH_SIZE);
            setCurrentString(String(chunk[0]?.source || '').slice(0, 100));

            try {
              const res = await translateServerStrings(
                {
                  keys: chunk.map((item) => item.key),
                  targetLang: langSlug,
                  sourceLang,
                  provider: providerId,
                },
                signal
              );

              if (signal.aborted || runId !== runIdRef.current) {
                aborted = true;
                break;
              }

              const map = (res && res.results) || {};
              chunk.forEach((item) => {
                const entry = map[item.key];
                if (entry && !entry.error && String(entry.translated ?? '').trim() !== '') {
                  const val = String(entry.translated);
                  recordResult(item.key, langSlug, {
                    status: 'success',
                    value: val,
                    generatedValue: val,
                    dirty: true,
                    error: '',
                    saveStatus: '',
                    saveError: '',
                  });
                } else {
                  const errText =
                    (entry && entry.error) || __('Translation missing or empty.', 'translatesense');
                  lastError = errText;
                  recordResult(item.key, langSlug, { status: 'failed', error: errText });
                }
              });
            } catch (err) {
              if (isAbortError(err) || signal.aborted || runId !== runIdRef.current) {
                aborted = true;
                break;
              }
              const errText = err.message || __('Translation request failed.', 'translatesense');
              lastError = errText;

              if (isFatalProviderError(err)) {
                langItems.slice(i).forEach((item) => {
                  recordResult(item.key, langSlug, { status: 'failed', error: errText });
                });
                break;
              }

              chunk.forEach((item) => {
                recordResult(item.key, langSlug, { status: 'failed', error: errText });
              });
            }
          }
        }
      }

      if (abortRef.current === controller) {
        abortRef.current = null;
      }

      await new Promise((resolve) => setTimeout(resolve, 3000));

      if (aborted || runId !== runIdRef.current) {
        return;
      }

      const finalStats = computeTranslationStats(resultsRef.current, langsOrder, pendingTotal);
      setElapsedMs((prev) =>
        runStartRef.current > 0
          ? prev + Math.max(0, Math.round(performance.now() - runStartRef.current))
          : prev
      );
      runStartRef.current = 0;
      setCurrentString('');
      setCurrentLangSlug('');

      if (finalStats.failed > 0) {
        setErrorMessage(
          lastError ||
          __(
            'Some strings could not be translated. You can retry failed strings or continue.',
            'translatesense'
          )
        );
        setStatusText(__('Completed with errors.', 'translatesense'));
        setPhase('error');
      } else {
        setStatusText(__('Translation completed!', 'translatesense'));
        setPhase('summary');
      }
    },
    [stopActiveRun, allLanguages, defaultLanguage, recordResult]
  );

  const startTranslation = useCallback(
    async ({ scope, targetLanguages: langs, providerId }) => {
      if (retrievingRef.current) {
        return;
      }

      stopActiveRun();
      const runId = ++runIdRef.current;
      const controller = new AbortController();
      abortRef.current = controller;
      retrievingRef.current = true;

      const isCurrentPageScope =
        scope === 'current_page' || scope === 'missing_current_page';
      const isMissingOnly =
        scope === 'missing_all' || scope === 'missing_current_page';

      let pageParams = {};
      if (isCurrentPageScope && typeof window !== 'undefined') {
        const sp = new URLSearchParams(window.location.search);
        pageParams = {
          group: sp.get('group') || '',
          s: sp.get('s') || '',
          orderby: sp.get('orderby') || '',
          order: sp.get('order') || '',
          paged: Number(sp.get('paged')) || 1,
        };
      }

      setTargetLanguages(langs);
      setActiveProvider(providerId);
      setRetryAttempt(0);
      setElapsedMs(0);
      setErrorMessage('');
      setFeedback(null);
      setStatusText(__('Retrieving Polylang strings...', 'translatesense'));
      setPhase('retrieving');

      try {
        const data = await retrievePolylangStrings(
          {
            scope,
            targetLanguages: langs,
            pageParams,
          },
          controller.signal
        );

        if (controller.signal.aborted || runId !== runIdRef.current) {
          return;
        }

        const normalizedData = {
          strings: (data && data.strings) || {},
          languages: (data && data.languages) || {},
          meta: (data && data.meta) || {},
        };
        stringDataRef.current = normalizedData;
        setStringData(normalizedData);

        const totalKeys = Object.keys(normalizedData.strings).length;
        if (totalKeys === 0) {
          setErrorMessage(
            isMissingOnly
              ? __(
                'No missing translations found for the selected scope and languages.',
                'translatesense'
              )
              : __('No registered Polylang strings found for the selected scope.', 'translatesense')
          );
          setPhase('select');
          return;
        }

        const { results: initResults, pairsByLang, pendingCount } = buildInitialResults(
          normalizedData,
          langs,
          isMissingOnly
        );

        setResultsSynced(initResults);
        setTotalPending(pendingCount);

        if (pendingCount === 0) {
          setStatusText(__('All selected strings already have translations.', 'translatesense'));
          setPhase('summary');
          return;
        }

        await executePairs(pairsByLang, providerId, pendingCount, langs);
      } catch (err) {
        if (isAbortError(err) || controller.signal.aborted || runId !== runIdRef.current) {
          return;
        }
        setErrorMessage(err.message || __('Failed to retrieve Polylang strings.', 'translatesense'));
        setPhase('select');
      } finally {
        retrievingRef.current = false;
        if (abortRef.current === controller) {
          abortRef.current = null;
        }
      }
    },
    [stopActiveRun, executePairs, setResultsSynced]
  );

  const retryFailed = useCallback(async () => {
    const currentResults = resultsRef.current;
    const data = stringDataRef.current;
    const pairsByLang = {};
    let hasFailed = false;

    targetLanguages.forEach((slug) => {
      const list = [];
      Object.keys(data.strings || {}).forEach((key) => {
        const entry = currentResults[key] && currentResults[key][slug];
        if (entry && entry.status === 'failed') {
          list.push({ key, source: data.strings[key] || '' });
          hasFailed = true;
        }
      });
      pairsByLang[slug] = list;
    });

    if (!hasFailed) {
      return;
    }

    setResultsSynced((prev) => {
      const next = {};
      Object.entries(prev).forEach(([key, byLang]) => {
        next[key] = {};
        Object.entries(byLang).forEach(([slug, entry]) => {
          next[key][slug] =
            entry && entry.status === 'failed'
              ? { ...entry, status: 'pending', error: '' }
              : entry;
        });
      });
      return next;
    });

    setRetryAttempt((n) => n + 1);
    await executePairs(pairsByLang, activeProvider, totalPending, targetLanguages);
  }, [targetLanguages, activeProvider, totalPending, executePairs, setResultsSynced]);

  const updateTranslation = useCallback(
    (stringKey, langSlug, value) => {
      recordResult(stringKey, langSlug, {
        value,
        dirty: true,
        saveStatus: '',
        saveError: '',
      });
      setFeedback(null);
    },
    [recordResult]
  );

  const resetTranslation = useCallback(
    (stringKey, langSlug) => {
      const current = resultsRef.current[stringKey] && resultsRef.current[stringKey][langSlug];
      if (!current) {
        return;
      }
      const restoreVal =
        current.generatedValue !== undefined
          ? current.generatedValue
          : current.originalValue || '';
      recordResult(stringKey, langSlug, {
        value: restoreVal,
        dirty: current.generatedValue !== undefined,
        saveStatus: '',
        saveError: '',
      });
    },
    [recordResult]
  );

  const saveTranslations = useCallback(async () => {
    const payload = {};
    const currentResults = resultsRef.current;

    Object.entries(currentResults).forEach(([key, byLang]) => {
      Object.entries(byLang || {}).forEach(([slug, entry]) => {
        if (!entry || entry.status === 'failed' || !entry.dirty) {
          return;
        }
        if (!payload[slug]) {
          payload[slug] = {};
        }
        payload[slug][key] = String(entry.value ?? '');
      });
    });

    if (Object.keys(payload).length === 0) {
      setFeedback({
        type: 'info',
        message: __('No new or edited translations to save.', 'translatesense'),
      });
      return;
    }

    setIsSaving(true);
    setFeedback(null);

    try {
      const res = await savePolylangStrings(payload);

      const savedCount = Number(res && res.saved_count) || 0;
      const failedCount = Number(res && res.failed_count) || 0;

      if (failedCount > 0) {
        setFeedback({
          type: 'error',
          message: sprintf(
            /* translators: 1: Saved count, 2: Failed count. */
            __('Saved %1$d translation(s), %2$d failed. Review highlighted items and try again.', 'translatesense'),
            savedCount,
            failedCount
          ),
        });
      } else {
        if (Array.isArray(targetLanguages) && targetLanguages.length === 1 && targetLanguages[0] && savedCount > 0) {
          const url = new URL(window.location.href);
          url.searchParams.set('lang', targetLanguages[0]);
          const nextUrl = url.toString();
          if (nextUrl !== window.location.href) {
            window.location.href = nextUrl;
            return;
          }
        }
        window.location.reload();
        return;
      }
    } catch (err) {
      setFeedback({
        type: 'error',
        message: err.message || __('Failed to save translations.', 'translatesense'),
      });
    } finally {
      setIsSaving(false);
    }
  }, [setResultsSynced, targetLanguages]);

  const continueWithSuccess = useCallback(() => {
    setPhase('summary');
  }, []);

  const cancelTranslation = useCallback(() => {
    stopActiveRun();
    setStatusText(__('Translation cancelled.', 'translatesense'));
    const currentStats = computeTranslationStats(resultsRef.current, targetLanguages, totalPending);
    if (Object.keys(stringDataRef.current.strings || {}).length > 0 || currentStats.translated > 0) {
      setPhase('summary');
    } else {
      setPhase('idle');
    }
  }, [stopActiveRun, targetLanguages, totalPending]);

  const closeModal = useCallback(() => {
    stopActiveRun();
    setPhase('idle');
    setErrorMessage('');
    setFeedback(null);
  }, [stopActiveRun]);

  const stats = computeTranslationStats(results, targetLanguages, totalPending);

  return {
    phase,
    setPhase,
    stringData,
    targetLanguages,
    results,
    stats,
    currentLangSlug,
    currentString,
    statusText,
    errorMessage,
    setErrorMessage,
    retryAttempt,
    isSaving,
    feedback,
    elapsedMs,
    startTranslation,
    retryFailed,
    updateTranslation,
    resetTranslation,
    saveTranslations,
    continueWithSuccess,
    cancelTranslation,
    closeModal,
  };
}
