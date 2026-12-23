/**
 * UnifiedBulkSelection Component
 * Thin wrapper around the shared TranslationSelectionModal for Bulk Translation.
 */

import { TranslationSelectionModal } from '../../components/TranslationSelectionModal';
import { BulkNotices } from './BulkNotices';
import { getBulkItemLabels } from '../utils/bulkFormatters';
import { __, sprintf } from '@wordpress/i18n';

export function UnifiedBulkSelection({
  isOpen = true,
  onClose,
  postIds = [],
  allLanguages = [],
  selectedLanguages = [],
  onLanguagesChange,
  providers = [],
  selectedProvider = '',
  onSelectProvider,
  onStartTranslation,
  onViewError,
  activeBatches = [],
  onShowRunning,
  isTranslating = false,
  itemMeta = {},
}) {
  const { plural: itemPlural, pluralTitle: itemPluralTitle } = getBulkItemLabels(itemMeta);

  const localizedData =
    (typeof window !== 'undefined' &&
      (window.TranslateSenseBulkData ||
        window.TranslateSenseEditorData ||
        window.TranslateSenseData)) ||
    {};

  return (
    <TranslationSelectionModal
      isOpen={isOpen}
      onClose={onClose}
      title={__('Bulk Translation', 'translatesense')}
      subtitle={sprintf(
        /* translators: %s: Item plural. */
        __('Translate multiple %s into one or more languages using AI.', 'translatesense'),
        itemPlural
      )}
      startLabel={__('Start Bulk Translation', 'translatesense')}
      itemCount={postIds.length}
      itemLabel={itemPluralTitle}
      jobsLabel={__('Translation Jobs', 'translatesense')}
      allLanguages={allLanguages}
      selectedLanguages={selectedLanguages}
      onLanguagesChange={onLanguagesChange}
      providers={providers}
      selectedProvider={selectedProvider}
      onSelectProvider={onSelectProvider}
      onStartTranslation={onStartTranslation}
      onViewError={onViewError}
      isTranslating={isTranslating}
      defaultLanguage={localizedData.defaultLanguage || ''}
      notices={
        <BulkNotices
          activeBatches={activeBatches}
          onShowRunning={onShowRunning}
          isCustomFieldsSyncEnabled={Boolean(localizedData.isCustomFieldsSyncEnabled)}
        />
      }
    />
  );
}
