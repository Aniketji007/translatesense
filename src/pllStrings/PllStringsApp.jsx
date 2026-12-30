/**
 * PllStringsApp Component
 * Root UI for translating existing Polylang strings using the shared UnifiedBulkSelection.
 */

import { useState, useEffect, useCallback, useMemo, createInterpolateElement } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { UnifiedBulkSelection } from '../components/UnifiedBulkSelection';
import { LanguageSelection } from '../components/LanguageSelector';
import { ProviderSelection } from '../components/ProviderCard';
import { ErrorModal } from '../components/ErrorModal';
import { useIsCompact } from '../utils/useIsCompact';
import { getLanguageFlag } from '../utils/language';
import { getEvaluatedProviders } from '../services/providers/providerService';
import { StringScopeModal } from './components/StringScopeModal';
import { StringTranslationProgress } from './components/StringTranslationProgress';
import { StringTranslationResult } from './components/StringTranslationResult';
import { StringDiscoveryModal } from './components/StringDiscovery';
import { useStringTranslation } from './hooks/useStringTranslation';

const SCOPE_OPTIONS = [
  {
    value: 'missing_all',
    label: __('Missing Translations Only', 'translatesense'),
    description: __('Translate only strings missing translations in the selected target languages.', 'translatesense'),
  },
  {
    value: 'all',
    label: __('All Strings', 'translatesense'),
    description: __('Translate all registered Polylang strings.', 'translatesense'),
  },
];

