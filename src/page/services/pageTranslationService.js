/**
 * Page Editor Translation Service
 */

import { apiRequest } from '../../services/api/apiClient';
import { ENDPOINTS } from '../../services/api/endpoints';

/**
 * Extract translatable strings from post content
 */
export async function extractPostStrings(postId, builder, targetLang, options = {}) {
  const data = {
    post_id: Number(postId),
    builder,
    target_lang: targetLang,
    include_taxonomies: false,
  };

  if (options.changedOnly) {
    data.changed_only = true;
    data.target_post_id = Number(options.targetPostId || 0);
  }

  return await apiRequest(ENDPOINTS.EXTRACT_STRINGS, {
    method: 'POST',
    data,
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

