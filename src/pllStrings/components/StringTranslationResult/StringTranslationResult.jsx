/**
 * StringTranslationResult Component
 * Polylang String Preview / Editor Modal.
 * Reuses the Page Editor modal's toolbar (Search + Time / Characters / Strings stats),
 * footer counter, and string table styling, with accordion rows per string to view/edit
 * each target language cleanly.
 */

import { useState, useMemo, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Modal, ModalHeader, ModalFooter } from '../../../components/Modal';
import { Button } from '../../../components/Button';
import { SearchInput } from '../../../components/SearchInput';
import { TranslationStats } from '../../../page/components/TranslationStats';
import { TranslationProgress } from '../../../page/components/TranslationProgress';
import { getLanguageFlag } from '../../../utils/language';

function formatElapsedTime(ms) {
  const totalSeconds = Math.max(0, Number(ms) || 0) / 1000;
  if (totalSeconds >= 60) {
    const minutes = Math.floor(totalSeconds / 60);
    const seconds = Math.round(totalSeconds % 60);
    return `${minutes}m ${String(seconds).padStart(2, '0')}s`;
  }
  return `${totalSeconds.toFixed(1)}s`;
}

function ResetIcon() {
  return (
    <svg
      width="12"
      height="12"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth="2.5"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8" />
      <path d="M3 3v5h5" />
    </svg>
  );
}

function EditIcon() {
  return (
    <svg
      width="14"
      height="14"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth="2"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      <path d="M17 3a2.828 2.828 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5L17 3z" />
    </svg>
  );
}

function ChevronIcon({ expanded }) {
  return (
    <svg
      width="14"
      height="14"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth="2.2"
      strokeLinecap="round"
      strokeLinejoin="round"
      className={`ts-pll-accordion-chevron ${expanded ? 'is-expanded' : ''}`}
      aria-hidden="true"
    >
      <polyline points="9 18 15 12 9 6" />
    </svg>
  );
}

