/**
 * DiscoveryResults Component (Screen C)
 * Displays extracted candidates with status tabs, search, pagination, and selection.
 */

import { useState, useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { SearchInput } from '../../../components/SearchInput';

const STATUS_TABS = [
  { key: 'new', label: __('New', 'translatesense') },
  { key: 'existing', label: __('Already registered', 'translatesense') },
  { key: 'duplicate', label: __('Duplicates in scan', 'translatesense') },
  { key: 'unsupported', label: __('Unsupported', 'translatesense') },
  { key: 'all', label: __('All', 'translatesense') },
];

const FILE_TYPE_OPTIONS = [
  { key: 'all', label: __('All files', 'translatesense') },
  { key: 'php', label: __('PHP', 'translatesense') },
  { key: 'js', label: __('JS', 'translatesense') },
];

export function DiscoveryResults({
  items = [],
  counts = {},
  typeCounts = {},
  status = 'new',
  fileType = 'all',
  search = '',
  loading = false,
  error = '',
  warnings = [],
  selectedIds = [],
  allNewIds = [],
  onStatusChange,
  onFileTypeChange,
  onSearchChange,
  onToggleId,
  onSelectAllNew,
  onClearSelection,
}) {
  const [warningsDismissed, setWarningsDismissed] = useState(false);

  useEffect(() => {
    setWarningsDismissed(false);
  }, [warnings]);

  const selectedSet = new Set(selectedIds);
  const allNewSelected =
    allNewIds.length > 0 && allNewIds.every((id) => selectedSet.has(id));

  return (
    <div className="ts-pll-disc-results-wrap">
      {error && (
        <div className="ts-pll-feedback is-error" role="alert">
          {error}
        </div>
      )}

      {warnings.length > 0 && !warningsDismissed && (
        <div className="ts-pll-feedback is-info is-dismissible">
          <div className="ts-pll-feedback-content">
            <strong>{__('Scan notes:', 'translatesense')}</strong>{' '}
            {warnings.slice(0, 3).join(' ')}
          </div>
          <button
            type="button"
            className="ts-pll-feedback-dismiss"
            onClick={() => setWarningsDismissed(true)}
            aria-label={__('Dismiss notice', 'translatesense')}
            title={__('Dismiss notice', 'translatesense')}
          >
            &times;
          </button>
        </div>
      )}

      <div className="ts-pll-disc-tabs" role="tablist">
        {STATUS_TABS.map((tab) => (
          <button
            key={tab.key}
            type="button"
            role="tab"
            aria-selected={status === tab.key}
            className={`ts-pll-disc-tab ${status === tab.key ? 'is-active' : ''}`}
            onClick={() => onStatusChange(tab.key)}
          >
            {tab.label}{' '}
            <span className="ts-pll-disc-tab-count">
              {counts[tab.key] || 0}
            </span>
          </button>
        ))}
      </div>

      <div className="ts-pll-disc-toolbar">
        <SearchInput
          value={search}
          onChange={(e) => onSearchChange(e.target.value)}
          placeholder={__('Search string, domain, plugin, or file…', 'translatesense')}
        />

        <div className="ts-pll-disc-type-pills" role="group" aria-label={__('File type filter', 'translatesense')}>
          {FILE_TYPE_OPTIONS.map((opt) => (
            <button
              key={opt.key}
              type="button"
              className={`ts-pll-disc-type-pill ${fileType === opt.key ? 'is-active' : ''}`}
              onClick={() => onFileTypeChange(opt.key)}
            >
              {opt.label}{' '}
              <span className="ts-pll-disc-tab-count">
                {typeCounts[opt.key] || 0}
              </span>
            </button>
          ))}
        </div>

        {allNewIds.length > 0 && (
          <div className="ts-pll-disc-bulk-links">
            <button
              type="button"
              className="button-link ts-pll-disc-link-btn"
              onClick={allNewSelected ? onClearSelection : onSelectAllNew}
            >
              {allNewSelected
                ? __('Clear selection', 'translatesense')
                : sprintf(
                    /* translators: %d: Number of new strings. */
                    __('Select all new (%d)', 'translatesense'),
                    allNewIds.length
                  )}
            </button>
          </div>
        )}
      </div>

      <div className="ts-pll-disc-list">
        {loading ? (
          <div className="ts-pll-empty-card">
            {__('Loading results…', 'translatesense')}
          </div>
        ) : items.length === 0 ? (
          <div className="ts-pll-empty-card">
            {__('No strings match this filter.', 'translatesense')}
          </div>
        ) : (
          items.map((item) => {
            const isSelectable = item.status === 'new';
            const isChecked = isSelectable && selectedSet.has(item.id);

            return (
              <div
                key={item.id}
                className={`ts-pll-disc-row ${isChecked ? 'is-selected' : ''} ${
                  !isSelectable ? 'is-muted' : ''
                }`}
              >
                <div className="ts-pll-disc-row-check">
                  <input
                    type="checkbox"
                    checked={isChecked}
                    disabled={!isSelectable}
                    onChange={() => isSelectable && onToggleId(item.id)}
                    aria-label={__('Select string for registration', 'translatesense')}
                  />
                </div>

                <div className="ts-pll-disc-row-content">
                  {/* Rendered strictly as JSX text so HTML/placeholders stay intact and safe. */}
                  <div className="ts-pll-disc-string">{item.string}</div>

                  <div className="ts-pll-disc-meta">
                    <span className="ts-pll-badge is-existing">
                      {item.source_name}
                    </span>
                    {item.text_domain && (
                      <span className="ts-pll-disc-meta-chip">
                        {item.text_domain}
                      </span>
                    )}
                    <span className="ts-pll-disc-meta-chip ts-pll-disc-fn">
                      {item.function}()
                    </span>
                    <span className="ts-pll-disc-loc">
                      {item.file}:{item.line}
                    </span>
                    {item.occurrences > 1 && (
                      <span className="ts-pll-badge is-info-soft">
                        {sprintf(
                          /* translators: %d: Number of occurrences. */
                          __('%d occurrences', 'translatesense'),
                          item.occurrences
                        )}
                      </span>
                    )}
                    {item.shared_text && (
                      <span className="ts-pll-badge is-warn">
                        {__('Shared across sources', 'translatesense')}
                      </span>
                    )}
                    {item.status === 'new' && (
                      <span className="ts-pll-badge is-success">
                        {__('New', 'translatesense')}
                      </span>
                    )}
                    {item.status === 'existing' && (
                      <span className="ts-pll-badge is-existing">
                        {item.existing_in
                          ? sprintf(
                              /* translators: %s: Existing Polylang group name. */
                              __('In Polylang (%s)', 'translatesense'),
                              item.existing_in
                            )
                          : __('Already registered', 'translatesense')}
                      </span>
                    )}
                    {item.status === 'unsupported' && (
                      <span className="ts-pll-badge is-error">
                        {__('Unsupported', 'translatesense')}
                      </span>
                    )}
                  </div>

                  {item.reason && item.status === 'unsupported' && (
                    <div className="ts-pll-disc-reason">{item.reason}</div>
                  )}
                </div>
              </div>
            );
          })
        )}
      </div>
    </div>
  );
}
