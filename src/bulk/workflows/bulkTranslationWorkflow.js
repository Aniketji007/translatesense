import { __, sprintf } from '@wordpress/i18n';
import { translateBulkTerm, translateBulkMedia, updateBulkJob } from '../services/bulkService';
import { getBatchStatus } from '../services/batchService';
import { extractStrings, translatePost } from '../../services/core/translationService';
import { getCoreInstance } from '../../services/core/coreService';
import { isBrowserAiProvider } from '../../services/providers/providerService';
import { isEmailOrUrl } from '../../utils/validation';
import { getPostProgress, getOverallProgress } from '../utils/bulkCalculations';

function createAbortError(message = 'Translation cancelled by user') {
  const err = new Error(message);
  err.name = 'AbortError';
  return err;
}

function isAbortError(error) {
  return Boolean(error && error.name === 'AbortError');
}

function abortableDelay(ms, signal = null, isCancelled = null) {
  if (signal?.aborted || (typeof isCancelled === 'function' && isCancelled())) {
    return Promise.reject(createAbortError());
  }

  return new Promise((resolve, reject) => {
    let settled = false;
    let timerId = null;

    const cleanup = () => {
      if (timerId) {
        clearTimeout(timerId);
        timerId = null;
      }
      if (signal) {
        signal.removeEventListener('abort', onAbort);
      }
    };

    const onAbort = () => {
      if (settled) return;
      settled = true;
      cleanup();
      reject(createAbortError());
    };

    if (signal) {
      signal.addEventListener('abort', onAbort, { once: true });
    }

    timerId = setTimeout(() => {
      if (settled) return;
      settled = true;
      cleanup();
      if (signal?.aborted || (typeof isCancelled === 'function' && isCancelled())) {
        reject(createAbortError());
      } else {
        resolve();
      }
    }, ms);
  });
}

/**
 * Checks if a queued translation job has expired (more than 24 hours old).
 *
 * @param {Object} job Translation job object.
 * @return {boolean} True if job is expired, false otherwise.
 */
function isTranslationJobExpired(job) {
  if (!job || !job.created_at) {
    return false;
  }
  const normalizedCreatedAt =
    typeof job.created_at === 'string' && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(job.created_at)
      ? `${job.created_at.replace(' ', 'T')}Z`
      : job.created_at;
  const jobCreated = normalizedCreatedAt ? new Date(normalizedCreatedAt).getTime() : 0;
  return jobCreated > 0 && (Date.now() - jobCreated) >= 86400000;
}

/**
 * Validates provider registration, language support, and device availability.
 *
 * @param {Object} core Core translation instance.
 * @param {string} providerName Provider key (e.g. 'chrome_ai').
 * @param {string} sourceLanguage Source language code.
 * @param {string} targetLang Target language code.
 */
async function validateTranslationProvider(core, providerName, sourceLanguage, targetLang, isCancelled = null) {
  if (typeof isCancelled === 'function' && isCancelled()) {
    throw createAbortError();
  }
  if (!core) {
    return;
  }
  const provider = typeof core.getProvider === 'function' ? core.getProvider(providerName) : null;
  if (!provider) {
    throw new Error(__( 'Built-in AI translation provider is not registered.', 'translatesense' ));
  }

  if (
    typeof provider.isLanguageSupported === 'function' &&
    !provider.isLanguageSupported(sourceLanguage, targetLang)
  ) {
    const err = new Error(
      sprintf(
        /* translators: 1: Source language code, 2: Target language code, 3: Provider title. */
        __( 'Language pair (%1$s → %2$s) is not supported by %3$s.', 'translatesense' ),
        sourceLanguage.toUpperCase(),
        targetLang.toUpperCase(),
        provider.title || __( 'Built-in AI', 'translatesense' )
      )
    );
    err.errorObj = { reason: err.message };
    throw err;
  }

  if (typeof provider.checkAvailability === 'function') {
    const availability = await provider.checkAvailability(sourceLanguage, targetLang);
    if (typeof isCancelled === 'function' && isCancelled()) {
      throw createAbortError();
    }
    if (availability && availability.available === false) {
      const reasonMsg =
        availability.reason ||
        sprintf(
          /* translators: 1: Source language code, 2: Target language code, 3: Provider title. */
          __( 'Language pair (%1$s → %2$s) is not supported by %3$s.', 'translatesense' ),
          sourceLanguage.toUpperCase(),
          targetLang.toUpperCase(),
          provider.title || __( 'Built-in AI', 'translatesense' )
        );
      const err = new Error(reasonMsg);
      err.errorObj = availability;
      throw err;
    }
  }
}

