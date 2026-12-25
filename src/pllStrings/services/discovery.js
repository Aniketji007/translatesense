/**
 * REST service for Polylang plugin/theme string discovery and registration.
 */

import { apiRequest } from '../../services/api/apiClient';
import { ENDPOINTS } from '../../services/api/endpoints';

/**
 * Fetch installed plugins and themes eligible for scanning.
 *
 * @param {AbortSignal} [signal]
 * @returns {Promise<{ plugins: Array, themes: Array }>}
 */
export async function fetchDiscoverySources(signal) {
  return await apiRequest(ENDPOINTS.PLL_STRINGS_DISCOVER_SOURCES, {
    method: 'GET',
    signal,
  });
}

/**
 * Scan one server-validated plugin or theme source (stateless; returns signed candidates).
 *
 * @param {Object} payload
 * @param {string} payload.sourceId
 * @param {AbortSignal} [signal]
 * @returns {Promise<{ source_id: string, source_name: string, files_scanned: number, truncated: boolean, warnings: string[], items: Array }>}
 */
export async function scanDiscoverySource({ sourceId }, signal) {
  return await apiRequest(ENDPOINTS.PLL_STRINGS_DISCOVER_SCAN, {
    method: 'POST',
    signal,
    data: {
      source_id: sourceId,
    },
  });
}

/**
 * Register selected HMAC-verified candidate items with Polylang.
 *
 * @param {Object} payload
 * @param {Array<{ source_id: string, source_slug: string, string: string, text_domain: string, is_js?: boolean, token: string }>} payload.items
 * @returns {Promise<{ registered: number, already_registered: number, skipped: number, failed: number }>}
 */
export async function registerDiscoveredStrings({ items }) {
  return await apiRequest(ENDPOINTS.PLL_STRINGS_DISCOVER_REGISTER, {
    method: 'POST',
    data: { items },
  });
}
