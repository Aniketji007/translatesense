/**
 * Server-side Translation Service
 */

import { apiRequest } from '../api/apiClient';
import { ENDPOINTS } from '../api/endpoints';

/**
 * Extract translatable strings from post
 * @param {number} postId
 * @param {string} [builder]
 * @param {string} [targetLang]
 * @returns {Promise<{ success: boolean, strings: Array }>}
 */
export async function extractStrings(postId, builder = '', targetLang = '', options = {}) {
  const {
    type = 'post',
    subtype = '',
    includeTaxonomies = true,
    signal,
  } = options || {};

  return await apiRequest(ENDPOINTS.EXTRACT_STRINGS, {
    method: 'POST',
    signal,
    data: {
      post_id: Number(postId),
      builder,
      target_lang: targetLang,
      type,
      subtype,
      include_taxonomies: Boolean(includeTaxonomies),
    },
  });
}

/**
 * Create or save translated post on server
 * @param {Object} payload
 * @param {Object} [options={}]
 * @returns {Promise<{ success: boolean, target_post_id: number, edit_url: string, translated_title: string }>}
 */
export async function translatePost(payload, options = {}) {
  return await apiRequest(ENDPOINTS.TRANSLATE_POST, {
    method: 'POST',
    signal: options?.signal,
    data: payload,
  });
}

