import { __, sprintf } from '@wordpress/i18n';
import { addUtm } from '../../utils/url';
/**
 * TopHeader Component - Modern SaaS Header Bar
 */

export function TopHeader({
  docsUrl = addUtm('https://docs.dragwyb.com/', 'translatesense', 'dashboard_header', 'documentation'),
  supportUrl = addUtm('https://dragwyb.com/contact/', 'translatesense', 'dashboard_header', 'support'),
  pluginUrl = '',
}) {
  const logoSrc = pluginUrl ? `${pluginUrl}assets/img/logo.png` : 'assets/img/logo.png';

  return (
    <header className="ts-top-header">
      <div className="ts-top-brand">
        <div className="ts-brand-logo-wrap">
          <img
            src={logoSrc}
            alt={sprintf( /* translators: %s: plugin name. */ __('%s Logo', 'translatesense'), 'TranslateSense')}
            onError={(e) => {
              e.target.style.display = 'none';
            }}
          />
        </div>
        <h1 className="ts-brand-title">TranslateSense</h1>
      </div>
      <div className="ts-top-actions">
        <a
          href={docsUrl}
          target="_blank"
          rel="noopener noreferrer"
          className="ts-header-action-btn"
        >
          <span className="ts-header-btn-text">{__('Documentation', 'translatesense')}</span>
          <span className="ts-external-arrow">↗</span>
        </a>
        <a
          href={supportUrl}
          target="_blank"
          rel="noopener noreferrer"
          className="ts-header-action-btn"
        >
          <span className="ts-header-btn-text">{__('Support', 'translatesense')}</span>
          <span className="ts-external-arrow">↗</span>
        </a>
      </div>
    </header>
  );
}

