/**
 * SettingsTab Component - General Settings Panel
 */

import { useState, useEffect } from '@wordpress/element';
import { DashboardIcons } from './DashboardIcons';
import { DocsLink } from '../../utils/DocsLink';
import { getProviderDocsName } from '../../utils/docs';
import { __, sprintf } from '@wordpress/i18n';

const DEFAULT_PERFORMANCE_SETTINGS = {
  response_timeout: 60,
  max_tokens: 500,
  temperature: 0.2,
};

const isMaskedApiKey = (val) => typeof val === 'string' && val.includes('•');

const getInlineKeyValidation = (providerId, rawValue, serverError, isTouched) => {
  if (serverError) return serverError;
  if (!isTouched || typeof rawValue !== 'string') return '';
  const trimmed = rawValue.trim();
  if (!trimmed || isMaskedApiKey(trimmed)) return '';
  if (/\s/.test(trimmed)) {
    return __('API key cannot contain spaces.', 'translatesense');
  }
  if (providerId === 'openai' && (!trimmed.startsWith('sk-') || trimmed.length < 15)) {
    return __('Invalid OpenAI API key format. Keys should start with "sk-".', 'translatesense');
  }
  if (providerId === 'deepseek' && (!trimmed.startsWith('sk-') || trimmed.length < 15)) {
    return __('Invalid DeepSeek API key format. Keys should start with "sk-".', 'translatesense');
  }
  if (providerId === 'gemini' && trimmed.length < 20) {
    return __('Invalid Gemini API key format. Please enter a complete key.', 'translatesense');
  }
  return '';
};

