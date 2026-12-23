/**
 * PllStringsApp Component
 * Root UI for translating existing Polylang strings using the shared TranslationSelectionModal.
 */

import { useState, useEffect, useCallback, useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { TranslationSelectionModal } from '../components/TranslationSelectionModal';
import { ErrorModal } from '../components/ErrorModal';
import { getEvaluatedProviders } from '../services/providers/providerService';
import { StringScopeModal } from './components/StringScopeModal';
import { StringTranslationProgress } from './components/StringTranslationProgress';
import { StringTranslationResult } from './components/StringTranslationResult';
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
  {
    value: 'current_page',
    label: __('Strings Visible on Current Page', 'translatesense'),
    description: __('Translate all strings displayed on the current Polylang page.', 'translatesense'),
  },
  {
    value: 'missing_current_page',
    label: __('Missing Translations on Current Page', 'translatesense'),
    description: __('Translate only current-page strings missing translations in selected languages.', 'translatesense'),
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

  const [selectedLanguages, setSelectedLanguages] = useState([]);
  const [selectedProvider, setSelectedProvider] = useState('openai');
  const [providers, setProviders] = useState([]);
  const [scope, setScope] = useState('missing_all');
  const [providerError, setProviderError] = useState(null);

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
    setErrorMessage('');
    setPhase('scope');
  }, [setErrorMessage, setPhase]);

  // Inject "Translate Strings" button into Polylang's #string-translation tablenav.
  useEffect(() => {
    const form = document.getElementById('string-translation');
    if (!form) return undefined;

    const btnId = 'ts-pll-strings-translate-btn';
    if (document.getElementById(btnId)) return undefined;

    const wrapper = document.createElement('div');
    wrapper.className = 'alignleft actions ts-pll-strings-action';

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
    const anchor = topNav && topNav.querySelector('.alignleft.actions:last-of-type');
    if (anchor) {
      anchor.insertAdjacentElement('afterend', wrapper);
    } else if (topNav) {
      topNav.insertBefore(wrapper, topNav.firstChild);
    } else {
      form.insertBefore(wrapper, form.firstChild);
    }

    return () => {
      btn.removeEventListener('click', openSelectionModal);
      if (wrapper.parentNode) {
        wrapper.parentNode.removeChild(wrapper);
      }
    };
  }, [openSelectionModal]);

  const isCurrentPageScope =
    scope === 'current_page' || scope === 'missing_current_page';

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
      if (providerError) {
        setProviderError(null);
        return;
      }
      if (state.phase === 'scope' || state.phase === 'select' || state.phase === 'summary') {
        state.closeModal();
      }
    },
    [providerError, state]
  );

  if (state.phase === 'idle') {
    return null;
  }

  return (
    <div
      className="ts-modal-overlay"
      onClick={handleOverlayClick}
      role="presentation"
    >
      <div className="ts-modal-content-slot is-visible">
        {providerError ? (
          <ErrorModal
            isOpen={true}
            title={providerError.title}
            reasonHTML={providerError.reasonHTML}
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
              setErrorMessage('');
              setPhase('select');
            }}
            onClose={state.closeModal}
          />
        ) : state.phase === 'select' ? (
          <TranslationSelectionModal
            isOpen={true}
            onClose={state.closeModal}
            title={__('Translate Polylang Strings', 'translatesense')}
            subtitle={__('Choose target languages and an AI provider to translate Polylang strings.', 'translatesense')}
            startLabel={__('Start Translation', 'translatesense')}
            itemCount={isCurrentPageScope ? __('Page', 'translatesense') : __('All', 'translatesense')}
            itemLabel={isCurrentPageScope ? __('Page Strings', 'translatesense') : __('Registered Strings', 'translatesense')}
            jobsLabel={__('Translations', 'translatesense')}
            totalJobs={__('Auto', 'translatesense')}
            allLanguages={allLanguages}
            selectedLanguages={selectedLanguages}
            onLanguagesChange={setSelectedLanguages}
            providers={providers}
            selectedProvider={selectedProvider}
            onSelectProvider={setSelectedProvider}
            onStartTranslation={handleStart}
            onViewError={(p) =>
              setProviderError({
                title: sprintf(
                  /* translators: %s: Provider title. */
                  __('%s Notice', 'translatesense'),
                  p.title
                ),
                reasonHTML: p.isSupported?.reasonHTML || p.isSupported?.reason || '',
                icon: p.logo,
              })
            }
            defaultLanguage={defaultLanguage}
            allowDefaultLanguage={true}
            notices={
              state.errorMessage ? (
                <div className="ts-pll-feedback is-error" role="alert">
                  {state.errorMessage}
                </div>
              ) : null
            }
          />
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
