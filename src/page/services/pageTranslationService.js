/**
 * Page Editor Translation Service
 */

import { apiRequest } from '../../services/api/apiClient';
import { ENDPOINTS } from '../../services/api/endpoints';

/**
 * Extract translatable strings from post content
 */
export async function extractPostStrings(postId, builder, targetLang) {
  return await apiRequest(ENDPOINTS.EXTRACT_STRINGS, {
    method: 'POST',
    data: {
      post_id: Number(postId),
      builder,
      target_lang: targetLang,
      include_taxonomies: false,
    },
  });
}

/**
 * Fetch cached/lazy re-translation change counts for a target post (no source strings returned).
 */
export async function getRetranslateStatus(targetPostId, sourcePostId = 0) {
  const params = new URLSearchParams({
    target_post_id: String(Number(targetPostId || 0)),
  });
  if (Number(sourcePostId) > 0) {
    params.set('source_post_id', String(Number(sourcePostId)));
  }

  return await apiRequest(`${ENDPOINTS.RE_TRANSLATE_STATUS}?${params.toString()}`, {
    method: 'GET',
  });
}

/**
 * Save mark-translated status and statistics to WordPress
 */
export async function markPostTranslated(payload) {
  return await apiRequest(ENDPOINTS.MARK_TRANSLATED, {
    method: 'POST',
    data: payload,
  });
}