export function SettingsTab({
  settings,
  setSettings,
  languages = {},
  showNotice,
  activeProviders = {},
  connectorsUrl = 'options-connectors.php',
  providerModels = {},
  apiKeyErrors = {},
  onClearApiKeyError,
}) {
  const [keyVisibility, setKeyVisibility] = useState({});
  const [touchedKeys, setTouchedKeys] = useState({});
  const enabledProviders = settings.enabled_providers || ['chrome_ai', 'google_translate', 'openai', 'gemini', 'deepseek', 'claude'];

  useEffect(() => {
    if (typeof window === 'undefined' || !window.location.hash) {
      return;
    }
    const targetId = decodeURIComponent(window.location.hash.slice(1));
    if (!targetId) {
      return;
    }
    const targetEl = document.getElementById(targetId);
    if (!targetEl) {
      return;
    }

    targetEl.classList.add('is-highlighted');
    targetEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
    window.history.replaceState(null, '', window.location.pathname + window.location.search);

    return () => {
      targetEl.classList.remove('is-highlighted');
    };
  }, []);
  const currentDefaultProvider = settings.provider || '';

  const getProviderStatus = (id) => {
    if (activeProviders && typeof activeProviders === 'object' && activeProviders[id]) {
      const meta = activeProviders[id];
      return {
        isConnected: meta.isConnected !== false,
        connectors: Boolean(meta.connectors),
        isProviderInstall: meta.isProviderInstall !== undefined ? Boolean(meta.isProviderInstall) : true,
        isProviderActive: meta.isProviderActive !== undefined ? Boolean(meta.isProviderActive) : true,
        status: meta.status || '',
        reason: meta.reason || '',
        hasWpAi: meta.hasWpAi !== undefined ? Boolean(meta.hasWpAi) : undefined,
        hasApiKey: meta.hasApiKey !== undefined ? Boolean(meta.hasApiKey) : undefined,
        wpVersion: meta.wpVersion || '',
        minWpVersion: meta.minWpVersion || '7.0',
        credentialsUrl: meta.credentialsUrl || 'https://platform.claude.com/settings/keys',
      };
    }
    const isKeyConfigured =
      id === 'openai'
        ? Boolean(typeof settings.openai_api_key === 'string' ? settings.openai_api_key.trim() : settings.openai_api_key)
        : id === 'gemini'
          ? Boolean(typeof settings.gemini_api_key === 'string' ? settings.gemini_api_key.trim() : settings.gemini_api_key)
          : id === 'deepseek'
            ? Boolean(typeof settings.deepseek_api_key === 'string' ? settings.deepseek_api_key.trim() : settings.deepseek_api_key)
            : id !== 'claude';
    return {
      isConnected: isKeyConfigured,
      connectors: id === 'claude',
      isProviderInstall: false,
      isProviderActive: false,
      status: id === 'claude' ? 'wp_version_unsupported' : '',
      reason: '',
      minWpVersion: '7.0',
      wpVersion: '',
      credentialsUrl: id === 'claude' ? 'https://platform.claude.com/settings/keys' : '',
    };
  };

  const openAiStatus = getProviderStatus('openai');
  const geminiStatus = getProviderStatus('gemini');
  const deepSeekStatus = getProviderStatus('deepseek');
  const claudeStatus = getProviderStatus('claude');

  const defaultOpenAiModels = [
    { id: 'gpt-6-luna', name: sprintf('%s ( %s )', 'gpt-6-luna', __('Fast & Cost-Effective', 'translatesense')) },
    { id: 'gpt-4o', name: sprintf('%s ( %s )', 'gpt-4o', __('Flagship Reasoning', 'translatesense')) },
    { id: 'gpt-3.5-turbo', name: sprintf('%s ( %s )', 'gpt-3.5-turbo', __('Legacy', 'translatesense')) },
  ];
  const defaultGeminiModels = [
    { id: 'gemini-2.0-flash', name: sprintf('%s ( %s )', 'gemini-2.0-flash', __('High Speed & Quality', 'translatesense')) },
    { id: 'gemini-1.5-flash', name: sprintf('%s ( %s )', 'gemini-1.5-flash', __('Fast & Efficient', 'translatesense')) },
    { id: 'gemini-1.5-pro', name: sprintf('%s ( %s )', 'gemini-1.5-pro', __('Deep Context', 'translatesense')) },
  ];
  const defaultDeepSeekModels = [
    { id: 'deepseek-chat', name: sprintf('%s ( %s )', 'deepseek-chat', __('Fast & Cost-Effective', 'translatesense')) },
    { id: 'deepseek-reasoner', name: sprintf('%s ( %s )', 'deepseek-reasoner', __('Advanced Reasoning', 'translatesense')) },
  ];

  const openAiModels =
    providerModels && Array.isArray(providerModels.openai) && providerModels.openai.length > 0
      ? providerModels.openai
      : defaultOpenAiModels;

  const geminiModels =
    providerModels && Array.isArray(providerModels.gemini) && providerModels.gemini.length > 0
      ? providerModels.gemini
      : providerModels && Array.isArray(providerModels.google) && providerModels.google.length > 0
        ? providerModels.google
        : defaultGeminiModels;

  const deepSeekModels =
    providerModels && Array.isArray(providerModels.deepseek) && providerModels.deepseek.length > 0
      ? providerModels.deepseek
      : defaultDeepSeekModels;

  const claudeModels =
    providerModels && Array.isArray(providerModels.claude) && providerModels.claude.length > 0
      ? providerModels.claude
      : providerModels && Array.isArray(providerModels.anthropic) && providerModels.anthropic.length > 0
        ? providerModels.anthropic
        : [];

  const toggleProvider = (providerId) => {
    let updated;
    if (enabledProviders.includes(providerId)) {
      if (enabledProviders.length === 1) {
        if (showNotice) showNotice(__('At least one translation provider must remain enabled.', 'translatesense'), 'error');
        return;
      }
      updated = enabledProviders.filter((p) => p !== providerId);
    } else {
      updated = [...enabledProviders, providerId];
    }
    setSettings({ ...settings, enabled_providers: updated });
  };

  const getTemperatureLabel = (temp) => {
    const t = parseFloat(temp);
    if (t <= 0.25) return __('0.0 - 0.25: Highly Precise & Literal (Best for UI & Technical Terms)', 'translatesense');
    if (t <= 0.6) return __('0.3 - 0.6: Balanced & Natural (Recommended)', 'translatesense');
    return __('0.7 - 1.0: Creative & Fluid (More expressive variation)', 'translatesense');
  };

  const currentContextVal =
    typeof settings.translation_context === 'string' ? settings.translation_context : '';

  const getProviderLogo = (providerId) => {
    const pluginUrl =
      typeof window !== 'undefined' && window.TranslateSenseData && window.TranslateSenseData.pluginUrl
        ? window.TranslateSenseData.pluginUrl
        : '';
    return pluginUrl ? `${pluginUrl}assets/img/providers/${providerId}.png` : '';
  };

  const getProviderBadge = (id, status, keyValue) => {
    if (status.connectors && status.isProviderInstall) {
      if (!status.isProviderActive) {
        return {
          tagClass: 'setup-connector',
          tagText: __('Activate Provider', 'translatesense'),
          connectorBtnText: __('Activate in WP Connectors ↗', 'translatesense'),
        };
      }
      if (!status.isConnected) {
        return {
          tagClass: 'key-needed',
          tagText: __('API Key Needed', 'translatesense'),
          connectorBtnText: __('Manage API key in WP Connectors ↗', 'translatesense'),
        };
      }
      return {
        tagClass: 'wp-connector',
        tagText: __('WP Connector Active', 'translatesense'),
        connectorBtnText: __('Manage in WP Connectors ↗', 'translatesense'),
      };
    }

    const hasKey = Boolean(typeof keyValue === 'string' ? keyValue.trim() : keyValue);
    return {
      tagClass: hasKey ? 'ready' : 'key-needed',
      tagText: hasKey ? __('Configured', 'translatesense') : __('API Key Needed', 'translatesense'),
      connectorBtnText: '',
    };
  };

  const providers = [
    {
      id: 'chrome_ai',
      name: 'Chrome Built-in AI',
      fallbackText: 'AI',
      tagClass: 'ready',
      tagText: __('No API Key Required', 'translatesense'),
      description: __('Local On-Device Processing. Your data stays on your device.', 'translatesense'),
    },
    {
      id: 'google_translate',
      name: __('Google Translate', 'translatesense'),
      fallbackText: 'G',
      tagClass: 'ready',
      tagText: __('No API Key Required', 'translatesense'),
      description: __('Wide Language Coverage. Supports 130+ languages across all modern browsers.', 'translatesense'),
    },
    {
      id: 'openai',
      name: 'OpenAI',
      fallbackText: 'AI',
      keyField: 'openai_api_key',
      modelField: 'openai_model',
      defaultModel: 'gpt-6-luna',
      models: openAiModels,
      placeholder: __('Enter OpenAI API Key', 'translatesense'),
      getKeyUrl: 'https://platform.openai.com/api-keys',
      status: openAiStatus,
      ...getProviderBadge('openai', openAiStatus, settings.openai_api_key),
    },
    {
      id: 'gemini',
      name: 'Gemini AI',
      fallbackText: 'AI',
      keyField: 'gemini_api_key',
      modelField: 'gemini_model',
      defaultModel: (geminiModels[0] && geminiModels[0].id) || 'gemini-2.0-flash',
      models: geminiModels,
      placeholder: __('Enter Gemini API Key', 'translatesense'),
      getKeyUrl: 'https://aistudio.google.com/app/apikey',
      status: geminiStatus,
      ...getProviderBadge('gemini', geminiStatus, settings.gemini_api_key),
    },
    {
      id: 'deepseek',
      name: 'DeepSeek',
      fallbackText: 'DS',
      keyField: 'deepseek_api_key',
      modelField: 'deepseek_model',
      defaultModel: (deepSeekModels[0] && deepSeekModels[0].id) || 'deepseek-chat',
      models: deepSeekModels,
      placeholder: __('Enter DeepSeek API Key', 'translatesense'),
      getKeyUrl: 'https://platform.deepseek.com/api_keys',
      status: deepSeekStatus,
      ...getProviderBadge('deepseek', deepSeekStatus, settings.deepseek_api_key),
    },
    {
      id: 'claude',
      name: 'Anthropic Claude',
      fallbackText: 'C',
      isClaudeConnector: true,
      modelField: 'claude_model',
      defaultModel: '',
      models: claudeModels,
      getKeyUrl: claudeStatus.credentialsUrl || 'https://platform.claude.com/settings/keys',
      status: claudeStatus,
      ...(claudeStatus.status === 'ready'
        ? {
          tagClass: 'wp-connector',
          tagText: __('WP Connector Active', 'translatesense'),
          connectorBtnText: __('Manage in WP Connectors ↗', 'translatesense'),
        }
        : claudeStatus.status === 'missing_api_key'
          ? {
            tagClass: 'key-needed',
            tagText: __('API Key Needed', 'translatesense'),
            connectorBtnText: __('Manage API key in WP Connectors ↗', 'translatesense'),
          }
          : claudeStatus.status === 'provider_inactive'
            ? {
              tagClass: 'setup-connector',
              tagText: claudeStatus.isProviderInstall
                ? __('Activate Provider', 'translatesense')
                : __('Install Provider', 'translatesense'),
              connectorBtnText: claudeStatus.isProviderInstall
                ? __('Activate in WP Connectors ↗', 'translatesense')
                : __('Install in WP Connectors ↗', 'translatesense'),
            }
            : {
              tagClass: 'unavailable',
              tagText: __('WP Update Required', 'translatesense'),
              connectorBtnText: '',
            }),
    },
  ];

  const handleApiKeyChange = (providerId, keyField, value) => {
    const trimmed = value.trim();
    setSettings({ ...settings, [keyField]: trimmed });
    if (onClearApiKeyError) {
      onClearApiKeyError(providerId);
    }
  };

  const toggleKeyVisibility = (providerId, isMasked) => {
    setKeyVisibility((prev) => {
      const currentlyVisible = prev[providerId] !== undefined ? prev[providerId] : isMasked;
      return { ...prev, [providerId]: !currentlyVisible };
    });
  };

  const curStatus = ['draft', 'publish'].includes(settings.post_status) ? settings.post_status : 'draft';
  const curSlugMode = ['keep_orignal', 'title_based', 'slug_translate'].includes(settings.slug_translation)
    ? settings.slug_translation
    : 'slug_translate';

  const curTimeout = parseInt(settings.response_timeout, 10) || DEFAULT_PERFORMANCE_SETTINGS.response_timeout;
  const curMaxTokens = parseInt(settings.max_tokens, 10) || DEFAULT_PERFORMANCE_SETTINGS.max_tokens;
  const parsedTemp = parseFloat(settings.temperature);
  const curTemperature = Number.isNaN(parsedTemp) ? DEFAULT_PERFORMANCE_SETTINGS.temperature : parsedTemp;

  const isTimeoutModified = curTimeout !== DEFAULT_PERFORMANCE_SETTINGS.response_timeout;
  const isMaxTokensModified = curMaxTokens !== DEFAULT_PERFORMANCE_SETTINGS.max_tokens;
  const isTempModified = Math.abs(curTemperature - DEFAULT_PERFORMANCE_SETTINGS.temperature) > 0.001;
  const hasPerformanceChanges = isTimeoutModified || isMaxTokensModified || isTempModified;

  const handleResetPerformanceField = (field) => {
    setSettings({ ...settings, [field]: DEFAULT_PERFORMANCE_SETTINGS[field] });
  };

  const renderParamDefault = (field, label, defaultText, isModified) => (
    <div className="ts-param-default">
      <span>{sprintf(
        /* translators: %s: Default setting value. */
        __('Default: %s', 'translatesense'),
        defaultText
      )}</span>
      <button
        type="button"
        className="ts-param-reset-btn"
        disabled={!isModified}
        onClick={() => handleResetPerformanceField(field)}
        aria-label={sprintf(
          /* translators: 1: Setting label, 2: Default value. */
          __('Reset %1$s to default (%2$s)', 'translatesense'),
          label,
          defaultText
        )}
        title={sprintf(
          /* translators: %s: Default value. */
          __('Reset to default (%s)', 'translatesense'),
          defaultText
        )}
      >
        {DashboardIcons.refresh({ size: 11 })}
        <span>{__('Reset', 'translatesense')}</span>
      </button>
    </div>
  );

  const handleResetPerformance = () => {
    setSettings({ ...settings, ...DEFAULT_PERFORMANCE_SETTINGS });
    if (showNotice) {
      showNotice(__('AI performance controls reset to default values. Click Save Settings to apply.', 'translatesense'));
    }
  };

  return (
    <div className="ts-settings-panel">
      {/* 1. AI Translation Engines Card */}
      <div className="ts-settings-card">
        <div className="ts-settings-card-header">
          <div className="ts-settings-title-wrap">
            <div className="ts-settings-globe-icon">{DashboardIcons.globe()}</div>
            <div className="ts-settings-card-title-group">
              <h3>{__('AI Translation Engines & Models', 'translatesense')}</h3>
              <p>{__('Configure active translation engines, API authentication keys, and target neural models.', 'translatesense')}</p>
            </div>
          </div>
          <DocsLink
            docsName="ai-providers-settings"
            utmCampaign="provider_configuration"
            label={__('Docs', 'translatesense')}
          />
        </div>

        {/* Horizontal Provider Rows */}
        <div className="ts-providers-list">
          {providers.map((provider) => {
            const isEnabled = enabledProviders.includes(provider.id);
            const isDefault = currentDefaultProvider === provider.id;
            const hasApiConfig = Boolean(provider.keyField);
            const isConnectorManaged =
              hasApiConfig && provider.status && provider.status.connectors && provider.status.isProviderInstall;
            const isProviderSupported = provider.isClaudeConnector
              ? Boolean(provider.status && provider.status.status === 'ready' && provider.status.isConnected)
              : hasApiConfig
                ? isConnectorManaged
                  ? Boolean(provider.status.isProviderActive && provider.status.isConnected)
                  : Boolean(typeof settings[provider.keyField] === 'string' ? settings[provider.keyField].trim() : settings[provider.keyField])
                : provider.status
                  ? provider.status.isConnected !== false
                  : true;
            const canSetDefault = isEnabled && isProviderSupported;
            const starDisabledTitle = !isEnabled
              ? __('Enable this provider to set it as default', 'translatesense')
              : provider.isClaudeConnector && provider.status && provider.status.status === 'wp_version_unsupported'
                ? __('Not supported on this WordPress version', 'translatesense')
                : __('Configure this provider to set it as default', 'translatesense');
            const rawKeyValue = hasApiConfig && typeof settings[provider.keyField] === 'string'
              ? settings[provider.keyField]
              : '';
            const isMasked = hasApiConfig && isMaskedApiKey(rawKeyValue);
            const isKeyVisible = keyVisibility[provider.id] !== undefined
              ? keyVisibility[provider.id]
              : isMasked;
            const inlineError = hasApiConfig
              ? getInlineKeyValidation(
                provider.id,
                rawKeyValue,
                apiKeyErrors[provider.id],
                touchedKeys[provider.id]
              )
              : '';
            const keyInputId = `ts-api-key-${provider.id}`;
            const keyErrorId = `ts-api-key-error-${provider.id}`;
            const modelSelectId = `ts-model-select-${provider.id}`;

            return (
              <div
                key={provider.id}
                className={`ts-provider-row-item ${provider.id}${isDefault ? ' default-provider' : ''}${isEnabled ? '' : ' is-disabled'}`}
              >
                {/* Column 1: Provider Information */}
                <div className="ts-provider-col-info">
                  <div className="ts-provider-icon">
                    <img
                      src={getProviderLogo(provider.id)}
                      alt={provider.name}
                      className="ts-provider-logo-img"
                      onError={(e) => {
                        e.target.style.display = 'none';
                        if (e.target.parentNode) e.target.parentNode.textContent = provider.fallbackText;
                      }}
                    />
                  </div>
                  <div className="ts-provider-meta">
                    <div className="ts-provider-name-row">
                      <h4 className="ts-provider-name">{provider.name}</h4>
                      <DocsLink
                        docsName={getProviderDocsName(provider.id)}
                        utmCampaign="provider_configuration"
                        className="ts-docs-link-card"
                        size={13}
                      />
                    </div>
                    <span className={`ts-provider-tag ${provider.tagClass}`}>{provider.tagText}</span>
                  </div>
                </div>

                {/* Column 2: Provider Configuration */}
                <div className="ts-provider-col-config" aria-disabled={!isEnabled ? 'true' : undefined}>
                  {provider.isClaudeConnector ? (
                    (() => {
                      const cStatus = provider.status || {};
                      const diagStatus = cStatus.status || 'wp_version_unsupported';
                      const isReady = diagStatus === 'ready';
                      const isUnsupportedWp =
                        diagStatus !== 'ready' &&
                        diagStatus !== 'missing_api_key' &&
                        diagStatus !== 'provider_inactive';

                      if (isUnsupportedWp) {
                        return (
                          <div className="ts-claude-config-wrap">
                            <div className="ts-claude-diagnostic is-error">
                              <div className="ts-claude-diagnostic-body">
                                <strong className="ts-claude-diagnostic-title">
                                  {__('WordPress Version Not Supported', 'translatesense')}
                                </strong>
                                <p className="ts-claude-diagnostic-desc">
                                  {cStatus.reason ||
                                    sprintf(
                                      /* translators: 1: Minimum required WordPress version, 2: Current WordPress version. */
                                      __('Anthropic Claude requires WordPress %1$s or newer. Your site is running WordPress %2$s. Please update WordPress to use Claude.', 'translatesense'),
                                      cStatus.minWpVersion || '7.0',
                                      cStatus.wpVersion || __('Unknown', 'translatesense')
                                    )}
                                </p>
                                <div className="ts-claude-version-meta">
                                  <span>
                                    {sprintf(
                                      /* translators: %s: Minimum required WordPress version. */
                                      __('Minimum Required: WordPress %s', 'translatesense'),
                                      cStatus.minWpVersion || '7.0'
                                    )}
                                  </span>
                                  <span>
                                    {sprintf(
                                      /* translators: %s: Currently installed WordPress version. */
                                      __('Installed: WordPress %s', 'translatesense'),
                                      cStatus.wpVersion || __('Unknown', 'translatesense')
                                    )}
                                  </span>
                                </div>
                              </div>
                            </div>
                          </div>
                        );
                      }

                      return (
                        <div className="ts-provider-fields">
                          <div className="ts-provider-field">
                            <label>
                              <span>{__('WordPress AI Connector', 'translatesense')}</span>
                              <a
                                href={provider.getKeyUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="ts-input-link"
                                tabIndex={isEnabled ? undefined : -1}
                              >
                                {__('Get Key ↗', 'translatesense')}
                              </a>
                            </label>
                            <a
                              href={isEnabled ? connectorsUrl : undefined}
                              target="_blank"
                              rel="noopener noreferrer"
                              className="ts-btn-connector"
                              aria-disabled={!isEnabled ? 'true' : undefined}
                              tabIndex={isEnabled ? undefined : -1}
                              onClick={!isEnabled ? (e) => e.preventDefault() : undefined}
                            >
                              {provider.connectorBtnText}
                            </a>
                          </div>

                          <div className="ts-provider-field">
                            <label htmlFor={modelSelectId}>
                              <span>{__('Translation Model', 'translatesense')}</span>
                            </label>
                            <select
                              id={modelSelectId}
                              className="ts-form-select"
                              value={settings[provider.modelField] || ''}
                              disabled={!isEnabled || !isReady}
                              onChange={(e) => setSettings({ ...settings, [provider.modelField]: e.target.value })}
                            >
                              <option value="">{__('WordPress Default (Recommended)', 'translatesense')}</option>
                              {provider.models.map((m) => (
                                <option key={m.id} value={m.id}>
                                  {m.name ? (m.name === m.id ? m.id : m.name) : m.id}
                                </option>
                              ))}
                            </select>
                          </div>
                        </div>
                      );
                    })()
                  ) : hasApiConfig ? (
                    <div className="ts-provider-fields">
                      {isConnectorManaged ? (
                        <div className="ts-provider-field">
                          <label htmlFor={keyInputId}>
                            <span>{__('WordPress AI Connector', 'translatesense')}</span>
                            <a
                              href={provider.getKeyUrl}
                              target="_blank"
                              rel="noopener noreferrer"
                              className="ts-input-link"
                              tabIndex={isEnabled ? undefined : -1}
                            >
                              {__('Get Key ↗', 'translatesense')}
                            </a>
                          </label>
                          <a
                            href={isEnabled ? connectorsUrl : undefined}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="ts-btn-connector"
                            aria-disabled={!isEnabled ? 'true' : undefined}
                            tabIndex={isEnabled ? undefined : -1}
                            onClick={!isEnabled ? (e) => e.preventDefault() : undefined}
                          >
                            {provider.connectorBtnText}
                          </a>
                        </div>
                      ) : (
                        <div className="ts-provider-field">
                          <label htmlFor={keyInputId}>
                            <span>{__('API Key', 'translatesense')}</span>
                            <a
                              href={provider.getKeyUrl}
                              target="_blank"
                              rel="noopener noreferrer"
                              className="ts-input-link"
                              tabIndex={isEnabled ? undefined : -1}
                            >
                              {__('Get Key ↗', 'translatesense')}
                            </a>
                          </label>
                          <div className={`ts-provider-input-wrap${inlineError ? ' has-error' : ''}`}>
                            <span className="ts-provider-input-icon" aria-hidden="true">
                              {DashboardIcons.key({ size: 14 })}
                            </span>
                            <input
                              id={keyInputId}
                              type={isKeyVisible ? 'text' : 'password'}
                              className="ts-form-input ts-provider-key-input"
                              value={rawKeyValue}
                              placeholder={provider.placeholder}
                              autoComplete="off"
                              spellCheck={false}
                              disabled={!isEnabled}
                              aria-invalid={Boolean(inlineError)}
                              aria-describedby={inlineError ? keyErrorId : undefined}
                              onChange={(e) => handleApiKeyChange(provider.id, provider.keyField, e.target.value)}
                              onBlur={() => setTouchedKeys((prev) => ({ ...prev, [provider.id]: true }))}
                            />
                            <button
                              type="button"
                              className="ts-provider-eye-btn"
                              disabled={!isEnabled}
                              aria-pressed={isKeyVisible}
                              aria-label={
                                isKeyVisible
                                  ? sprintf( /* translators: %s: Provider name. */ __('Hide %s API key', 'translatesense'), provider.name)
                                  : sprintf( /* translators: %s: Provider name. */ __('Show %s API key', 'translatesense'), provider.name)
                              }
                              onClick={() => toggleKeyVisibility(provider.id, isMasked)}
                            >
                              {isKeyVisible ? DashboardIcons.eyeOff({ size: 15 }) : DashboardIcons.eye({ size: 15 })}
                            </button>
                          </div>
                          {inlineError && (
                            <span id={keyErrorId} className="ts-provider-field-error" role="alert">
                              {inlineError}
                            </span>
                          )}
                        </div>
                      )}

                      <div className="ts-provider-field">
                        <label htmlFor={modelSelectId}>
                          <span>{__('Translation Model', 'translatesense')}</span>
                        </label>
                        <select
                          id={modelSelectId}
                          className="ts-form-select"
                          value={settings[provider.modelField] || provider.defaultModel}
                          disabled={!isEnabled}
                          onChange={(e) => setSettings({ ...settings, [provider.modelField]: e.target.value })}
                        >
                          {(() => {
                            const selectedModel = settings[provider.modelField] || provider.defaultModel;
                            const hasSelectedModel = provider.models.some((m) => m.id === selectedModel);
                            const options = hasSelectedModel
                              ? provider.models
                              : [
                                { id: selectedModel, name: sprintf('%s ( %s )', selectedModel, __('Current', 'translatesense')) },
                                ...provider.models,
                              ];
                            return options.map((m) => (
                              <option key={m.id} value={m.id}>
                                {m.name ? (m.name === m.id ? m.id : m.name) : m.id}
                              </option>
                            ));
                          })()}
                        </select>
                      </div>
                    </div>
                  ) : (
                    <p className="ts-provider-inline-desc">{provider.description}</p>
                  )}
                </div>

                {/* Column 3: Provider Actions */}
                <div className="ts-provider-col-actions">
                  <button
                    type="button"
                    className={`ts-provider-star-btn${isDefault ? ' is-default' : ''}`}
                    disabled={!canSetDefault}
                    aria-pressed={isDefault}
                    aria-label={
                      !canSetDefault
                        ? starDisabledTitle
                        : isDefault
                          ? sprintf( /* translators: %s: Provider name. */ __('%s is the default provider', 'translatesense'), provider.name)
                          : sprintf( /* translators: %s: Provider name. */ __('Set %s as default provider', 'translatesense'), provider.name)
                    }
                    title={
                      !canSetDefault
                        ? starDisabledTitle
                        : isDefault
                          ? __('Default provider', 'translatesense')
                          : __('Set as default provider', 'translatesense')
                    }
                    onClick={() => {
                      if (!canSetDefault) return;
                      setSettings({ ...settings, provider: provider.id });
                    }}
                  >
                    {DashboardIcons.star({ size: 20, filled: isDefault })}
                  </button>

                  <label
                    className="ts-modern-switch"
                    title={sprintf( /* translators: %s: Provider brand name. */ __('Enable/Disable %s', 'translatesense'), provider.name)}
                  >
                    <input
                      type="checkbox"
                      checked={isEnabled}
                      aria-label={sprintf( /* translators: %s: Provider brand name. */ __('Enable %s', 'translatesense'), provider.name)}
                      onChange={() => toggleProvider(provider.id)}
                    />
                    <span className="ts-modern-slider" />
                  </label>
                </div>
              </div>
            );
          })}
        </div>
      </div>

      {/* 2. AI Performance & Execution Controls */}
      <div className="ts-settings-card">
        <div className="ts-settings-card-header">
          <div className="ts-settings-card-title-group">
            <h3>{__('AI Performance & Execution Controls', 'translatesense')}</h3>
            <p>{__('Tune batching concurrency, token allocation, timeouts, and translation creativity.', 'translatesense')}</p>
          </div>
          <div className="ts-settings-card-header-actions">
            <DocsLink
              docsName="improve-translation-performance"
              utmCampaign="general_settings"
              label={__('Docs', 'translatesense')}
            />
            <button
              type="button"
              className="ts-btn ts-btn-secondary ts-btn-sm ts-reset-defaults-btn"
              disabled={!hasPerformanceChanges}
              onClick={handleResetPerformance}
              title={__('Reset Timeout Wait, Max Tokens, and Temperature to default values', 'translatesense')}
            >
              {DashboardIcons.refresh({ size: 13 })}
              <span>{__('Reset to Defaults', 'translatesense')}</span>
            </button>
          </div>
        </div>
        <div className="ts-params-grid">
          {/* Max Tokens */}
          <div className="ts-param-card">
            <div className="ts-param-header">
              <span className="ts-param-title">{__('Max Tokens', 'translatesense')}</span>
              <span className="ts-param-badge">{curMaxTokens.toLocaleString()}</span>
            </div>
            <p className="ts-param-desc">{__('Lower values help avoid API limits; higher values reduce API requests.', 'translatesense')}</p>
            <input
              type="range"
              min={256}
              max={10000}
              step={256}
              className="ts-param-slider"
              value={curMaxTokens}
              aria-label={__('Max Tokens', 'translatesense')}
              onChange={(e) => setSettings({ ...settings, max_tokens: parseInt(e.target.value, 10) })}
            />
            {renderParamDefault(
              'max_tokens',
              __('Max Tokens', 'translatesense'),
              DEFAULT_PERFORMANCE_SETTINGS.max_tokens.toLocaleString(),
              isMaxTokensModified
            )}
          </div>

          {/* Temperature */}
          <div className="ts-param-card">
            <div className="ts-param-header">
              <span className="ts-param-title">{__('Temperature', 'translatesense')}</span>
              <span className="ts-param-badge">
                {curTemperature.toFixed(2)}
              </span>
            </div>
            <p className="ts-param-desc">{getTemperatureLabel(curTemperature)}</p>
            <input
              type="range"
              min={0}
              max={1}
              step={0.05}
              className="ts-param-slider"
              value={curTemperature}
              aria-label={__('Temperature', 'translatesense')}
              onChange={(e) => setSettings({ ...settings, temperature: parseFloat(e.target.value) })}
            />
            {renderParamDefault(
              'temperature',
              __('Temperature', 'translatesense'),
              DEFAULT_PERFORMANCE_SETTINGS.temperature.toFixed(2),
              isTempModified
            )}
          </div>
          {/* Response Timeout */}
          <div className="ts-param-card">
            <div className="ts-param-header">
              <span className="ts-param-title">{__('Timeout Wait', 'translatesense')}</span>
              <span className="ts-param-badge">{`${curTimeout}s`}</span>
            </div>
            <p className="ts-param-desc">{__('Maximum wait limit before retrying API translation.', 'translatesense')}</p>
            <input
              type="range"
              min={5}
              max={300}
              step={5}
              className="ts-param-slider"
              value={curTimeout}
              aria-label={__('Timeout Wait', 'translatesense')}
              onChange={(e) => setSettings({ ...settings, response_timeout: parseInt(e.target.value, 10) })}
            />
            {renderParamDefault(
              'response_timeout',
              __('Timeout Wait', 'translatesense'),
              `${DEFAULT_PERFORMANCE_SETTINGS.response_timeout}s`,
              isTimeoutModified
            )}
          </div>
        </div>
      </div>

      {/* 3. Context-Aware Translation Settings */}
      <div className="ts-settings-card">
        <div className="ts-settings-card-header">
          <div className="ts-settings-card-title-group">
            <h3>{__('Translation Context', 'translatesense')}</h3>
            <p>{sprintf( /* translators: 1: First provider name, 2: Second provider name, 3: Third provider name, 4: Fourth provider name. */ __('Provide brand details, preferred tone, audience, or terminology instructions to make %1$s, %2$s, %3$s, and %4$s translations context-aware. Leave empty to use default behavior.', 'translatesense'), 'OpenAI', 'Gemini', 'DeepSeek', 'Anthropic Claude')}</p>
          </div>
          <DocsLink
            docsName="configure-translatesense-settings"
            utmCampaign="general_settings"
            label={__('Docs', 'translatesense')}
          />
        </div>
        <div className="ts-context-studio">
          <div className="ts-context-editor-wrap">
            <textarea
              id="ts-translation-context-editor"
              className="ts-context-textarea"
              rows={5}
              value={currentContextVal}
              placeholder={__('Translation tone: Professional and natural.\nBrand details: Mention about your brand, products, or target audience.\nTerminology: Keep brand names or specific terms untranslated.', 'translatesense')}
              onChange={(e) => setSettings({ ...settings, translation_context: e.target.value })}
            />
          </div>
          <div className="ts-context-footer">
            <span>
              {sprintf(
                /* translators: %s: Character count. */
                __('%s characters', 'translatesense'),
                currentContextVal.length
              )}
            </span>
            {currentContextVal.length > 0 && (
              <div className="ts-context-actions">
                <button
                  type="button"
                  className="ts-btn ts-btn-secondary ts-btn-sm"
                  onClick={() => setSettings({ ...settings, translation_context: '' })}
                >
                  {__('Clear', 'translatesense')}
                </button>
              </div>
            )}
          </div>
        </div>
      </div>

      {/* 4. Create Post Settings Card */}
      <div className="ts-settings-card">
        <div className="ts-settings-card-header">
          <div className="ts-settings-card-title-group">
            <h3>{__('Create Post Settings', 'translatesense')}</h3>
            <p>{__('Configure default post status and URL slug handling applied during bulk translation.', 'translatesense')}</p>
          </div>
          <DocsLink
            docsName="configure-translatesense-settings"
            utmCampaign="general_settings"
            label={__('Docs', 'translatesense')}
          />
        </div>
        <div className="ts-params-grid">
          {/* Post Status */}
          <div className="ts-param-card">
            <div className="ts-param-header">
              <span className="ts-param-title">{__('Post Status', 'translatesense')}</span>
              <span className="ts-param-badge">{curStatus.toUpperCase()}</span>
            </div>
            <p className="ts-param-desc">{__('Status for created posts in bulk translation (Draft or Publish).', 'translatesense')}</p>
            <select
              className="ts-form-select"
              value={curStatus}
              onChange={(e) => {
                const val = String(e.target.value || '').trim().toLowerCase();
                if (['draft', 'publish'].includes(val)) {
                  setSettings({ ...settings, post_status: val });
                }
              }}
            >
              <option value="draft">{__('Draft (Default)', 'translatesense')}</option>
              <option value="publish">{__('Publish', 'translatesense')}</option>
            </select>
          </div>

          {/* Slug Translation Mode */}
          <div className="ts-param-card">
            <div className="ts-param-header">
              <span className="ts-param-title">{__('Slug Translation', 'translatesense')}</span>
              <span className="ts-param-badge">
                {curSlugMode === 'keep_orignal'
                  ? __('KEEP ORIGINAL', 'translatesense')
                  : curSlugMode === 'title_based'
                    ? __('TITLE BASED', 'translatesense')
                    : __('TRANSLATE SLUG', 'translatesense')}
              </span>
            </div>
            <p className="ts-param-desc">{__('How URL permalinks/slugs are generated for translated posts.', 'translatesense')}</p>
            <select
              className="ts-form-select"
              value={curSlugMode}
              onChange={(e) => {
                const val = String(e.target.value || '').trim().toLowerCase();
                if (['keep_orignal', 'title_based', 'slug_translate'].includes(val)) {
                  setSettings({ ...settings, slug_translation: val });
                }
              }}
            >
              <option value="slug_translate">{__('Translate Slug (Default)', 'translatesense')}</option>
              <option value="title_based">{__('Generate from Translated Title', 'translatesense')}</option>
              <option value="keep_orignal">{__('Keep Original Slug', 'translatesense')}</option>
            </select>
          </div>
        </div>
      </div>

      {/* 4b. String Translation (Themes & Plugins) Settings Card */}
      <div
        id="ts-string-translation-settings"
        className={`ts-settings-card${settings.enable_string_translation === false ? ' is-disabled' : ''}`}
      >
        <div className="ts-settings-card-header">
          <div className="ts-settings-card-title-group">
            <h3>{__('String Translation (Themes & Plugins)', 'translatesense')}</h3>
            <p>{__('Control where discovered and registered theme and plugin strings are automatically translated.', 'translatesense')}</p>
          </div>
          <div className="ts-settings-card-header-actions">
            <DocsLink
              docsName="polylang-string-translation"
              utmCampaign="general_settings"
              label={__('Docs', 'translatesense')}
            />
            <label
              className="ts-modern-switch"
              title={__('Enable/Disable String Translation (Themes & Plugins)', 'translatesense')}
            >
              <input
                type="checkbox"
                checked={settings.enable_string_translation !== false}
                aria-label={__('Enable String Translation (Themes & Plugins)', 'translatesense')}
                onChange={(e) => setSettings({ ...settings, enable_string_translation: e.target.checked })}
              />
              <span className="ts-modern-slider" />
            </label>
          </div>
        </div>
        {settings.enable_string_translation !== false && (
          <div className="ts-params-grid">
            {/* Admin String Translation */}
            <div className="ts-param-card">
              <div className="ts-param-header">
                <span className="ts-param-title">{__('Admin String Translation', 'translatesense')}</span>
                <label
                  className="ts-modern-switch"
                  title={__('Enable/Disable Admin String Translation (Themes & Plugins)', 'translatesense')}
                >
                  <input
                    type="checkbox"
                    checked={Boolean(settings.admin_string_translation)}
                    aria-label={__('Enable Admin String Translation (Themes & Plugins)', 'translatesense')}
                    onChange={(e) => setSettings({ ...settings, admin_string_translation: e.target.checked })}
                  />
                  <span className="ts-modern-slider" />
                </label>
              </div>
              <p className="ts-param-desc">{__('Apply Polylang translations for registered theme and plugin strings inside the WordPress admin dashboard.', 'translatesense')}</p>
            </div>

            {/* Frontend String Translation */}
            <div className="ts-param-card">
              <div className="ts-param-header">
                <span className="ts-param-title">{__('Frontend String Translation', 'translatesense')}</span>
                <label
                  className="ts-modern-switch"
                  title={__('Enable/Disable Frontend String Translation (Themes & Plugins)', 'translatesense')}
                >
                  <input
                    type="checkbox"
                    checked={Boolean(settings.frontend_string_translation)}
                    aria-label={__('Enable Frontend String Translation (Themes & Plugins)', 'translatesense')}
                    onChange={(e) => setSettings({ ...settings, frontend_string_translation: e.target.checked })}
                  />
                  <span className="ts-modern-slider" />
                </label>
              </div>
              <p className="ts-param-desc">{__('Apply Polylang translations for registered theme and plugin strings on your site frontend.', 'translatesense')}</p>
            </div>
          </div>
        )}
      </div>

      {/* 4c. Menu Sync Settings Card */}
      <div
        id="ts-menu-sync-settings"
        className={`ts-settings-card${!settings.menu_sync ? ' is-disabled' : ''}`}
      >
        <div className="ts-settings-card-header">
          <div className="ts-settings-card-title-group">
            <h3>{__('Navigation Menu Sync', 'translatesense')}</h3>
            <p>{__('Automatically mirror navigation menu structure to other Polylang languages when saving a menu under Appearance → Menus.', 'translatesense')}</p>
          </div>
          <div className="ts-settings-card-header-actions">
            <DocsLink
              docsName="synchronize-navigation-menus-across-languages"
              utmCampaign="general_settings"
              label={__('Docs', 'translatesense')}
            />
            <label
              className="ts-modern-switch"
              title={__('Enable/Disable Navigation Menu Sync', 'translatesense')}
            >
              <input
                type="checkbox"
                checked={Boolean(settings.menu_sync)}
                aria-label={__('Enable Navigation Menu Sync', 'translatesense')}
                onChange={(e) => setSettings({ ...settings, menu_sync: e.target.checked })}
              />
              <span className="ts-modern-slider" />
            </label>
          </div>
        </div>
      </div>

      {/* 5. Multilingual Setup (Polylang) Overview Card */}
      {languages && Object.keys(languages).length > 0 && (
        <div className="ts-settings-card">
          <div className="ts-settings-card-header">
            <div className="ts-settings-card-title-group">
              <h3>{sprintf( /* translators: %s: Plugin brand name. */ __('Multilingual Setup (%s)', 'translatesense'), 'Polylang')}</h3>
              <p>{sprintf( /* translators: %s: Plugin brand name. */ __('Active languages detected from %s integration for full-site automatic and editor translations.', 'translatesense'), 'Polylang')}</p>
            </div>
            <div className="ts-settings-card-header-actions">
              <DocsLink
                docsName="configure-polylang-languages"
                utmCampaign="general_settings"
                label={__('Docs', 'translatesense')}
              />
              <a href="admin.php?page=mlang" className="ts-btn ts-btn-secondary ts-btn-md">
                {__('Manage Languages ↗', 'translatesense')}
              </a>
            </div>
          </div>
          <div className="ts-lang-tags-container">
            {Object.keys(languages).map((key) => (
              <div
                key={languages[key].slug || languages[key].code}
                className={`ts-lang-tag ${languages[key].is_default ? 'default' : ''}`}
              >
                {languages[key].flag ? (
                  <img src={languages[key].flag} alt={languages[key].name || languages[key].slug} />
                ) : (
                  <span className="ts-lang-fallback">{languages[key].code ? languages[key].code.toUpperCase() : ''}</span>
                )}
                <span>{languages[key].name || languages[key].slug}</span>
                <span style={{ opacity: 0.6, fontSize: '11px', fontFamily: 'monospace' }}>
                  {`(${languages[key].slug || languages[key].code})`}
                </span>
                {languages[key].is_default && <span className="ts-lang-badge-default">{__('DEFAULT', 'translatesense')}</span>}
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  );
}
