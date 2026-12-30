/**
 * SourceSelector Component (Screen A)
 * Lets administrators choose installed plugins and themes to scan.
 */

import { useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { SearchInput } from '../../../components/SearchInput';

function formatLastScanned(timestamp) {
  if (!timestamp) return '';
  try {
    return new Date(timestamp * 1000).toLocaleDateString();
  } catch (e) {
    return '';
  }
}

export function SourceSelector({
  plugins = [],
  themes = [],
  selectedIds = [],
  loading = false,
  error = '',
  onToggle,
  onSelectGroup,
}) {
  const [search, setSearch] = useState('');
  const query = search.trim().toLowerCase();

  const filterList = (list) => {
    if (!query) return list;
    return list.filter(
      (item) =>
        (item.name || '').toLowerCase().includes(query) ||
        (item.slug || '').toLowerCase().includes(query) ||
        (item.text_domain || '').toLowerCase().includes(query)
    );
  };

  const filteredPlugins = useMemo(() => filterList(plugins), [plugins, query]);
  const filteredThemes = useMemo(() => filterList(themes), [themes, query]);

  const selectedSet = useMemo(() => new Set(selectedIds), [selectedIds]);

  const renderGroup = (title, items) => {
    if (items.length === 0) {
      return null;
    }

    const ids = items.map((item) => item.id);
    const allSelected = ids.every((id) => selectedSet.has(id));

    return (
      <div className="ts-pll-disc-group">
        <div className="ts-pll-disc-group-head">
          <h4>
            {title} <span className="ts-pll-disc-count">({items.length})</span>
          </h4>
          <button
            type="button"
            className="button-link ts-pll-disc-link-btn"
            onClick={() => onSelectGroup(ids, !allSelected)}
          >
            {allSelected
              ? __('Deselect all', 'translatesense')
              : __('Select all', 'translatesense')}
          </button>
        </div>

        <div className="ts-pll-disc-source-list">
          {items.map((item) => {
            const isSelected = selectedSet.has(item.id);
            const lastDate = formatLastScanned(item.last_scanned);

            return (
              <label
                key={item.id}
                className={`ts-pll-disc-source-card ${isSelected ? 'is-selected' : ''}`}
              >
                <input
                  type="checkbox"
                  checked={isSelected}
                  onChange={() => onToggle(item.id)}
                />
                <div className="ts-pll-disc-source-body">
                  <div className="ts-pll-disc-source-title">
                    <strong>{item.name}</strong>
                    {item.version && (
                      <span className="ts-pll-disc-meta-chip">v{item.version}</span>
                    )}
                    <span
                      className={`ts-pll-badge ${item.active ? 'is-success' : 'is-existing'}`}
                    >
                      {item.active
                        ? __('Active', 'translatesense')
                        : __('Inactive', 'translatesense')}
                    </span>
                    {item.registered_count > 0 && (
                      <span className="ts-pll-badge is-info-soft">
                        {sprintf(
                          /* translators: %d: Number of registered strings. */
                          __('%d registered', 'translatesense'),
                          item.registered_count
                        )}
                      </span>
                    )}
                  </div>
                  <div className="ts-pll-disc-source-sub">
                    <span>{item.slug}</span>
                    {item.text_domain && item.text_domain !== item.slug && (
                      <span>
                        {' · '}
                        {sprintf(
                          /* translators: %s: Text domain. */
                          __('domain: %s', 'translatesense'),
                          item.text_domain
                        )}
                      </span>
                    )}
                    {lastDate && (
                      <span>
                        {' · '}
                        {sprintf(
                          /* translators: %s: Last scan date. */
                          __('last scanned %s', 'translatesense'),
                          lastDate
                        )}
                      </span>
                    )}
                  </div>
                </div>
              </label>
            );
          })}
        </div>
      </div>
    );
  };

  if (loading) {
    return (
      <div className="ts-pll-empty-card ts-pll-loading-card" role="status" aria-live="polite">
        <span className="ts-pll-loading-spinner" aria-hidden="true" />
        <span className="ts-pll-loading-text">
          {__('Loading installed plugins and themes', 'translatesense')}
          <span className="ts-pll-loading-dots" aria-hidden="true">
            <span>.</span>
            <span>.</span>
            <span>.</span>
          </span>
        </span>
      </div>
    );
  }

  return (
    <div className="ts-pll-disc-select-wrap">
      {error && (
        <div className="ts-pll-feedback is-error" role="alert">
          {error}
        </div>
      )}

      <div className="ts-pll-feedback is-info">
        {__(
          'Unselecting a plugin or theme only skips future scans. Previously registered Polylang strings and translations are kept intact.',
          'translatesense'
        )}
      </div>

      <SearchInput
        value={search}
        onChange={(e) => setSearch(e.target.value)}
        placeholder={__('Filter plugins and themes…', 'translatesense')}
      />

      <div className="ts-pll-disc-scroll">
        {renderGroup(__('Plugins', 'translatesense'), filteredPlugins)}
        {renderGroup(__('Themes', 'translatesense'), filteredThemes)}

        {filteredPlugins.length === 0 && filteredThemes.length === 0 && (
          <div className="ts-pll-empty-card">
            {__('No matching plugins or themes found.', 'translatesense')}
          </div>
        )}
      </div>
    </div>
  );
}
