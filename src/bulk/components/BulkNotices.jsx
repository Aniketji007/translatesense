/**
 * Shared notices for active background bulk batches and Polylang custom field sync.
 */

import { __, sprintf } from '@wordpress/i18n';

export function BulkNotices({
  activeBatches = [],
  onShowRunning = null,
  isCustomFieldsSyncEnabled = false,
}) {
  return (
    <>
      {activeBatches && activeBatches.length > 0 && (
        <div className="ts-previous-active-notice" id="ts-previous-active-notice">
          <div className="ts-notice-inner">
            <span className="ts-notice-icon" aria-hidden="true">
              ⚡
            </span>
            <div className="ts-notice-text">
              <strong className="ts-notice-title">{ __( 'Background translations are running', 'translatesense' ) }</strong>
              <span className="ts-notice-desc">
                {activeBatches.length === 1
                  ? __( 'There is 1 active translation batch in progress.', 'translatesense' )
                  : sprintf( /* translators: %s: Number of items. */ __( 'There are %s active translation batches in progress.', 'translatesense' ), activeBatches.length )}
              </span>
            </div>
          </div>
          {onShowRunning && (
            <button
              type="button"
              className="button button-secondary ts-show-running-btn"
              onClick={onShowRunning}
            >
              { __( 'View Progress', 'translatesense' ) }
            </button>
          )}
        </div>
      )}

      {isCustomFieldsSyncEnabled && (
        <div
          className="ts-bulk-sync-notice"
          style={{
            display: 'flex',
            alignItems: 'center',
            gap: '8px',
            padding: '8px 14px',
            background: '#eff6ff',
            border: '1px solid #bfdbfe',
            borderRadius: '6px',
            color: '#1e40af',
            fontSize: '12.5px',
            marginBottom: '14px',
            lineHeight: 1.4,
          }}
        >
          <span style={{ fontSize: '14px', flexShrink: 0 }}>ℹ️</span>
          <span>
            <strong>{ sprintf( /* translators: %s: Plugin brand name. */ __( '%s Synchronization active:', 'translatesense' ), 'Polylang' ) }</strong> { __( 'Custom fields are synced automatically and will not be translated.', 'translatesense' ) }
          </span>
        </div>
      )}
    </>
  );
}
