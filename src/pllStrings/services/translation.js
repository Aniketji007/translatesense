/**
 * REST service for Polylang existing string retrieval, translation, and saving.
 */

import { apiRequest } from '../../services/api/apiClient';
import { ENDPOINTS } from '../../services/api/endpoints';

/**
 * Retrieve registered Polylang strings and existing translations by scope from the backend.
 *
 * @param {Object} payload
 * @param {'all'|'missing_all'|'current_page'|'missing_current_page'} payload.scope
 * @param {string[]} payload.targetLanguages
 * @param {Object} [payload.pageParams={}]
 * @param {AbortSignal} [signal]
 * @returns {Promise<{ scope: string, strings: Object, languages: Object, meta: Object, total_strings: number, missing_pairs: number }>}
 */
export async function retrievePolylangStrings(
  { scope, targetLanguages, pageParams = {} },
  signal
) {
  return await apiRequest(ENDPOINTS.PLL_STRINGS_RETRIEVE, {
    method: 'POST',
    signal,
    data: {
      scope,
      target_languages: targetLanguages,
      page_params: pageParams,
    },
  });
}

/**
 * Translate a batch of registered Polylang string keys on the server (OpenAI / Gemini).
 *
 * @param {Object} payload
 * @param {string[]} payload.keys
 * @param {string} payload.targetLang
 * @param {string} payload.sourceLang
 * @param {string} payload.provider
 * @param {AbortSignal} [signal]
 * @returns {Promise<{ results: Object }>}
 */
export async function translateServerStrings(
  { keys, targetLang, sourceLang, provider },
  signal
) {
  return await apiRequest(ENDPOINTS.PLL_STRINGS_TRANSLATE, {
    method: 'POST',
    signal,
    data: {
      keys,
      target_lang: targetLang,
      source_lang: sourceLang,
      provider,
    },
  });
}

/**
 * Save edited Polylang string translations via the backend PLL_MO endpoint.
 *
 * @param {Object} translations Map of { [langSlug]: { [stringKey]: value } }
 * @returns {Promise<{ saved_count: number, failed_count: number, results: Object }>}
 */
export async function savePolylangStrings(translations) {
  return await apiRequest(ENDPOINTS.PLL_STRINGS_SAVE, {
    method: 'POST',
    data: { translations },
  });
}
