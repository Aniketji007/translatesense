/**
 * Reusable AlertPopup Component
 * Displays a confirmation popup with customizable title, description, and action callbacks.
 */

import { useEffect, useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export function AlertPopup({
  isOpen = true,
  title = __('Close Modal?', 'translatesense'),
  description = __(
    'Are you sure you want to close this modal? Any unsaved changes or ongoing progress may be lost.',
    'translatesense'
  ),
  okText = __('Close', 'translatesense'),
  cancelText = __('Cancel', 'translatesense'),
  onConfirm,
  onCancel,
  className = '',
}) {
  const titleId = useId();
  const descId = useId();

  // Handle Escape in capture phase so underlying modal Escape listeners do not bypass confirmation
  useEffect(() => {
    if (!isOpen || !onCancel) return undefined;

    const handleKeyDown = (e) => {
      if (e.key === 'Escape') {
        e.stopPropagation();
        onCancel();
      }
    };

    window.addEventListener('keydown', handleKeyDown, true);
    return () => {
      window.removeEventListener('keydown', handleKeyDown, true);
    };
  }, [isOpen, onCancel]);

  return (
    <div
      className={`ts-alert-popup ${isOpen ? 'is-open' : 'is-closed'} ${className}`.trim()}
      onClick={(e) => e.stopPropagation()}
      role="alertdialog"
      aria-modal="true"
      aria-hidden={!isOpen}
      aria-labelledby={title ? titleId : undefined}
      aria-describedby={description ? descId : undefined}
    >
      <div className="ts-alert-popup-header">
        <div className="ts-alert-popup-icon" aria-hidden="true">
          <svg
            width="20"
            height="20"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="2"
            strokeLinecap="round"
            strokeLinejoin="round"
          >
            <circle cx="12" cy="12" r="10" />
            <line x1="12" y1="8" x2="12" y2="12" />
            <line x1="12" y1="16" x2="12.01" y2="16" />
          </svg>
        </div>
        <div className="ts-alert-popup-content">
          {title && (
            <h3 id={titleId} className="ts-alert-popup-title">
              {title}
            </h3>
          )}
          {description && (
            <p id={descId} className="ts-alert-popup-description">
              {description}
            </p>
          )}
        </div>
      </div>

      <div className="ts-alert-popup-actions">
        <button
          type="button"
          className="ts-alert-popup-btn ts-alert-popup-btn-cancel"
          onClick={onCancel}
          tabIndex={isOpen ? 0 : -1}
        >
          {cancelText}
        </button>
        <button
          type="button"
          className="ts-alert-popup-btn ts-alert-popup-btn-ok"
          onClick={onConfirm}
          tabIndex={isOpen ? 0 : -1}
        >
          {okText}
        </button>
      </div>
    </div>
  );
}