/**
 * Extracts strings for an item or retrieves them from extraction cache.
 *
 * @param {string|number} postId Post or term ID.
 * @param {string} targetLang Target language code.
 * @param {Object} options Options containing type, subtype, isTaxonomy.
 * @param {Object} cache In-memory extraction cache object.
 * @return {Promise<Object>} Extracted strings and item metadata.
 */
async function extractTranslationStrings(postId, targetLang, options = {}, cache = {}) {
  const {
    type = 'post',
    subtype = '',
    isTaxonomy = false,
    isMedia = false,
    signal = null,
  } = options;
  const extractionKey = `${postId}:${targetLang}`;

  if (signal?.aborted) {
    throw createAbortError();
  }

  let rawStrings = [];
  let sourceLanguage = 'en';
  let itemTaxonomy = isTaxonomy ? subtype : '';
  let itemIsTaxonomy = isTaxonomy;
  let itemIsMedia = isMedia;

  if (cache[extractionKey]) {
    rawStrings = cache[extractionKey].strings || [];
    sourceLanguage = cache[extractionKey].sourceLanguage || 'en';
    itemTaxonomy = cache[extractionKey].taxonomy || itemTaxonomy;
    itemIsTaxonomy = cache[extractionKey].isTaxonomy;
    itemIsMedia = cache[extractionKey].isMedia;
  } else {
    const extRes = await extractStrings(postId, '', targetLang, {
      type,
      subtype,
      includeTaxonomies: !isTaxonomy && !isMedia,
      signal,
    });
    if (signal?.aborted) {
      throw createAbortError();
    }
    rawStrings = extRes.strings || [];
    sourceLanguage = extRes.source_language || 'en';
    itemIsTaxonomy = extRes.editor_type === 'taxonomy' || isTaxonomy;
    itemIsMedia = extRes.editor_type === 'media' || isMedia;
    itemTaxonomy = extRes.taxonomy || itemTaxonomy;
    cache[extractionKey] = {
      strings: rawStrings,
      sourceLanguage,
      taxonomy: itemTaxonomy,
      isTaxonomy: itemIsTaxonomy,
      isMedia: itemIsMedia,
    };
  }

  const translatable = rawStrings.filter(
    (s) => s.value && s.value.trim() && !isEmailOrUrl(s.value)
  );

  if (translatable.length === 0 && !itemIsMedia) {
    console.error(`No translatable text found in ${itemIsTaxonomy ? 'taxonomy term' : 'post'}.`);
  }

  return {
    rawStrings,
    translatable,
    sourceLanguage,
    itemTaxonomy,
    itemIsTaxonomy,
    itemIsMedia,
  };
}

/**
 * Formats translatable strings into items for core translation engine.
 *
 * @param {Array} translatable Translatable string objects.
 * @return {Array} Formatted items for translation.
 */
function buildTranslationItems(translatable = []) {
  return translatable.map((s) => ({
    hash: s.hash,
    widget_id: s.name,
    field: s.key,
    content: s.value,
  }));
}


/**
 * Creates the mutable progress model used while processing a runtime batch.
 * The jobs are intentionally processed sequentially to preserve queue ordering
 * and accurate progress updates.
 */
function createBulkRunState(jobsList = []) {
  let hasQueueJob = false;

  const runningJobs = jobsList.map((job) => {
    if (!hasQueueJob && job.status !== 'already_exists') {
      hasQueueJob = true;
    }

    return {
      id: job.id,
      post_id: job.post_id,
      target_language: job.target_language,
      status: job.status || 'pending',
      total_strings: Number(job.total_strings) || 0,
      completed_strings: Number(job.completed_strings) || 0,
    };
  });

  return { runningJobs, hasQueueJob, failedCount: 0, extractedCache: {} };
}

