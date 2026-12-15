/**
 * SettingsTab Component - General Settings Panel
 */

import { DashboardIcons } from './DashboardIcons';
import { __, _n, sprintf } from '@wordpress/i18n';

export function SettingsTab({
  settings,
  setSettings,
  languages = {},
  showNotice,
  activeProviders = {},
  connectorsUrl = 'options-connectors.php',
  providerModels = {},
}) {
  const enabledProviders = settings.enabled_providers || ['chrome_ai', 'google_translate', 'openai', 'gemini'];
  const currentDefaultProvider = settings.provider || '';

  const getProviderStatus = (id) => {
    if (activeProviders && typeof activeProviders === 'object' && activeProviders[id]) {
      const meta = activeProviders[id];
      return {
        isConnected: meta.isConnected !== false,
        connectors: Boolean(meta.connectors),
        isProviderInstall: meta.isProviderInstall !== undefined ? Boolean(meta.isProviderInstall) : true,
        isProviderActive: meta.isProviderActive !== undefined ? Boolean(meta.isProviderActive) : true,
      };
    }
    const isKeyConfigured =
      id === 'openai'
        ? Boolean(typeof settings.openai_api_key === 'string' ? settings.openai_api_key.trim() : settings.openai_api_key)
        : id === 'gemini'
          ? Boolean(typeof settings.gemini_api_key === 'string' ? settings.gemini_api_key.trim() : settings.gemini_api_key)
          : true;
    return {
      isConnected: isKeyConfigured,
      connectors: false,
      isProviderInstall: false,
      isProviderActive: false,
    };
  };

  const openAiStatus = getProviderStatus('openai');
  const geminiStatus = getProviderStatus('gemini');

  const defaultOpenAiModels = [
    { id: 'gpt-4o-mini', name: sprintf( '%s ( %s )', 'gpt-4o-mini', __( 'Fast & Cost-Effective', 'translatesense' ) ) },
    { id: 'gpt-4o', name: sprintf( '%s ( %s )', 'gpt-4o', __( 'Flagship Reasoning', 'translatesense' ) ) },
    { id: 'gpt-3.5-turbo', name: sprintf( '%s ( %s )', 'gpt-3.5-turbo', __( 'Legacy', 'translatesense' ) ) },
  ];
  const defaultGeminiModels = [
    { id: 'gemini-2.0-flash', name: sprintf( '%s ( %s )', 'gemini-2.0-flash', __( 'High Speed & Quality', 'translatesense' ) ) },
    { id: 'gemini-1.5-flash', name: sprintf( '%s ( %s )', 'gemini-1.5-flash', __( 'Fast & Efficient', 'translatesense' ) ) },
    { id: 'gemini-1.5-pro', name: sprintf( '%s ( %s )', 'gemini-1.5-pro', __( 'Deep Context', 'translatesense' ) ) },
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

  const toggleProvider = (providerId) => {
    let updated;
    if (enabledProviders.includes(providerId)) {
      if (enabledProviders.length === 1) {
        if (showNotice) showNotice(__( 'At least one translation provider must remain enabled.', 'translatesense' ), 'error');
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
    if (t <= 0.25) return __( '0.0 - 0.25: Highly Precise & Literal (Best for UI & Technical Terms)', 'translatesense' );
    if (t <= 0.6) return __( '0.3 - 0.6: Balanced & Natural (Recommended)', 'translatesense' );
    return __( '0.7 - 1.0: Creative & Fluid (More expressive variation)', 'translatesense' );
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

  // Determine OpenAI badge tag class, label & action button
  let openAiTagClass = 'offline';
  let openAiTagText = __( 'Disabled', 'translatesense' );
  let openAiConnectorDesc = '';
  let openAiConnectorBtnText = '';

  if (enabledProviders.includes('openai')) {
    if (openAiStatus.connectors && openAiStatus.isProviderInstall) {
      if (!openAiStatus.isProviderActive) {
        openAiTagClass = 'setup-connector';
        openAiTagText = __( 'Activate Provider', 'translatesense' );
        openAiConnectorDesc = sprintf( /* translators: %s: Provider brand name. */ __( 'WordPress AI Connector plugin for %s is installed but inactive.', 'translatesense' ), 'OpenAI' );
        openAiConnectorBtnText = __( 'Activate in WP Connectors ↗', 'translatesense' );
      } else if (!openAiStatus.isConnected) {
        openAiTagClass = 'key-needed';
        openAiTagText = __( 'API Key Needed', 'translatesense' );
        openAiConnectorDesc = __( 'WordPress AI Connector plugin is active. API key is needed.', 'translatesense' );
        openAiConnectorBtnText = __( 'Connect in WP Connectors ↗', 'translatesense' );
      } else {
        openAiTagClass = 'wp-connector';
        openAiTagText = __( 'WP Connector Active', 'translatesense' );
        openAiConnectorDesc = __( 'Managed natively via WordPress AI Client.', 'translatesense' );
        openAiConnectorBtnText = __( 'Manage in WP Connectors ↗', 'translatesense' );
      }
    } else {
      const hasOpenAiKey = Boolean(typeof settings.openai_api_key === 'string' ? settings.openai_api_key.trim() : settings.openai_api_key);
      openAiTagClass = hasOpenAiKey ? 'ready' : 'key-needed';
      openAiTagText = hasOpenAiKey ? __( 'Configured', 'translatesense' ) : __( 'API Key Needed', 'translatesense' );
    }
  }

  // Determine Gemini badge tag class, label & action button
  let geminiTagClass = 'offline';
  let geminiTagText = __( 'Disabled', 'translatesense' );
  let geminiConnectorDesc = '';
  let geminiConnectorBtnText = '';

  if (enabledProviders.includes('gemini')) {
    if (geminiStatus.connectors && geminiStatus.isProviderInstall) {
      if (!geminiStatus.isProviderActive) {
        geminiTagClass = 'setup-connector';
        geminiTagText = __( 'Activate Provider', 'translatesense' );
        geminiConnectorDesc = sprintf( /* translators: %s: Provider brand name. */ __( 'WordPress AI Connector plugin for %s is installed but inactive.', 'translatesense' ), 'Google Gemini' );
        geminiConnectorBtnText = __( 'Activate in WP Connectors ↗', 'translatesense' );
      } else if (!geminiStatus.isConnected) {
        geminiTagClass = 'key-needed';
        geminiTagText = __( 'API Key Needed', 'translatesense' );
        geminiConnectorDesc = __( 'WordPress AI Connector plugin is active. API key is needed.', 'translatesense' );
        geminiConnectorBtnText = __( 'Connect in WP Connectors ↗', 'translatesense' );
      } else {
        geminiTagClass = 'wp-connector';
        geminiTagText = __( 'WP Connector Active', 'translatesense' );
        geminiConnectorDesc = sprintf( /* translators: %s: Provider company name. */ __( 'Managed natively via WordPress AI Client (%s).', 'translatesense' ), 'Google' );
        geminiConnectorBtnText = __( 'Manage in WP Connectors ↗', 'translatesense' );
      }
    } else {
      const hasGeminiKey = Boolean(typeof settings.gemini_api_key === 'string' ? settings.gemini_api_key.trim() : settings.gemini_api_key);
      geminiTagClass = hasGeminiKey ? 'ready' : 'key-needed';
      geminiTagText = hasGeminiKey ? __( 'Configured', 'translatesense' ) : __( 'API Key Needed', 'translatesense' );
    }
  }

  const isOpenAiConnected = openAiStatus.isConnected || Boolean(settings.openai_api_key);
  const isGeminiConnected = geminiStatus.isConnected || Boolean(settings.gemini_api_key);

  const curStatus = ['draft', 'publish'].includes(settings.post_status) ? settings.post_status : 'draft';
  const curSlugMode = ['keep_orignal', 'title_based', 'slug_translate'].includes(settings.slug_translation)
    ? settings.slug_translation
    : 'slug_translate';

  return (
    <div className="ts-settings-panel">
      {/* 1. AI Translation Engines Card */}
      <div className="ts-settings-card">
        <div className="ts-settings-card-header">
          <div style={{ display: 'flex', alignItems: 'center', gap: '12px' }}>
            <div className="ts-settings-globe-icon">{DashboardIcons.globe()}</div>
            <div className="ts-settings-card-title-group">
              <h3>{ __( 'AI Translation Engines & Models', 'translatesense' ) }</h3>
              <p>{ __( 'Configure active translation engines, API authentication keys, and target neural models.', 'translatesense' ) }</p>
            </div>
          </div>
          <div className="ts-default-engine-wrap">
            <span className="ts-default-engine-label">{ __( 'Default Engine:', 'translatesense' ) }</span>
            <div className="ts-default-engine-select-box">
              {currentDefaultProvider && (
                <img
                  src={getProviderLogo(currentDefaultProvider)}
                  alt={currentDefaultProvider}
                  className="ts-default-engine-logo"
                  onError={(e) => {
                    e.target.style.display = 'none';
                  }}
                />
              )}
              <select
                className="ts-default-engine-select"
                value={currentDefaultProvider}
                onChange={(e) => setSettings({ ...settings, provider: e.target.value })}
              >
                <option value="">{ __( '— Select Default —', 'translatesense' ) }</option>
                <option value="chrome_ai">Chrome Built-in AI</option>
                <option value="google_translate">Google Translate</option>
                <option value="openai">OpenAI (ChatGPT)</option>
                <option value="gemini">Google Gemini AI</option>
              </select>
            </div>
          </div>
        </div>

        {/* Providers 3-Card Grid */}
        <div className="ts-providers-grid">
          {/* OpenAI Card */}
          <div className={`ts-provider-card openai ${enabledProviders.includes('openai') ? 'enabled' : ''} ${currentDefaultProvider === 'openai' ? 'default-provider' : ''}`}>
            <div className="ts-provider-card-top">
              <div className="ts-provider-info">
                <div className="ts-provider-icon">
                  <img
                    src={getProviderLogo('openai')}
                    alt="OpenAI"
                    className="ts-provider-logo-img"
                    onError={(e) => {
                      e.target.style.display = 'none';
                      if (e.target.parentNode) e.target.parentNode.textContent = 'AI';
                    }}
                  />
                </div>
                <div>
                  <h4 className="ts-provider-name">OpenAI (ChatGPT)</h4>
                  <span className={`ts-provider-tag ${openAiTagClass}`}>{openAiTagText}</span>
                </div>
              </div>
              <label className="ts-modern-switch" title={ sprintf( /* translators: %s: Provider brand name. */ __( 'Enable/Disable %s', 'translatesense' ), 'OpenAI' ) }>
                <input
                  type="checkbox"
                  checked={enabledProviders.includes('openai')}
                  onChange={() => toggleProvider('openai')}
                />
                <span className="ts-modern-slider" />
              </label>
            </div>
            <p className="ts-provider-desc">
              { __( 'Industry standard high-accuracy neural machine translation with strict HTML tags and attribute preservation.', 'translatesense' ) }
            </p>
            <div className="ts-provider-body">
              {openAiStatus.connectors && openAiStatus.isProviderInstall ? (
                <div className="ts-connector-box">
                  <div className="ts-connector-header">
                    <span className="ts-connector-icon">{DashboardIcons.bolt({ size: 12 })}</span>
                    <span className="ts-connector-title">{ __( 'WordPress AI Connector', 'translatesense' ) }</span>
                  </div>
                  <p className="ts-connector-desc">{openAiConnectorDesc}</p>
                  <a
                    href={connectorsUrl}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="ts-btn-connector"
                  >
                    {openAiConnectorBtnText}
                  </a>
                </div>
              ) : (
                <div className="ts-input-group">
                  <label>
                    <span>{ __( 'OpenAI API Key', 'translatesense' ) }</span>
                    <a
                      href="https://platform.openai.com/api-keys"
                      target="_blank"
                      rel="noopener noreferrer"
                      className="ts-input-link"
                    >
                      { __( 'Get Key ↗', 'translatesense' ) }
                    </a>
                  </label>
                  <input
                    type="text"
                    className="ts-form-input"
                    value={typeof settings.openai_api_key === 'string' ? settings.openai_api_key : ''}
                    placeholder="sk-proj-..."
                    disabled={!enabledProviders.includes('openai')}
                    onChange={(e) => setSettings({ ...settings, openai_api_key: e.target.value.trim() })}
                  />
                </div>
              )}

              {isOpenAiConnected && (
                <div className="ts-input-group">
                  <label>
                    <span>{ __( 'Translation Model', 'translatesense' ) }</span>
                  </label>
                  <select
                    className="ts-form-select"
                    value={settings.openai_model || (openAiModels[0] && openAiModels[0].id) || 'gpt-4o-mini'}
                    disabled={!enabledProviders.includes('openai')}
                    onChange={(e) => setSettings({ ...settings, openai_model: e.target.value })}
                  >
                    {openAiModels.map((m) => (
                      <option key={m.id} value={m.id}>
                        {m.name ? (m.name === m.id ? m.id : m.name) : m.id}
                      </option>
                    ))}
                  </select>
                </div>
              )}
            </div>
          </div>

          {/* Gemini Card */}
          <div className={`ts-provider-card gemini ${enabledProviders.includes('gemini') ? 'enabled' : ''} ${currentDefaultProvider === 'gemini' ? 'default-provider' : ''}`}>
            <div className="ts-provider-card-top">
              <div className="ts-provider-info">
                <div className="ts-provider-icon">
                  <img
                    src={getProviderLogo('gemini')}
                    alt="Google Gemini AI"
                    className="ts-provider-logo-img"
                    onError={(e) => {
                      e.target.style.display = 'none';
                      if (e.target.parentNode) e.target.parentNode.textContent = 'AI';
                    }}
                  />
                </div>
                <div>
                  <h4 className="ts-provider-name">Google Gemini AI</h4>
                  <span className={`ts-provider-tag ${geminiTagClass}`}>{geminiTagText}</span>
                </div>
              </div>
              <label className="ts-modern-switch" title={ sprintf( /* translators: %s: Provider brand name. */ __( 'Enable/Disable %s', 'translatesense' ), 'Gemini' ) }>
                <input
                  type="checkbox"
                  checked={enabledProviders.includes('gemini')}
                  onChange={() => toggleProvider('gemini')}
                />
                <span className="ts-modern-slider" />
              </label>
            </div>
            <p className="ts-provider-desc">
              { __( 'Ultra-fast contextual multilingual models by Google with massive token windows and excellent localization fluency.', 'translatesense' ) }
            </p>
            <div className="ts-provider-body">
              {geminiStatus.connectors && geminiStatus.isProviderInstall ? (
                <div className="ts-connector-box">
                  <div className="ts-connector-header">
                    <span className="ts-connector-icon">{DashboardIcons.bolt({ size: 12 })}</span>
                    <span className="ts-connector-title">{ __( 'WordPress AI Connector', 'translatesense' ) }</span>
                  </div>
                  <p className="ts-connector-desc">{geminiConnectorDesc}</p>
                  <a
                    href={connectorsUrl}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="ts-btn-connector"
                  >
                    {geminiConnectorBtnText}
                  </a>
                </div>
              ) : (
                <div className="ts-input-group">
                  <label>
                    <span>{ __( 'Gemini API Key', 'translatesense' ) }</span>
                    <a
                      href="https://aistudio.google.com/app/apikey"
                      target="_blank"
                      rel="noopener noreferrer"
                      className="ts-input-link"
                    >
                      { __( 'Get Key ↗', 'translatesense' ) }
                    </a>
                  </label>
                  <input
                    type="text"
                    className="ts-form-input"
                    value={typeof settings.gemini_api_key === 'string' ? settings.gemini_api_key : ''}
                    placeholder="AIzaSy..."
                    disabled={!enabledProviders.includes('gemini')}
                    onChange={(e) => setSettings({ ...settings, gemini_api_key: e.target.value.trim() })}
                  />
                </div>
              )}

              {isGeminiConnected && (
                <div className="ts-input-group">
                  <label>
                    <span>{ __( 'Translation Model', 'translatesense' ) }</span>
                  </label>
                  <select
                    className="ts-form-select"
                    value={settings.gemini_model || 'gemini-2.0-flash'}
                    disabled={!enabledProviders.includes('gemini')}
                    onChange={(e) => setSettings({ ...settings, gemini_model: e.target.value })}
                  >
                    {geminiModels.map((m) => (
                      <option key={m.id} value={m.id}>
                        {m.name ? (m.name === m.id ? m.id : m.name) : m.id}
                      </option>
                    ))}
                  </select>
                </div>
              )}
            </div>
          </div>

          {/* Chrome AI Card */}
          <div className={`ts-provider-card chrome_ai ${enabledProviders.includes('chrome_ai') ? 'enabled' : ''} ${currentDefaultProvider === 'chrome_ai' ? 'default-provider' : ''}`}>
            <div className="ts-provider-card-top">
              <div className="ts-provider-info">
                <div className="ts-provider-icon">
                  <img
                    src={getProviderLogo('chrome_ai')}
                    alt="Chrome Built-in AI"
                    className="ts-provider-logo-img"
                    onError={(e) => {
                      e.target.style.display = 'none';
                      if (e.target.parentNode) e.target.parentNode.textContent = 'AI';
                    }}
                  />
                </div>
                <div>
                  <h4 className="ts-provider-name">Chrome Built-in AI</h4>
                  <span className="ts-provider-tag local">{ __( 'Local & Free', 'translatesense' ) }</span>
                </div>
              </div>
              <label className="ts-modern-switch" title={ sprintf( /* translators: %s: Provider brand name. */ __( 'Enable/Disable %s', 'translatesense' ), 'Chrome Built-in AI' ) }>
                <input
                  type="checkbox"
                  checked={enabledProviders.includes('chrome_ai')}
                  onChange={() => toggleProvider('chrome_ai')}
                />
                <span className="ts-modern-slider" />
              </label>
            </div>
            <p className="ts-provider-desc">
              { sprintf( /* translators: %s: Browser version name. */ __( '100% private on-device local translation using %s built-in Translation API. Zero cloud latency and zero API cost.', 'translatesense' ), 'Chrome 128+' ) }
            </p>
            <div className="ts-provider-body">
              <div className="ts-chrome-features-wrap">
                <div className="ts-feature-item">
                  <div className="ts-feature-icon-circle blue">
                    <span className="dashicons dashicons-shield" />
                  </div>
                  <div className="ts-feature-text">
                    <span className="ts-feature-title">{ __( 'On-Device Processing', 'translatesense' ) }</span>
                    <span className="ts-feature-subtext">{ __( 'No API keys required. Operates directly in supporting browsers.', 'translatesense' ) }</span>
                  </div>
                </div>
                <div className="ts-feature-item">
                  <div className="ts-feature-icon-circle green">
                    <span className="dashicons dashicons-lock" />
                  </div>
                  <div className="ts-feature-text">
                    <span className="ts-feature-title">{ __( '100% Local Processing', 'translatesense' ) }</span>
                    <span className="ts-feature-subtext">{ __( 'Your data stays on your device.', 'translatesense' ) }</span>
                  </div>
                </div>
                <div className="ts-feature-item">
                  <div className="ts-feature-icon-circle amber">
                    {DashboardIcons.bolt({ size: 14 })}
                  </div>
                  <div className="ts-feature-text">
                    <span className="ts-feature-title">{ __( 'Zero Latency & Zero Cost', 'translatesense' ) }</span>
                    <span className="ts-feature-subtext">{ __( 'Fast, private and always available.', 'translatesense' ) }</span>
                  </div>
                </div>
              </div>
            </div>
          </div>

          {/* Google Translate Widget Card */}
          <div className={`ts-provider-card google_translate ${enabledProviders.includes('google_translate') ? 'enabled' : ''} ${currentDefaultProvider === 'google_translate' ? 'default-provider' : ''}`}>
            <div className="ts-provider-card-top">
              <div className="ts-provider-info">
                <div className="ts-provider-icon">
                  <img
                    src={getProviderLogo('google_translate')}
                    alt="Google Translate"
                    className="ts-provider-logo-img"
                    onError={(e) => {
                      e.target.style.display = 'none';
                      if (e.target.parentNode) e.target.parentNode.textContent = 'G';
                    }}
                  />
                </div>
                <div>
                  <h4 className="ts-provider-name">{ __( 'Google Translate', 'translatesense' ) }</h4>
                  <span className="ts-provider-tag ready">{ __( 'Free Widget', 'translatesense' ) }</span>
                </div>
              </div>
              <label className="ts-modern-switch" title={ sprintf( /* translators: %s: Provider brand name. */ __( 'Enable/Disable %s', 'translatesense' ), 'Google Translate' ) }>
                <input
                  type="checkbox"
                  checked={enabledProviders.includes('google_translate')}
                  onChange={() => toggleProvider('google_translate')}
                />
                <span className="ts-modern-slider" />
              </label>
            </div>
            <p className="ts-provider-desc">
              { __( 'Browser-based website translation powered by the Google Translate widget with broad language support and no API key required.', 'translatesense' ) }
            </p>
            <div className="ts-provider-body">
              <div className="ts-chrome-features-wrap">
                <div className="ts-feature-item">
                  <div className="ts-feature-icon-circle blue">
                    <span className="dashicons dashicons-admin-site-alt3" />
                  </div>
                  <div className="ts-feature-text">
                    <span className="ts-feature-title">{ __( 'Wide Language Coverage', 'translatesense' ) }</span>
                    <span className="ts-feature-subtext">{ __( 'Supports 130+ languages across all modern browsers.', 'translatesense' ) }</span>
                  </div>
                </div>
                <div className="ts-feature-item">
                  <div className="ts-feature-icon-circle green">
                    <span className="dashicons dashicons-yes-alt" />
                  </div>
                  <div className="ts-feature-text">
                    <span className="ts-feature-title">{ __( 'No API Key Needed', 'translatesense' ) }</span>
                    <span className="ts-feature-subtext">{ __( 'Runs client-side via the Google Translate widget.', 'translatesense' ) }</span>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>

      {/* 2. AI Performance & Execution Controls */}
      <div className="ts-settings-card">
        <div className="ts-settings-card-header">
          <div className="ts-settings-card-title-group">
            <h3>{ __( 'AI Performance & Execution Controls', 'translatesense' ) }</h3>
            <p>{ __( 'Tune batching concurrency, token allocation, timeouts, and translation creativity.', 'translatesense' ) }</p>
          </div>
        </div>
        <div className="ts-params-grid">
          {/* Batch Size */}
          <div className="ts-param-card">
            <div className="ts-param-header">
              <span className="ts-param-title">{ __( 'Batch Size', 'translatesense' ) }</span>
              <span className="ts-param-badge">{sprintf(
                /* translators: %s: Number of items processed per batch. */
                _n( '%s item', '%s items', settings.batch_size || 25, 'translatesense' ),
                settings.batch_size || 25
              )}</span>
            </div>
            <p className="ts-param-desc">{ __( 'Translatable strings packaged per single AI request.', 'translatesense' ) }</p>
            <input
              type="range"
              min={1}
              max={50}
              step={1}
              className="ts-param-slider"
              value={settings.batch_size || 25}
              onChange={(e) => setSettings({ ...settings, batch_size: parseInt(e.target.value, 10) })}
            />
          </div>

          {/* Response Timeout */}
          <div className="ts-param-card">
            <div className="ts-param-header">
              <span className="ts-param-title">{ __( 'Timeout Wait', 'translatesense' ) }</span>
              <span className="ts-param-badge">{`${settings.response_timeout || 30}s`}</span>
            </div>
            <p className="ts-param-desc">{ __( 'Maximum wait limit before retrying API translation.', 'translatesense' ) }</p>
            <input
              type="range"
              min={5}
              max={120}
              step={5}
              className="ts-param-slider"
              value={settings.response_timeout || 30}
              onChange={(e) => setSettings({ ...settings, response_timeout: parseInt(e.target.value, 10) })}
            />
          </div>

          {/* Max Tokens */}
          <div className="ts-param-card">
            <div className="ts-param-header">
              <span className="ts-param-title">{ __( 'Max Tokens', 'translatesense' ) }</span>
              <span className="ts-param-badge">{(settings.max_tokens || 4096).toLocaleString()}</span>
            </div>
            <p className="ts-param-desc">{ __( 'Max output tokens allocated for JSON translated responses.', 'translatesense' ) }</p>
            <input
              type="range"
              min={512}
              max={16384}
              step={512}
              className="ts-param-slider"
              value={settings.max_tokens || 4096}
              onChange={(e) => setSettings({ ...settings, max_tokens: parseInt(e.target.value, 10) })}
            />
          </div>

          {/* Temperature */}
          <div className="ts-param-card">
            <div className="ts-param-header">
              <span className="ts-param-title">{ __( 'Temperature', 'translatesense' ) }</span>
              <span className="ts-param-badge">
                {(settings.temperature !== undefined ? parseFloat(settings.temperature) : 0.2).toFixed(2)}
              </span>
            </div>
            <p className="ts-param-desc">{getTemperatureLabel(settings.temperature !== undefined ? settings.temperature : 0.2)}</p>
            <input
              type="range"
              min={0}
              max={1}
              step={0.05}
              className="ts-param-slider"
              value={settings.temperature !== undefined ? settings.temperature : 0.2}
              onChange={(e) => setSettings({ ...settings, temperature: parseFloat(e.target.value) })}
            />
          </div>
        </div>
      </div>

      {/* 3. Context-Aware Translation Settings */}
      <div className="ts-settings-card">
        <div className="ts-settings-card-header">
          <div className="ts-settings-card-title-group">
            <h3>{ __( 'Translation Context', 'translatesense' ) }</h3>
            <p>{ sprintf( /* translators: 1: First provider name, 2: Second provider name. */ __( 'Provide brand details, preferred tone, audience, or terminology instructions to make %1$s and %2$s translations context-aware. Leave empty to use default behavior.', 'translatesense' ), 'OpenAI', 'Gemini' ) }</p>
          </div>
        </div>
        <div className="ts-context-studio">
          <div className="ts-context-editor-wrap">
            <textarea
              id="ts-translation-context-editor"
              className="ts-context-textarea"
              rows={5}
              value={currentContextVal}
              placeholder={ __( 'Translation tone: Professional and natural.\nBrand details: Mention about your brand, products, or target audience.\nTerminology: Keep brand names or specific terms untranslated.', 'translatesense' ) }
              onChange={(e) => setSettings({ ...settings, translation_context: e.target.value })}
            />
          </div>
          <div className="ts-context-footer">
            <span>
              {sprintf(
                /* translators: %s: Character count. */
                __( '%s characters', 'translatesense' ),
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
                  { __( 'Clear', 'translatesense' ) }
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
            <h3>{ __( 'Create Post Settings', 'translatesense' ) }</h3>
            <p>{ __( 'Configure default post status and URL slug handling applied during bulk translation.', 'translatesense' ) }</p>
          </div>
        </div>
        <div className="ts-params-grid">
          {/* Post Status */}
          <div className="ts-param-card">
            <div className="ts-param-header">
              <span className="ts-param-title">{ __( 'Post Status', 'translatesense' ) }</span>
              <span className="ts-param-badge">{curStatus.toUpperCase()}</span>
            </div>
            <p className="ts-param-desc">{ __( 'Status for created posts in bulk translation (Draft or Publish).', 'translatesense' ) }</p>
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
              <option value="draft">{ __( 'Draft (Default)', 'translatesense' ) }</option>
              <option value="publish">{ __( 'Publish', 'translatesense' ) }</option>
            </select>
          </div>

          {/* Slug Translation Mode */}
          <div className="ts-param-card">
            <div className="ts-param-header">
              <span className="ts-param-title">{ __( 'Slug Translation', 'translatesense' ) }</span>
              <span className="ts-param-badge">
                {curSlugMode === 'keep_orignal'
                  ? __( 'KEEP ORIGINAL', 'translatesense' )
                  : curSlugMode === 'title_based'
                    ? __( 'TITLE BASED', 'translatesense' )
                    : __( 'TRANSLATE SLUG', 'translatesense' )}
              </span>
            </div>
            <p className="ts-param-desc">{ __( 'How URL permalinks/slugs are generated for translated posts.', 'translatesense' ) }</p>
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
              <option value="slug_translate">{ __( 'Translate Slug (Default)', 'translatesense' ) }</option>
              <option value="title_based">{ __( 'Generate from Translated Title', 'translatesense' ) }</option>
              <option value="keep_orignal">{ __( 'Keep Original Slug', 'translatesense' ) }</option>
            </select>
          </div>
        </div>
      </div>

      {/* 5. Multilingual Setup (Polylang) Overview Card */}
      {languages && Object.keys(languages).length > 0 && (
        <div className="ts-settings-card">
          <div className="ts-settings-card-header">
            <div className="ts-settings-card-title-group">
              <h3>{ sprintf( /* translators: %s: Plugin brand name. */ __( 'Multilingual Setup (%s)', 'translatesense' ), 'Polylang' ) }</h3>
              <p>{ sprintf( /* translators: %s: Plugin brand name. */ __( 'Active languages detected from %s integration for full-site automatic and editor translations.', 'translatesense' ), 'Polylang' ) }</p>
            </div>
            <a href="admin.php?page=mlang" className="ts-btn ts-btn-secondary ts-btn-md">
              { __( 'Manage Languages ↗', 'translatesense' ) }
            </a>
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
                {languages[key].is_default && <span className="ts-lang-badge-default">{ __( 'DEFAULT', 'translatesense' ) }</span>}
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  );
}
