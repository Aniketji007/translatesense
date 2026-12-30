/**
 * ProviderModal Component (Page Editor)
 */

import { Modal, ModalHeader, ModalFooter } from '../../components/Modal';
import { ProviderCard } from '../../components/ProviderCard';
import { Button } from '../../components/Button';
import { DocsLink } from '../../utils/DocsLink';
import { __, _n, sprintf } from '@wordpress/i18n';

export function ProviderModal({
  isOpen,
  onClose,
  providers = [],
  selectedProvider = '',
  onSelectProvider,
  onStartTranslation,
  onViewError,
  isRetranslate = false,
  editorType = 'classic',
  proUrl = '',
  retranslateStatus = null,
  selectedScopes = null,
  onToggleScope = null,
  translateFullPage = false,
  onToggleFullPage = null,
}) {
  if (!isOpen) return null;

  const hasAvailable = providers.some((p) => p.isAvailable);
  const counts = retranslateStatus?.counts || { title: 0, custom_fields: 0, content: 0, blocks: 0, total: 0 };
  const isChecking = Boolean(isRetranslate && retranslateStatus?.loading);
  const hasOutdatedChanges = Boolean(!isChecking && !retranslateStatus?.error && retranslateStatus?.hasManifest && counts.total > 0);
  const isInvalidManifest = Boolean(
    isRetranslate &&
    !isChecking &&
    retranslateStatus?.loaded &&
    !retranslateStatus?.error &&
    !retranslateStatus?.hasManifest &&
    retranslateStatus?.manifestState !== 'valid'
  );
  const isUpToDate = Boolean(
    isRetranslate &&
    !isChecking &&
    retranslateStatus?.loaded &&
    !retranslateStatus?.error &&
    retranslateStatus?.hasManifest &&
    counts.total === 0
  );
  const activeScopes = selectedScopes || { title: false, custom_fields: false, content: false };
  const canSubmit = !isRetranslate && hasAvailable && Boolean(selectedProvider);

  const scopeItems = [
    { key: 'title', label: __('Title', 'translatesense'), count: counts.title },
    { key: 'custom_fields', label: __('Custom Fields', 'translatesense'), count: counts.custom_fields },
    { key: 'content', label: __('Page Content', 'translatesense'), count: counts.content },
  ];

  const getChangesSummaryText = () => {
    const normalizedEditor = String(editorType || '').toLowerCase();
    const isElementor = normalizedEditor === 'elementor';
    const isGutenberg = normalizedEditor === 'gutenberg';
    const blockCount = Number(counts.blocks) || 0;
    const totalCount = Number(counts.total) || 0;
    const otherChanges = Math.max(0, totalCount - blockCount);

    if (blockCount > 0 && otherChanges > 0) {
      if (isElementor) {
        return sprintf(
          /* translators: 1: Widgets count, 2: widget/widgets, 3: Other changes count, 4: change/changes. */
          __('%1$d %2$s and %3$d other %4$s found for update.', 'translatesense'),
          blockCount,
          _n('widget', 'widgets', blockCount, 'translatesense'),
          otherChanges,
          _n('change', 'changes', otherChanges, 'translatesense')
        );
      }
      if (isGutenberg) {
        return sprintf(
          /* translators: 1: Blocks count, 2: block/blocks, 3: Other changes count, 4: change/changes. */
          __('%1$d %2$s and %3$d other %4$s found for update.', 'translatesense'),
          blockCount,
          _n('block', 'blocks', blockCount, 'translatesense'),
          otherChanges,
          _n('change', 'changes', otherChanges, 'translatesense')
        );
      }
      return sprintf(
        /* translators: 1: Content changes count, 2: content change/content changes, 3: Other changes count, 4: change/changes. */
        __('%1$d %2$s and %3$d other %4$s found for update.', 'translatesense'),
        blockCount,
        _n('content item', 'content items', blockCount, 'translatesense'),
        otherChanges,
        _n('change', 'changes', otherChanges, 'translatesense')
      );
    }
    if (blockCount > 0) {
      if (isElementor) {
        return sprintf(
          /* translators: %d: Number of outdated widgets found. */
          _n('%d content widget found for update.', '%d content widgets found for update.', blockCount, 'translatesense'),
          blockCount
        );
      }
      if (isGutenberg) {
        return sprintf(
          /* translators: %d: Number of outdated blocks found. */
          _n('%d content block found for update.', '%d content blocks found for update.', blockCount, 'translatesense'),
          blockCount
        );
      }
      return sprintf(
        /* translators: %d: Number of changed items found. */
        _n('%d content change found for update.', '%d content changes found for update.', blockCount, 'translatesense'),
        blockCount
      );
    }
    return sprintf(
      /* translators: %d: Number of changed items found. */
      _n('%d content change found for update.', '%d content changes found for update.', totalCount, 'translatesense'),
      totalCount
    );
  };

  const renderStatusBanner = () => {
    if (!retranslateStatus) return null;

    if (retranslateStatus.loading) {
      return (
        <div
          style={{
            padding: '10px 12px',
            borderRadius: '6px',
            background: '#f8fafc',
            border: '1px solid #e2e8f0',
            color: '#475569',
            fontSize: '12.5px',
          }}
        >
          {__('Checking for changed content...', 'translatesense')}
        </div>
      );
    }

    if (retranslateStatus.error) {
      return (
        <div
          style={{
            padding: '10px 12px',
            borderRadius: '6px',
            background: '#fef2f2',
            border: '1px solid #fecaca',
            color: '#991b1b',
            fontSize: '12.5px',
          }}
        >
          {retranslateStatus.error}
        </div>
      );
    }

    const primaryNoticeStyle = {
      padding: '11px 13px',
      borderRadius: '6px',
      background: '#eff6ff',
      border: '1px solid #93c5fd',
      color: '#1e40af',
      fontSize: '12.5px',
      lineHeight: 1.5,
    };

    const renderProInlineLink = (label) => {
      if (!proUrl) {
        return <strong>{label}</strong>;
      }
      return (
        <a
          href={proUrl}
          target="_blank"
          rel="noopener noreferrer"
          style={{
            color: '#1d4ed8',
            fontWeight: 700,
            textDecoration: 'underline',
          }}
        >
          {label}
        </a>
      );
    };

    if (hasOutdatedChanges) {
      return (
        <div style={primaryNoticeStyle}>
          <strong style={{ display: 'block', marginBottom: '2px' }}>
            {getChangesSummaryText()}
          </strong>
          <span>
            {__('Outdated content found in this post. To retranslate this content, you need the ', 'translatesense')}
            {renderProInlineLink(__('Pro version', 'translatesense'))}
            {'.'}
          </span>
        </div>
      );
    }

    if (isInvalidManifest) {
      return (
        <div style={primaryNoticeStyle}>
          <strong style={{ display: 'block', marginBottom: '2px' }}>
            {__('Unable to detect changes', 'translatesense')}
          </strong>
          <span>
            {__("We couldn't check what changed because this page's translation history is missing or incomplete. To translate the full page again, ", 'translatesense')}
            {renderProInlineLink(__('upgrade to TranslateSense Pro', 'translatesense'))}
            {'.'}
          </span>
        </div>
      );
    }

    return (
      <div style={primaryNoticeStyle}>
        <strong style={{ display: 'block', marginBottom: '2px' }}>
          {__('This page is up to date', 'translatesense')}
        </strong>
        <span>
          {__('No outdated content found. This post is already up to date. To translate the entire page again, ', 'translatesense')}
          {renderProInlineLink(__('upgrade to Pro', 'translatesense'))}
          {'.'}
        </span>
      </div>
    );
  };

  return (
    <Modal
      isOpen={isOpen}
      onClose={onClose}
      className="ts-provider-modal-container"
      maxWidth={isRetranslate ? '600px' : '500px'}
      header={
        <ModalHeader
          title={
            isRetranslate
              ? (isUpToDate
                ? __('Translation Up to Date', 'translatesense')
                : isInvalidManifest
                  ? __('Preview Re-Translation', 'translatesense')
                  : __('Re-Translate Outdated Content', 'translatesense'))
              : __('Choose Translation Provider', 'translatesense')
          }
          subtitle={
            isRetranslate
              ? __('Explore providers and options — upgrading to Pro unlocks re-translation', 'translatesense')
              : __('Choose a translation provider', 'translatesense')
          }
          onClose={onClose}
          actions={
            <DocsLink
              docsName={
                isRetranslate
                  ? 'retranslate-updated-content-in-editor'
                  : 'editor-translation'
              }
              utmCampaign="provider_modal"
            />
          }
        />
      }
      footer={
        <ModalFooter align="right">
          <Button variant="secondary" onClick={onClose}>
            {isRetranslate ? __('Close', 'translatesense') : __('Cancel', 'translatesense')}
          </Button>
          {isRetranslate ? (
            proUrl ? (
              <a
                href={proUrl}
                target="_blank"
                rel="noopener noreferrer"
                className="ts-btn ts-btn-primary"
                style={{ textDecoration: 'none', display: 'inline-flex', alignItems: 'center', gap: '6px' }}
              >
                {__('Buy Pro', 'translatesense')}
              </a>
            ) : null
          ) : (
            <Button
              variant={canSubmit ? 'primary' : 'disabled'}
              disabled={!canSubmit}
              onClick={onStartTranslation}
            >
              {__('Start Translation', 'translatesense')}
            </Button>
          )}
        </ModalFooter>
      }
    >
      {isRetranslate && (
        <>
          {renderStatusBanner()}

          <div
            style={{
              display: 'grid',
              gridTemplateColumns: 'repeat(4, minmax(0, 1fr))',
              gap: '8px',
              marginTop: '12px',
              marginBottom: '14px',
            }}
          >
            {scopeItems.map((item) => {
              const hasChanges = Boolean(!isChecking && !isInvalidManifest && item.count > 0);
              const isChecked = !translateFullPage && hasChanges && Boolean(activeScopes[item.key]);
              const isDisabled = !hasChanges || Boolean(translateFullPage);

              return (
                <button
                  key={item.key}
                  type="button"
                  disabled={isDisabled}
                  onClick={() => onToggleScope && onToggleScope(item.key)}
                  style={{
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'space-between',
                    gap: '4px',
                    padding: '8px 9px',
                    borderRadius: '6px',
                    border: `1px solid ${isChecked ? '#2563eb' : '#e2e8f0'}`,
                    background: isDisabled ? '#f8fafc' : (isChecked ? '#eff6ff' : '#ffffff'),
                    color: isDisabled ? '#94a3b8' : (isChecked ? '#1e40af' : '#1e293b'),
                    fontSize: '12px',
                    fontWeight: isChecked ? 600 : 500,
                    cursor: isDisabled ? 'not-allowed' : 'pointer',
                    opacity: isDisabled ? 0.75 : 1,
                    whiteSpace: 'nowrap',
                    minWidth: 0,
                  }}
                >
                  <span style={{ overflow: 'hidden', textOverflow: 'ellipsis' }}>{item.label}</span>
                  <span
                    style={{
                      fontSize: '11px',
                      fontWeight: 600,
                      padding: '1px 5px',
                      borderRadius: '999px',
                      flexShrink: 0,
                      background: hasChanges ? (isChecked ? '#dbeafe' : '#fef3c7') : '#f1f5f9',
                      color: hasChanges ? (isChecked ? '#1d4ed8' : '#92400e') : '#94a3b8',
                    }}
                  >
                    {isChecking ? '…' : (isInvalidManifest ? '—' : item.count)}
                  </span>
                </button>
              );
            })}

            <button
              type="button"
              disabled={isChecking}
              onClick={() => onToggleFullPage && onToggleFullPage(!translateFullPage)}
              style={{
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'space-between',
                gap: '4px',
                padding: '8px 9px',
                borderRadius: '6px',
                border: `1px solid ${translateFullPage ? '#2563eb' : '#e2e8f0'}`,
                background: translateFullPage ? '#eff6ff' : '#ffffff',
                color: isChecking ? '#94a3b8' : (translateFullPage ? '#1e40af' : '#1e293b'),
                fontSize: '12px',
                fontWeight: translateFullPage ? 600 : 500,
                cursor: isChecking ? 'not-allowed' : 'pointer',
                whiteSpace: 'nowrap',
                minWidth: 0,
              }}
            >
              <span style={{ overflow: 'hidden', textOverflow: 'ellipsis' }}>{__('Full Page', 'translatesense')}</span>
              <input
                type="checkbox"
                checked={Boolean(translateFullPage)}
                readOnly
                style={{ margin: 0, pointerEvents: 'none', flexShrink: 0 }}
              />
            </button>
          </div>
        </>
      )}

      <div className="ts-provider-list">
        {providers.map((p) => (
          <ProviderCard
            key={p.id}
            provider={p}
            isSelected={selectedProvider === p.id}
            onSelect={onSelectProvider}
            onViewError={onViewError}
          />
        ))}
      </div>
    </Modal>
  );
}