/**
 * Updates the UI and queue record when a queued job has expired.
 */
async function handleExpiredBulkJob(job, index, state, context) {
  const postId = String(job.post_id);
  const targetLang = String(job.target_language);
  const errorMessage = __( 'Translation job expired: queued for more than 1 day.', 'translatesense' );
  const progressStatus = __( 'Failed: Job expired (more than 1 day old)', 'translatesense' );

  state.failedCount += 1;
  state.runningJobs[index].status = 'failed';

  try {
    await updateBulkJob(
      job.id,
      {
        status: 'failed',
        progress_status: progressStatus,
        error_message: errorMessage,
      },
      context.itemType
    );
  } catch {
    // Queue synchronization is non-blocking; the local UI still reflects failure.
  }

  context.updatePostTranslation(postId, targetLang, {
    status: 'failed',
    error: errorMessage,
    progressPercent: 100,
    progressStatus,
    targetTitle: sprintf( /* translators: %s: Post ID. */ __( 'Failed #%s', 'translatesense' ), postId ),
  });
}

/**
 * Executes a standalone taxonomy or media job through the server-side provider.
 */
async function executeServerItemJob(job, jobContext) {
  const { postId, targetLang, postTitle, activeProvider, context, startJobPct } = jobContext;

  context.setStatusText(
    sprintf(
      /* translators: 1: Post title, 2: Target language code, 3: Progress percentage. */
      __( 'Translating %1$s (%2$s)... (%3$s%%)', 'translatesense' ),
      postTitle,
      targetLang.toUpperCase(),
      startJobPct
    )
  );

  const response = context.isMedia
    ? await translateBulkMedia({
      job_id: job.id,
      attachment_id: Number(postId),
      target_lang: targetLang,
      provider: activeProvider,
    })
    : await translateBulkTerm({
      job_id: job.id,
      term_id: Number(postId),
      taxonomy: context.subtype,
      target_lang: targetLang,
      provider: activeProvider,
    });

  const totalStrings = Number(response.total_strings) || 0;
  const totalCharacters = Number(response.total_characters) || 0;

  return {
    response,
    rawStrings: [],
    totalStringsCount: totalStrings,
    completedStringsCount: totalStrings,
    totalCharacters,
    updateBulkJobData: {},
  };
}

/**
 * Executes a browser-AI translation after extracting and validating strings.
 * Saving remains delegated to the existing translation services.
 */