export function PllStringsApp() {
  const localizedData =
    (typeof window !== 'undefined' && window.TranslateSenseBulkData) || {};
  const defaultLanguage = localizedData.defaultLanguage || '';
  const allowedSlugs = Array.isArray(localizedData.allowedLanguages)
    ? localizedData.allowedLanguages
    : null;

  const allLanguages = useMemo(() => {
    const raw = Object.values(localizedData.languages || {});
    if (!allowedSlugs) return raw;
    return raw.filter((l) => allowedSlugs.includes(l.slug));
  }, [localizedData.languages, allowedSlugs]);

  const canDiscoverStrings = Boolean(localizedData.canDiscoverStrings);
  const [selectedLanguages, setSelectedLanguages] = useState([]);
  const [selectedProvider, setSelectedProvider] = useState('openai');
  const [providers, setProviders] = useState([]);
  const [scope, setScope] = useState('missing_all');
  const [compactStep, setCompactStep] = useState(1);
  const [providerError, setProviderError] = useState(null);
  const [isDiscoverOpen, setIsDiscoverOpen] = useState(false);
  const isCompact = useIsCompact(864);

  const state = useStringTranslation({ allLanguages, defaultLanguage });
  const { setErrorMessage, setPhase, startTranslation } = state;

  // Load providers when the selection modal opens.
  useEffect(() => {
    if (state.phase !== 'select') return undefined;
    let mounted = true;
    const sourceLang = defaultLanguage || 'en';
    const targetLang = selectedLanguages[0] || allLanguages[0]?.slug || 'es';

    getEvaluatedProviders(sourceLang, targetLang).then((list) => {
      if (!mounted) return;
      setProviders(list);
      const currentValid = list.find((p) => p.id === selectedProvider && p.isAvailable);
      if (!currentValid) {
        const firstAvail = list.find((p) => p.isAvailable && p.statusMeta?.isConnected);
        if (firstAvail) {
          setSelectedProvider(firstAvail.id);
        }
      }
    });

    return () => {
      mounted = false;
    };
  }, [state.phase, defaultLanguage]);

  const openSelectionModal = useCallback(() => {
    setIsDiscoverOpen(false);
    setCompactStep(1);
    setErrorMessage('');
    setPhase('scope');
  }, [setErrorMessage, setPhase]);

  const openDiscoveryModal = useCallback(() => {
    if (!canDiscoverStrings) return;
    setIsDiscoverOpen(true);
  }, [canDiscoverStrings]);

  // Inject "Translate Strings" (and "Discover Strings" for admins) into Polylang's tablenav.
  useEffect(() => {
    const form = document.getElementById('string-translation');
    if (!form) return undefined;

    const btnId = 'ts-pll-strings-translate-btn';
    if (document.getElementById(btnId)) return undefined;

    const wrapper = document.createElement('div');
    wrapper.className = 'alignleft actions ts-pll-strings-action';

    let discoverBtn = null;
    if (canDiscoverStrings) {
      discoverBtn = document.createElement('button');
      discoverBtn.type = 'button';
      discoverBtn.id = 'ts-pll-strings-discover-btn';
      discoverBtn.className = 'button button-secondary ts-filter-action-btn';

      const discoverIcon = document.createElement('span');
      discoverIcon.className = 'dashicons dashicons-search';

      discoverBtn.appendChild(discoverIcon);
      discoverBtn.appendChild(document.createTextNode(` ${__('Discover Strings', 'translatesense')}`));
      discoverBtn.addEventListener('click', openDiscoveryModal);
      wrapper.appendChild(discoverBtn);
    }

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.id = btnId;
    btn.className = 'button button-primary ts-filter-action-btn';

    const icon = document.createElement('span');
    icon.className = 'dashicons dashicons-translation';

    btn.appendChild(icon);
    btn.appendChild(document.createTextNode(` ${__('Translate Strings', 'translatesense')}`));
    btn.addEventListener('click', openSelectionModal);
    wrapper.appendChild(btn);

    const topNav = form.querySelector('.tablenav.top');
    const anchors = topNav && topNav.querySelectorAll('.alignleft.actions');
    if (anchors && anchors.length > 0) {
      anchors[anchors.length - 1].insertAdjacentElement('afterend', wrapper);
    } else if (topNav) {
      topNav.insertBefore(wrapper, topNav.firstChild);
    } else {
      form.insertBefore(wrapper, form.firstChild);
    }



    return () => {
      btn.removeEventListener('click', openSelectionModal);
      if (discoverBtn) {
        discoverBtn.removeEventListener('click', openDiscoveryModal);
      }
      if (wrapper.parentNode) {
        wrapper.parentNode.removeChild(wrapper);
      }
    };
  }, [openSelectionModal, openDiscoveryModal, canDiscoverStrings]);

  const activeProviderTitle = useMemo(() => {
    const found = providers.find((p) => p.id === selectedProvider);
    return found ? found.title : selectedProvider.toUpperCase();
  }, [providers, selectedProvider]);

  const progressSubText = useMemo(() => {
    if (state.phase === 'retrieving') {
      return __('Fetching registered strings...', 'translatesense');
    }
    const counts = sprintf(
      /* translators: 1: Translated count, 2: Total count, 3: Failed count, 4: Remaining count. */
      __('%1$d / %2$d translated · %3$d failed · %4$d remaining', 'translatesense'),
      state.stats.translated || 0,
      state.stats.total || 0,
      state.stats.failed || 0,
      state.stats.remaining || 0
    );
    return counts;
  }, [state.phase, state.stats, state.currentString]);

  const handleStart = useCallback(() => {
    startTranslation({
      scope,
      targetLanguages: selectedLanguages,
      providerId: selectedProvider,
    });
  }, [startTranslation, scope, selectedLanguages, selectedProvider]);

  const handleOverlayClick = useCallback(
    (e) => {
      if (e.target !== e.currentTarget) {
        return;
      }
      // Only allow overlay click when ErrorModal is open, returning to the previous modal.
      if (providerError) {
        setProviderError(null);
      }
    },
    [providerError]
  );

  if (state.phase === 'idle' && !isDiscoverOpen) {
    return null;
  }

  return (
    <div
      className="ts-modal-overlay"
      onClick={handleOverlayClick}
      role="presentation"
    >
      <div className="ts-modal-content-slot is-visible">
        {isDiscoverOpen ? (
          <StringDiscoveryModal
            isOpen={true}
            onClose={() => setIsDiscoverOpen(false)}
          />
        ) : providerError ? (
          <ErrorModal
            isOpen={true}
            title={providerError.title}
            message={providerError.message || ''}
            reasonHTML={providerError.reasonHTML}
            actionUrl={providerError.actionUrl || ''}
            actionLabel={providerError.actionLabel || ''}
            icon={providerError.icon}
            onClose={() => setProviderError(null)}
          />
        ) : state.phase === 'scope' ? (
          <StringScopeModal
            isOpen={true}
            scope={scope}
            options={SCOPE_OPTIONS}
            onScopeChange={setScope}
            onNext={() => {
              setCompactStep(1);
              setErrorMessage('');
              setPhase('select');
            }}
            onClose={state.closeModal}
          />
        ) : state.phase === 'select' ? (
          (() => {
            const selectionNotice = state.errorMessage ? (
              <div className="ts-pll-feedback is-error" role="alert">
                {state.errorMessage}
              </div>
            ) : null;
            const handleViewProviderError = (p) =>
              setProviderError({
                title: p.isSupported?.title || sprintf(
                  /* translators: %s: Provider title. */
                  __('%s Notice', 'translatesense'),
                  p.title
                ),
                message: p.isSupported?.reasonHTML ? '' : (p.isSupported?.message || ''),
                reasonHTML: p.isSupported?.reasonHTML || p.isSupported?.reason || '',
                actionUrl: p.isSupported?.actionUrl || '',
                actionLabel: p.isSupported?.actionLabel || '',
                icon: p.logo,
              });

            if (isCompact) {
              return compactStep === 1 ? (
                <LanguageSelection
                  isOpen={true}
                  onClose={state.closeModal}
                  title={__('Translate Polylang Strings', 'translatesense')}
                  subtitle={__('Choose target languages to translate Polylang strings.', 'translatesense')}
                  allLanguages={allLanguages}
                  selectedLanguages={selectedLanguages}
                  onLanguagesChange={setSelectedLanguages}
                  onNext={() => setCompactStep(2)}
                  notices={selectionNotice}
                  docsName="translate-registered-plugin-theme-strings"
                  docsCampaign="string_translation"
                  infoBanner={
                    <div className="ts-lang-info-banner">
                      <span className="ts-info-icon" aria-hidden="true">ℹ️</span>
                      <span>
                        {scope === 'missing_all'
                          ? __('Targeting missing Polylang string translations. Choose one or more target languages for translation.', 'translatesense')
                          : __('Targeting all registered Polylang strings. Choose one or more target languages for translation.', 'translatesense')}
                      </span>
                    </div>
                  }
                />
              ) : (
                <ProviderSelection
                  isOpen={true}
                  onClose={state.closeModal}
                  title={__('Translate Polylang Strings', 'translatesense')}
                  subtitle={__('Choose a translation provider', 'translatesense')}
                  providers={providers}
                  selectedProvider={selectedProvider}
                  onSelectProvider={setSelectedProvider}
                  onBack={() => setCompactStep(1)}
                  onStartTranslation={handleStart}
                  onViewError={handleViewProviderError}
                  startLabel={__('Start Translation', 'translatesense')}
                  radioName="ts_pll_provider"
                  notices={selectionNotice}
                  docsName="translate-registered-plugin-theme-strings"
                  docsCampaign="string_translation"
                  summaryContent={
                    <div className="ts-summary-box">
                      <div className="ts-summary-info">
                        <span>
                          {createInterpolateElement(
                            sprintf(
                              /* translators: 1: Scope label, 2: Number of target languages. */
                              __('Targeting <strong>%1$s</strong> across <strong>%2$s</strong>:', 'translatesense'),
                              scope === 'missing_all'
                                ? __('Missing Strings', 'translatesense')
                                : __('All Registered Strings', 'translatesense'),
                              sprintf(
                                /* translators: %s: Number of languages. */
                                _n('%s language', '%s languages', selectedLanguages.length, 'translatesense'),
                                selectedLanguages.length
                              )
                            ),
                            { strong: <strong /> }
                          )}
                        </span>
                        <div className="ts-summary-langs-tags">
                          {selectedLanguages.map((slug) => {
                            const flagInfo = getLanguageFlag(slug, allLanguages);
                            return (
                              <span key={slug} className="ts-summary-lang-pill">
                                {flagInfo.hasFlag && (
                                  <img src={flagInfo.flagUrl} alt="" className="ts-pill-flag" />
                                )}
                                {` (${flagInfo.code})`}
                              </span>
                            );
                          })}
                        </div>
                      </div>
                    </div>
                  }
                />
              );
            }

            return (
              <UnifiedBulkSelection
                isOpen={true}
                onClose={state.closeModal}
                title={__('Translate Polylang Strings', 'translatesense')}
                subtitle={__('Choose target languages and an AI provider to translate Polylang strings.', 'translatesense')}
                startLabel={__('Start Translation', 'translatesense')}
                itemCount={__('All', 'translatesense')}
                itemLabel={__('Registered Strings', 'translatesense')}
                jobsLabel={__('Translations', 'translatesense')}
                totalJobs={__('Auto', 'translatesense')}
                allLanguages={allLanguages}
                selectedLanguages={selectedLanguages}
                onLanguagesChange={setSelectedLanguages}
                providers={providers}
                selectedProvider={selectedProvider}
                onSelectProvider={setSelectedProvider}
                onStartTranslation={handleStart}
                onViewError={handleViewProviderError}
                defaultLanguage={defaultLanguage}
                allowDefaultLanguage={true}
                notices={selectionNotice}
                docsName="translate-registered-plugin-theme-strings"
                docsCampaign="string_translation"
              />
            );
          })()
        ) : state.phase === 'error' ? (
          <StringTranslationProgress
            isOpen={true}
            stats={state.stats}
            statusText={state.statusText}
            errorMessage={state.errorMessage}
            retryAttempt={state.retryAttempt}
            onRetryFailed={state.retryFailed}
            onContinueWithSuccess={state.continueWithSuccess}
          />
        ) : state.phase === 'retrieving' || state.phase === 'translating' || state.phase === 'summary' ? (
          <StringTranslationResult
            isOpen={true}
            stringData={state.stringData}
            results={state.results}
            stats={state.stats}
            targetLanguages={state.targetLanguages}
            allLanguages={allLanguages}
            defaultLanguage={defaultLanguage}
            elapsedMs={state.elapsedMs}
            isExtracting={state.phase === 'retrieving'}
            progressIsOpen={state.phase === 'translating'}
            progressPercent={state.stats.percent || 0}
            progressStatus={state.statusText}
            progressSubText={progressSubText}
            progressTargetLang={state.currentLangSlug || state.targetLanguages[0] || ''}
            progressProviderTitle={activeProviderTitle}
            isSaving={state.isSaving}
            feedback={state.feedback}
            onUpdateTranslation={state.updateTranslation}
            onResetTranslation={state.resetTranslation}
            onRetryFailed={state.retryFailed}
            onSave={state.saveTranslations}
            onClose={state.phase === 'summary' ? state.closeModal : state.cancelTranslation}
          />
        ) : null}
      </div>
    </div>
  );
}
