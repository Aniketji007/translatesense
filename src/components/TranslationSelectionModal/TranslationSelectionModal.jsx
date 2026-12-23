/**
 * TranslationSelectionModal Component
 * Shared reusable modal combining Target Language Selection and AI Provider Selection.
 * Used by both Bulk Post/Page/Term/Media Translation and Polylang Existing String Translation.
 */

import { useState, useMemo } from '@wordpress/element';
import { Modal, ModalHeader } from '../Modal';
import { getLanguageFlag } from '../../utils/language';
import { __, sprintf } from '@wordpress/i18n';

function GlobeIcon({ size = 18, color = 'currentColor' }) {
  return (
    <svg width={size} height={size} fill="none" stroke={color} strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <circle r="8" cy="10" cx="9" />
      <path d="M9 2a15.3 15.3 0 0 1 3 8 15 15 0 0 1-3 8 15 15 0 0 1-3-8 15 15 0 0 1 3-8z" />
      <path d="M2 10h14" />
    </svg>
  );
}

function SparklesIcon({ size = 18, color = 'currentColor' }) {
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 24 24"
      fill="none"
      stroke={color}
      strokeWidth="2"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      <path d="M9.937 15.5A2 2 0 0 0 8.5 14.063l-6.135-1.582a.5.5 0 0 1 0-.962L8.5 9.936A2 2 0 0 0 9.937 8.5l1.582-6.135a.5.5 0 0 1 .963 0L14.063 8.5A2 2 0 0 0 15.5 9.937l6.135 1.581a.5.5 0 0 1 0 .964L15.5 14.063a2 2 0 0 0-1.437 1.437l-1.582 6.135a.5.5 0 0 1-.963 0z" />
      <path d="M20 3v4" />
      <path d="M22 5h-4" />
    </svg>
  );
}

function LayersIcon({ size = 18, color = '#3858e9' }) {
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 24 24"
      fill="none"
      stroke={color}
      strokeWidth="2"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      <polygon points="12 2 2 7 12 12 22 7 12 2" />
      <polyline points="2 17 12 22 22 17" />
      <polyline points="2 12 12 17 22 12" />
    </svg>
  );
}

function TranslateIcon({ size = 18, color = 'currentColor' }) {
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 24 24"
      fill="none"
      stroke={color}
      strokeWidth="2"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      <path d="m5 8 6 6" />
      <path d="m4 14 6-6 2-3" />
      <path d="M2 5h12" />
      <path d="M7 2h1" />
      <path d="m22 22-5-10-5 10" />
      <path d="M14 18h6" />
    </svg>
  );
}

function SearchIcon({ size = 15, color = '#94a3b8' }) {
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 24 24"
      fill="none"
      stroke={color}
      strokeWidth="2.2"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      <circle cx="11" cy="11" r="8" />
      <line x1="21" y1="21" x2="16.65" y2="16.65" />
    </svg>
  );
}

function CheckIcon({ size = 10, color = '#ffffff' }) {
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 12 10"
      fill="none"
      stroke={color}
      strokeWidth="2.5"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      <polyline points="1.5 5 4.5 8 10.5 1.5" />
    </svg>
  );
}

function ArrowRightIcon({ size = 14, color = 'currentColor' }) {
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 24 24"
      fill="none"
      stroke={color}
      strokeWidth="2.5"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      <line x1="5" y1="12" x2="19" y2="12" />
      <polyline points="12 5 19 12 12 19" />
    </svg>
  );
}