async function executeBrowserTranslation(job, jobContext) {
  const {
    postId,
    targetLang,
    postTitle,
    index,
    state,
    context,
    core,
    jobStartTime,
    startJobPct,
    signal,
    isCancelled,
  } = jobContext;

  const throwIfCancelled = () => {
    if (signal?.aborted || (typeof isCancelled === 'function' && isCancelled())) {
      throw createAbortError();
    }
  };

  throwIfCancelled();

  context.setStatusText(
    sprintf(
      /* translators: 1: Post title, 2: Target language code, 3: Progress percentage. */
      __( 'Extracting strings for %1$s (%2$s)... (%3$s%%)', 'translatesense' ),
      postTitle,
      targetLang.toUpperCase(),
      startJobPct
    )
  );

  if (!core) {
    throw new Error(__( 'Built-in AI translation is unavailable in this browser session.', 'translatesense' ));
  }

  const extracted = await extractTranslationStrings(
    postId,
    targetLang,
    {
      type: context.itemType,
      subtype: context.subtype,
      isTaxonomy: context.isTaxonomy,
      isMedia: context.isMedia,
      signal,
    },
    state.extractedCache
  );

  throwIfCancelled();

  const {
    rawStrings,
    translatable,
    sourceLanguage,
    itemTaxonomy,
    itemIsTaxonomy,
    itemIsMedia,
  } = extracted;

  if (translatable.length > 0) {
    await validateTranslationProvider(core, 'chrome_ai', sourceLanguage, targetLang, isCancelled);
    throwIfCancelled();
  }

  const totalStrings = translatable.length;
  const totalCharacters = translatable.reduce(
    (total, item) => total + (item.value ? item.value.length : 0),
    0
  );

  let completedStrings = 0;
  let completedCharacters = 0;

  state.runningJobs[index].total_strings = totalStrings;
  state.runningJobs[index].completed_strings = 0;
  state.runningJobs[index].total_characters = totalCharacters;
  state.runningJobs[index].completed_characters = 0;
  state.runningJobs[index].status = 'running';

  const extractDonePct = Math.round(getOverallProgress(state.runningJobs));
  context.setProgressPercent(extractDonePct);
  context.setStatusText(
    sprintf(
      /* translators: 1: Total strings count, 2: Post title, 3: Target language code, 4: Progress percentage. */
      __( 'Translating %1$s strings on-device for %2$s (%3$s)... (%4$s%%)', 'translatesense' ),
      totalStrings,
      postTitle,
      targetLang.toUpperCase(),
      extractDonePct
    )
  );

  context.updatePostTranslation(postId, targetLang, {
    status: 'running',
    totalStrings,
    completedStrings: 0,
    totalCharacters,
    completedCharacters: 0,
    progressPercent: getPostProgress(state.runningJobs[index]),
    progressStatus: sprintf( /* translators: %s: Total strings count. */ __( '0/%s strings translated', 'translatesense' ), totalStrings ),
    targetTitle: sprintf( /* translators: %s: Total strings count. */ __( 'Translating 0/%s strings...', 'translatesense' ), totalStrings ),
  });

  const inMemoryTranslations = {};
  const itemsToTranslate = buildTranslationItems(translatable);

  // O(1) lookup for the original source string during progress callbacks.
  const stringMap = new Map();
  translatable.forEach((item) => {
    if (item && item.hash) {
      stringMap.set(item.hash, item);
    }
  });

  if (itemsToTranslate.length > 0) {
    throwIfCancelled();
    await core.translate(
      'chrome_ai',
      {
        items: itemsToTranslate,
        sourceLang: sourceLanguage,
        targetLang,
        postId,
        signal,
      },
      (resultItem) => {
        if (signal?.aborted || (typeof isCancelled === 'function' && isCancelled())) {
          return;
        }
        if (resultItem && resultItem.translated && resultItem.hash) {
          inMemoryTranslations[resultItem.hash] = resultItem.translated;
        }

        completedStrings += 1;

        const original = resultItem?.hash ? stringMap.get(resultItem.hash) : null;
        if (original && original.value) {
          completedCharacters += original.value.length;
        } else if (resultItem && resultItem.source) {
          completedCharacters += resultItem.source.length;
        }

        state.runningJobs[index].completed_strings = completedStrings;
        state.runningJobs[index].total_strings = totalStrings;
        state.runningJobs[index].completed_characters = completedCharacters;
        state.runningJobs[index].total_characters = totalCharacters;
        state.runningJobs[index].status = 'running';

        const postPercent = getPostProgress(state.runningJobs[index]);
        const overallPercent = Math.round(getOverallProgress(state.runningJobs));

        context.setProgressPercent(overallPercent);
        context.setStatusText(
          sprintf(
            /* translators: 1: Post title, 2: Target language code, 3: Completed string count, 4: Total strings count, 5: Overall percentage. */
            __( 'Translating on-device: %1$s (%2$s) - string %3$s of %4$s (%5$s%%)', 'translatesense' ),
            postTitle,
            targetLang.toUpperCase(),
            completedStrings,
            totalStrings,
            overallPercent
          )
        );

        context.updatePostTranslation(postId, targetLang, {
          status: 'running',
          completedStrings,
          totalStrings,
          completedCharacters,
          totalCharacters,
          progressPercent: postPercent,
          progressStatus: sprintf(
            /* translators: 1: Completed string count, 2: Total strings count, 3: Post percentage. */
            __( 'Translating string %1$s of %2$s (%3$s%%)', 'translatesense' ),
            completedStrings,
            totalStrings,
            postPercent
          ),
          targetTitle: sprintf(
            /* translators: 1: Completed string count, 2: Total strings count, 3: Post percentage. */
            __( 'Translating string %1$s of %2$s (%3$s%%)...', 'translatesense' ),
            completedStrings,
            totalStrings,
            postPercent
          ),
        });
      }
    );

    throwIfCancelled();
    await abortableDelay(1500, signal, isCancelled);
    throwIfCancelled();
  }

  const saveStatus = itemIsTaxonomy
    ? __( 'Saving translated term to WordPress...', 'translatesense' )
    : itemIsMedia
      ? __( 'Saving translated media to WordPress...', 'translatesense' )
      : __( 'Saving translated post to WordPress...', 'translatesense' );

  context.setStatusText(
    sprintf(
      /* translators: 1: Post title, 2: Target language code. */
      __( 'Saving %1$s (%2$s) to WordPress...', 'translatesense' ),
      postTitle,
      targetLang.toUpperCase()
    )
  );
  context.updatePostTranslation(postId, targetLang, {
    progressStatus: saveStatus,
    targetTitle: saveStatus,
  });

  throwIfCancelled();

  const response = itemIsTaxonomy
    ? await translateBulkTerm(
      {
        job_id: job.id,
        term_id: Number(postId),
        taxonomy: itemTaxonomy,
        target_lang: targetLang,
        provider: 'chrome_ai',
        in_memory_translations: inMemoryTranslations,
      },
      { signal }
    )
    : itemIsMedia
      ? await translateBulkMedia(
        {
          job_id: job.id,
          attachment_id: Number(postId),
          target_lang: targetLang,
          provider: 'chrome_ai',
          in_memory_translations: inMemoryTranslations,
        },
        { signal }
      )
      : await translatePost(
        {
          post_id: postId,
          target_lang: targetLang,
          provider: 'chrome_ai',
          in_memory_translations: inMemoryTranslations,
          include_taxonomies: true,
        },
        { signal }
      );

  throwIfCancelled();

  return {
    response,
    rawStrings,
    totalStringsCount: rawStrings.length,
    completedStringsCount: rawStrings.length,
    totalCharacters,
    updateBulkJobData: {
      status: 'completed',
      progress_status: __( 'Completed successfully', 'translatesense' ),
      total_strings: rawStrings.length,
      completed_strings: rawStrings.length,
      total_characters: totalCharacters,
      completed_characters: totalCharacters,
      time_take: Math.round(performance.now() - jobStartTime),
      target_post_id: response.target_post_id,
    },
  };
}

