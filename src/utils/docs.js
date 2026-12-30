/**
 * Centralized documentation URL builder backed by localized `docsUrl`
 * (defaults to `https://docs.dragwyb.com/`) and documentation slugs.
 */

import { addUtm } from './url';

const DEFAULT_DOCS_BASE_URL = 'https://docs.dragwyb.com/';

/**
 * Documentation URL slugs for supported translation providers.
 */
export const PROVIDER_DOCS_MAP = {
  openai: 'translatesense-connect-openai',
  gemini: 'translatesense-connect-google-gemini',
  google: 'translatesense-connect-google-gemini',
  deepseek: 'connect-deepseek',
  claude: 'connect-claude-wordpress-ai-connectors',
  anthropic: 'connect-claude-wordpress-ai-connectors',
  google_translate: 'use-google-translate',
  chrome_ai: 'use-built-in-ai-translation',
};

function getDocsBaseUrl() {
  if (typeof window === 'undefined') {
    return DEFAULT_DOCS_BASE_URL;
  }

  const candidate =
    (window.TranslateSenseData && window.TranslateSenseData.docsUrl) ||
    (window.TranslateSenseEditorData && window.TranslateSenseEditorData.docsUrl) ||
    (window.TranslateSenseBulkData && window.TranslateSenseBulkData.docsUrl) ||
    DEFAULT_DOCS_BASE_URL;

  const trimmed = typeof candidate === 'string' ? candidate.trim() : '';
  if (!isValidHttpUrl(trimmed)) {
    return DEFAULT_DOCS_BASE_URL;
  }

  return trimmed.endsWith('/') ? trimmed : `${trimmed}/`;
}

function normalizeSlug(value) {
  return String(value || '')
    .trim()
    .replace(/^\/+|\/+$/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');
}

function isValidHttpUrl(url) {
  if (typeof url !== 'string' || !url.trim()) {
    return false;
  }
  try {
    const parsed = new URL(url.trim());
    return parsed.protocol === 'http:' || parsed.protocol === 'https:';
  } catch {
    return false;
  }
}

/**
 * Build a documentation URL with UTM parameters from a documentation slug.
 *
 * @param {string} docsName    Documentation URL slug (e.g. `translate-registered-plugin-theme-strings`).
 * @param {string} utmSource   UTM source (`utm_source`).
 * @param {string} utmMedium   UTM medium (`utm_medium`).
 * @param {string} utmCampaign UTM campaign (`utm_campaign`).
 * @return {string} Resolved URL or empty string when the slug is empty/invalid.
 */
export function getDocsUrl(
  docsName,
  utmSource = 'translatesense',
  utmMedium = 'plugin_ui',
  utmCampaign = 'general'
) {
  const slug = normalizeSlug(docsName);
  if (!slug) {
    return '';
  }

  const url = `${getDocsBaseUrl()}${slug}/`;
  if (!isValidHttpUrl(url)) {
    return '';
  }

  return addUtm(url, utmSource, utmMedium, utmCampaign);
}

/**
 * Return the documentation slug for a provider ID.
 *
 * @param {string} providerId Provider slug.
 * @return {string} Documentation slug or empty string when unmapped.
 */
export function getProviderDocsName(providerId) {
  const key = typeof providerId === 'string' ? providerId.trim().toLowerCase() : '';
  return PROVIDER_DOCS_MAP[key] || '';
}
