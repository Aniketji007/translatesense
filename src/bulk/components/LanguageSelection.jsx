/**
 * LanguageSelection Component (Bulk Step 1 Modal)
 */

import { Modal, ModalHeader, ModalFooter } from '../../components/Modal';
import { Button } from '../../components/Button';
import { LanguageSelector } from '../../components/LanguageSelector';
import { BulkNotices } from './BulkNotices';
import { getBulkItemLabels } from '../utils/bulkFormatters';
import { __, _n, sprintf } from '@wordpress/i18n';

import { createInterpolateElement } from '@wordpress/element';
export function LanguageSelection({
  isOpen = true,
  onClose,
  postIds = [],
  allLanguages = [],
  selectedLanguages = [],
  onLanguagesChange,
  onNext,
  activeBatches = [],
  onShowRunning,
  itemMeta = {},
}) {
  const postsCount = postIds.length;
  const { singular: itemSingular, plural: itemPlural } = getBulkItemLabels(itemMeta);

  const localizedData =
    (typeof window !== 'undefined' &&
      (window.TranslateSenseBulkData ||
        window.TranslateSenseEditorData ||
        window.TranslateSenseData)) ||
    {};

  return (
    <Modal
      isOpen={isOpen}
      onClose={onClose}
      className="ts-bulk-wizard-modal"
      dataStep={1}
      header={
        <ModalHeader
          title={ __( 'Bulk Translation', 'translatesense' ) }
          subtitle={ __( 'Fast & Accurate Multi-Language Content Localizer', 'translatesense' ) }
          onClose={onClose}
          closeClass="ts-bulk-close"
        />
      }
      footer={
        <ModalFooter align="right">
          <Button
            variant="primary"
            disabled={selectedLanguages.length === 0}
            title={ __( 'Select at least one target language', 'translatesense' ) }
            onClick={onNext}
          >
            { __( 'Next: Choose Provider →', 'translatesense' ) }
          </Button>
        </ModalFooter>
      }
    >
      <BulkNotices
        activeBatches={activeBatches}
        onShowRunning={onShowRunning}
        isCustomFieldsSyncEnabled={Boolean(localizedData.isCustomFieldsSyncEnabled)}
      />

      <div className="ts-lang-info-banner">
        <span className="ts-info-icon" aria-hidden="true">ℹ️</span>
        <span>
          {createInterpolateElement(
            sprintf(
              /* translators: %s: Number of items followed by the item type. */
              __( 'Targeting <strong>%s</strong>. Choose target language(s) to translate into:', 'translatesense' ),
              sprintf(
                /* translators: 1: Number of items, 2: Item type label. */
                _n( '%1$s %2$s', '%1$s %2$s', postsCount, 'translatesense' ),
                postsCount,
                postsCount === 1 ? itemSingular : itemPlural
              )
            ),
            { strong: <strong className="ts-highlight-tag" /> }
          )}
        </span>
      </div>

      <LanguageSelector
        languages={allLanguages}
        selectedLanguages={selectedLanguages}
        onChange={onLanguagesChange}
      />
    </Modal>
  );
}