/**
 * Processes one non-expired job and returns the result used by the UI.
 */
async function processBulkTranslationJob(job, index, state, runOptions, context) {
  const {
    activeProvider,
    useBrowserAi,
    core,
    signal,
    isCancelled,
  } = runOptions;

  if (signal?.aborted || (typeof isCancelled === 'function' && isCancelled())) {
    throw createAbortError();
  }

  const postId = String(job.post_id);
  const targetLang = String(job.target_language);
  const postTitle = job.post_title || `${context.itemTitlePrefix} #${postId}`;

  state.runningJobs[index].status = 'running';
  const startJobPct = Math.round(getOverallProgress(state.runningJobs));
  context.setProgressPercent(startJobPct);

  const initialProgressStatus =
    (context.isTaxonomy || context.isMedia) && !useBrowserAi
      ? sprintf( /* translators: %s: Item title. */ __( 'Translating %s...', 'translatesense' ), postTitle )
      : sprintf( /* translators: %s: Item title. */ __( 'Extracting strings for %s...', 'translatesense' ), postTitle );

  context.updatePostTranslation(postId, targetLang, {
    status: 'running',
    progressStatus: initialProgressStatus,
    targetTitle: initialProgressStatus,
    progressPercent: getPostProgress(state.runningJobs[index]),
  });

  const jobStartTime = performance.now();
  let rawStrings = [];
  const updatedPostResult = {};
  let updateBulkJobData = {};

  try {
    let jobResult;

    if ((context.isTaxonomy || context.isMedia) && !useBrowserAi) {
      jobResult = await executeServerItemJob(job, {
        postId,
        targetLang,
        postTitle,
        activeProvider,
        startJobPct,
        context,
      });
    } else {
      jobResult = await executeBrowserTranslation(job, {
        postId,
        targetLang,
        postTitle,
        index,
        state,
        context,
        core,
        jobStartTime,
        startJobPct,
        signal,
        isCancelled,
      });
    }

    if (signal?.aborted || (typeof isCancelled === 'function' && isCancelled())) {
      throw createAbortError();
    }

    rawStrings = jobResult.rawStrings || [];
    updateBulkJobData = jobResult.updateBulkJobData || {};

    const response = jobResult.response;
    const totalStringsCount = jobResult.totalStringsCount;
    const completedStringsCount = jobResult.completedStringsCount;
    const totalCharacters = jobResult.totalCharacters;

    state.runningJobs[index].status = 'completed';
    state.runningJobs[index].completed_strings = completedStringsCount;
    state.runningJobs[index].total_strings = totalStringsCount;
    state.runningJobs[index].completed_characters = totalCharacters;
    state.runningJobs[index].total_characters = totalCharacters;

    updatedPostResult.status = 'completed';
    updatedPostResult.targetPostId = response.target_post_id;
    updatedPostResult.targetTitle = response.translated_title || postTitle;
    updatedPostResult.editUrl = response.edit_url;
    updatedPostResult.viewUrl = response.view_url;
    updatedPostResult.completedStrings = completedStringsCount;
    updatedPostResult.totalStrings = totalStringsCount;
    updatedPostResult.completedCharacters = totalCharacters;
    updatedPostResult.totalCharacters = totalCharacters;
    updatedPostResult.progressPercent = 100;
    updatedPostResult.progressStatus = __( 'Completed successfully', 'translatesense' );
  } catch (error) {
    if (isAbortError(error) || signal?.aborted || (typeof isCancelled === 'function' && isCancelled())) {
      state.runningJobs[index].status = 'cancelled';
      const cancelledStatus = __( 'Cancelled by user', 'translatesense' );

      if (useBrowserAi) {
        updateBulkJob(
          job.id,
          {
            status: 'cancelled',
            progress_status: cancelledStatus,
          },
          context.itemType
        ).catch(() => {});
      }

      context.updatePostTranslation(postId, targetLang, {
        status: 'cancelled',
        progressStatus: cancelledStatus,
      });

      throw isAbortError(error) ? error : createAbortError();
    }

    state.failedCount += 1;
    state.runningJobs[index].status = 'failed';

    const errorMessage = error?.message || __( 'Translation failed.', 'translatesense' );

    updateBulkJobData = {
      status: 'failed',
      progress_status: sprintf( /* translators: %s: Error message. */ __( 'Failed: %s', 'translatesense' ), errorMessage ),
      error_message: errorMessage,
      total_strings: rawStrings.length || 0,
      time_take: Math.round(performance.now() - jobStartTime),
    };

    updatedPostResult.status = 'failed';
    updatedPostResult.error = errorMessage;
    updatedPostResult.errorObj = error.errorObj || null;
    updatedPostResult.progressPercent = 100;
    updatedPostResult.progressStatus = sprintf( /* translators: %s: Error message. */ __( 'Failed: %s', 'translatesense' ), errorMessage );
    updatedPostResult.targetTitle = sprintf( /* translators: %s: Post ID. */ __( 'Failed #%s', 'translatesense' ), postId );
  }

  // Keep the original behavior: browser-AI jobs are synchronized to the queue;
  // server-side taxonomy jobs are completed by translateBulkTerm itself.
  if (useBrowserAi) {
    try {
      await updateBulkJob(job.id, updateBulkJobData, context.itemType);
    } catch {
      // Non-blocking queue progress synchronization.
    }
  }

  if (signal?.aborted || (typeof isCancelled === 'function' && isCancelled())) {
    throw createAbortError();
  }

  const postFinishPct = Math.round(getOverallProgress(state.runningJobs));
  context.setProgressPercent(postFinishPct);
  context.updatePostTranslation(postId, targetLang, updatedPostResult);
}

