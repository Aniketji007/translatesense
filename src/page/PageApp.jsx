/**
 * PageApp Component
 * Root component for Universal Page Editor Application (Gutenberg, Elementor, Classic)
 * Coordinates modals inside a single root ts-modal-overlay when any modal is open.
 */

import { useState, useEffect, useCallback } from '@wordpress/element';
import { usePageTranslation } from './hooks/usePageTranslation';
import { usePageEditor } from './hooks/usePageEditor';
import { SourcePrompt } from './components/SourcePrompt';
import { ProviderModal } from './components/ProviderModal';
import { ReviewModal } from './components/ReviewModal';
import { ErrorModal } from '../components/ErrorModal';
import { AlertPopup } from '../components/AlertPopup';
import { dismissInitialPrompt } from '../services/api/promptService';
import { __, sprintf } from '@wordpress/i18n';

export function PageApp() {
  const config =
    (typeof window !== 'undefined' && window.TranslateSenseEditorData) || {};
  const isRetranslate = Boolean(config.isRetranslate);
  const proUrl = config.proUrl || '';
  const [translateFullPage, setTranslateFullPage] = useState(false);
  const [selectedScopes, setSelectedScopes] = useState({
    title: false,
    custom_fields: false,
    content: false,
  });

  const translation = usePageTranslation(config);

  const {
    loadProviders,
    checkRetranslateStatus,
    retranslateStatus,
    setIsProviderModalOpen,
    isProviderModalOpen,
    isReviewModalOpen,
    isSourcePromptOpen,
    setIsSourcePromptOpen,
  } = translation;
  const isProgressOpen = Boolean(translation.progress?.isOpen);

  // Sync preview scope selection with detected counts only when a valid manifest exists.
  useEffect(() => {
    if (!isRetranslate || !retranslateStatus?.loaded || !retranslateStatus?.hasManifest) return;
    const counts = retranslateStatus.counts || { title: 0, custom_fields: 0, content: 0 };
    setSelectedScopes({
      title: counts.title > 0,
      custom_fields: counts.custom_fields > 0,
      content: counts.content > 0,
    });
  }, [isRetranslate, retranslateStatus]);

  const handleToggleScope = useCallback((scopeKey) => {
    setSelectedScopes((prev) => ({
      ...prev,
      [scopeKey]: !prev[scopeKey],
    }));
  }, []);

  const handleOpenProvider = useCallback(() => {
    if (config.postId) {
      dismissInitialPrompt(config.postId);
    }
    setTranslateFullPage(false);
    loadProviders();
    if (isRetranslate) {
      checkRetranslateStatus();
    }
    setIsProviderModalOpen(true);
  }, [loadProviders, checkRetranslateStatus, isRetranslate, setIsProviderModalOpen, config.postId]);

  const handleShowInitialPrompt = useCallback(() => {
    if (
      isProviderModalOpen ||
      isReviewModalOpen ||
      isProgressOpen
    ) {
      return;
    }
    if (null === isSourcePromptOpen) {
      setIsSourcePromptOpen(true);
    }
  }, [
    isProviderModalOpen,
    isReviewModalOpen,
    isProgressOpen,
    isSourcePromptOpen,
    setIsSourcePromptOpen,
  ]);

  const { markButtonsApplied } = usePageEditor({
    onOpenProviderModal: handleOpenProvider,
    onShowInitialPrompt: handleShowInitialPrompt,
    translation
  });

  const handleStartTranslation = async () => {
    if (isRetranslate) {
      return;
    }
    translation.setIsProviderModalOpen(false);
    await translation.extractAndTranslate(translation.selectedProvider);
  };

  const handleApplyToPage = async () => {
    const res = await translation.applyTranslationsToPage();
    markButtonsApplied();
    return res;
  };

  const handleUpdateTranslation = (index, newVal) => {
    translation.setStrings((prev) => {
      const updated = [...prev];
      if (updated[index]) {
        const hasVal = Boolean(newVal !== null && newVal !== undefined && String(newVal).trim() !== '');
        updated[index] = {
          ...updated[index],
          translated: newVal,
          status: hasVal ? 'Custom' : 'Pending',
        };
      }
      return updated;
    });
  };

  const handleResetTranslation = (index) => {
    translation.setStrings((prev) => {
      const updated = [...prev];
      if (updated[index]) {
        const provVal = updated[index].providerTranslated || '';
        const hasVal = Boolean(provVal && String(provVal).trim() !== '');
        updated[index] = {
          ...updated[index],
          translated: provVal,
          status: hasVal ? 'Completed' : 'Pending',
        };
      }
      return updated;
    });
  };

  const selectedProviderObj = translation.providers.find(
    (p) => p.id === translation.selectedProvider
  );
  const providerTitle = selectedProviderObj?.title || __('AI Provider', 'translatesense');
  const allLanguages = Object.values(config.languages || {});

  const isAnyModalOpen = Boolean(
    (translation.errorModal && translation.errorModal.isOpen) ||
    (translation.progress && translation.progress.isOpen) ||
    translation.isReviewModalOpen ||
    translation.isProviderModalOpen ||
    translation.isSourcePromptOpen
  );

  const [showCloseConfirm, setShowCloseConfirm] = useState(false);

  useEffect(() => {
    if (!isAnyModalOpen) {
      setShowCloseConfirm(false);
    }
  }, [isAnyModalOpen]);

  const handleCloseSourcePrompt = useCallback(() => {
    if (config.postId) {
      dismissInitialPrompt(config.postId);
    }
    translation.setIsSourcePromptOpen(false);
  }, [config.postId, translation.setIsSourcePromptOpen]);

  const handleOverlayClick = (e) => {
    if (e.target !== e.currentTarget) return;
    if (showCloseConfirm) return;

    if (translation.errorModal?.isOpen) {
      translation.setErrorModal({
        isOpen: false,
        title: '',
        message: '',
        errorObj: null,
        reasonHTML: '',
      });
      return;
    }
    if (translation.progress?.isOpen) {
      return; // Do not close while translation is actively processing
    }
    if (
      translation.isReviewModalOpen ||
      translation.isProviderModalOpen ||
      translation.isSourcePromptOpen
    ) {
      setShowCloseConfirm(true);
    }
  };

  const handleConfirmClose = () => {
    setShowCloseConfirm(false);

    if (translation.isReviewModalOpen) {
      translation.setIsReviewModalOpen(false);
      return;
    }
    if (translation.isProviderModalOpen) {
      translation.setIsProviderModalOpen(false);
      return;
    }
    if (translation.isSourcePromptOpen) {
      handleCloseSourcePrompt();
    }
  };

  const getCloseConfirmCopy = () => {
    if (translation.isReviewModalOpen) {
      return {
        cancelText: __('Continue Reviewing', 'translatesense'),
        description: __(
          'If you close now, your translated and edited strings will not be applied to the page, and any unapplied edits will be lost.',
          'translatesense'
        ),
      };
    }
    if (translation.isProviderModalOpen) {
      return {
        cancelText: __('Continue Choosing Provider', 'translatesense'),
        description: __(
          'If you close now, your AI provider selection will be canceled and page translation will not start.',
          'translatesense'
        ),
      };
    }
    return {
      cancelText: __('Continue Translation Setup', 'translatesense'),
      description: __(
        'If you close now, this automatic translation guide will be dismissed for this page. You can still start translation later from the Auto Translate button.',
        'translatesense'
      ),
    };
  };

  const closeConfirmCopy = getCloseConfirmCopy();

  return (
    <div className="translatesense-page-app">
      {isAnyModalOpen && (
        <div
          className="ts-modal-overlay"
          onClick={handleOverlayClick}
          role="presentation"
        >
          <div
            className={`ts-modal-content-slot ${showCloseConfirm ? 'is-hidden' : 'is-visible'}`}
            aria-hidden={showCloseConfirm}
          >
            {/* 1. Error Modal (highest priority) */}
            {translation.errorModal?.isOpen ? (
              <ErrorModal
                isOpen={true}
                title={translation.errorModal.title}
                message={translation.errorModal.message}
                reasonHTML={translation.errorModal.reasonHTML}
                actionUrl={translation.errorModal.actionUrl || ''}
                actionLabel={translation.errorModal.actionLabel || ''}
                icon={translation.errorModal.icon}
                onClose={() =>
                  translation.setErrorModal({
                    isOpen: false,
                    title: '',
                    message: '',
                    errorObj: null,
                    reasonHTML: '',
                    actionUrl: '',
                    actionLabel: '',
                  })
                }
              />
            ) : translation.isReviewModalOpen ? (
              /* 3. String Review Modal */
              <>
                <ReviewModal
                  isOpen={true}
                  onClose={() => translation.setIsReviewModalOpen(false)}
                  strings={translation.strings}
                  translationStats={translation.translationStats}
                  onUpdateTranslation={handleUpdateTranslation}
                  onResetTranslation={handleResetTranslation}
                  isExtracting={translation.progress.isExtracting}
                  progressIsOpen={translation.progress?.isOpen}
                  progressPercent={translation.progress.percent}
                  progressStatus={translation.progress.status}
                  progressSubText={translation.progress.subText}
                  progressTargetLang={translation.targetLang}
                  progressLanguages={allLanguages}
                  progressProviderTitle={providerTitle}
                  isCustomFieldsSyncEnabled={translation.isCustomFieldsSyncEnabled}
                  skippedCustomFieldsCount={translation.skippedCustomFieldsCount}
                  showReTranslateAll={translation.showReTranslateAll}
                  isRetrying={translation.isRetrying}
                  isTranslationComplete={translation.isTranslationComplete}
                  hideReviewNotice={translation.hideReviewNotice}
                  onDismissReviewNotice={translation.handleDismissReviewNotice}
                  onReTranslateAll={translation.retranslateFailed}
                  onApply={handleApplyToPage}
                />
              </>
            ) : translation.isProviderModalOpen ? (
              /* 4. Provider Selection Modal */
              <ProviderModal
                isOpen={true}
                onClose={() => translation.setIsProviderModalOpen(false)}
                providers={translation.providers}
                selectedProvider={translation.selectedProvider}
                onSelectProvider={translation.setSelectedProvider}
                onStartTranslation={handleStartTranslation}
                isRetranslate={isRetranslate}
                proUrl={proUrl}
                retranslateStatus={retranslateStatus}
                selectedScopes={selectedScopes}
                onToggleScope={handleToggleScope}
                translateFullPage={translateFullPage}
                onToggleFullPage={setTranslateFullPage}
                onViewError={(p) =>
                  translation.setErrorModal({
                    isOpen: true,
                    title: p.isSupported?.title || sprintf( /* translators: %s: Title. */ __('%s Notice', 'translatesense'), p.title),
                    message: p.isSupported?.reasonHTML ? '' : (p.isSupported?.message || ''),
                    reasonHTML: p.isSupported?.reasonHTML || p.isSupported?.reason || '',
                    actionUrl: p.isSupported?.actionUrl || '',
                    actionLabel: p.isSupported?.actionLabel || '',
                    icon: p.logo,
                  })
                }
              />
            ) : translation.isSourcePromptOpen ? (
              /* 5. Initial Page Load Guidance Modal */
              <SourcePrompt
                isOpen={true}
                onClose={handleCloseSourcePrompt}
                onConfirm={() => {
                  handleCloseSourcePrompt();
                  handleOpenProvider();
                }}
                sourceLanguage={translation.sourceLang}
                targetLanguage={translation.targetLang}
                languages={allLanguages}
              />
            ) : null}
          </div>

          <AlertPopup
            isOpen={showCloseConfirm}
            title={__('Close Modal?', 'translatesense')}
            description={closeConfirmCopy.description}
            okText={__('Close', 'translatesense')}
            cancelText={closeConfirmCopy.cancelText}
            onConfirm={handleConfirmClose}
            onCancel={() => setShowCloseConfirm(false)}
          />
        </div>
      )}
    </div>
  );
}
