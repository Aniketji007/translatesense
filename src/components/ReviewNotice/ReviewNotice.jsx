/**
 * Common ReviewNotice Component for Translation Modals
 * Shared by Bulk Translation Progress Modal and Editor String Translation Modal.
 */

import { useState, useRef } from '@wordpress/element';
import {
  REVIEW_URL,
  REVIEW_NOTICE_BODY,
  REVIEW_NOTICE_LINK_TEXT,
  dismissReviewNotice,
} from '../../services/api/reviewService';
import { __, sprintf } from '@wordpress/i18n';

export function ReviewNotice({ isVisible = false, onDismiss = null, className = '' }) {
  const [isDismissed, setIsDismissed] = useState(false);
  const isSubmittingRef = useRef(false);

  if (!isVisible || isDismissed) {
    return null;
  }

  const handleDismiss = async (reviewAction) => {
    if (isSubmittingRef.current) {
      return;
    }
    isSubmittingRef.current = true;

    const result = await dismissReviewNotice(reviewAction);
    if (result && result.success) {
      setIsDismissed(true);
      if (typeof onDismiss === 'function') {
        onDismiss(reviewAction);
      }
    } else {
      isSubmittingRef.current = false;
    }
  };

  return (
    <div
      className={`ts-review-notice ${className}`.trim()}
      role="region"
      aria-label={ sprintf( /* translators: %s: Plugin brand name. */ __( '%s Review Notice', 'translatesense' ), 'TranslateSense' ) }
    >
      <p className="ts-review-notice-text">
        <span dangerouslySetInnerHTML={{ __html: REVIEW_NOTICE_BODY }} />{' '}
        <a
          href={REVIEW_URL}
          target="_blank"
          rel="noopener noreferrer"
          className="ts-review-notice-link"
        >
          {REVIEW_NOTICE_LINK_TEXT}
        </a>
      </p>

      <div className="ts-review-notice-actions">
        <button
          type="button"
          className="ts-review-notice-action"
          onClick={() => handleDismiss('already_reviewed')}
          style={{ borderLeftWidth: '0px' }}
        >
          { __( 'Already Reviewed', 'translatesense' ) }
        </button>

        <button
          type="button"
          className="ts-review-notice-action"
          onClick={() => handleDismiss('not_interested')}
        >
          { __( 'Dismiss', 'translatesense' ) }
        </button>
      </div>
    </div>
  );
}
