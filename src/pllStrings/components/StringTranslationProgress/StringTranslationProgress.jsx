/**
 * StringTranslationProgress Component
 * Dedicated progress and error/retry UI for Polylang existing string translation.
 */

import { Modal, ModalHeader, ModalFooter } from '../../../components/Modal';
import { Button } from '../../../components/Button';
import { __, sprintf } from '@wordpress/i18n';

export function StringTranslationProgress({
  isOpen = true,
  stats = {},
  statusText = '',
  errorMessage = '',
  retryAttempt = 0,
  onRetryFailed,
  onContinueWithSuccess,
}) {
  const { total = 0, translated = 0, failed = 0, remaining = 0, percent = 0 } = stats;

  return (
    <Modal
      isOpen={isOpen}
      onClose={onContinueWithSuccess}
      maxWidth="620px"
      className="ts-pll-strings-modal"
      header={
        <ModalHeader
          title={__('Translating Polylang Strings', 'translatesense')}
          subtitle={
            retryAttempt > 0
              ? sprintf(
                /* translators: %d: Retry attempt number. */
                __('Retry attempt #%d', 'translatesense'),
                retryAttempt
              )
              : __('Translating selected strings into your target languages.', 'translatesense')
          }
          onClose={onContinueWithSuccess}
        />
      }
      footer={
        <ModalFooter align="right">
          <div className="ts-pll-actions">
            <Button variant="secondary" onClick={onContinueWithSuccess}>
              {__('Continue with Successfully Translated Strings', 'translatesense')}
            </Button>
            <Button variant="primary" onClick={onRetryFailed}>
              {__('Retry Failed Strings', 'translatesense')}
            </Button>
          </div>
        </ModalFooter>
      }
    >
      <div className="ts-pll-progress-body">
        <div className="ts-pll-progress-top">
          <span className="ts-pll-progress-status">{statusText}</span>
          <strong className="ts-pll-progress-pct">
            {sprintf(
              /* translators: %d: Progress percentage. */
              __('Overall Progress: %d%%', 'translatesense'),
              percent
            )}
          </strong>
        </div>

        <div className="ts-pll-progress-bar-bg">
          <div
            className="ts-pll-progress-bar-fill has-errors"
            style={{ width: `${Math.min(100, Math.max(0, percent))}%` }}
          />
        </div>

        <div className="ts-pll-stats-grid">
          <div className="ts-pll-stat-card">
            <span className="ts-pll-stat-label">{__('Translated', 'translatesense')}</span>
            <span className="ts-pll-stat-value is-success">
              {translated} / {total}
            </span>
          </div>
          <div className="ts-pll-stat-card">
            <span className="ts-pll-stat-label">{__('Failed', 'translatesense')}</span>
            <span className={`ts-pll-stat-value ${failed > 0 ? 'is-error' : ''}`}>{failed}</span>
          </div>
          <div className="ts-pll-stat-card">
            <span className="ts-pll-stat-label">{__('Remaining', 'translatesense')}</span>
            <span className="ts-pll-stat-value">{remaining}</span>
          </div>
        </div>

        {errorMessage && (
          <div className="ts-pll-feedback is-error" role="alert">
            <strong>{__('Some translations failed:', 'translatesense')}</strong> {errorMessage}
          </div>
        )}
      </div>
    </Modal>
  );
}
