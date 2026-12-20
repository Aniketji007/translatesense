/**
 * BulkWizard Component
 */

import { useCallback, useState, useEffect } from '@wordpress/element';
import { UnifiedBulkSelection } from './UnifiedBulkSelection';
import { LanguageSelection } from './LanguageSelection';
import { ProviderSelection } from './ProviderSelection';
import { BulkProgressModal } from './BulkProgressModal';
import { SkipConfirmation } from './SkipConfirmation';
import { ErrorModal } from '../../components/ErrorModal';
import { AlertPopup } from '../../components/AlertPopup';
import { useIsCompact } from '../hooks/useIsCompact';
import { __, sprintf } from '@wordpress/i18n';

export function BulkWizard({
  isOpen,
  onClose,
  translationState,
  allLanguages = [],
  itemMeta = {},
}) {
  const {
    currentStep,
    setCurrentStep,
    postIds,
    selectedLanguages,
    setSelectedLanguages,
    selectedProvider,
    setSelectedProvider,
    providers,
    activeBatches,
    currentBatchId,
    currentBatch,
    setCurrentBatchId,
    postResultsMap,
    orderedPostIds,
    isTranslating,
    isCompleted,
    progressPercent,
    statusText,
    totalJobsCount,
    formattedTimer,
    humanReadableTimer,
    statsSummary,
    statusFilters,
    setStatusFilters,
    startTranslation,
    skipModal,
    setSkipModal,
    errorModal,
    setErrorModal,
    handleSkipPost,
    pollStatus,
    switchBatch,
    openBatchMonitor,
    progressSessionType,
    progressModalSource,
    isQueueChromeAi,
    isBrowserAiSession,
    cancelBulkTranslation,
    hideReviewNotice,
    handleDismissReviewNotice,
    endpointLoading,
    emptyBatchesState,
    retryFailedTranslations,
  } = translationState;

  // Responsive breakpoint hook: <= 864px uses two-step flow, > 864px uses combined flow
  const isCompact = useIsCompact(864);
  const [compactStep, setCompactStep] = useState(1);
  const [showCloseConfirm, setShowCloseConfirm] = useState(false);

  // Reset compact step and close confirmation when modal is closed
  useEffect(() => {
    if (!isOpen) {
      setCompactStep(1);
      setShowCloseConfirm(false);
    }
  }, [isOpen]);

  // Dismiss running-translation stop confirmation automatically if browser AI finishes
  useEffect(() => {
    if (currentStep === 2 && !isTranslating && showCloseConfirm) {
      setShowCloseConfirm(false);
    }
  }, [currentStep, isTranslating, showCloseConfirm]);

  const showBackButton =
    progressSessionType === 'existing_queue' &&
    progressModalSource === 'language_selection_view_progress';

  const canSkip = progressSessionType === 'existing_queue';

  const handleModalClose = useCallback(() => {
    setCompactStep(1);
    setShowCloseConfirm(false);
    if (onClose) {
      onClose();
    }
  }, [onClose]);

  const handleProgressCloseRequest = useCallback(() => {
    if (isTranslating && isBrowserAiSession) {
      setShowCloseConfirm(true);
      return;
    }
    handleModalClose();
  }, [isTranslating, isBrowserAiSession, handleModalClose]);

  const handleConfirmClose = useCallback(() => {
    if (currentStep === 2 && isTranslating && isBrowserAiSession && cancelBulkTranslation) {
      cancelBulkTranslation();
    }
    handleModalClose();
  }, [currentStep, isTranslating, isBrowserAiSession, cancelBulkTranslation, handleModalClose]);

  const handleBackFromProgress = useCallback(() => {
    setCompactStep(1);
    setCurrentStep(1);
  }, [setCurrentStep]);

  if (!isOpen) return null;

  const handleOverlayClick = (e) => {
    if (e.target !== e.currentTarget) return;
    if (showCloseConfirm) return;

    if (skipModal?.isOpen) {
      setSkipModal({ isOpen: false, postId: null, batchId: null });
      return;
    }
    if (errorModal?.isOpen) {
      setErrorModal({ isOpen: false, title: '', message: '', errorObj: null, reasonHTML: '' });
      return;
    }
    if (currentStep === 2) {
      if (isTranslating && isBrowserAiSession) {
        setShowCloseConfirm(true);
        return;
      }
      handleModalClose();
      return;
    }
    setShowCloseConfirm(true);
  };

  const getCloseConfirmCopy = () => {
    if (currentStep === 2 && isTranslating && isBrowserAiSession) {
      return {
        title: __('Stop Bulk Translation?', 'translatesense'),
        okText: __('Stop Translation', 'translatesense'),
        cancelText: __('Continue Translation', 'translatesense'),
        description: __(
          'Your selected AI provider is running directly in your browser.\n\nIf you close this modal or browser tab, the bulk translation process will stop.\n\nTo continue translating, keep this modal and browser tab open until the translation is completed.\n\nDo you want to stop the bulk translation process?',
          'translatesense'
        ),
      };
    }

    if (isCompact && compactStep === 1) {
      return {
        title: __('Close Modal?', 'translatesense'),
        okText: __('Close', 'translatesense'),
        cancelText: __('Continue Selecting Languages', 'translatesense'),
        description: __(
          'If you close now, your selected target languages will be discarded and bulk translation will not start.',
          'translatesense'
        ),
      };
    }

    if (isCompact && compactStep === 2) {
      return {
        title: __('Close Modal?', 'translatesense'),
        okText: __('Close', 'translatesense'),
        cancelText: __('Continue Choosing Provider', 'translatesense'),
        description: __(
          'If you close now, your selected languages and AI provider choice will be lost without starting bulk translation.',
          'translatesense'
        ),
      };
    }

    return {
      title: __('Close Modal?', 'translatesense'),
      okText: __('Close', 'translatesense'),
      cancelText: __('Continue Bulk Setup', 'translatesense'),
      description: __(
        'If you close now, your selected target languages and AI provider setup will be lost and bulk translation will not start.',
        'translatesense'
      ),
    };
  };

  const closeConfirmCopy = getCloseConfirmCopy();

  return (
    <div
      className="ts-modal-overlay"
      onClick={handleOverlayClick}
      role="presentation"
    >
      <div
        className={`ts-modal-content-slot ${showCloseConfirm ? 'is-hidden' : 'is-visible'}`}
        aria-hidden={showCloseConfirm}
      >
      {/* 1. Skip Confirmation Dialog (highest priority overlay dialog) */}
      {skipModal?.isOpen ? (
        <SkipConfirmation
          isOpen={true}
          postId={skipModal.postId}
          itemMeta={itemMeta}
          onClose={() => setSkipModal({ isOpen: false, postId: null, batchId: null })}
          onConfirm={() => handleSkipPost(skipModal.postId, skipModal.batchId)}
        />
      ) : errorModal?.isOpen ? (
        /* 2. Error Details Modal */
        <ErrorModal
          isOpen={true}
          type={errorModal.type}
          title={errorModal.title}
          subtitle={errorModal.subtitle}
          heading={errorModal.heading}
          stepTip={errorModal.stepTip}
          message={errorModal.message}
          reasonHTML={errorModal.reasonHTML}
          actionUrl={errorModal.actionUrl}
          actionLabel={errorModal.actionLabel}
          icon={errorModal.icon}
          onClose={() => {
            setErrorModal({
              isOpen: false,
              type: 'error',
              title: '',
              subtitle: '',
              heading: '',
              stepTip: '',
              message: '',
              errorObj: null,
              reasonHTML: '',
              actionUrl: '',
              actionLabel: '',
            })
            if (!postResultsMap || Object.keys(postResultsMap).length <= 0) {
              handleModalClose();
            }
          }
          }
        />
      ) : currentStep === 1 ? (
        isCompact ? (
          compactStep === 1 ? (
            /* Compact Step 1: Language Selection Modal (<= 864px) */
            <LanguageSelection
              isOpen={true}
              onClose={handleModalClose}
              postIds={postIds}
              itemMeta={itemMeta}
              allLanguages={allLanguages}
              selectedLanguages={selectedLanguages}
              onLanguagesChange={setSelectedLanguages}
              onNext={() => setCompactStep(2)}
              activeBatches={activeBatches}
              onShowRunning={() => {
                const activeBatch = activeBatches && activeBatches[0] ? activeBatches[0] : null;
                if (openBatchMonitor) {
                  openBatchMonitor(
                    activeBatch ? activeBatch.batch_id : null,
                    activeBatch,
                    activeBatches,
                    {
                      sessionType: 'existing_queue',
                      modalSource: 'language_selection_view_progress',
                    }
                  );
                }
              }}
            />
          ) : (
            /* Compact Step 2: Provider Selection Modal (<= 864px) */
            <ProviderSelection
              isOpen={true}
              onClose={handleModalClose}
              postIds={postIds}
              itemMeta={itemMeta}
              allLanguages={allLanguages}
              selectedLanguages={selectedLanguages}
              providers={providers}
              selectedProvider={selectedProvider}
              onSelectProvider={setSelectedProvider}
              onBack={() => setCompactStep(1)}
              onStartTranslation={startTranslation}
              onViewError={(p) =>
                setErrorModal({
                  isOpen: true,
                  title: sprintf( /* translators: %s: Title. */ __( '%s Notice', 'translatesense' ), p.title ),
                  message: '',
                  reasonHTML: p.isSupported?.reasonHTML || p.isSupported?.reason,
                  icon: p.logo,
                })
              }
              isTranslating={isTranslating}
            />
          )
        ) : (
          /* Desktop Combined Flow (> 864px) */
          <UnifiedBulkSelection
            isOpen={true}
            onClose={handleModalClose}
            postIds={postIds}
            itemMeta={itemMeta}
            allLanguages={allLanguages}
            selectedLanguages={selectedLanguages}
            onLanguagesChange={setSelectedLanguages}
            providers={providers}
            selectedProvider={selectedProvider}
            onSelectProvider={setSelectedProvider}
            onStartTranslation={startTranslation}
            onViewError={(p) =>
              setErrorModal({
                isOpen: true,
                title: sprintf( /* translators: %s: Title. */ __( '%s Notice', 'translatesense' ), p.title ),
                message: '',
                reasonHTML: p.isSupported?.reasonHTML || p.isSupported?.reason,
                icon: p.logo,
              })
            }
            activeBatches={activeBatches}
            onShowRunning={() => {
              const activeBatch = activeBatches && activeBatches[0] ? activeBatches[0] : null;
              if (openBatchMonitor) {
                openBatchMonitor(
                  activeBatch ? activeBatch.batch_id : null,
                  activeBatch,
                  activeBatches,
                  {
                    sessionType: 'existing_queue',
                    modalSource: 'language_selection_view_progress',
                  }
                );
              }
            }}
            isTranslating={isTranslating}
          />
        )
      ) : currentStep === 2 ? (
        /* Progress & Results Modal */
        <BulkProgressModal
          isOpen={true}
          onClose={handleProgressCloseRequest}
          isTranslating={isTranslating}
          isCompleted={isCompleted}
          statusText={statusText}
          progressPercent={progressPercent}
          totalJobsCount={totalJobsCount}
          retryingRequests={currentBatch?.retrying_jobs ?? statsSummary?.retrying ?? 0}
          totalRetryRequests={currentBatch?.total_retry_requests ?? 0}
          formattedTimer={formattedTimer}
          humanReadableTimer={humanReadableTimer}
          statsSummary={statsSummary}
          selectedProvider={selectedProvider}
          isChromeAi={isQueueChromeAi}
          activeBatches={activeBatches}
          currentBatchId={currentBatchId}
          onBatchChange={(id) => {
            if (switchBatch) {
              switchBatch(id);
            } else {
              setCurrentBatchId(id);
              pollStatus(id);
            }
          }}
          orderedPostIds={orderedPostIds}
          postResultsMap={postResultsMap}
          allLanguages={allLanguages}
          selectedLanguages={selectedLanguages}
          selectedFilters={statusFilters}
          onFilterChange={setStatusFilters}
          onSkipPost={(pId, bId) =>
            setSkipModal({ isOpen: true, postId: pId, batchId: bId })
          }
          onErrorDetail={(detail) =>
            setErrorModal({
              isOpen: true,
              type: detail.type || 'error',
              title: detail.title,
              subtitle: detail.subtitle || '',
              heading: detail.heading || '',
              stepTip: detail.stepTip || '',
              message: detail.message,
              errorObj: detail.errorObj,
              reasonHTML: detail.reasonHTML || detail.errorObj?.reasonHTML,
              actionUrl: detail.actionUrl || '',
              actionLabel: detail.actionLabel || __( 'Edit', 'translatesense' ),
              icon: detail.icon || 'dashicons-warning',
            })
          }
          onTranslateAgain={retryFailedTranslations}
          showBackButton={showBackButton}
          onBack={handleBackFromProgress}
          canSkip={canSkip}
          itemMeta={itemMeta}
          hideReviewNotice={hideReviewNotice}
          onDismissReviewNotice={handleDismissReviewNotice}
          endpointLoading={endpointLoading}
          emptyBatchesState={emptyBatchesState}
        />
      ) : null}
      </div>

      <AlertPopup
        isOpen={showCloseConfirm}
        title={closeConfirmCopy.title}
        description={closeConfirmCopy.description}
        okText={closeConfirmCopy.okText}
        cancelText={closeConfirmCopy.cancelText}
        onConfirm={handleConfirmClose}
        onCancel={() => setShowCloseConfirm(false)}
      />
    </div>
  );
}