/**
 * Refreshes the batch and marks the runtime workflow as complete.
 */
async function finalizeBulkTranslation(state, batchId, context, signal = null, isCancelled = null) {
  const throwIfCancelled = () => {
    if (signal?.aborted || (typeof isCancelled === 'function' && isCancelled())) {
      throw createAbortError();
    }
  };

  throwIfCancelled();

  const hasRunnableJobs = state.runningJobs.some(
    (job) => job.status === 'completed' || job.status === 'failed'
  );

  context.setProgressPercent(100);
  context.setStatusText(
    state.failedCount > 0
      ? sprintf( /* translators: %s: Failed job count. */ __( 'Completed with %s errors.', 'translatesense' ), state.failedCount )
      : hasRunnableJobs
        ? __( 'All translations completed successfully!', 'translatesense' )
        : __( 'All selected translations already exist.', 'translatesense' )
  );
  context.setIsTranslating(false);
  context.stopTimer();

  if (state.hasQueueJob && batchId) {
    try {
      const freshBatch = await getBatchStatus(batchId);
      throwIfCancelled();
      if (freshBatch && Array.isArray(freshBatch.items) && freshBatch.items.length > 0) {
        context.populateMapFromBatch(freshBatch, false);
        context.setTotalJobsCount(freshBatch.total_jobs || freshBatch.items.length);
      }
    } catch (err) {
      if (isAbortError(err)) {
        throw err;
      }
      // The locally tracked job results remain available if refresh fails.
    }
  }

  await abortableDelay(3000, signal, isCancelled);
  throwIfCancelled();
  context.setIsCompleted(true);
}

