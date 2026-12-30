/**
 * StringScopeModal Component
 * Initial step modal for choosing which Polylang strings scope to translate.
 */

import { __ } from '@wordpress/i18n';
import { Modal, ModalHeader, ModalFooter } from '../../../components/Modal';
import { Button } from '../../../components/Button';
import { DocsLink } from '../../../utils/DocsLink';

export function StringScopeModal({
  isOpen = true,
  scope = 'missing_all',
  options = [],
  onScopeChange,
  onNext,
  onClose,
}) {
  return (
    <Modal
      isOpen={isOpen}
      onClose={onClose}
      maxWidth="620px"
      className="ts-pll-strings-modal ts-pll-scope-modal"
      header={
        <ModalHeader
          title={__('Translate Polylang Strings', 'translatesense')}
          subtitle={__('Choose which strings you want to translate.', 'translatesense')}
          onClose={onClose}
          actions={
            <DocsLink
              docsName="translate-registered-plugin-theme-strings"
              utmCampaign="string_translation"
            />
          }
        />
      }
      footer={
        <ModalFooter align="right">
          <div className="ts-pll-actions">
            <Button variant="secondary" onClick={onClose}>
              {__('Cancel', 'translatesense')}
            </Button>
            <Button variant="primary" onClick={onNext}>
              {__('Next →', 'translatesense')}
            </Button>
          </div>
        </ModalFooter>
      }
    >
      <div
        className="ts-pll-mode-options"
        role="radiogroup"
        aria-label={__('Translation scope', 'translatesense')}
      >
        {options.map((option) => (
          <label
            key={option.value}
            className={`ts-pll-mode-card ${scope === option.value ? 'is-selected' : ''}`}
          >
            <input
              type="radio"
              name="ts_pll_translation_scope"
              value={option.value}
              checked={scope === option.value}
              onChange={() => onScopeChange && onScopeChange(option.value)}
            />
            <span className="ts-pll-mode-copy">
              <strong>{option.label}</strong>
              <small>{option.description}</small>
            </span>
          </label>
        ))}
      </div>
    </Modal>
  );
}
