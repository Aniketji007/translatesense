/**
 * Reusable accessible documentation link component.
 * Builds URLs from the localized `docsUrl` base URL and documentation slug.
 */

import { __, sprintf } from '@wordpress/i18n';
import { getDocsUrl } from './docs';

function DocsIcon({ size = 14 }) {
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={2}
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
      focusable="false"
    >
      <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
      <polyline points="14 2 14 8 20 8" />
      <line x1={8} y1={13} x2={16} y2={13} />
      <line x1={8} y1={17} x2={13} y2={17} />
    </svg>
  );
}

export function DocsLink({
  docsName,
  utmSource = 'translatesense',
  utmMedium = 'plugin_ui',
  utmCampaign = 'general',
  label = '',
  className = '',
  title = '',
  ariaLabel = '',
  size = 14,
  stopPropagation = false,
}) {
  const url = getDocsUrl(docsName, utmSource, utmMedium, utmCampaign);
  if (!url) {
    return null;
  }

  const trimmedLabel = typeof label === 'string' ? label.trim() : '';
  const computedTitle = title || __('View documentation', 'translatesense');
  const readableName = String(docsName || '')
    .trim()
    .replace(/[-_]+/g, ' ')
    .replace(/\b\w/g, (char) => char.toUpperCase());
  const computedAria =
    ariaLabel ||
    sprintf(
      /* translators: %s: Documentation article name. */
      __('View documentation: %s', 'translatesense'),
      readableName
    );
  const classes = `ts-docs-link${trimmedLabel ? ' has-label' : ''}${className ? ` ${className}` : ''}`;

  return (
    <a
      href={url}
      className={classes}
      target="_blank"
      rel="noopener noreferrer"
      title={computedTitle}
      aria-label={computedAria}
      onClick={stopPropagation ? (e) => e.stopPropagation() : undefined}
    >
      <DocsIcon size={size} />
      {trimmedLabel ? <span>{trimmedLabel}</span> : null}
    </a>
  );
}