/**
 * Main runtime workflow. This function intentionally processes jobs one at a
 * time because each completion updates the shared progress model and queue.
 */
export async function runBulkTranslationWorkflow(jobsList = [], batchId, activeProvider, context) {
  const normalizedJobs = Array.isArray(jobsList) ? jobsList : [];
  const useBrowserAi = isBrowserAiProvider(activeProvider);
  const signal = context?.signal || null;
  const isCancelled = () =>
    Boolean(signal?.aborted || (typeof context?.isCancelled === 'function' && context.isCancelled()));

  if (isCancelled()) {
    return { cancelled: true };
  }

  const core = useBrowserAi ? getCoreInstance() : null;
  const state = createBulkRunState(normalizedJobs);
  const totalJobs = normalizedJobs.length || 1;

  context.setTotalJobsCount(totalJobs);

  const initialPercent = Math.round(getOverallProgress(state.runningJobs));
  const runtimeLabel = useBrowserAi ? __( 'on-device translation', 'translatesense' ) : __( 'translation', 'translatesense' );

  context.setProgressPercent(initialPercent);
  context.setStatusText(
    initialPercent > 0
      ? sprintf( /* translators: 1: Runtime label, 2: Initial percentage. */ __( 'Starting %1$s... (%2$s%%)', 'translatesense' ), runtimeLabel, initialPercent )
      : sprintf( /* translators: %s: Runtime label. */ __( 'Starting %s...', 'translatesense' ), runtimeLabel )
  );

  try {
    for (let index = 0; index < normalizedJobs.length; index += 1) {
      if (isCancelled()) {
        throw createAbortError();
      }

      const job = normalizedJobs[index];

      if (!job || job.status === 'already_exists' || job.status === 'skipped') {
        continue;
      }

      if (isTranslationJobExpired(job)) {
        await handleExpiredBulkJob(job, index, state, context);
        continue;
      }

      await processBulkTranslationJob(
        job,
        index,
        state,
        { activeProvider, useBrowserAi, core, signal, isCancelled },
        context
      );
    }

    await finalizeBulkTranslation(state, batchId, context, signal, isCancelled);
    return { cancelled: false };
  } catch (error) {
    if (isAbortError(error) || isCancelled()) {
      context.setIsTranslating(false);
      context.stopTimer();
      return { cancelled: true };
    }
    throw error;
  }
}


