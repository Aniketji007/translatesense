/**
 * PostResultItem Component
 * Single post group card with accordion translation rows
 */

import { useState } from '@wordpress/element';
import { getLanguageFlag } from '../../utils/language';
import { getBulkItemLabels, getDisplayTitle } from '../utils/bulkFormatters';
import { __, _n, sprintf } from '@wordpress/i18n';

const escapeHtml = (str) =>
  String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');

const buildOutdatedDetailsHtml = (details, itemProUrl, editorType = '') => {
  const safeProUrl = itemProUrl ? escapeHtml(itemProUrl) : '';
  const normalizedEditor = String(editorType || '').toLowerCase();
  const isElementor = normalizedEditor === 'elementor';
  const isGutenberg = normalizedEditor === 'gutenberg';

  const proPhrase = safeProUrl
    ? `<a href="${safeProUrl}" target="_blank" rel="noopener noreferrer" class="ts-outdated-modal-link">${escapeHtml(__('Pro version', 'translatesense'))}</a>`
    : `<strong>${escapeHtml(__('Pro version', 'translatesense'))}</strong>`;

  const noticeText = sprintf(
    /* translators: %s: Linked or bold "Pro version" label. */
    __('Post is outdated. To translate this post again, you need the %s.', 'translatesense'),
    proPhrase
  );

  const d = details && typeof details === 'object' ? details : null;
  const rows = [];
  if (d) {
    const typeDefs = [
      {
        key: 'modified',
        label: isElementor
          ? __('Widgets Updated', 'translatesense')
          : isGutenberg
            ? __('Blocks Updated', 'translatesense')
            : __('Content Updated', 'translatesense'),
      },
      {
        key: 'added',
        label: isElementor
          ? __('Widgets Added', 'translatesense')
          : isGutenberg
            ? __('Blocks Added', 'translatesense')
            : __('Content Added', 'translatesense'),
      },
      {
        key: 'removed',
        label: isElementor
          ? __('Widgets Removed', 'translatesense')
          : isGutenberg
            ? __('Blocks Removed', 'translatesense')
            : __('Content Removed', 'translatesense'),
      },
      { key: 'title', label: __('Title', 'translatesense') },
      { key: 'excerpt', label: __('Excerpt', 'translatesense') },
      { key: 'post_name', label: __('Slug', 'translatesense') },
      { key: 'meta_fields', label: __('Custom Fields', 'translatesense') },
    ];
    typeDefs.forEach(({ key, label }) => {
      const count = Number(d[key]) || 0;
      if (count > 0) {
        rows.push(
          `<div class="ts-outdated-modal-row"><span>${escapeHtml(label)}</span><strong>${count}</strong></div>`
        );
      }
    });
  }

  const totalCount = d ? Number(d.total) || 0 : 0;
  const contentCount = d
    ? (Number(d.modified) || 0) + (Number(d.added) || 0) + (Number(d.removed) || 0)
    : 0;
  const isContentOnly = contentCount > 0 && contentCount === totalCount;
  const summaryHeadText =
    isContentOnly && isElementor
      ? sprintf(
          /* translators: %d: Number of outdated widgets found. */
          _n('%d content widget found for update', '%d content widgets found for update', contentCount, 'translatesense'),
          contentCount
        )
      : isContentOnly && isGutenberg
        ? sprintf(
            /* translators: %d: Number of outdated blocks found. */
            _n('%d content block found for update', '%d content blocks found for update', contentCount, 'translatesense'),
            contentCount
          )
        : sprintf(
            /* translators: %d: Total outdated changes count. */
            _n('%d outdated change detected', '%d outdated changes detected', totalCount, 'translatesense'),
            totalCount
          );

  const summaryHtml =
    rows.length > 0
      ? `<div class="ts-outdated-modal-summary">
          <div class="ts-outdated-modal-summary-head">
            <span>${escapeHtml(summaryHeadText)}</span>
          </div>
          <div class="ts-outdated-modal-list">${rows.join('')}</div>
        </div>`
      : '';

  return `<div class="ts-outdated-modal-notice">${noticeText}</div>${summaryHtml}`;
};

