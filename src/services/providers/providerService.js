/**
 * Provider Service
 * Evaluates provider availability, status badges, and options
 */

import { getRegisteredProviders } from './providerRegistry';
import { __ } from '@wordpress/i18n';

/**
 * Get plugin localized configuration
 */
function getConfig() {
  if (typeof window === 'undefined') return {};
  return (
    window.TranslateSenseEditorData ||
    window.TranslateSenseBulkData ||
    window.TranslateSenseData ||
    {}
  );
}

/**
 * Check single provider status metadata
 */
export function getProviderMeta(id, config = getConfig()) {
  const enabledProviders = config.enabledProviders || {};
  const settingsUrl = config.settingsUrl || 'admin.php?page=translatesense&tab=settings';
  const connectorsUrl = config.connectorsUrl || 'options-connectors.php';

  if (
    enabledProviders &&
    typeof enabledProviders === 'object' &&
    !Array.isArray(enabledProviders) &&
    enabledProviders[id]
  ) {
    const meta = enabledProviders[id];
    const isConn = meta.isConnected !== false;
    const isCore = Boolean(meta.connectors);
    const isInstall = meta.isProviderInstall !== undefined ? Boolean(meta.isProviderInstall) : true;
    const isActive = meta.isProviderActive !== undefined ? Boolean(meta.isProviderActive) : true;

    return {
      isConnected: isConn,
      connectors: isCore,
      isProviderInstall: isInstall,
      isProviderActive: isActive,
      status: meta.status || '',
      reason: meta.reason || '',
      hasWpAi: meta.hasWpAi !== undefined ? Boolean(meta.hasWpAi) : undefined,
      hasApiKey: meta.hasApiKey !== undefined ? Boolean(meta.hasApiKey) : undefined,
      wpVersion: meta.wpVersion || '',
      minWpVersion: meta.minWpVersion || '',
      credentialsUrl: meta.credentialsUrl || '',
      targetUrl: id === 'claude' ? settingsUrl : isCore ? connectorsUrl : settingsUrl,
      settingsUrl,
      connectorsUrl,
    };
  }

  const isMissing =
    id === 'openai'
      ? !config.hasOpenAiKey
      : id === 'gemini'
        ? !config.hasGeminiKey
        : id === 'deepseek'
          ? !config.hasDeepSeekKey
          : id === 'claude';

  return {
    isConnected: !isMissing,
    connectors: id === 'claude',
    isProviderInstall: false,
    isProviderActive: false,
    status: id === 'claude' ? 'wp_version_unsupported' : '',
    reason: '',
    targetUrl: settingsUrl,
    settingsUrl,
    connectorsUrl,
  };
}

/**
 * Determine whether a provider executes in the browser and requires an active session.
 * Covers Chrome Built-in AI and Edge Built-in AI.
 *
 * @param {string|Object} providerOrId Provider object or provider ID.
 * @returns {boolean}
 */
export function isBrowserAiProvider(providerOrId) {
  if (!providerOrId) return false;

  if (typeof providerOrId === 'object') {
    if (providerOrId.category === 'browser' || providerOrId.category === 'external') {
      return true;
    }
    const id = providerOrId.id || '';
    return id === 'chrome_ai' || id === 'google_translate';
  }

  const id = String(providerOrId);
  if (id === 'chrome_ai' || id === 'google_translate') {
    return true;
  }

  const registered = getRegisteredProviders(false).find((provider) => provider.id === id);
  return Boolean(registered && (registered.category === 'browser' || registered.category === 'external'));
}

/**
 * Evaluates full provider list with support checks for language pair
 *
 * @param {string} [sourceLang='en']
 * @param {string} [targetLang='es']
 * @returns {Promise<Array<Object>>}
 */
export async function getEvaluatedProviders(sourceLang = 'en', targetLang = 'es') {
  const config = getConfig();
  let providers = getRegisteredProviders(true);
  if (providers.length === 0) {
    providers = getRegisteredProviders(false);
  }

  // Deep clone to avoid mutating registry
  const list = providers.map((p) => ({ ...p }));

  for (const p of list) {
    const isFrontend = isBrowserAiProvider(p);
    const statusMeta = getProviderMeta(p.id, config);
    p.statusMeta = statusMeta;

    if (isFrontend) {
      if (typeof p.checkAvailability === 'function') {
        try {
          p.isSupported = await p.checkAvailability(sourceLang, targetLang, true);
        } catch (e) {
          p.isSupported = { available: false, reason: e.message };
        }
      }
      p.isAvailable = !(p.isSupported && p.isSupported.available === false);
      if (p.id === 'google_translate') {
        p.badgeType = p.isAvailable ? 'ready' : 'error';
        p.badgeText = p.isAvailable ? __('Free Widget', 'translatesense') : __('View Error', 'translatesense');
      } else {
        p.badgeType = p.isAvailable ? 'on-device' : 'error';
        p.badgeText = p.isAvailable ? __('On-device', 'translatesense') : __('View Error', 'translatesense');
      }
    } else if (p.id === 'claude') {
      // Claude always uses the WordPress AI Connector and surfaces ONLY two primary error states
      // in the translation modal: missing API key or unavailable.
      if (statusMeta.status === 'ready' && statusMeta.isConnected) {
        p.isAvailable = true;
        p.badgeType = 'ready';
        p.badgeText = __('Available', 'translatesense');
        p.isSupported = { available: true };
      } else if (statusMeta.status === 'missing_api_key') {
        p.isAvailable = false;
        p.badgeType = 'error';
        p.badgeText = __('API Key Missing', 'translatesense');
        p.isSupported = {
          available: false,
          errorState: 'missing_api_key',
          title: __('Claude API Key Missing', 'translatesense'),
          message: __(
            'The Claude API key is missing. Please configure your Anthropic Claude credentials through the WordPress AI Connector.',
            'translatesense'
          ),
          actionUrl: statusMeta.settingsUrl,
          actionLabel: __('Open TranslateSense Settings', 'translatesense'),
        };
      } else {
        p.isAvailable = false;
        p.badgeType = 'error';
        p.badgeText = __('Unavailable', 'translatesense');
        p.isSupported = {
          available: false,
          errorState: 'unavailable',
          title: __('Claude Not Available', 'translatesense'),
          message: __(
            'Anthropic Claude is currently unavailable. Please check the TranslateSense dashboard settings for details.',
            'translatesense'
          ),
          actionUrl: statusMeta.settingsUrl,
          actionLabel: __('Open TranslateSense Settings', 'translatesense'),
        };
      }
    } else if (statusMeta.connectors && statusMeta.isProviderInstall) {
      if (!statusMeta.isProviderActive) {
        p.isAvailable = false;
        p.badgeType = 'action';
        p.badgeText = __('Activate Provider', 'translatesense');
        p.actionUrl = statusMeta.targetUrl;
      } else if (!statusMeta.isConnected) {
        p.isAvailable = false;
        p.badgeType = 'action';
        p.badgeText = __('API key required', 'translatesense');
        p.actionUrl = statusMeta.targetUrl;
      } else {
        p.isAvailable = true;
        p.badgeType = 'ready';
        p.badgeText = __('Available', 'translatesense');
      }
    } else {
      // Direct API
      if (!statusMeta.isConnected) {
        p.isAvailable = false;
        p.badgeType = 'action';
        p.badgeText = __('API key required', 'translatesense');
        p.actionUrl = statusMeta.targetUrl;
      } else {
        p.isAvailable = true;
        p.badgeType = 'ready';
        p.badgeText = __('Available', 'translatesense');
      }
    }
  }

  return list;
}

