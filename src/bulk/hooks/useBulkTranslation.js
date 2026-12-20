import { useState, useEffect, useRef, useCallback, useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { getEvaluatedProviders, isBrowserAiProvider } from '../../services/providers/providerService';
import { getCoreInstance } from '../../services/core/coreService';
import { startBulkTranslation, skipBulkPost, retryFailedBatch } from '../services/bulkService';
import { getActiveBatches, getBatchStatus } from '../services/batchService';
import { parseHideReviewNotice } from '../../services/api/reviewService';
import { getPostProgress, getOverallProgress, calculateBatchStats } from '../utils/bulkCalculations';
import { useElapsedTimer } from './useElapsedTimer';
import { runBulkTranslationWorkflow } from '../workflows/bulkTranslationWorkflow';
import capitalizeText from '../../utils/capitalizedText';

const capitalizeStatus = (str, ID) => {
  const status = capitalizeText(str);
  return status ? `${status} #${ID}` : __('Processing...', 'translatesense');
};

export function useBulkTranslation(initialPostIds = [], options = {}) {
  const isPreviouslyRunning = Boolean(options.isPreviouslyRunning);
  const targetBatchId = options.batchId || null;
  const bulkConfig =
    (typeof window !== 'undefined' && window.TranslateSenseBulkData) || {};
  const itemType =
    options.type === 'term' || options.type === 'media' || options.type === 'post'
      ? options.type
      : (bulkConfig.type === 'term' ? 'term' : bulkConfig.type === 'media' ? 'media' : 'post');
  const subtype =
    options.subtype !== undefined ? options.subtype : (bulkConfig.subtype || '');
  const isTaxonomy = itemType === 'term';
  const isMedia = itemType === 'media';
  const isStandaloneRuntime = isTaxonomy || isMedia;
  const rawSingular =
    bulkConfig.itemSingular || (isTaxonomy ? __('term', 'translatesense') : isMedia ? __('media item', 'translatesense') : __('post', 'translatesense'));
  const itemTitlePrefix = rawSingular.charAt(0).toUpperCase() + rawSingular.slice(1);

  const [currentStep, setCurrentStep] = useState(isPreviouslyRunning ? 3 : 1);
  const [postIds, setPostIds] = useState(initialPostIds);

  const [selectedLanguages, setSelectedLanguages] = useState([]);
  const [selectedProvider, setSelectedProvider] = useState('openai');
  const [providers, setProviders] = useState([]);

  const [activeBatches, setActiveBatches] = useState([]);
  const [currentBatchId, setCurrentBatchId] = useState(targetBatchId);
  const [currentBatch, setCurrentBatch] = useState(null);
  const currentBatchIdRef = useRef(targetBatchId);

  useEffect(() => {
    currentBatchIdRef.current = currentBatchId;
  }, [currentBatchId]);

  const [postResultsMap, setPostResultsMap] = useState({});
  const [orderedPostIds, setOrderedPostIds] = useState([]);

  const [isTranslating, setIsTranslating] = useState(false);
  const [isCompleted, setIsCompleted] = useState(false);
  const [progressPercent, setProgressPercent] = useState(0);
  const [statusText, setStatusText] = useState(__('Initializing...', 'translatesense'));
  const [totalJobsCount, setTotalJobsCount] = useState(0);

  const [statsSummary, setStatsSummary] = useState(null);
  const [statusFilters, setStatusFilters] = useState([]);
  const [hideReviewNotice, setHideReviewNotice] = useState(true);

  const handleDismissReviewNotice = useCallback(() => {
    setHideReviewNotice(true);
  }, []);

  // Modal progress session context: separates new user queue from existing background queue
  const [progressSessionType, setProgressSessionType] = useState('new_queue'); // 'new_queue' | 'existing_queue'
  const [progressModalSource, setProgressModalSource] = useState('provider_selection'); // 'provider_selection' | 'bulk_button' | 'language_selection_view_progress'

  // Loading and batch states
  const [endpointLoading, setEndpointLoading] = useState(null); // null | 'start_bulk' | 'active_batches'
  const [emptyBatchesState, setEmptyBatchesState] = useState(false);

  // Modals
  const [skipModal, setSkipModal] = useState({ isOpen: false, postId: null, batchId: null });
  const [errorModal, setErrorModal] = useState({
    isOpen: false,
    title: '',
    message: '',
    errorObj: null,
    reasonHTML: '',
    actionUrl: '',
    actionLabel: '',
  });

  // Timer
  const { formattedTimer, humanReadable, startTimer, stopTimer, resetTimer } =
    useElapsedTimer(isTranslating);

  const pollTimerRef = useRef(null);
  const isPollingRef = useRef(false);
  const bulkRunTokenRef = useRef(0);
  const bulkAbortControllerRef = useRef(null);

  // Provider capability detection: Chrome Built-in AI and Edge Built-in AI run in the active browser
  const isBrowserAiSession = useMemo(() => {
    if (progressSessionType === 'new_queue') {
      return isBrowserAiProvider(selectedProvider);
    }

    const activeBatch = currentBatch || (activeBatches && activeBatches.find((b) => b.batch_id === currentBatchId));
    if (activeBatch) {
      if (isBrowserAiProvider(activeBatch.provider)) {
        return true;
      }
      if (Array.isArray(activeBatch.items)) {
        const hasActiveBrowserAi = activeBatch.items.some((item) => {
          const isActive = item.status === 'pending' || item.status === 'running' || item.status === 'processing';
          return isBrowserAiProvider(item.provider) && isActive;
        });
        if (hasActiveBrowserAi) return true;
      }
    }

    for (const post of Object.values(postResultsMap || {})) {
      if (isBrowserAiProvider(post.provider)) {
        const hasActiveTrans = Object.values(post.translations || {}).some(
          (t) => t.status === 'pending' || t.status === 'running' || t.status === 'processing'
        );
        if (hasActiveTrans) return true;
      }
      for (const t of Object.values(post.translations || {})) {
        const isActive = t.status === 'pending' || t.status === 'running' || t.status === 'processing';
        if (isBrowserAiProvider(t.provider) && isActive) return true;
      }
    }

    return false;
  }, [progressSessionType, selectedProvider, currentBatch, activeBatches, currentBatchId, postResultsMap]);

  // Runtime browser detection: browser-AI providers and standalone taxonomy/media runtime run sequentially in-browser
  const isQueueChromeAi = useMemo(() => {
    if (isBrowserAiSession) {
      return true;
    }
    if (progressSessionType === 'new_queue') {
      return isStandaloneRuntime;
    }
    return false;
  }, [isBrowserAiSession, progressSessionType, isStandaloneRuntime]);


  // Load providers and active background batches (posts only) on mount
  useEffect(() => {
    let mounted = true;

    getEvaluatedProviders('en', selectedLanguages[0] || 'es').then((list) => {
      if (!mounted) return;
      setProviders(list);

      const firstAvail = list.find((p) => p.isAvailable && p.statusMeta.isConnected);
      if (firstAvail) {
        setSelectedProvider(firstAvail.id);
      }
    });

    return () => {
      mounted = false;
      if (pollTimerRef.current) clearTimeout(pollTimerRef.current);
      bulkRunTokenRef.current += 1;
      if (bulkAbortControllerRef.current) {
        try {
          if (!bulkAbortControllerRef.current.signal.aborted) {
            bulkAbortControllerRef.current.abort('Component unmounted');
          }
        } catch {
          // Ignore abort error on cleanup
        }
        const core = getCoreInstance();
        if (core && typeof core.releaseAbortController === 'function') {
          core.releaseAbortController(bulkAbortControllerRef.current);
        }
        bulkAbortControllerRef.current = null;
      }
    };
  }, [isStandaloneRuntime]);

  // Register browser tab close warning only while browser-based AI bulk translation is actively running
  useEffect(() => {
    if (!isTranslating || !isBrowserAiSession || typeof window === 'undefined') {
      return undefined;
    }

    const handleBeforeUnload = (e) => {
      e.preventDefault();
      e.returnValue = '';
      return '';
    };

    window.addEventListener('beforeunload', handleBeforeUnload);
    return () => {
      window.removeEventListener('beforeunload', handleBeforeUnload);
    };
  }, [isTranslating, isBrowserAiSession]);

  useEffect(() => {
    if (!postResultsMap || Object.keys(postResultsMap).length === 0) return;
    const stats = calculateBatchStats(Object.values(postResultsMap).flatMap(item => Object.values(item.translations)) || []);
    setStatsSummary(stats);
  }, [postResultsMap])

  // Stop background polling timer
  const stopPolling = useCallback(() => {
    if (pollTimerRef.current) {
      clearTimeout(pollTimerRef.current);
      pollTimerRef.current = null;
    }
    isPollingRef.current = false;
  }, []);

  // Cancel any active browser-based bulk translation run immediately
  const cancelBulkTranslation = useCallback(() => {
    bulkRunTokenRef.current += 1;

    if (bulkAbortControllerRef.current) {
      try {
        if (!bulkAbortControllerRef.current.signal.aborted) {
          bulkAbortControllerRef.current.abort('Translation cancelled by user');
        }
      } catch {
        // Ignore abort errors
      }
      const core = getCoreInstance();
      if (core && typeof core.releaseAbortController === 'function') {
        core.releaseAbortController(bulkAbortControllerRef.current);
      }
      bulkAbortControllerRef.current = null;
    }

    stopPolling();
    stopTimer();
    setEndpointLoading(null);
    setIsTranslating(false);
    setStatusText(__('Bulk translation stopped.', 'translatesense'));
  }, [stopPolling, stopTimer]);

  // Populate map from batch
  const populateMapFromBatch = useCallback((batchData, replace = false) => {
    if (!batchData || !Array.isArray(batchData.items)) return;

    const firstItem = batchData.items[0];
    const batchEditorType = firstItem && firstItem.editor_type ? firstItem.editor_type : '';
    const batchIsTaxonomy = batchEditorType ? batchEditorType === 'taxonomy' : isTaxonomy;
    const batchIsMedia = batchEditorType ? batchEditorType === 'media' : isMedia;
    const prefix =
      batchIsTaxonomy === isTaxonomy && batchIsMedia === isMedia
        ? itemTitlePrefix
        : (batchIsTaxonomy ? __('Term', 'translatesense') : batchIsMedia ? __('Media', 'translatesense') : __('Post', 'translatesense'));

    setPostResultsMap((prev) => {
      const updated = replace ? {} : { ...prev };

      batchData.items.forEach((item) => {
        const pId = String(item.post_id);
        const tLang = String(item.target_language);

        if (!updated[pId]) {
          updated[pId] = {
            postId: item.post_id,
            postTitle: item.post_title || `${prefix} #${item.post_id}`,
            provider: item.provider || batchData.provider || 'openai',
            sourceEditUrl: item.source_edit_url || '',
            itemSubtype: item.subtype || '',
            translations: {},
          };
        }
        if (item.post_title) updated[pId].postTitle = item.post_title;
        if (item.source_edit_url) updated[pId].sourceEditUrl = item.source_edit_url;
        if (item.subtype) updated[pId].itemSubtype = item.subtype;

        updated[pId].translations[tLang] = {
          targetLang: item.target_language,
          targetPostId: item.target_post_id,
          targetTitle:
            item.target_post_title ||
            (item.status === 'already_exists' || item.status === 'completed'
              ? item.target_post_title || item.post_title
              : capitalizeStatus(item.status, pId)),
          editorType: item.editor_type,
          status: item.status,
          isRetrying: Boolean(item.is_retrying),
          retryState: item.retry_state || '',
          retryAttempt: Number(item.retry_attempt) || 0,
          retryMax: Number(item.retry_max) || 0,
          nextRetryAt: Number(item.next_retry_at) || 0,
          retryErrorCategory: item.retry_error_category || '',
          completedStrings: item.completed_strings,
          totalStrings: item.total_strings,
          completedCharacters: item.completed_characters || (item.completed_strings ? item.completed_strings * 45 : 0),
          totalCharacters: item.total_characters || (item.total_strings ? item.total_strings * 45 : 0),
          progressPercent: getPostProgress(item),
          progressStatus: item.progress_status || '',
          editUrl: item.edit_url,
          sourceEditUrl: item.source_edit_url || '',
          viewUrl: item.view_url,
          error: item.error_message,
          provider: item.provider || batchData.provider,
        };
      });

      return updated;
    });

    if (replace) {
      const itemsOrder = [];
      batchData.items.forEach((it) => {
        const pidStr = String(it.post_id);
        if (!itemsOrder.includes(pidStr)) itemsOrder.push(pidStr);
      });
      setOrderedPostIds(itemsOrder);
    }

  }, [isTaxonomy, isMedia, itemTitlePrefix]);

  // Server background polling logic
  const pollStatus = useCallback(
    async (batchIdToPoll) => {
      const bId = batchIdToPoll || currentBatchIdRef.current;
      if (!bId) return;

      if (pollTimerRef.current) {
        clearTimeout(pollTimerRef.current);
        pollTimerRef.current = null;
      }

      if (isPollingRef.current) return;
      isPollingRef.current = true;

      try {
        const startTime = performance.now();
        const data = await getBatchStatus(bId);

        // Discard result if user switched to another batch in the meantime
        if (currentBatchIdRef.current && currentBatchIdRef.current !== bId) {
          return;
        }

        setCurrentBatch(data);
        setCurrentBatchId(bId);
        currentBatchIdRef.current = bId;

        const percentage =
          Array.isArray(data.items) && data.items.length > 0
            ? Math.round(getOverallProgress(data.items))
            : Math.round(data.progress_percent || 0);

        setProgressPercent(percentage);
        setTotalJobsCount(data.total_jobs || (data.items ? data.items.length : 1));
        setStatusText(data.current_status || sprintf( /* translators: %s: Progress percentage. */ __('Translating content in background... (%s%%)', 'translatesense'), percentage));

        populateMapFromBatch(data, false);

        const isFinished =
          data.overall_status === 'completed' ||
          data.overall_status === 'failed' ||
          data.overall_status === 'skipped' ||
          data.overall_status === 'cancelled';

        const timeTaken = performance.now() - startTime;

        if (timeTaken < 3000) {
          await new Promise((resolve) => setTimeout(resolve, 3000 - timeTaken));
        }

        if (isFinished) {
          setIsTranslating(false);
          setIsCompleted(true);
          stopTimer();

          // Continue polling only while active batches exist; stop immediately if all finished
          try {
            const res = await getActiveBatches();
            const remaining = res.batches || [];
            setActiveBatches(remaining);
            if (remaining.length === 0) {
              // No more active batches: stop polling immediately, do not schedule another request
              return;
            }
          } catch {
            return;
          }
        } else {
          setIsTranslating(true);
          setIsCompleted(false);
          startTimer();
          // Active batches exist: continue polling using 5000ms interval
          pollTimerRef.current = setTimeout(() => pollStatus(bId), 5000);
        }
      } catch (err) {
        console.warn('[TranslateSense] Bulk polling error:', err);
        try {
          const res = await getActiveBatches();
          const remaining = res.batches || [];
          setActiveBatches(remaining);
          if (remaining.length > 0 && remaining.some((b) => b.batch_id === bId)) {
            pollTimerRef.current = setTimeout(() => pollStatus(bId), 5000);
          } else {
            setIsTranslating(false);
            stopTimer();
          }
        } catch {
          setIsTranslating(false);
          stopTimer();
        }
      } finally {
        isPollingRef.current = false;
      }
    },
    [populateMapFromBatch, startTimer, stopTimer]
  );

  // Monitor mode activator: immediately enters Step 3 with populated batch data
  const openBatchMonitor = useCallback(
    async (targetBatchId = null, initialBatchData = null, allBatches = null, contextOptions = {}) => {
      stopPolling();

      const sessionType = contextOptions.sessionType || 'existing_queue';
      const modalSource = contextOptions.modalSource || 'bulk_button';
      setProgressSessionType(sessionType);
      setProgressModalSource(modalSource);
      setStatusFilters([]);

      setCurrentStep(2);

      let bId = targetBatchId || currentBatchIdRef.current;
      let data = initialBatchData;

      if (allBatches && Array.isArray(allBatches)) {
        setActiveBatches(allBatches);
      }

      // If missing batch ID or data, trigger /bulk-active-batches immediately once
      if (!bId || !data) {
        setEndpointLoading('active_batches');
        setEmptyBatchesState(false);
        try {
          const res = await getActiveBatches();
          const batches = res.batches || [];
          setActiveBatches(batches);

          // If the response contains an empty batches array, stop polling immediately.
          // Do not schedule another request when there are no active batches.
          if (batches.length === 0) {
            setEndpointLoading(null);
            setIsTranslating(false);
            setIsCompleted(false);
            setStatsSummary(null);
            stopTimer();
            setStatusText(__('No active translation batches.', 'translatesense'));
            setEmptyBatchesState(true);
            return;
          }

          bId = bId || batches[0].batch_id;
          data = data || batches.find((b) => b.batch_id === bId) || batches[0];
        } catch (e) {
          console.warn('[TranslateSense] Failed to fetch active batches on openBatchMonitor:', e);
          setEndpointLoading(null);
          setIsTranslating(false);
          stopTimer();
          setStatusText(__('Failed to load active translation batches.', 'translatesense'));
          return;
        } finally {
          setEndpointLoading(null);
        }
      } else {
        setEmptyBatchesState(false);
      }

      if (bId) {
        setCurrentBatchId(bId);
        currentBatchIdRef.current = bId;

        if (data) {
          setCurrentBatch(data);
          // Immediately populate posts and items table
          populateMapFromBatch(data, true);

          const isFinished =
            data.overall_status === 'completed' ||
            data.overall_status === 'failed' ||
            data.overall_status === 'skipped' ||
            data.overall_status === 'cancelled';

          if (isFinished) {
            setIsTranslating(false);
            setIsCompleted(true);
            stopTimer();
            // Completed batch: do not schedule polling
            return;
          } else {
            setIsTranslating(true);
            setIsCompleted(false);
            startTimer();
          }

          const percentage =
            Array.isArray(data.items) && data.items.length > 0
              ? Math.round(getOverallProgress(data.items))
              : Math.round(data.progress_percent || 0);

          setProgressPercent(percentage);
          setTotalJobsCount(data.total_jobs || (data.items ? data.items.length : 1));
          setStatusText(
            data.current_status || sprintf( /* translators: %s: Progress percentage. */ __('Translating content in background... (%s%%)', 'translatesense'), percentage)
          );
        } else {
          setIsTranslating(true);
          setIsCompleted(false);
          startTimer();
        }

        // Start live polling cycle
        pollStatus(bId);
      }
    },
    [populateMapFromBatch, pollStatus, startTimer, stopTimer, stopPolling]
  );

  // Switch between multiple background batches preserving session context
  const switchBatch = useCallback(
    (newBatchId) => {
      if (!newBatchId) return;
      const batchData = activeBatches.find((b) => b.batch_id === newBatchId) || null;
      openBatchMonitor(newBatchId, batchData, activeBatches, {
        sessionType: progressSessionType,
        modalSource: progressModalSource,
      });
    },
    [activeBatches, openBatchMonitor, progressSessionType, progressModalSource]
  );

  // Auto-open monitor if options.isPreviouslyRunning is true
  useEffect(() => {
    if (isPreviouslyRunning) {
      openBatchMonitor(targetBatchId);
    }
  }, [isPreviouslyRunning, targetBatchId, openBatchMonitor]);

  // Updates a single post's target language translation state immutably
  const updatePostTranslation = useCallback((postId, targetLang, updates) => {
    const pId = String(postId);
    const tLang = String(targetLang);

    setPostResultsMap((prev) => {
      const currentPost = prev[pId];
      if (!currentPost || !currentPost.translations || !currentPost.translations[tLang]) {
        return prev;
      }

      return {
        ...prev,
        [pId]: {
          ...currentPost,
          translations: {
            ...currentPost.translations,
            [tLang]: {
              ...currentPost.translations[tLang],
              ...updates,
            },
          },
        },
      };
    });
  }, []);

  // Bulk translation workflow helpers are kept in this file to keep the hook focused.
  const bulkTranslationContext = {
    itemType,
    subtype,
    isTaxonomy,
    isMedia,
    itemTitlePrefix,
    updatePostTranslation,
    populateMapFromBatch,
    stopTimer,
    setTotalJobsCount,
    setProgressPercent,
    setStatusText,
    setIsTranslating,
    setIsCompleted,
  };

  const runBulkTranslation = useCallback(
    async (jobsList, batchId, providerOverride = null, existingRun = null) => {
      const activeProvider = providerOverride || selectedProvider || 'chrome_ai';
      const core = isBrowserAiProvider(activeProvider) ? getCoreInstance() : null;

      let runToken = existingRun?.runToken;
      let controller = existingRun?.controller;

      if (!controller) {
        if (bulkAbortControllerRef.current) {
          try {
            if (!bulkAbortControllerRef.current.signal.aborted) {
              bulkAbortControllerRef.current.abort('Superseded by new run');
            }
          } catch {
            // Ignore
          }
        }
        runToken = ++bulkRunTokenRef.current;
        controller =
          core && typeof core.createAbortController === 'function'
            ? core.createAbortController()
            : new AbortController();
        bulkAbortControllerRef.current = controller;
      }

      const isCancelled = () =>
        runToken !== bulkRunTokenRef.current || controller.signal.aborted;

      const guardedContext = {
        ...bulkTranslationContext,
        signal: controller.signal,
        isCancelled,
        updatePostTranslation: (pId, tLang, updates) => {
          if (isCancelled()) return;
          updatePostTranslation(pId, tLang, updates);
        },
        populateMapFromBatch: (batchData, replace) => {
          if (isCancelled()) return;
          populateMapFromBatch(batchData, replace);
        },
        setTotalJobsCount: (count) => {
          if (isCancelled()) return;
          setTotalJobsCount(count);
        },
        setProgressPercent: (pct) => {
          if (isCancelled()) return;
          setProgressPercent(pct);
        },
        setStatusText: (txt) => {
          if (isCancelled()) return;
          setStatusText(txt);
        },
        setIsTranslating: (val) => {
          if (val && isCancelled()) return;
          setIsTranslating(val);
        },
        setIsCompleted: (val) => {
          if (isCancelled()) return;
          setIsCompleted(val);
        },
      };

      try {
        await runBulkTranslationWorkflow(
          jobsList,
          batchId,
          activeProvider,
          guardedContext
        );
      } finally {
        if (core && typeof core.releaseAbortController === 'function') {
          core.releaseAbortController(controller);
        }
        if (bulkAbortControllerRef.current === controller) {
          bulkAbortControllerRef.current = null;
        }
      }
    },
    [
      selectedProvider,
      itemType,
      subtype,
      isTaxonomy,
      isMedia,
      itemTitlePrefix,
      updatePostTranslation,
      populateMapFromBatch,
      stopTimer,
    ]
  );

  // Start translation trigger from Step 2
  const startTranslation = useCallback(async () => {
    setProgressSessionType('new_queue');
    setProgressModalSource('provider_selection');
    setCurrentStep(2);
    setEndpointLoading('start_bulk');
    setEmptyBatchesState(false);
    setIsTranslating(true);
    setIsCompleted(false);
    setCurrentBatch(null);
    setStatsSummary(null);
    setStatusFilters([]);
    setHideReviewNotice(true);
    setProgressPercent(0);
    resetTimer();

    const isChromeAi = isBrowserAiProvider(selectedProvider);
    let runToken = null;
    let controller = null;
    let core = null;

    if (isChromeAi || isStandaloneRuntime) {
      if (bulkAbortControllerRef.current) {
        try {
          if (!bulkAbortControllerRef.current.signal.aborted) {
            bulkAbortControllerRef.current.abort('Superseded by new run');
          }
        } catch {
          // Ignore
        }
      }
      runToken = ++bulkRunTokenRef.current;
      core = isChromeAi ? getCoreInstance() : null;
      controller =
        core && typeof core.createAbortController === 'function'
          ? core.createAbortController()
          : new AbortController();
      bulkAbortControllerRef.current = controller;
    }

    // Initialize map
    const initialMap = {};
    postIds.forEach((pid) => {
      const pidStr = String(pid);
      initialMap[pidStr] = {
        postId: pid,
        postTitle: `${itemTitlePrefix} #${pid}`,
        provider: selectedProvider,
        translations: {},
      };
      selectedLanguages.forEach((lang) => {
        initialMap[pidStr].translations[lang] = {
          targetLang: lang,
          targetPostId: null,
          targetTitle: '',
          status: 'pending',
          completedStrings: 0,
          totalStrings: 0,
          editUrl: '',
          viewUrl: '',
          error: '',
          provider: selectedProvider,
        };
      });
    });

    setPostResultsMap(initialMap);
    setOrderedPostIds(postIds.map(String));
    setTotalJobsCount(postIds.length * selectedLanguages.length);

    try {
      const batchRes = await startBulkTranslation(
        {
          post_ids: postIds,
          target_languages: selectedLanguages,
          provider: selectedProvider,
          type: itemType,
          subtype,
        },
        controller ? { signal: controller.signal } : undefined
      );

      if (controller && (controller.signal.aborted || runToken !== bulkRunTokenRef.current)) {
        return;
      }

      setEndpointLoading(null);
      setHideReviewNotice(parseHideReviewNotice(batchRes));

      setCurrentBatchId(batchRes.batch_id);

      const batchJobs = Array.isArray(batchRes.jobs) ? batchRes.jobs : [];

      if (!batchJobs || !batchJobs.length) {
        if (controller && bulkAbortControllerRef.current === controller) {
          if (core && typeof core.releaseAbortController === 'function') {
            core.releaseAbortController(controller);
          }
          bulkAbortControllerRef.current = null;
        }
        setEndpointLoading(null);
        setHideReviewNotice(true);
        setIsTranslating(false);
        setPostResultsMap({})
        setStatusText(__('Error: No job found', 'translatesense'));
        setErrorModal({
          isOpen: true,
          title: __('No job found', 'translatesense'),
          message: sprintf(/* translators: %s: Item type. */ __('No job found to translate %s in selected languages.', 'translatesense'), bulkConfig.itemSingular || rawSingular),
        });
        return;
      }

      populateMapFromBatch(
        {
          subtype: batchRes.subtype || subtype,
          provider: selectedProvider,
          items: batchJobs,
        },
        true
      );
      setTotalJobsCount(batchJobs.length);
      setProgressPercent(Math.round(getOverallProgress(batchJobs)));

      if (isChromeAi || isStandaloneRuntime) {
        runBulkTranslation(batchJobs, batchRes.batch_id, selectedProvider, {
          runToken,
          controller,
        });
      } else {
        const hasQueueJobs = batchJobs.some((job) => job.status !== 'already_exists' && job.status !== 'skipped');

        if (hasQueueJobs) {
          pollStatus(batchRes.batch_id);
        } else {
          setIsTranslating(false);
          setIsCompleted(true);
          stopTimer();
          setStatusText(__('Translation completed!', 'translatesense'));
        }
      }
    } catch (err) {
      if (controller && (err?.name === 'AbortError' || controller.signal.aborted || runToken !== bulkRunTokenRef.current)) {
        if (core && typeof core.releaseAbortController === 'function') {
          core.releaseAbortController(controller);
        }
        if (bulkAbortControllerRef.current === controller) {
          bulkAbortControllerRef.current = null;
        }
        setEndpointLoading(null);
        setIsTranslating(false);
        return;
      }
      if (controller) {
        if (core && typeof core.releaseAbortController === 'function') {
          core.releaseAbortController(controller);
        }
        if (bulkAbortControllerRef.current === controller) {
          bulkAbortControllerRef.current = null;
        }
      }
      setEndpointLoading(null);
      setHideReviewNotice(true);
      setIsTranslating(false);
      setStatusText(sprintf( /* translators: %s: Error message. */ __('Error: %s', 'translatesense'), err.message));
      setErrorModal({
        isOpen: true,
        title: __('Batch Creation Error', 'translatesense'),
        message: err.message,
      });
    }
  }, [
    postIds,
    selectedLanguages,
    selectedProvider,
    itemType,
    subtype,
    isStandaloneRuntime,
    itemTitlePrefix,
    populateMapFromBatch,
    resetTimer,
    runBulkTranslation,
    pollStatus,
  ]);

  // Handle Skip Action
  const handleSkipPost = useCallback(
    async (postId, batchId) => {
      setSkipModal({ isOpen: false, postId: null, batchId: null });
      try {
        await skipBulkPost(batchId || currentBatchId, postId);
        pollStatus(batchId || currentBatchId);
      } catch (err) {
        setErrorModal({
          isOpen: true,
          title: __('Skip Failed', 'translatesense'),
          message: err.message || __('Could not skip translations.', 'translatesense'),
        });
      }
    },
    [currentBatchId, pollStatus]
  );

  // Handle Retry Failed Translations Action
  const retryFailedTranslations = useCallback(async () => {
    const bId = currentBatchId || currentBatchIdRef.current;
    if (!bId) return;

    try {
      setIsTranslating(true);
      setIsCompleted(false);
      setStatusText(__('Restarting failed translations...', 'translatesense'));
      startTimer(); // Resumes and merges elapsed timer from where it left off

      const res = await retryFailedBatch(bId);

      if (!res.success) {
        setIsTranslating(false);
        stopTimer();
        setStatusText(res.message || __('Failed to retry translations.', 'translatesense'));
        return;
      }

      if (res.batch) {
        setCurrentBatch(res.batch);
        populateMapFromBatch(res.batch, false);

        const percentage =
          Array.isArray(res.batch.items) && res.batch.items.length > 0
            ? Math.round(getOverallProgress(res.batch.items))
            : Math.round(res.batch.progress_percent || 0);

        setProgressPercent(percentage);
        setTotalJobsCount(res.batch.total_jobs || (res.batch.items ? res.batch.items.length : 1));
        setStatusText(sprintf( /* translators: %s: Retried count. */ __('Restarted %s translation job(s)...', 'translatesense'), res.retried_count));
      }

      // If Chrome AI, taxonomy, or media runtime, execute retried jobs sequentially in browser
      if (isQueueChromeAi && Array.isArray(res.retried_jobs) && res.retried_jobs.length > 0) {
        const retryProvider = (res.batch && res.batch.provider) || selectedProvider;
        runBulkTranslation(res.retried_jobs, bId, retryProvider);
      } else {
        // Backend provider (OpenAI / Gemini): resume live polling
        pollStatus(bId);
      }
    } catch (err) {
      console.error('[TranslateSense] Retry failed batch error:', err);
      setIsTranslating(false);
      stopTimer();
      setStatusText(sprintf( /* translators: %s: Error message. */ __('Retry failed: %s', 'translatesense'), err.message));
    }
  }, [
    currentBatchId,
    startTimer,
    stopTimer,
    populateMapFromBatch,
    isQueueChromeAi,
    runBulkTranslation,
    selectedProvider,
    pollStatus,
  ]);

  return {
    currentStep,
    setCurrentStep,
    postIds,
    setPostIds,
    selectedLanguages,
    setSelectedLanguages,
    selectedProvider,
    setSelectedProvider,
    providers,
    activeBatches,
    currentBatchId,
    setCurrentBatchId,
    currentBatch,
    postResultsMap,
    orderedPostIds,
    isTranslating,
    isCompleted,
    progressPercent,
    statusText,
    totalJobsCount,
    formattedTimer,
    humanReadableTimer: humanReadable,
    statsSummary,
    statusFilters,
    setStatusFilters,
    startTranslation,
    skipModal,
    setSkipModal,
    errorModal,
    setErrorModal,
    handleSkipPost,
    pollStatus,
    openBatchMonitor,
    switchBatch,
    stopPolling,
    populateMapFromBatch,
    setActiveBatches,
    progressSessionType,
    setProgressSessionType,
    progressModalSource,
    setProgressModalSource,
    isQueueChromeAi,
    isBrowserAiSession,
    cancelBulkTranslation,
    hideReviewNotice,
    handleDismissReviewNotice,
    endpointLoading,
    setEndpointLoading,
    emptyBatchesState,
    setEmptyBatchesState,
    retryFailedTranslations,
  };
}