export function TranslationSelectionModal({
  isOpen = true,
  onClose,
  title = __('Bulk Translation', 'translatesense'),
  subtitle = '',
  startLabel = __('Start Bulk Translation', 'translatesense'),
  itemCount = 0,
  itemLabel = __('Posts', 'translatesense'),
  jobsLabel = __('Translation Jobs', 'translatesense'),
  totalJobs: totalJobsProp,
  allLanguages = [],
  selectedLanguages = [],
  onLanguagesChange,
  providers = [],
  selectedProvider = '',
  onSelectProvider,
  onStartTranslation,
  onViewError,
  isTranslating = false,
  defaultLanguage: defaultLanguageProp,
  allowDefaultLanguage = false,
  notices = null,
  className = '',
}) {
  const [searchQuery, setSearchQuery] = useState('');

  const localizedData =
    (typeof window !== 'undefined' &&
      (window.TranslateSenseBulkData ||
        window.TranslateSenseEditorData ||
        window.TranslateSenseData)) ||
    {};
  const defaultLanguage =
    defaultLanguageProp !== undefined
      ? defaultLanguageProp
      : localizedData.defaultLanguage || '';

  const isSourceLang = (lang) => {
    if (!lang) return false;
    if (lang.is_default) return true;
    if (defaultLanguage && lang.slug && lang.slug.toLowerCase() === defaultLanguage.toLowerCase()) {
      return true;
    }
    return false;
  };

  const filteredLanguages = useMemo(() => {
    if (!searchQuery.trim()) return allLanguages;
    const q = searchQuery.toLowerCase().trim();
    return allLanguages.filter((l) => {
      const name = (l.name || '').toLowerCase();
      const code = (l.code || '').toLowerCase();
      const slug = (l.slug || '').toLowerCase();
      return name.includes(q) || code.includes(q) || slug.includes(q);
    });
  }, [allLanguages, searchQuery]);

  const selectableTargetLanguages = useMemo(() => {
    return allowDefaultLanguage ? allLanguages : allLanguages.filter((l) => !isSourceLang(l));
  }, [allLanguages, defaultLanguage, allowDefaultLanguage]);

  const handleToggleLanguage = (slug) => {
    if (selectedLanguages.includes(slug)) {
      onLanguagesChange(selectedLanguages.filter((s) => s !== slug));
    } else {
      onLanguagesChange([...selectedLanguages, slug]);
    }
  };

  const handleSelectAll = () => {
    onLanguagesChange(selectableTargetLanguages.map((l) => l.slug));
  };

  const handleClearAll = () => {
    onLanguagesChange([]);
  };

  const handleProviderClick = (p, e) => {
    const hasError =
      p.badgeType === 'error' ||
      (p.isSupported && p.isSupported.available === false);

    if (hasError && (p.id === 'chrome_ai' || p.id === 'google_translate')) {
      e.stopPropagation();
      if (onViewError) onViewError(p);
      return;
    }

    if (!p.isAvailable) return;

    if (onSelectProvider) {
      onSelectProvider(p.id);
    }
  };

  const renderProviderBadge = (p) => {
    const hasError =
      p.badgeType === 'error' ||
      (p.isSupported && p.isSupported.available === false);

    if (hasError) {
      return (
        <button
          type="button"
          className="ts-provider-badge error-badge ts-provider-error-btn"
          title={__('View Error Details', 'translatesense')}
          onClick={(e) => {
            e.stopPropagation();
            if (onViewError) onViewError(p);
          }}
        >
          {__('⚠️ View Error', 'translatesense')}
        </button>
      );
    }

    if (p.actionUrl) {
      return (
        <a
          href={p.actionUrl}
          target="_blank"
          rel="noopener noreferrer"
          className="ts-provider-badge error-badge api-required"
          onClick={(e) => e.stopPropagation()}
          title={p.badgeText || __('Configuration required', 'translatesense')}
        >
          {p.badgeText || __('API key required', 'translatesense')}
        </a>
      );
    }

    if (p.id === 'chrome_ai') {
      return (
        <div className="ts-badge-with-info">
          <span className="ts-provider-badge on-device-badge">{__('On Device', 'translatesense')}</span>
        </div>
      );
    }

    if (p.id === 'google_translate') {
      return <span className="ts-provider-badge available-badge">{__('Free Widget', 'translatesense')}</span>;
    }

    return <span className="ts-provider-badge available-badge">{__('Available', 'translatesense')}</span>;
  };

  const targetLangsCount = selectedLanguages.length;
  const isNumericCount = typeof itemCount === 'number';
  const totalJobs =
    totalJobsProp !== undefined
      ? totalJobsProp
      : isNumericCount
        ? itemCount * targetLangsCount
        : '—';

  const selectedProviderObj = providers.find((p) => p.id === selectedProvider);
  const isProviderAvailable = Boolean(selectedProviderObj?.isAvailable);
  const isStartDisabled =
    (isNumericCount && itemCount === 0) ||
    targetLangsCount === 0 ||
    !selectedProvider ||
    !isProviderAvailable ||
    isTranslating;

  const getDisableBtnTitle = () => {
    if (isNumericCount && itemCount === 0) {
      return __('No items available to translate', 'translatesense');
    }
    if (targetLangsCount === 0) {
      return __('Select at least one target language', 'translatesense');
    }
    if (!selectedProvider) {
      return __('Please select a translation provider', 'translatesense');
    }
    if (!isProviderAvailable) {
      return __('Selected provider is not available', 'translatesense');
    }
    if (isTranslating) {
      return __('Translation is already in progress', 'translatesense');
    }
    return '';
  };

  return (
    <Modal
      isOpen={isOpen}
      onClose={onClose}
      className={`ts-bulk-wizard-modal ts-bulk-unified-modal ${className}`.trim()}
      maxWidth="920px"
      dataStep={1}
      header={
        <ModalHeader
          title={title}
          subtitle={subtitle}
          onClose={onClose}
          closeClass="ts-bulk-close"
        />
      }
      footer={
        <div className="ts-bulk-footer">
          <button
            type="button"
            className="ts-btn ts-btn-secondary button-secondary"
            onClick={onClose}
          >
            {__('Cancel', 'translatesense')}
          </button>
          <button
            type="button"
            className="ts-btn ts-btn-primary button-primary"
            disabled={isStartDisabled}
            onClick={onStartTranslation}
            title={getDisableBtnTitle()}
          >
            <span className="ts-start-icon">
              <TranslateIcon size={16} />
            </span>
            <span>{startLabel}</span>
            <span className="ts-start-arrow">&rarr;</span>
          </button>
        </div>
      }
    >
      <div className="ts-bulk-unified-body">
        {notices}

        {/* Two-Column Selection Layout */}
        <div className="ts-bulk-columns">
          {/* Left Column: Target Languages */}
          <div className="ts-bulk-panel ts-bulk-languages-panel">
            <div className="ts-bulk-step-badge ts-bulk-step-1" aria-label={__('Step 1', 'translatesense')}>
              <span className="ts-step-number">1</span>
              <span className="ts-step-text">{__('Step', 'translatesense')}</span>
            </div>

            <div className="ts-bulk-panel-header">
              <div className="ts-panel-title-group">
                <div className="ts-panel-icon-circle">
                  <GlobeIcon size={19} color="#3858e9" />
                </div>
                <div>
                  <h3 className="ts-panel-title">{__('Target Languages', 'translatesense')}</h3>
                  <p className="ts-panel-subtitle">{__('Choose the languages to translate into.', 'translatesense')}</p>
                </div>
              </div>
              <div className="ts-bulk-count-pill">
                {sprintf(
                  /* translators: 1: Number of selected languages, 2: Total number of languages. */
                  __('%1$s of %2$s selected', 'translatesense'),
                  selectedLanguages.length,
                  allLanguages.length
                )}
              </div>
            </div>

            {/* Search and Action Buttons Row */}
            <div className="ts-bulk-filter-row">
              {allLanguages.length > 6 && (
                <div className="ts-bulk-search-box">
                  <span className="ts-bulk-search-icon">
                    <SearchIcon size={14} color="#94a3b8" />
                  </span>
                  <input
                    type="text"
                    className="ts-bulk-search-input"
                    placeholder={__('Search language...', 'translatesense')}
                    value={searchQuery}
                    onChange={(e) => setSearchQuery(e.target.value)}
                  />
                </div>
              )}
              <div className="ts-bulk-btn-group">
                <button
                  type="button"
                  className="ts-bulk-action-btn"
                  onClick={handleSelectAll}
                >
                  {__('Select All', 'translatesense')}
                </button>
                <button
                  type="button"
                  className="ts-bulk-action-btn"
                  onClick={handleClearAll}
                >
                  {__('Clear All', 'translatesense')}
                </button>
              </div>
            </div>

            {/* 2-Column Languages Grid */}
            <div className="ts-bulk-lang-grid">
              {filteredLanguages.length === 0 ? (
                <div className="ts-bulk-empty-langs">{__('No languages found.', 'translatesense')}</div>
              ) : (
                filteredLanguages.map((lang) => {
                  const isSource = isSourceLang(lang);
                  const isSelected = selectedLanguages.includes(lang.slug);
                  const flagInfo = getLanguageFlag(lang, allLanguages);
                  const displayCode = (lang.code || lang.slug || '').toUpperCase();

                  return (
                    <div
                      key={lang.slug}
                      className={`ts-bulk-lang-card ${isSelected ? 'selected' : ''}`}
                      onClick={() => handleToggleLanguage(lang.slug)}
                      dir={lang.rtl ? 'rtl' : 'ltr'}
                      title={
                        isSource
                          ? sprintf( /* translators: %s: Name. */ __('%s is the default language', 'translatesense'), lang.name)
                          : lang.name
                      }
                    >
                      <div
                        className={`ts-bulk-checkbox ${isSelected ? 'checked' : ''}`}
                      >
                        {isSelected && <CheckIcon size={9} color="#ffffff" />}
                      </div>

                      {flagInfo.hasFlag && (
                        <img
                          src={flagInfo.flagUrl}
                          alt=""
                          className="ts-bulk-lang-flag"
                        />
                      )}

                      <span className="ts-bulk-lang-name">{lang.name}</span>

                      <span className="ts-bulk-lang-code">{displayCode}</span>

                      {isSource && (
                        <span className="ts-bulk-source-badge">{__('Default', 'translatesense')}</span>
                      )}
                    </div>
                  );
                })
              )}
            </div>

            {/* Arrow connecting Language Selection to Provider Selection */}
            <div className="ts-bulk-step-arrow" aria-hidden="true">
              <div className="ts-bulk-step-arrow-circle">
                <ArrowRightIcon size={14} color="#3858e9" />
              </div>
            </div>
          </div>

          {/* Right Column: AI Provider */}
          <div className="ts-bulk-panel ts-bulk-provider-panel">
            <div className="ts-bulk-step-badge ts-bulk-step-2" aria-label={__('Step 2', 'translatesense')}>
              <span className="ts-step-number">2</span>
              <span className="ts-step-text">{__('Step', 'translatesense')}</span>
            </div>

            <div className="ts-bulk-panel-header">
              <div className="ts-panel-title-group">
                <div className="ts-panel-icon-circle ts-provider-icon-circle">
                  <SparklesIcon size={18} color="#3858e9" />
                </div>
                <div>
                  <h3 className="ts-panel-title">{__('AI Provider', 'translatesense')}</h3>
                  <p className="ts-panel-subtitle">{__('Choose a translation provider for this job.', 'translatesense')}</p>
                </div>
              </div>
            </div>

            {/* Provider Cards List */}
            <div className="ts-bulk-provider-list">
              {providers.map((p) => {
                const isSelected = selectedProvider === p.id;
                const isDisabled = !p.isAvailable;

                return (
                  <div
                    key={p.id}
                    className={`ts-bulk-provider-card ${isSelected ? 'selected' : ''} ${isDisabled ? 'disabled' : ''}`}
                    onClick={(e) => handleProviderClick(p, e)}
                  >
                    <div
                      className={`ts-bulk-radio ${isSelected ? 'selected' : ''} ${isDisabled ? 'disabled' : ''}`}
                    >
                      {isSelected && <span className="ts-bulk-radio-dot" />}
                    </div>

                    {p.logo && (
                      <img
                        src={p.logo}
                        alt={p.title}
                        className="ts-bulk-provider-logo"
                      />
                    )}

                    <span className="ts-bulk-provider-title">{p.title}</span>

                    <div className="ts-bulk-provider-badge-wrap">
                      {renderProviderBadge(p)}
                    </div>
                  </div>
                );
              })}
            </div>
          </div>
        </div>

        {/* Translation Summary Section */}
        <div className="ts-bulk-summary-bar">
          <div className="ts-summary-item">
            <span className="ts-summary-icon">
              <LayersIcon size={18} color="#3858e9" />
            </span>
            <div className="ts-summary-text">
              <span className="ts-summary-num">{itemCount}</span>
              <span className="ts-summary-lbl">{itemLabel}</span>
            </div>
          </div>

          <div className="ts-summary-divider" />

          <div className="ts-summary-item">
            <span className="ts-summary-icon">
              <GlobeIcon size={19} color="#3858e9" />
            </span>
            <div className="ts-summary-text">
              <span className="ts-summary-num">{targetLangsCount}</span>
              <span className="ts-summary-lbl">{__('Target Languages', 'translatesense')}</span>
            </div>
          </div>

          <div className="ts-summary-divider" />

          <div className="ts-summary-item">
            <span className="ts-summary-icon">
              <TranslateIcon size={18} color="#3858e9" />
            </span>
            <div className="ts-summary-text">
              <span className="ts-summary-num">{totalJobs}</span>
              <span className="ts-summary-lbl">{jobsLabel}</span>
            </div>
          </div>
        </div>
      </div>
    </Modal>
  );
}
