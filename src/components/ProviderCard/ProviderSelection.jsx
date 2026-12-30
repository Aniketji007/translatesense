/**
 * ProviderSelection Component (Compact Step 2 Modal)
 * Shared reusable provider selection step for Bulk Translation and Polylang Strings.
 */

import { Modal, ModalHeader, ModalFooter } from '../Modal';
import { Button } from '../Button';
import { ProviderCard } from './ProviderCard';
import { DocsLink } from '../../utils/DocsLink';
import { __ } from '@wordpress/i18n';

export function ProviderSelection({
  isOpen = true,
  onClose,
  title = __('Bulk Translation', 'translatesense'),
  subtitle = __('Choose a translation provider', 'translatesense'),
  providers = [],
  selectedProvider = '',
  onSelectProvider,
  onBack,
  onStartTranslation,
  onViewError,
  startLabel = __('Start Bulk Translation', 'translatesense'),
  summaryContent = null,
  notices = null,
  radioName = 'ts_bulk_provider',
  isTranslating = false,
  docsName = 'bulk-translation-jobs',
  docsCampaign = 'bulk_translation',
}) {
  const selectedProviderObj = providers.find((p) => p.id === selectedProvider);
  const isProviderAvailable = Boolean(selectedProviderObj?.isAvailable);
  const isTranslateDisabled = !selectedProvider || !isProviderAvailable || isTranslating;

  const getDisableBtnTitle = () => {
    if (!selectedProvider) {
      return __('Please select a translation provider', 'translatesense');
    }
    if (!isProviderAvailable) {
      return __('Selected provider is not available', 'translatesense');
    }
    if (isTranslating) {
      return __('Translation is already in progress', 'translatesense');
    }
    return '';
  };

  return (
    <Modal
      isOpen={isOpen}
      onClose={onClose}
      className="ts-bulk-wizard-modal"
      dataStep={2}
      maxWidth="500px"
      header={
        <ModalHeader
          title={title}
          subtitle={subtitle}
          onClose={onClose}
          closeClass="ts-bulk-close"
          actions={
            docsName ? (
              <DocsLink docsName={docsName} utmCampaign={docsCampaign} />
            ) : null
          }
        />
      }
      footer={
        <ModalFooter align="right">
          <div style={{ display: 'flex', gap: '10px' }}>
            <Button variant="secondary" onClick={onBack}>
              {__('← Back', 'translatesense')}
            </Button>
            <Button
              variant="primary"
              onClick={onStartTranslation}
              disabled={isTranslateDisabled}
              title={getDisableBtnTitle()}
            >
              {startLabel}
            </Button>
          </div>
        </ModalFooter>
      }
    >
      {notices}
      {summaryContent}

      <div className="ts-provider-list" id="ts-bulk-provider-list">
        {providers.map((p) => (
          <ProviderCard
            key={p.id}
            provider={p}
            isSelected={selectedProvider === p.id}
            onSelect={onSelectProvider}
            onViewError={onViewError}
            name={radioName}
          />
        ))}
      </div>
    </Modal>
  );
}
