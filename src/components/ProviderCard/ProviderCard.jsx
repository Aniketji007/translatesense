import { __ } from '@wordpress/i18n';
import { DocsLink } from '../../utils/DocsLink';
import { getProviderDocsName } from '../../utils/docs';
/**
 * Reusable ProviderCard Component
 */

export function ProviderCard({
  provider,
  isSelected = false,
  onSelect,
  onViewError,
  name = 'ts_provider_choice',
  className = '',
}) {
  const { id, title, logo, desc, isAvailable, badgeType, badgeText, actionUrl, isSupported } = provider;
  const isDisabled = !isAvailable;
  const hasErrorModal = Boolean(isSupported && isSupported.available === false && (isSupported.reason || isSupported.message));

  const handleCardClick = (e) => {
    if ((id === 'chrome_ai' || id === 'google_translate' || id === 'claude') && (badgeType === 'error' || hasErrorModal)) {
      handleErrorBtnClick(e);
      return;
    }
    if (isDisabled || !onSelect) return;
    onSelect(id);
  };

  const handleActionClick = (e) => {
    e.stopPropagation();
  };

  const handleErrorBtnClick = (e) => {
    e.stopPropagation();
    if (onViewError) {
      onViewError(provider);
    }
  };

  const hasError = badgeType === 'error' || hasErrorModal;

  if ('' !== className) {
    className = ' ' + className;
  }

  if (hasError) {
    className += ' ts-provider-error-btn';
  }

  if (isSelected && !isDisabled) {
    className += ' selected';
  }

  if (isDisabled) {
    className += ' disabled';
  }

  return (
    <div
      className={`ts-provider-row${className}`}
      data-provider={id}
      data-disabled={isDisabled ? 'true' : undefined}
      role="radio"
      aria-checked={Boolean(isSelected && !isDisabled)}
      aria-disabled={isDisabled && !hasError ? true : undefined}
      onClick={handleCardClick}
    >
      {isSelected && !isDisabled && (
        <span className="ts-provider-check-badge" aria-hidden="true">
          <svg
            width="11"
            height="11"
            viewBox="0 0 12 10"
            fill="none"
            xmlns="http://www.w3.org/2000/svg"
          >
            <path
              d="M1.5 5.2L4.4 8.1L10.5 1.9"
              stroke="#ffffff"
              strokeWidth="2.2"
              strokeLinecap="round"
              strokeLinejoin="round"
            />
          </svg>
        </span>
      )}
      <div className="ts-provider-card-top">
        <div className="ts-provider-icon-box">
          {logo && <img src={logo} alt={title} className="ts-provider-logo-img" />}
        </div>
        <div className="ts-provider-header-content">
          <div className="ts-provider-name-row">
            <div className="ts-provider-name">{title}</div>
            <DocsLink
              docsName={getProviderDocsName(id)}
              utmCampaign="provider_card"
              className="ts-docs-link-card"
              size={13}
              stopPropagation={true}
            />
          </div>
          <div className="ts-provider-badge-wrap">
            {hasError ? (
              <button
                type="button"
                className="ts-provider-badge error-badge ts-provider-error-btn"
                title={desc || badgeText}
                onClick={handleErrorBtnClick}
              >
                {id === 'claude' && badgeText ? `⚠️ ${badgeText}` : __('⚠️ View Error', 'translatesense')}
              </button>
            ) : actionUrl ? (
              <a
                href={actionUrl}
                target="_blank"
                rel="noopener noreferrer"
                className="ts-provider-badge error-badge api-required"
                onClick={handleActionClick}
                title={badgeText}
              >
                {badgeText}
              </a>
            ) : (
              <span className={`ts-provider-badge ${badgeType}`}>{badgeText}</span>
            )}
          </div>
        </div>
      </div>
    </div>
  );
}

