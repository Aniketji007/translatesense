/**
 * LanguageSelection Component (Compact Step 1 Modal)
 * Shared reusable language selection step for Bulk Translation and Polylang Strings.
 */

import { Modal, ModalHeader, ModalFooter } from '../Modal';
import { Button } from '../Button';
import { LanguageSelector } from './LanguageSelector';
import { DocsLink } from '../../utils/DocsLink';
import { __ } from '@wordpress/i18n';

export function LanguageSelection({
  isOpen = true,
  onClose,
  title = __('Bulk Translation', 'translatesense'),
  subtitle = __('Fast & Accurate Multi-Language Content Localizer', 'translatesense'),
  allLanguages = [],
  selectedLanguages = [],
  onLanguagesChange,
  onNext,
  nextLabel = __('Next: Choose Provider →', 'translatesense'),
  notices = null,
  infoBanner = null,
  docsName = 'bulk-translation-jobs',
  docsCampaign = 'bulk_translation',
}) {
  return (
    <Modal
      isOpen={isOpen}
      onClose={onClose}
      className="ts-bulk-wizard-modal"
      dataStep={1}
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
          <Button
            variant="primary"
            disabled={selectedLanguages.length === 0}
            title={__('Select at least one target language', 'translatesense')}
            onClick={onNext}
          >
            {nextLabel}
          </Button>
        </ModalFooter>
      }
    >
      {notices}
      {infoBanner}

      <LanguageSelector
        languages={allLanguages}
        selectedLanguages={selectedLanguages}
        onChange={onLanguagesChange}
      />
    </Modal>
  );
}