export function PostResultItem({
  postId,
  postData,
  allLanguages = [],
  isBackgroundMode = false,
  canSkip = false,
  activeBatchId = null,
  onSkipPost,
  onErrorDetail,
  itemMeta = {},
  proUrl = '',
}) {
  const [expanded, setExpanded] = useState(true);
  const { isTaxonomy, isMedia, singular: itemSingular, singularTitle: itemSingularTitle } = getBulkItemLabels(itemMeta);

  const {
    postTitle = `${itemSingularTitle} #${postId}`,
    translations = {},
    provider = '',
  } = postData;
  const transKeys = Object.keys(translations);

  let compCount = 0;
  let failCount = 0;
  let runCount = 0;
  let retryCount = 0;
  let pendCount = 0;
  let skipCount = 0;

  transKeys.forEach((langSlug) => {
    const t = translations[langSlug];
    if (t.status === 'completed' || t.status === 'already_exists') {
      compCount++;
    } else if (t.status === 'failed') {
      failCount++;
    } else if (t.status === 'skipped') {
      skipCount++;
    } else if (t.isRetrying) {
      retryCount++;
    } else if (t.status === 'running' || t.status === 'processing' || t.status === 'cancelling') {
      runCount++;
    } else {
      pendCount++;
    }
  });

  // Skip button strictly visible in background monitor mode for OpenAI/Gemini with pending/running/retrying items
  // AND only when progress session context allows skip (existing_queue sessions)
  const isEligibleProvider = ['openai', 'gemini', 'deepseek', 'claude'].includes(provider);
  const hasActiveJobs = runCount > 0 || pendCount > 0 || retryCount > 0;
  const showSkipBtn = Boolean(canSkip) && isBackgroundMode && isEligibleProvider && hasActiveJobs;

  const handleSkipClick = (e) => {
    e.stopPropagation();
    if (onSkipPost) {
      onSkipPost(postId, activeBatchId);
    }
  };

  return (
    <div className={`ts-post-group-card ${expanded ? 'expanded extended' : ''}`}>
      <div
        className="ts-post-group-header"
        onClick={() => setExpanded((prev) => !prev)}
      >
        <div className="ts-post-source-info">
          <div className="ts-post-icon-box">
            <span className={`dashicons ${isTaxonomy ? 'dashicons-tag' : isMedia ? 'dashicons-format-image' : 'dashicons-media-text'}`} />
          </div>
          <span className="ts-source-title-text">{postTitle}</span>
          <span className="ts-post-id-tag">#{postId}</span>
        </div>

        <div className="ts-post-header-right">
          {showSkipBtn && (
            <button
              type="button"
              className="ts-post-skip-btn button button-small"
              onClick={handleSkipClick}
              title={sprintf( /* translators: %s: Item singular. */ __('Skip remaining translations for this %s', 'translatesense'), itemSingular)}
            >
              {__('Skip Translations', 'translatesense')}
            </button>
          )}

          {retryCount > 0 && (
            <span className="ts-post-status-pill retrying">
              {sprintf(
                /* translators: %s: Number of retrying translations. */
                __('Retrying (%s)', 'translatesense'),
                retryCount
              )}
            </span>
          )}

          {failCount > 0 && (
            <span className="ts-post-status-pill failed">
              {sprintf(
                /* translators: %s: Number of failed translations. */
                __('Failed (%s)', 'translatesense'),
                failCount
              )}
            </span>
          )}

          {skipCount > 0 && skipCount + compCount === transKeys.length && compCount === 0 && (
            <span
              className={`ts-post-status-pill ${transKeys.every(
                (k) =>
                  translations[k]?.error === 'no_language' ||
                  translations[k]?.progressStatus === 'No Language'
              )
                ? 'no-language'
                : 'skipped'
                }`}
            >
              {transKeys.every(
                (k) =>
                  translations[k]?.error === 'no_language' ||
                  translations[k]?.progressStatus === 'No Language'
              )
                ? __('No Language', 'translatesense')
                : __('Skipped', 'translatesense')}
            </span>
          )}

          <span
            className={`ts-post-chevron dashicons ${expanded ? 'dashicons-arrow-up-alt2' : 'dashicons-arrow-down-alt2'
              }`}
          />
        </div>
      </div>

      {expanded && (
        <div className="ts-post-translations-list ts-translations-accordion-body">
          {transKeys.map((langSlug) => {
            const trans = translations[langSlug];
            const flagInfo = getLanguageFlag(langSlug, allLanguages);
            const displayTitle = getDisplayTitle(trans, postTitle, postId, itemSingularTitle);
            const isDone =
              trans.status === 'completed' ||
              (trans.status === 'already_exists' && !trans.error);
            const isFail = trans.status === 'failed';
            const isSkipped = trans.status === 'skipped';
            const isCancelling = trans.status === 'cancelling';
            const isRetrying = Boolean(trans.isRetrying);
            const isRetryRunning = isRetrying && trans.retryState === 'running';
            const isRunning = !isRetrying && (trans.status === 'running' || trans.status === 'processing');

            const editUrl = trans.editUrl && '' !== trans.editUrl ? trans.editUrl : '';
            const viewUrl = trans.viewUrl && '' !== trans.viewUrl ? trans.viewUrl : ''

            const isUnsupported =
              trans.error &&
              trans.error.toLowerCase().includes('not supported');
            const failText = isUnsupported ? __('Language not supported', 'translatesense') : __('Failed', 'translatesense');

            return (
              <div key={langSlug} className={`ts-translation-item ${isRetrying ? 'retrying' : trans.status}`}>
                <div className="ts-trans-lang-col">
                  {flagInfo.hasFlag ? (
                    <img src={flagInfo.flagUrl} alt="" className="ts-lang-flag-img" />
                  ) : null}
                  <span className="ts-trans-lang-code">{flagInfo.code}</span>
                </div>

                <div className="ts-trans-title-col">
                  <span className="ts-trans-title-text" title={displayTitle}>
                    {displayTitle}
                  </span>
                </div>

                <div className="ts-trans-status-col">
                  {trans.status === 'already_exists' ? (
                    trans.error ? (
                      <button
                        type="button"
                        className="ts-row-status already-exists ts-error-detail-btn"
                        onClick={() =>
                          onErrorDetail &&
                          onErrorDetail({
                            title: sprintf( /* translators: %1$s: Name, %2$s: Code. */ __('%1$s (%2$s) — Already Exists', 'translatesense'), flagInfo.name, flagInfo.code),
                            message: trans.error,
                            icon: flagInfo.hasFlag ? (
                              <img src={flagInfo.flagUrl} alt="" className="ts-lang-flag-img" />
                            ) : null
                          })
                        }
                        title={__('Click to view details', 'translatesense')}
                      >
                        <span className="dashicons dashicons-warning" /> {__('Already exist In Trash', 'translatesense')}
                      </button>
                    ) : trans.isOutdated ? (
                      <button
                        type="button"
                        className="ts-row-status outdated ts-error-detail-btn"
                        onClick={() =>
                          onErrorDetail &&
                          onErrorDetail({
                            type: 'outdated',
                            title: sprintf(
                              /* translators: %1$s: Language name, %2$s: Language code. */
                              __('%1$s (%2$s) — Translation Outdated', 'translatesense'),
                              flagInfo.name,
                              flagInfo.code
                            ),
                            subtitle: displayTitle || postTitle,
                            reasonHTML: buildOutdatedDetailsHtml(trans.outdatedDetails, trans.proUrl || proUrl, trans.editorType || ''),
                            actionUrl: trans.proUrl || proUrl,
                            actionLabel: __('Buy Pro', 'translatesense'),
                            icon: flagInfo.hasFlag ? (
                              <img src={flagInfo.flagUrl} alt="" className="ts-lang-flag-img" />
                            ) : (
                              'dashicons-update'
                            ),
                          })
                        }
                        title={__('Click to view outdated details', 'translatesense')}
                      >
                        <span className="dashicons dashicons-update" /> {__('Translation Outdated', 'translatesense')}
                      </button>
                    ) : (
                      <span className="ts-row-status already-exists">
                        <span className="dashicons dashicons-yes-alt" /> {__('Already exist', 'translatesense')}
                      </span>
                    )
                  ) : trans.status === 'completed' ? (
                    <span className="ts-row-status completed">
                      <span className="dashicons dashicons-yes-alt" /> {__('Completed', 'translatesense')}
                    </span>
                  ) : isSkipped ? (
                    trans.error === 'no_language' || trans.progressStatus === 'No Language' ? (
                      <button
                        type="button"
                        className="ts-row-status failed ts-error-detail-btn"
                        onClick={() => {
                          const targetLabel = (itemSingular || 'item').toLowerCase();
                          const capitalizedTarget = itemSingularTitle || (targetLabel.charAt(0).toUpperCase() + targetLabel.slice(1));
                          const sourceUrl = trans.sourceEditUrl || postData.sourceEditUrl || editUrl || '';
                          if (onErrorDetail) {
                            onErrorDetail({
                              type: 'no_language',
                              title: __('Language Not Assigned', 'translatesense'),
                              subtitle: `${flagInfo.name} (${flagInfo.code}) — ${displayTitle || postTitle}`,
                              heading: sprintf( /* translators: 1: Target label, 2: Plugin brand name. */ __('This %1$s doesn\'t have a language assigned in %2$s.', 'translatesense'), targetLabel, 'Polylang'),
                              message: __('Assign a language before translating it. Open the editor to select the default language or choose another language.', 'translatesense'),
                              stepTip: __('After assigning a language, click Translate Again in the progress modal to translate only failed items.', 'translatesense'),
                              actionUrl: sourceUrl,
                              actionLabel: sprintf( /* translators: %s: Capitalized target. */ __('Edit %s', 'translatesense'), capitalizedTarget),
                              icon: 'dashicons-warning',
                            });
                          }
                        }}
                        title={__('Click to view details and assign a language', 'translatesense')}
                      >
                        <span className="dashicons dashicons-warning" /> {__('No Language', 'translatesense')}
                      </button>
                    ) : (
                      <span className="ts-row-status skipped">
                        {__('Skipped', 'translatesense')}
                      </span>
                    )
                  ) : isCancelling ? (
                    <span className="ts-row-status cancelling">
                      <span className="ts-spinner-circle" /> {__('Cancelling...', 'translatesense')}
                    </span>
                  ) : isFail ? (
                    <button
                      type="button"
                      className="ts-row-status failed ts-error-detail-btn"
                      onClick={() =>
                        onErrorDetail &&
                        onErrorDetail({
                          title: sprintf( /* translators: %1$s: Name, %2$s: Code. */ __('%1$s (%2$s) Error', 'translatesense'), flagInfo.name, flagInfo.code),
                          message: trans.error || __('Translation failed.', 'translatesense'),
                          errorObj: trans.errorObj,
                        })
                      }
                      title={__('Click to view error details', 'translatesense')}
                    >
                      <span className="dashicons dashicons-dismiss" /> {failText}
                    </button>
                  ) : isRetrying ? (
                    <span className="ts-retry-status-wrap">
                      <span
                        className={`ts-row-status retrying ${isRetryRunning ? 'is-running' : 'is-scheduled'}`}
                        title={
                          trans.progressStatus ||
                          (isRetryRunning
                            ? __('Retry attempt in progress...', 'translatesense')
                            : __('Request failed. Retrying...', 'translatesense'))
                        }
                      >
                        <span className="ts-spinner-circle" />
                        <span className="ts-translating-label">
                          {trans.retryMax > 0
                            ? sprintf(
                              /* translators: 1: Current retry attempt, 2: Maximum retry attempts. */
                              __('Retrying %1$d/%2$d', 'translatesense'),
                              trans.retryAttempt || 1,
                              trans.retryMax
                            )
                            : __('Retrying', 'translatesense')}
                        </span>
                      </span>
                      <button
                        type="button"
                        className="ts-row-status warning"
                        onClick={() =>
                          onErrorDetail &&
                          onErrorDetail({
                            type: 'error',
                            title: sprintf(
                              /* translators: %1$s: Language name, %2$s: Language code. */
                              __('%1$s (%2$s) — Retry Reason', 'translatesense'),
                              flagInfo.name,
                              flagInfo.code
                            ),
                            subtitle: displayTitle || postTitle,
                            heading: trans.retryMax > 0
                              ? sprintf(
                                /* translators: 1: Current retry attempt, 2: Maximum retry attempts, 3: Retry status message. */
                                __('Attempt %1$d of %2$d — %3$s', 'translatesense'),
                                trans.retryAttempt || 1,
                                trans.retryMax,
                                trans.progressStatus ||
                                (isRetryRunning
                                  ? __('Retry attempt in progress...', 'translatesense')
                                  : __('Request failed. Retrying...', 'translatesense'))
                              )
                              : (trans.progressStatus ||
                                (isRetryRunning
                                  ? __('Retry attempt in progress...', 'translatesense')
                                  : __('Request failed. Retrying...', 'translatesense'))),
                            message:
                              trans.error ||
                              __('The previous translation request failed and has been scheduled for automatic retry.', 'translatesense'),
                            icon: 'dashicons-update',
                          })
                        }
                        title={__('Click to view why this job is retrying', 'translatesense')}
                      >
                        <span className="dashicons dashicons-info-outline" /> {__('View Retry Reason', 'translatesense')}
                      </button>
                    </span>
                  ) : isRunning ? (
                    <span className="ts-row-status translating">
                      <span className="ts-spinner-circle" />
                      <span className="ts-translating-label">{__('Translating', 'translatesense')}</span>
                      <span className="ts-ellipsis-dots">
                        <span className="ts-dot" />
                        <span className="ts-dot" />
                        <span className="ts-dot" />
                      </span>
                    </span>
                  ) : (
                    <span className="ts-row-status pending">
                      <span className="dashicons dashicons-clock" /> {__('Pending...', 'translatesense')}
                    </span>
                  )}
                </div>

                <div className="ts-trans-actions-col">
                  {isDone ? (
                    <>
                      {viewUrl && viewUrl !== '#' && (
                        <a
                          href={viewUrl}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="ts-row-action-btn view"
                          title={sprintf( /* translators: %s: Item singular. */ __('View translated %s on site', 'translatesense'), itemSingular)}
                        >
                          <span className="dashicons dashicons-visibility" /> {__('View', 'translatesense')}
                        </a>
                      )}
                      {trans.isOutdated && (trans.proUrl || proUrl) && (
                        <a
                          href={trans.proUrl || proUrl}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="ts-row-action-btn pro"
                          title={__('Upgrade to Pro to retranslate this post', 'translatesense')}
                        >
                          {__('Buy Pro', 'translatesense')}
                        </a>
                      )}
                      {editUrl && editUrl !== '#' && (
                        <a
                          href={editUrl}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="ts-row-action-btn edit"
                          title={sprintf( /* translators: %s: Item singular. */ __('Edit translated %s', 'translatesense'), itemSingular)}
                        >
                          <span className="dashicons dashicons-edit" /> {__('Edit', 'translatesense')}
                        </a>
                      )}
                    </>
                  ) : isSkipped && (trans.error === 'no_language' || trans.progressStatus === 'No Language') ? (
                    trans.sourceEditUrl || postData.sourceEditUrl ? (
                      <a
                        href={trans.sourceEditUrl || postData.sourceEditUrl}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="ts-row-action-btn edit"
                        title={sprintf( /* translators: %s: Item singular. */ __('Edit source %s to assign language', 'translatesense'), itemSingular)}
                      >
                        <span className="dashicons dashicons-edit" /> {__('Edit', 'translatesense')}
                      </a>
                    ) : null
                  ) : !isFail && !isSkipped ? (
                    <>
                      <span className="ts-row-action-btn view disabled">
                        <span className="dashicons dashicons-visibility" /> {__('View', 'translatesense')}
                      </span>
                      <span className="ts-row-action-btn edit disabled">
                        <span className="dashicons dashicons-edit" /> {__('Edit', 'translatesense')}
                      </span>
                    </>
                  ) : null}
                </div>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}