export function StringTranslationResult({
  isOpen = true,
  stringData = { strings: {}, languages: {}, meta: {} },
  results = {},
  stats = {},
  targetLanguages = [],
  allLanguages = [],
  defaultLanguage = '',
  elapsedMs = 0,
  isExtracting = false,
  progressIsOpen = false,
  progressPercent = 0,
  progressStatus = '',
  progressSubText = '',
  progressTargetLang = '',
  progressProviderTitle = '',
  isSaving = false,
  feedback = null,
  onUpdateTranslation,
  onResetTranslation,
  onRetryFailed,
  onSave,
  onClose,
}) {
  const [search, setSearch] = useState('');
  const fieldRefs = useRef({});

  const stringKeys = useMemo(
    () => Object.keys((stringData && stringData.strings) || {}),
    [stringData]
  );

  const [collapsedKeys, setCollapsedKeys] = useState({});

  const {
    totalStrings = 0,
    failed = 0,
    perLanguage = {},
  } = stats;
  const isPartial = failed > 0;

  const langMap = useMemo(() => {
    const map = {};
    allLanguages.forEach((l) => {
      map[l.slug] = l;
    });
    return map;
  }, [allLanguages]);

  const localizedLanguages =
    (typeof window !== 'undefined' &&
      window.TranslateSenseBulkData &&
      Object.values(window.TranslateSenseBulkData.languages || {})) ||
    allLanguages;

  const sourceFlag = useMemo(
    () => (defaultLanguage ? getLanguageFlag(defaultLanguage, localizedLanguages) : { hasFlag: false }),
    [defaultLanguage, localizedLanguages]
  );

  const translationStats = useMemo(() => {
    let totalChars = 0;
    stringKeys.forEach((key) => {
      totalChars += String(stringData.strings[key] || '').length;
    });
    return {
      timeTaken: formatElapsedTime(elapsedMs),
      totalChars,
      stringCount: totalStrings || stringKeys.length,
    };
  }, [stringKeys, stringData, elapsedMs, totalStrings]);

  const filteredKeys = useMemo(() => {
    const q = search.trim().toLowerCase();
    if (!q) {
      return stringKeys;
    }

    return stringKeys.filter((key) => {
      const source = String(stringData.strings[key] || '').toLowerCase();
      const meta = (stringData.meta && stringData.meta[key]) || {};
      const context = String(meta.context || '').toLowerCase();
      const name = String(meta.name || '').toLowerCase();
      if (source.includes(q) || context.includes(q) || name.includes(q)) {
        return true;
      }

      return targetLanguages.some((slug) => {
        const entry = results[key] && results[key][slug];
        return entry && String(entry.value || '').toLowerCase().includes(q);
      });
    });
  }, [search, stringKeys, stringData, targetLanguages, results]);

  const translatedStringsCount = useMemo(() => {
    return stringKeys.filter((key) => {
      const byLang = results[key] || {};
      return targetLanguages.some((slug) => {
        const entry = byLang[slug];
        return entry && entry.status !== 'failed' && String(entry.value ?? '').trim() !== '';
      });
    }).length;
  }, [stringKeys, results, targetLanguages]);

  const dirtyCount = useMemo(() => {
    let count = 0;
    Object.values(results || {}).forEach((byLang) => {
      Object.values(byLang || {}).forEach((entry) => {
        if (entry && entry.status !== 'failed' && entry.dirty) {
          count += 1;
        }
      });
    });
    return count;
  }, [results]);

  const toggleExpanded = (key) => {
    setCollapsedKeys((prev) => ({
      ...prev,
      [key]: !prev[key],
    }));
  };

  const focusField = (key, slug) => {
    const el = fieldRefs.current[`${key}::${slug}`];
    if (el) {
      el.focus();
      if (typeof el.select === 'function') {
        el.select();
      }
    }
  };

  const getLangName = (slug) => {
    return langMap[slug] ? langMap[slug].name : slug.toUpperCase();
  };

  const renderStatusBadge = (entry) => {
    if (!entry) {
      return null;
    }
    if (entry.saveStatus === 'saved') {
      return <span className="ts-pll-badge is-saved">{__('Saved', 'translatesense')}</span>;
    }
    if (entry.saveStatus === 'failed') {
      return (
        <span className="ts-pll-badge is-error" title={entry.saveError || ''}>
          {__('Save failed', 'translatesense')}
        </span>
      );
    }
    if (entry.status === 'failed') {
      return (
        <span className="ts-pll-badge is-error" title={entry.error || ''}>
          {__('Failed', 'translatesense')}
        </span>
      );
    }
    if (entry.status === 'success') {
      return (
        <span className="ts-pll-badge is-success">
          {entry.generatedValue !== undefined && entry.value !== entry.generatedValue
            ? __('Edited', 'translatesense')
            : __('Translated', 'translatesense')}
        </span>
      );
    }
    if (entry.status === 'existing') {
      return (
        <span className="ts-pll-badge is-existing">
          {entry.dirty ? __('Edited', 'translatesense') : __('Existing', 'translatesense')}
        </span>
      );
    }
    return null;
  };

  if (!isOpen) return null;

  return (
    <Modal
      isOpen={isOpen}
      onClose={onClose}
      className="ts-review-container ts-pll-editor-modal"
      header={
        <ModalHeader
          title={
            isPartial
              ? __('Review Translations (Partial Results)', 'translatesense')
              : __('Review Translations', 'translatesense')
          }
          subtitle={__(
            'Review and edit Polylang string translations before applying or saving.',
            'translatesense'
          )}
          onClose={onClose}
          closeId="ts-review-modal-close"
        />
      }
      footer={
        <ModalFooter
          align="space-between"
          customHtml={
            <span className="ts-footer-string-counter">
              {sprintf(
                /* translators: 1: Number of translated strings, 2: Total number of strings. */
                __('%1$s of %2$s strings translated', 'translatesense'),
                translatedStringsCount,
                stringKeys.length
              )}
            </span>
          }
        >
          <div style={{ display: 'flex', gap: '8px' }}>
            {isPartial && (
              <Button variant="secondary" disabled={isSaving} onClick={onRetryFailed}>
                {__('Retry Failed Strings', 'translatesense')}
              </Button>
            )}
            <Button variant="secondary" disabled={isSaving || isExtracting || progressIsOpen} onClick={onClose}>
              {__('Close', 'translatesense')}
            </Button>
            <Button
              variant="primary"
              loading={isSaving}
              disabled={isSaving || isExtracting || progressIsOpen || dirtyCount === 0}
              onClick={onSave}
            >
              {isSaving ? __('Saving...', 'translatesense') : __('Save', 'translatesense')}
            </Button>
          </div>
        </ModalFooter>
      }
    >
      <div className="ts-review-body-wrap ts-pll-editor-wrap">
        {feedback && (
          <div className={`ts-pll-feedback is-${feedback.type}`} role="status">
            {feedback.message}
          </div>
        )}

        {/* Toolbar: Exact same Search + Time / Characters / Strings cards as Page Editor */}
        <div className="ts-review-toolbar">
          <SearchInput
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder={__('Search source or translation...', 'translatesense')}
          />
          <TranslationStats stats={translationStats} />
        </div>

        {/* Per-language counts strip */}
        {targetLanguages.length > 0 && (
          <div className="ts-pll-lang-strip">
            {targetLanguages.map((slug) => {
              const flag = getLanguageFlag(slug, localizedLanguages);
              const langStats = perLanguage[slug] || { translated: 0, existing: 0, failed: 0 };
              return (
                <div key={slug} className="ts-pll-lang-chip">
                  {flag.hasFlag && <img src={flag.flagUrl} alt="" className="ts-lang-flag-img" />}
                  <strong>{getLangName(slug)}</strong>
                  <span>
                    {__('Translated:', 'translatesense')} {langStats.translated}
                    {langStats.existing > 0
                      ? ` | ${__('Existing:', 'translatesense')} ${langStats.existing}`
                      : ''}
                    {' | '}
                    {__('Failed:', 'translatesense')}{' '}
                    <em className={langStats.failed > 0 ? 'is-error' : ''}>{langStats.failed}</em>
                  </span>
                </div>
              );
            })}
          </div>
        )}

        {/* Custom accordion cards (all open by default) */}
        <div className="ts-pll-cards-wrap">
          {isExtracting ? (
            <div className="ts-table-card ts-pll-skeleton-wrap">
              <div className="ts-pll-skeleton-head">
                <div className="ts-circle-spinner" />
                <span>{progressStatus || __('Retrieving Polylang strings...', 'translatesense')}</span>
              </div>
              {[1, 2, 3].map((i) => (
                <div key={i} className="ts-pll-skeleton-card">
                  <div
                    className="ts-skeleton-shimmer"
                    style={{ width: i % 2 === 0 ? '68%' : '52%', height: '16px' }}
                  />
                  <div
                    className="ts-skeleton-shimmer"
                    style={{ width: '100%', height: '38px', borderRadius: '4px' }}
                  />
                </div>
              ))}
            </div>
          ) : filteredKeys.length === 0 ? (
            <div className="ts-table-card ts-pll-empty-card">
              <div style={{ fontSize: '24px', marginBottom: '8px' }}>🔍</div>
              <div>{__('No matching strings found.', 'translatesense')}</div>
            </div>
          ) : (
            filteredKeys.map((key) => {
              const source = stringData.strings[key] || '';
              const meta = (stringData.meta && stringData.meta[key]) || {};
              const isMultiline = Boolean(meta.multiline);
              const byLang = results[key] || {};
              const isExpanded = !collapsedKeys[key];

              let rowDone = 0;
              let rowFailed = 0;
              targetLanguages.forEach((slug) => {
                const entry = byLang[slug];
                if (entry && entry.status === 'failed') {
                  rowFailed += 1;
                } else if (entry && String(entry.value ?? '').trim() !== '') {
                  rowDone += 1;
                }
              });

              return (
                <div
                  key={key}
                  className={`ts-pll-accordion-card ${isExpanded ? 'is-expanded' : ''}`}
                >
                  <div
                    className="ts-pll-accordion-card-head"
                    onClick={() => toggleExpanded(key)}
                    role="button"
                    tabIndex={0}
                    aria-expanded={isExpanded}
                    onKeyDown={(e) => {
                      if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        toggleExpanded(key);
                      }
                    }}
                  >
                    <div className="ts-pll-accordion-head-left">
                      <ChevronIcon expanded={isExpanded} />
                      <div className="ts-pll-source-inline">
                        {sourceFlag.hasFlag && (
                          <img src={sourceFlag.flagUrl} alt="" className="ts-lang-flag-img" />
                        )}
                        <span className="ts-source-text">{source}</span>
                        {meta.context && (
                          <span className="ts-widget-tag ts-pll-inline-group">
                            <span className="ts-tag-symbol">&lt;&gt;</span>
                            <span>{meta.context}</span>
                          </span>
                        )}
                      </div>
                    </div>

                    <div className="ts-pll-accordion-meta">
                      <span className="ts-pll-badge is-existing">
                        {sprintf(
                          /* translators: 1: Translated languages count, 2: Total target languages count. */
                          __('%1$d/%2$d translated', 'translatesense'),
                          rowDone,
                          targetLanguages.length
                        )}
                      </span>
                      {rowFailed > 0 && (
                        <span className="ts-pll-badge is-error">
                          {sprintf(
                            /* translators: %d: Failed languages count. */
                            __('%d failed', 'translatesense'),
                            rowFailed
                          )}
                        </span>
                      )}
                    </div>
                  </div>

                  {isExpanded && (
                    <div className="ts-pll-accordion-card-body">
                      {targetLanguages.map((slug) => {
                        const entry = byLang[slug] || {
                          status: 'pending',
                          value: '',
                          originalValue: '',
                        };
                        const flag = getLanguageFlag(slug, localizedLanguages);
                        const langObj = langMap[slug];
                        const baseline =
                          entry.generatedValue !== undefined
                            ? entry.generatedValue
                            : entry.originalValue || '';
                        const canReset = entry.value !== baseline;
                        const errorText = entry.saveError || entry.error || '';
                        const hasErr =
                          entry.saveStatus === 'failed' || entry.status === 'failed';

                        return (
                          <div key={slug} className="ts-pll-accordion-lang-row">
                            <div className="ts-pll-accordion-lang-col">
                              {flag.hasFlag && (
                                <img src={flag.flagUrl} alt="" className="ts-lang-flag-img" />
                              )}
                              <span className="ts-pll-lang-label">{getLangName(slug)}</span>
                              {renderStatusBadge(entry)}
                            </div>

                            <div className="ts-pll-accordion-input-col">
                              <div className="ts-trans-cell-wrap">
                                <div
                                  className={`ts-trans-box ${hasErr ? 'ts-trans-failed' : ''} ${entry.saveStatus === 'saved' ? 'ts-pll-box-saved' : ''}`}
                                  title={hasErr && errorText ? errorText : undefined}
                                >
                                  {isMultiline ? (
                                    <textarea
                                      ref={(el) => {
                                        fieldRefs.current[`${key}::${slug}`] = el;
                                      }}
                                      className="ts-trans-text ts-pll-native-input"
                                      rows={2}
                                      value={entry.value ?? ''}
                                      dir={langObj && langObj.rtl ? 'rtl' : 'ltr'}
                                      placeholder={__('Enter translation...', 'translatesense')}
                                      onChange={(e) =>
                                        onUpdateTranslation &&
                                        onUpdateTranslation(key, slug, e.target.value)
                                      }
                                    />
                                  ) : (
                                    <input
                                      ref={(el) => {
                                        fieldRefs.current[`${key}::${slug}`] = el;
                                      }}
                                      type="text"
                                      className="ts-trans-text ts-pll-native-input"
                                      value={entry.value ?? ''}
                                      dir={langObj && langObj.rtl ? 'rtl' : 'ltr'}
                                      placeholder={__('Enter translation...', 'translatesense')}
                                      onChange={(e) =>
                                        onUpdateTranslation &&
                                        onUpdateTranslation(key, slug, e.target.value)
                                      }
                                    />
                                  )}
                                  {canReset && (
                                    <button
                                      type="button"
                                      className="ts-trans-reset-btn"
                                      onClick={() =>
                                        onResetTranslation && onResetTranslation(key, slug)
                                      }
                                      title={__('Reset translation', 'translatesense')}
                                    >
                                      <ResetIcon />
                                    </button>
                                  )}
                                </div>
                                <button
                                  type="button"
                                  className="ts-row-edit-btn"
                                  onClick={() => focusField(key, slug)}
                                  title={__('Edit translation', 'translatesense')}
                                >
                                  <EditIcon />
                                </button>
                              </div>

                              {hasErr && errorText && (
                                <div className="ts-pll-field-error">{errorText}</div>
                              )}
                            </div>
                          </div>
                        );
                      })}
                    </div>
                  )}
                </div>
              );
            })
          )}
        </div>
      </div>

      {(isExtracting || progressIsOpen) && (
        <div className="ts-review-progress-overlay">
          <TranslationProgress
            isOpen={true}
            isExtracting={isExtracting}
            percent={progressPercent}
            status={progressStatus}
            subText={progressSubText}
            targetLang={progressTargetLang}
            languages={localizedLanguages}
            providerTitle={progressProviderTitle}
          />
        </div>
      )}
    </Modal>
  );
}
