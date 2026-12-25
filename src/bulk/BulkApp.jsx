/**
 * BulkApp Component
 * Root component for Bulk Translation
 */

import { useState, useEffect, useCallback, useRef } from '@wordpress/element';
import { BulkWizard } from './components/BulkWizard';
import { useBulkTranslation } from './hooks/useBulkTranslation';
import { getActiveBatches } from './services/batchService';
import { getCoreInstance } from '../services/core/coreService';
import { __, sprintf } from '@wordpress/i18n';

export function BulkApp() {
  const [isOpen, setIsOpen] = useState(false);
  const [hasActiveJobs, setHasActiveJobs] = useState(false);
  const [selectedPostIds, setSelectedPostIds] = useState([]);
  const [isPrevRunningMode, setIsPrevRunningMode] = useState(false);

  const bgTimerRef = useRef(null);
  const isCheckingBgRef = useRef(false);

  const localizedData =
    (typeof window !== 'undefined' && window.TranslateSenseBulkData) || {};
  const allLanguages = Object.values(localizedData.languages || {});
  const itemType =
    localizedData.type === 'term'
      ? 'term'
      : localizedData.type === 'media'
        ? 'media'
        : 'post';
  const subtype = localizedData.subtype || '';
  const isTaxonomy = itemType === 'term';
  const isMedia = itemType === 'media';
  const isStandaloneRuntime = isTaxonomy || isMedia;
  const itemSingular =
    localizedData.itemSingular ||
    (isTaxonomy ? 'term' : isMedia ? 'media item' : 'post');
  const itemPlural =
    localizedData.itemPlural ||
    (isTaxonomy ? 'terms' : isMedia ? 'media items' : 'posts');
  const itemLabel = localizedData.itemLabel || '';

  const translationState = useBulkTranslation(selectedPostIds, {
    isPreviouslyRunning: isPrevRunningMode,
    type: itemType,
    subtype,
  });

  // Query selected posts, taxonomy terms, or media items from DOM checkboxes
  const getCheckedPostIds = useCallback(() => {
    const selector = isTaxonomy
      ? '#posts-filter input[name="delete_tags[]"]:checked, input[name="delete_tags[]"]:checked'
      : isMedia
        ? 'input[name="media[]"]:checked'
        : 'input[name="post[]"]:checked, input[name="media[]"]:checked';
    const checkedBoxes = document.querySelectorAll(selector);
    const ids = [];
    const seen = new Set();
    checkedBoxes.forEach((cb) => {
      const val = parseInt(cb.value, 10);
      if (!isNaN(val) && val > 0 && !seen.has(val)) {
        seen.add(val);
        ids.push(val);
      }
    });
    return ids;
  }, [isTaxonomy, isMedia]);

  // Update animated pulse dot on Bulk Translate buttons in table header/footer
  const updatePulseDot = useCallback((active) => {
    const buttons = document.querySelectorAll('.ts-filter-action-btn');
    buttons.forEach((btn) => {
      const dot = btn.querySelector('.ts-active-pulse-dot');
      if (dot) {
        dot.style.display = active ? 'inline-flex' : 'none';
      }
      btn.classList.toggle('ts-has-active-jobs', Boolean(active));
    });
  }, []);

  // On supported Polylang taxonomy (edit-tags.php) and Media Library (upload.php) listing pages,
  // inject Bulk Translate buttons into top and bottom tablenav matching edit.php markup.
  useEffect(() => {
    if (!isStandaloneRuntime || typeof document === 'undefined') return undefined;

    const insertedWrappers = [];
    const positions = [
      { navSelector: '#posts-filter .tablenav.top', btnId: 'ts-quick-filter-translate-btn' },
      { navSelector: '#posts-filter .tablenav.bottom', btnId: 'ts-quick-filter-translate-btn-bottom' },
    ];

    positions.forEach(({ navSelector, btnId }) => {
      const tablenav = document.querySelector(navSelector);
      if (!tablenav || document.getElementById(btnId)) return;

      const wrapper = document.createElement('div');
      wrapper.className = 'alignleft actions ts-bulk-tablenav-action';

      const btn = document.createElement('button');
      btn.type = 'button';
      btn.id = btnId;
      btn.className = 'button button-primary ts-filter-action-btn';

      const icon = document.createElement('span');
      icon.className = 'dashicons dashicons-translation';

      const labelText = document.createTextNode(` ${__('Bulk Translate', 'translatesense')} `);

      const pulseDot = document.createElement('span');
      pulseDot.className = 'ts-active-pulse-dot';
      pulseDot.style.display = 'none';
      pulseDot.title = __('Background translations running', 'translatesense');

      btn.appendChild(icon);
      btn.appendChild(labelText);
      btn.appendChild(pulseDot);
      wrapper.appendChild(btn);

      const bulkActions = tablenav.querySelector('.alignleft.actions.bulkactions');
      if (bulkActions) {
        bulkActions.insertAdjacentElement('afterend', wrapper);
      } else {
        tablenav.insertBefore(wrapper, tablenav.firstChild);
      }

      insertedWrappers.push(wrapper);
    });

    return () => {
      insertedWrappers.forEach((wrapper) => {
        if (wrapper && wrapper.parentNode) {
          wrapper.parentNode.removeChild(wrapper);
        }
      });
    };
  }, [isStandaloneRuntime]);

  // Keep pulse dot synced whenever active job state changes (including right after button injection)
  useEffect(() => {
    updatePulseDot(hasActiveJobs);
  }, [hasActiveJobs, updatePulseDot]);

  // Stop background polling timer cleanly
  const stopBgPolling = useCallback(() => {
    if (bgTimerRef.current) {
      clearTimeout(bgTimerRef.current);
      bgTimerRef.current = null;
    }
    isCheckingBgRef.current = false;
  }, []);

  // Check background jobs with conditional interval scheduling
  const checkBackgroundJobs = useCallback(async (shouldSchedule = false) => {
    if (isStandaloneRuntime) {
      setHasActiveJobs(false);
      updatePulseDot(false);
      stopBgPolling();
      return [];
    }

    if (isCheckingBgRef.current) return [];
    isCheckingBgRef.current = true;

    try {
      const res = await getActiveBatches();
      const batches = res.batches || [];
      const active = batches.length > 0;
      setHasActiveJobs(active);
      updatePulseDot(active);

      // Clean up previous timer
      if (bgTimerRef.current) {
        clearTimeout(bgTimerRef.current);
        bgTimerRef.current = null;
      }

      // If active batches exist and scheduled polling is requested, poll again in 10s
      // If NO active batches exist, stop polling immediately (do not schedule another request)
      if (active && shouldSchedule) {
        bgTimerRef.current = setTimeout(() => checkBackgroundJobs(true), 10000);
      }
      return batches;
    } catch {
      setHasActiveJobs(false);
      updatePulseDot(false);
      return [];
    } finally {
      isCheckingBgRef.current = false;
    }
  }, [isStandaloneRuntime, updatePulseDot, stopBgPolling]);

  // Initial check on mount: perform one fresh check for background post queues.
  // Continues polling only while active batches exist; stops immediately if empty.
  useEffect(() => {
    if (isStandaloneRuntime) {
      return undefined;
    }
    checkBackgroundJobs(true);
    return () => stopBgPolling();
  }, [isStandaloneRuntime, checkBackgroundJobs, stopBgPolling]);

  // Bind click listener to table action buttons
  useEffect(() => {
    const {
      setPostIds,
      setProgressSessionType,
      setProgressModalSource,
      setCurrentStep,
      setActiveBatches,
    } = translationState;

    const handleClick = async (e) => {
      const btn = e.target.closest('.ts-filter-action-btn');
      if (!btn) return;
      e.preventDefault();

      const ids = getCheckedPostIds();

      // Case B1: User has NOT selected any posts, terms, or media items
      if (ids.length === 0) {
        if (!isStandaloneRuntime) {
          setIsPrevRunningMode(true);
          setSelectedPostIds([]);
          setIsOpen(true);
          return;
        }

        alert(sprintf( /* translators: %s: Item plural. */ __('Please select %s first.', 'translatesense'), itemPlural));
        return;
      }

      // Case B2 / Workflow A: User HAS selected posts, terms, or media items
      setIsPrevRunningMode(false);
      setSelectedPostIds(ids);
      setPostIds(ids);
      setProgressSessionType('new_queue');
      setProgressModalSource('provider_selection');
      setCurrentStep(1);

      if (!isStandaloneRuntime) {
        // Perform one fresh check to see if background jobs are running, so Step 1 notice banner can show
        checkBackgroundJobs(false).then((batches) => {
          if (setActiveBatches) {
            setActiveBatches(batches || []);
          }
        });
      }

      setIsOpen(true);
    };

    document.addEventListener('click', handleClick);
    return () => document.removeEventListener('click', handleClick);
  }, [
    getCheckedPostIds,
    checkBackgroundJobs,
    updatePulseDot,
    translationState.setPostIds,
    translationState.setProgressSessionType,
    translationState.setProgressModalSource,
    translationState.setCurrentStep,
    translationState.setActiveBatches,
    isStandaloneRuntime,
    itemPlural,
  ]);

  return (
    <BulkWizard
      isOpen={isOpen}
      onClose={() => {
        setIsOpen(false);
        setIsPrevRunningMode(false);
        if (translationState.stopPolling) {
          translationState.stopPolling();
        }
        const core = getCoreInstance();
        if (core && typeof core.destroy === 'function') {
          core.destroy();
        }
        if (!isStandaloneRuntime) {
          // When modal is closed: perform one fresh check.
          // If active batches exist, resumes polling; if none, does not start polling.
          checkBackgroundJobs(true);
        }
      }}
      translationState={translationState}
      allLanguages={allLanguages}
      itemMeta={{
        type: itemType,
        isTaxonomy,
        isMedia,
        subtype,
        itemLabel,
        itemSingular,
        itemPlural,
      }}
    />
  );
}
