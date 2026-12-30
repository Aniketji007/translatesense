/**
 * StringDiscoveryModal Component
 * Coordinates Screens A (Select Sources) -> B (Scanning) -> C (Preview) -> D (Register Summary).
 */

import { useState, useEffect, useCallback, useMemo, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Modal, ModalHeader, ModalFooter } from '../../../components/Modal';
import { Button } from '../../../components/Button';
import { DocsLink } from '../../../utils/DocsLink';
import {
  fetchDiscoverySources,
  scanDiscoverySource,
  registerDiscoveredStrings,
} from '../../services/discovery';
import { SourceSelector } from './SourceSelector';
import { DiscoveryResults } from './DiscoveryResults';

const PER_PAGE = 50;

function getItemFileType(file = '') {
  const lower = file.toLowerCase();
  if (lower.endsWith('.js')) return 'js';
  if (lower.endsWith('.php') || lower.endsWith('.inc')) return 'php';
  return 'other';
}

export function StringDiscoveryModal({ isOpen = true, onClose }) {
  const [step, setStep] = useState('select'); // select | scanning | results | summary
  const [plugins, setPlugins] = useState([]);
  const [themes, setThemes] = useState([]);
  const [selectedSources, setSelectedSources] = useState([]);
  const [loadingSources, setLoadingSources] = useState(true);
  const [error, setError] = useState('');

  // Scan progress state (results held purely in memory — no scan transient).
  const [scanIndex, setScanIndex] = useState(0);
  const [scanCompleted, setScanCompleted] = useState(0);
  const [scanTotal, setScanTotal] = useState(0);
  const [currentSourceName, setCurrentSourceName] = useState('');
  const [scanWarnings, setScanWarnings] = useState([]);
  const [allItems, setAllItems] = useState([]);

  // Preview filter state.
  const [statusFilter, setStatusFilter] = useState('new');
  const [fileTypeFilter, setFileTypeFilter] = useState('all');
  const [searchTerm, setSearchTerm] = useState('');
  const [page, setPage] = useState(1);
  const [selectedCandidateIds, setSelectedCandidateIds] = useState([]);

  // Registration state.
  const [isRegistering, setIsRegistering] = useState(false);
  const [registerSummary, setRegisterSummary] = useState(null);
  const [summaryNoteDismissed, setSummaryNoteDismissed] = useState(false);

  const abortRef = useRef(null);

  const cancelOngoing = useCallback(() => {
    if (abortRef.current) {
      abortRef.current.abort();
      abortRef.current = null;
    }
  }, []);

  useEffect(() => () => cancelOngoing(), [cancelOngoing]);

  // Load installed plugins & themes when opened.
  useEffect(() => {
    if (!isOpen) return undefined;
    const controller = new AbortController();
    setLoadingSources(true);
    setError('');

    fetchDiscoverySources(controller.signal)
      .then((data) => {
        setPlugins(Array.isArray(data?.plugins) ? data.plugins : []);
        setThemes(Array.isArray(data?.themes) ? data.themes : []);
      })
      .catch((err) => {
        if (err?.name !== 'AbortError') {
          setError(err?.message || __('Could not load installed plugins and themes.', 'translatesense'));
        }
      })
      .finally(() => setLoadingSources(false));

    return () => controller.abort();
  }, [isOpen]);

  // Flag cross-source shared text and compute status counts in memory.
  const { enrichedItems, counts, allNewIds } = useMemo(() => {
    const hashSources = new Map();
    for (const item of allItems) {
      if (item.hash) {
        if (!hashSources.has(item.hash)) {
          hashSources.set(item.hash, new Set());
        }
        hashSources.get(item.hash).add(item.source_id);
      }
    }

    const nextCounts = {
      new: 0,
      existing: 0,
      duplicate: 0,
      unsupported: 0,
      all: allItems.length,
    };
    const nextNewIds = [];

    const enriched = allItems.map((item) => {
      if (item.status === 'new') {
        nextCounts.new += 1;
        nextNewIds.push(item.id);
      } else if (item.status === 'existing') {
        nextCounts.existing += 1;
      } else if (item.status === 'unsupported') {
        nextCounts.unsupported += 1;
      }
      if ((item.occurrences || 1) > 1) {
        nextCounts.duplicate += 1;
      }

      const sharedText = Boolean(
        item.hash && hashSources.get(item.hash)?.size > 1
      );
      return sharedText ? { ...item, shared_text: true } : item;
    });

    return {
      enrichedItems: enriched,
      counts: nextCounts,
      allNewIds: nextNewIds,
    };
  }, [allItems]);

  // Instant client-side status filter, search, file-type counts, PHP/JS interleave, and pagination.
  const { results, typeCounts, total, totalPages, safePage } = useMemo(() => {
    const q = searchTerm.trim().toLowerCase();
    const phpItems = [];
    const jsItems = [];
    const otherItems = [];
    const nextTypeCounts = { all: 0, php: 0, js: 0 };

    for (const item of enrichedItems) {
      if (statusFilter === 'duplicate') {
        if ((item.occurrences || 1) <= 1) continue;
      } else if (statusFilter !== 'all' && item.status !== statusFilter) {
        continue;
      }

      if (q) {
        const hay = `${item.string} ${item.text_domain || ''} ${item.source_name || ''} ${item.file || ''}`.toLowerCase();
        if (!hay.includes(q)) continue;
      }

      const fType = getItemFileType(item.file);
      nextTypeCounts.all += 1;
      if (fType === 'php') {
        nextTypeCounts.php += 1;
        phpItems.push(item);
      } else if (fType === 'js') {
        nextTypeCounts.js += 1;
        jsItems.push(item);
      } else {
        otherItems.push(item);
      }
    }

    let filtered;
    if (fileTypeFilter === 'php') {
      filtered = phpItems;
    } else if (fileTypeFilter === 'js') {
      filtered = jsItems;
    } else {
      // Interleave PHP and JS round-robin so both appear on page 1 by default.
      filtered = [];
      const maxLen = Math.max(phpItems.length, jsItems.length);
      for (let i = 0; i < maxLen; i += 1) {
        if (i < phpItems.length) filtered.push(phpItems[i]);
        if (i < jsItems.length) filtered.push(jsItems[i]);
      }
      for (const item of otherItems) filtered.push(item);
    }

    const totalCount = filtered.length;
    const pages = Math.max(1, Math.ceil(totalCount / PER_PAGE));
    const currentPage = Math.min(Math.max(1, page), pages);
    const start = (currentPage - 1) * PER_PAGE;

    return {
      results: filtered.slice(start, start + PER_PAGE),
      typeCounts: nextTypeCounts,
      total: totalCount,
      totalPages: pages,
      safePage: currentPage,
    };
  }, [enrichedItems, statusFilter, fileTypeFilter, searchTerm, page]);

  const handleToggleSource = useCallback((id) => {
    setSelectedSources((prev) =>
      prev.includes(id) ? prev.filter((item) => item !== id) : [...prev, id]
    );
  }, []);

  const handleSelectGroup = useCallback((ids, shouldSelect) => {
    setSelectedSources((prev) => {
      const next = new Set(prev);
      ids.forEach((id) => {
        if (shouldSelect) {
          next.add(id);
        } else {
          next.delete(id);
        }
      });
      return Array.from(next);
    });
  }, []);

  const handleStartScan = useCallback(async () => {
    if (selectedSources.length === 0) return;

    cancelOngoing();
    const controller = new AbortController();
    abortRef.current = controller;

    setStep('scanning');
    setError('');
    setScanWarnings([]);
    setScanIndex(0);
    setScanCompleted(0);
    setScanTotal(selectedSources.length);
    setAllItems([]);
    setSelectedCandidateIds([]);
    setStatusFilter('new');
    setFileTypeFilter('all');
    setSearchTerm('');
    setPage(1);

    const sourceLookup = new Map(
      [...plugins, ...themes].map((s) => [s.id, s.name])
    );

    const collectedItems = [];
    const collectedWarnings = [];

    try {
      for (let i = 0; i < selectedSources.length; i += 1) {
        if (controller.signal.aborted) {
          return;
        }
        const sourceId = selectedSources[i];
        const sourceName = sourceLookup.get(sourceId) || sourceId;
        setScanIndex(i + 1);
        setCurrentSourceName(sourceName);

        const res = await scanDiscoverySource(
          { sourceId },
          controller.signal
        );

        setScanCompleted(i + 1);

        if (Array.isArray(res.items) && res.items.length > 0) {
          res.items.forEach((item) => collectedItems.push(item));
          setAllItems([...collectedItems]);
        }
        if (Array.isArray(res.warnings) && res.warnings.length > 0) {
          res.warnings.forEach((w) =>
            collectedWarnings.push(`${sourceName}: ${w}`)
          );
        }
      }

      setScanWarnings(collectedWarnings);
      setSelectedCandidateIds(
        collectedItems.filter((item) => item.status === 'new').map((item) => item.id)
      );
      setStep('results');
    } catch (err) {
      if (err?.name !== 'AbortError') {
        setError(err?.message || __('Scanning failed. Please try again.', 'translatesense'));
        setStep('select');
      }
    }
  }, [selectedSources, plugins, themes, cancelOngoing]);

  const handleRegister = useCallback(async () => {
    const selectedSet = new Set(selectedCandidateIds);
    const payload = allItems
      .filter((item) => item.status === 'new' && item.token && selectedSet.has(item.id))
      .map((item) => ({
        source_id: item.source_id,
        source_slug: item.source_slug,
        string: item.string,
        text_domain: item.text_domain || '',
        is_js: Boolean(item.is_js),
        token: item.token,
      }));

    if (payload.length === 0) return;

    setIsRegistering(true);
    setError('');

    try {
      const summary = await registerDiscoveredStrings({ items: payload });
      setRegisterSummary(summary);
      setSummaryNoteDismissed(false);
      setStep('summary');
    } catch (err) {
      setError(err?.message || __('Failed to register selected strings.', 'translatesense'));
    } finally {
      setIsRegistering(false);
    }
  }, [allItems, selectedCandidateIds]);

  const handleToggleCandidate = useCallback((id) => {
    setSelectedCandidateIds((prev) =>
      prev.includes(id) ? prev.filter((item) => item !== id) : [...prev, id]
    );
  }, []);

  const handleClose = useCallback(() => {
    cancelOngoing();
    onClose();
  }, [cancelOngoing, onClose]);

  const progressPercent =
    scanTotal > 0 ? Math.min(100, Math.round((scanCompleted / scanTotal) * 100)) : 0;

  const modalTitle =
    step === 'select'
      ? __('Discover Strings', 'translatesense')
      : step === 'scanning'
        ? __('Scanning Source Files…', 'translatesense')
        : step === 'results'
          ? __('Review Discovered Strings', 'translatesense')
          : __('Strings Registered', 'translatesense');

  const modalSubtitle =
    step === 'select'
      ? __('Select installed plugins or themes to scan for static translatable strings.', 'translatesense')
      : step === 'scanning'
        ? __('Extracting static PHP and @wordpress/i18n JavaScript strings safely.', 'translatesense')
        : step === 'results'
          ? __('Select new strings to register with Polylang. No translation runs automatically.', 'translatesense')
          : __('Reload the page to view newly registered strings in Polylang.', 'translatesense');

  const footer =
    step === 'select' ? (
      <ModalFooter align="right">
        <div className="ts-pll-actions">
          <Button variant="secondary" onClick={handleClose}>
            {__('Cancel', 'translatesense')}
          </Button>
          <Button
            variant="primary"
            disabled={selectedSources.length === 0 || loadingSources}
            onClick={handleStartScan}
          >
            {sprintf(
              /* translators: %d: Number of selected sources. */
              __('Scan Selected (%d)', 'translatesense'),
              selectedSources.length
            )}
          </Button>
        </div>
      </ModalFooter>
    ) : step === 'scanning' ? (
      <ModalFooter align="right">
        <div className="ts-pll-actions">
          <Button
            variant="secondary"
            onClick={() => {
              cancelOngoing();
              setStep('select');
            }}
          >
            {__('Cancel Scan', 'translatesense')}
          </Button>
        </div>
      </ModalFooter>
    ) : step === 'results' ? (
      <ModalFooter
        align={total > 0 ? 'space-between' : 'right'}
        className="ts-pll-disc-results-footer"
        customHtml={
          total > 0 ? (
            <div className="ts-pll-disc-pagination">
              <span className="ts-pll-disc-page-info">
                {sprintf(
                  /* translators: 1: Current page, 2: Total pages, 3: Total items. */
                  __('Page %1$d of %2$d (%3$d items)', 'translatesense'),
                  safePage,
                  totalPages,
                  total
                )}
              </span>
              <div className="ts-pll-disc-page-nav">
                <button
                  type="button"
                  className="button button-secondary"
                  disabled={safePage <= 1}
                  onClick={() => setPage(safePage - 1)}
                >
                  {__('← Previous', 'translatesense')}
                </button>
                <button
                  type="button"
                  className="button button-secondary"
                  disabled={safePage >= totalPages}
                  onClick={() => setPage(safePage + 1)}
                >
                  {__('Next →', 'translatesense')}
                </button>
              </div>
            </div>
          ) : null
        }
      >
        <div className="ts-pll-actions">
          <Button variant="secondary" onClick={() => setStep('select')}>
            {__('← Back to Sources', 'translatesense')}
          </Button>
          <Button variant="secondary" onClick={handleClose}>
            {__('Close', 'translatesense')}
          </Button>
          <Button
            variant="primary"
            disabled={selectedCandidateIds.length === 0 || isRegistering}
            onClick={handleRegister}
          >
            {isRegistering
              ? __('Registering…', 'translatesense')
              : sprintf(
                  /* translators: %d: Number of selected strings. */
                  __('Register Selected (%d)', 'translatesense'),
                  selectedCandidateIds.length
                )}
          </Button>
        </div>
      </ModalFooter>
    ) : (
      <ModalFooter align="right">
        <div className="ts-pll-actions">
          <Button variant="secondary" onClick={() => setStep('select')}>
            {__('Scan More', 'translatesense')}
          </Button>
          <Button
            variant="primary"
            onClick={() => window.location.reload()}
          >
            {__('Reload String List', 'translatesense')}
          </Button>
        </div>
      </ModalFooter>
    );

  return (
    <Modal
      isOpen={isOpen}
      onClose={handleClose}
      maxWidth={step === 'results' ? '880px' : '720px'}
      className="ts-pll-strings-modal ts-pll-disc-modal"
      header={
        <ModalHeader
          title={modalTitle}
          subtitle={modalSubtitle}
          onClose={handleClose}
          actions={
            <DocsLink
              docsName="discover-and-register-plugin-theme-strings"
              utmCampaign="string_discovery"
            />
          }
        />
      }
      footer={footer}
    >
      {step === 'select' && (
        <SourceSelector
          plugins={plugins}
          themes={themes}
          selectedIds={selectedSources}
          loading={loadingSources}
          error={error}
          onToggle={handleToggleSource}
          onSelectGroup={handleSelectGroup}
        />
      )}

      {step === 'scanning' && (
        <div className="ts-pll-progress-body">
          <div className="ts-pll-progress-top">
            <span>
              {sprintf(
                /* translators: 1: Source index, 2: Total sources, 3: Source name. */
                __('Scanning %1$d of %2$d: %3$s', 'translatesense'),
                scanIndex,
                scanTotal,
                currentSourceName
              )}
            </span>
            <strong className="ts-pll-progress-pct">{progressPercent}%</strong>
          </div>
          <div className="ts-pll-progress-bar-bg is-scanning">
            <div
              className="ts-pll-progress-bar-fill is-scanning"
              style={{ width: `${progressPercent}%` }}
            />
          </div>
          <div className="ts-pll-stats-grid">
            <div className="ts-pll-stat-card">
              <span className="ts-pll-stat-label">{__('New', 'translatesense')}</span>
              <span className="ts-pll-stat-value is-success">{counts.new || 0}</span>
            </div>
            <div className="ts-pll-stat-card">
              <span className="ts-pll-stat-label">{__('Existing', 'translatesense')}</span>
              <span className="ts-pll-stat-value">{counts.existing || 0}</span>
            </div>
            <div className="ts-pll-stat-card">
              <span className="ts-pll-stat-label">{__('Unsupported', 'translatesense')}</span>
              <span className="ts-pll-stat-value">{counts.unsupported || 0}</span>
            </div>
          </div>
        </div>
      )}

      {step === 'results' && (
        <DiscoveryResults
          items={results}
          counts={counts}
          typeCounts={typeCounts}
          status={statusFilter}
          fileType={fileTypeFilter}
          search={searchTerm}
          loading={false}
          error={error}
          warnings={scanWarnings}
          selectedIds={selectedCandidateIds}
          allNewIds={allNewIds}
          onStatusChange={(next) => {
            setStatusFilter(next);
            setPage(1);
          }}
          onFileTypeChange={(next) => {
            setFileTypeFilter(next);
            setPage(1);
          }}
          onSearchChange={(next) => {
            setSearchTerm(next);
            setPage(1);
          }}
          onToggleId={handleToggleCandidate}
          onSelectAllNew={() => setSelectedCandidateIds(allNewIds)}
          onClearSelection={() => setSelectedCandidateIds([])}
        />
      )}

      {step === 'summary' && registerSummary && (
        <div className="ts-pll-disc-summary">
          <div className="ts-pll-feedback is-success">
            {__(
              'Selected strings have been saved and will be registered with Polylang on page reload.',
              'translatesense'
            )}
          </div>
          <div className="ts-pll-stats-grid">
            <div className="ts-pll-stat-card">
              <span className="ts-pll-stat-label">{__('Registered', 'translatesense')}</span>
              <span className="ts-pll-stat-value is-success">
                {registerSummary.registered || 0}
              </span>
            </div>
            <div className="ts-pll-stat-card">
              <span className="ts-pll-stat-label">{__('Already registered', 'translatesense')}</span>
              <span className="ts-pll-stat-value">
                {registerSummary.already_registered || 0}
              </span>
            </div>
            <div className="ts-pll-stat-card">
              <span className="ts-pll-stat-label">{__('Skipped / Failed', 'translatesense')}</span>
              <span
                className={`ts-pll-stat-value ${
                  (registerSummary.failed || 0) > 0 ? 'is-error' : ''
                }`}
              >
                {(registerSummary.skipped || 0) + (registerSummary.failed || 0)}
              </span>
            </div>
          </div>
          {!summaryNoteDismissed && (
            <div className="ts-pll-feedback is-info is-dismissible">
              <div className="ts-pll-feedback-content">
                {__(
                  'Note: JavaScript @wordpress/i18n strings are registered in Polylang\'s String Translation screen; pre-built JS bundles will only display them if the source plugin reads Polylang translations at runtime.',
                  'translatesense'
                )}
              </div>
              <button
                type="button"
                className="ts-pll-feedback-dismiss"
                onClick={() => setSummaryNoteDismissed(true)}
                aria-label={__('Dismiss notice', 'translatesense')}
                title={__('Dismiss notice', 'translatesense')}
              >
                &times;
              </button>
            </div>
          )}
        </div>
      )}
    </Modal>
  );
}
