/**
 * TranslateSense Dashboard Application Root
 * 2-Column SaaS Layout with TopHeader, Tab Switcher, HomeGuidePanel, Settings,
 * Gutenberg/Elementor Builders, Cache Manager, RightSidebar, and FooterBar.
 */

import { useState, useEffect, useCallback } from '@wordpress/element';
import { useDashboardData } from './hooks/useDashboardData';
import { TopHeader } from './components/TopHeader';
import { RightSidebar } from './components/RightSidebar';
import { FooterBar } from './components/FooterBar';
import { HomeGuidePanel } from './components/HomeGuidePanel';
import { SettingsTab } from './components/SettingsTab';
import { BuilderConfigTab } from './components/BuilderConfigTab';
import { CacheTab } from './components/CacheTab';
import { XmlConfigModal } from './components/XmlConfigModal';
import { DashboardIcons } from './components/DashboardIcons';
import * as dashboardService from './services/dashboardService';
import { apiRequest } from '../services/api/apiClient';
import { ENDPOINTS } from '../services/api/endpoints';
import { ReviewNotice } from '../components/ReviewNotice';
import { addUtm } from '../utils/url';
import { __, sprintf } from '@wordpress/i18n';

export function DashboardApp() {
  const {
    activeTab,
    changeTab,
    activeBuilders,
    widgetsData,
    settings,
    setSettings,
    languages,
    stats,
    activeProviders,
    providerModels,
    connectorsUrl,
    cacheCounts,
    widgetsLoading,
    settingsLoading,
    notice,
    showNotice,
    dismissNotice,
    applySettingsResponse,
    syncCacheCounts,
    refreshWidgets,
    refreshCacheStats,
    refreshCurrentTab,
  } = useDashboardData();

  const [xmlModal, setXmlModal] = useState({
    isOpen: false,
    builder: 'gutenberg',
    widget: null,
    xmlCode: '',
  });

  const [isCreatingSandbox, setIsCreatingSandbox] = useState(false);
  const [isSavingSettings, setIsSavingSettings] = useState(false);
  const [isRefreshingCache, setIsRefreshingCache] = useState(false);
  const [apiKeyErrors, setApiKeyErrors] = useState({});

  const localizedData =
    (typeof window !== 'undefined' && window.TranslateSenseData) || {};

  const showDashboardReviewNotice = Boolean(
    localizedData.showReviewNotice &&
    !localizedData.hideReviewNotice
  );

  const clearApiKeyError = useCallback((providerId) => {
    setApiKeyErrors((prev) => {
      if (!prev[providerId]) return prev;
      const next = { ...prev };
      delete next[providerId];
      return next;
    });
  }, []);

  const handleSaveSettings = useCallback(async (newSettings) => {
    setIsSavingSettings(true);
    setApiKeyErrors({});
    try {
      const payload = newSettings && newSettings.enabled_providers ? newSettings : settings;
      const res = await dashboardService.saveSettings(payload);
      if (res && res.success !== false) {
        showNotice(res.message || __('Settings saved successfully!', 'translatesense'));
        if (res.settings || res.active_providers || res.provider_models) {
          applySettingsResponse(res);
        } else {
          await refreshCurrentTab('settings');
        }
      } else {
        showNotice((res && res.message) || __('Failed to save settings', 'translatesense'), 'error');
      }
    } catch (err) {
      const errCode = err && err.data && err.data.code;
      const errMsg = (err && err.message) || __('Unknown error', 'translatesense');
      const keyErrorMatch = typeof errMsg === 'string' && errMsg.match(/^(openai|gemini|deepseek):\s*(.+)$/i);
      if (errCode === 'api_key_validation_failed' && keyErrorMatch) {
        const providerId = keyErrorMatch[1].toLowerCase();
        setApiKeyErrors({ [providerId]: keyErrorMatch[2].trim() });
      }
      showNotice(sprintf( /* translators: %s: Error message. */ __('Error saving settings: %s', 'translatesense'), errMsg), 'error');
    } finally {
      setIsSavingSettings(false);
    }
  }, [settings, showNotice, applySettingsResponse, refreshCurrentTab]);

  // Global keyboard shortcut (Ctrl+S / Cmd+S) to save settings when on settings tab
  useEffect(() => {
    const handleKeyDown = (e) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
        if (activeTab === 'settings') {
          e.preventDefault();
          handleSaveSettings(settings);
        }
      }
    };
    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, [activeTab, settings, handleSaveSettings]);

  const handleOpenXmlModal = async (builder, widget = null) => {
    let xmlCode = '';
    if (!widget) {
      try {
        const res = await dashboardService.fetchXmlConfig(builder);
        xmlCode = res.xml || res.custom_xml || '';
      } catch {
        xmlCode = '';
      }
    }
    setXmlModal({
      isOpen: true,
      builder: builder || activeTab,
      widget,
      xmlCode,
    });
  };

  const handleCloseXmlModal = () => {
    setXmlModal({ isOpen: false, builder: 'gutenberg', widget: null, xmlCode: '' });
  };

  const handleSaveXml = async (newXml) => {
    try {
      const widgetId = xmlModal.widget?.id || '';
      const res = await dashboardService.saveXmlConfig(xmlModal.builder, newXml, widgetId);
      showNotice(res.message || sprintf( /* translators: %s: XML text. */ __('%s configuration saved successfully!', 'translatesense'), 'XML'));
      handleCloseXmlModal();
      refreshWidgets().catch((err) => {
        console.warn('[TranslateSense] Could not refresh widgets after XML save:', err);
      });
    } catch (err) {
      showNotice(sprintf( /* translators: %1$s: XML text, %2$s: Error message. */ __('Error saving %1$s: %2$s', 'translatesense'), 'XML', err.message || __('Validation error', 'translatesense')), 'error');
    }
  };

  const handleGenerateConfigSandbox = async (builder = activeTab, widgetSlug = '') => {
    setIsCreatingSandbox(true);
    try {
      const res = await apiRequest(ENDPOINTS.OPEN_MAPPING_SANDBOX, {
        method: 'POST',
        data: { builder, widget_slug: widgetSlug },
      });
      if (res && res.editor_url) {
        showNotice(sprintf( /* translators: %s: Page builder name. */ __('Opening %s Editor sandbox... Add widget with placeholder \'Translate This Content\'.', 'translatesense'), builder.toUpperCase()));
        window.open(res.editor_url, '_blank');
      } else {
        showNotice(__('Sandbox generated, but no editor URL was returned.', 'translatesense'), 'info');
      }
    } catch (err) {
      showNotice(sprintf( /* translators: %s: Error message. */ __('Failed to open mapping sandbox: %s', 'translatesense'), err.message || __('Unknown error', 'translatesense')), 'error');
    } finally {
      setIsCreatingSandbox(false);
    }
  };

  const handleRefreshCache = async () => {
    setIsRefreshingCache(true);
    try {
      await refreshCacheStats();
      showNotice(__('Cache statistics refreshed successfully!', 'translatesense'));
    } catch (err) {
      showNotice(sprintf( /* translators: %s: Error message. */ __('Failed to refresh cache stats: %s', 'translatesense'), err.message || __('Unknown error', 'translatesense')), 'error');
    } finally {
      setIsRefreshingCache(false);
    }
  };

  const handleClearCache = async (type) => {
    try {
      const res = await dashboardService.clearCache(type);
      if (res && res.counts) {
        syncCacheCounts(res.counts, type);
      } else {
        await refreshCurrentTab('cache');
      }
      showNotice(res.message || __('Cache cleared successfully!', 'translatesense'));
    } catch (err) {
      showNotice(sprintf( /* translators: %s: Error message. */ __('Failed to clear cache: %s', 'translatesense'), err.message || __('Unknown error', 'translatesense')), 'error');
    }
  };

  const isActiveTabLoading =
    activeTab === 'home'
      ? false
      : activeTab === 'gutenberg' || activeTab === 'elementor'
        ? widgetsLoading
        : settingsLoading;

  const docsBaseUrl = localizedData.docsUrl || 'https://docs.dragwyb.com/';
  const siteBaseUrl = localizedData.siteUrl || 'https://dragwyb.com/';
  const headerDocsUrl = addUtm(
    `${docsBaseUrl}ai-automatic-translation-addon-for-polylang/`,
    'translatesense',
    'dashboard_header',
    'documentation'
  );
  const headerSupportUrl = addUtm(
    `${siteBaseUrl}contact/`,
    'translatesense',
    'dashboard_header',
    'support'
  );

  if (isActiveTabLoading) {
    return (
      <div className="translatesense-dashboard">
        <TopHeader
          docsUrl={headerDocsUrl}
          supportUrl={headerSupportUrl}
          pluginUrl={localizedData.pluginUrl}
        />
        <div className="ts-loading-placeholder">
          <div className="ts-spinner" />
          <p>{sprintf( /* translators: %s: plugin name. */ __('Loading %s Dashboard...', 'translatesense'), 'TranslateSense')}</p>
        </div>
      </div>
    );
  }

  const totalCacheRecords =
    (cacheCounts.strings || 0) +
    (cacheCounts.translations || 0) +
    (cacheCounts.packages || 0) +
    (cacheCounts.logs || 0);

  return (
    <div className="translatesense-dashboard">
      {/* 1. Top Header Bar */}
      <TopHeader
        docsUrl={headerDocsUrl}
        supportUrl={headerSupportUrl}
        pluginUrl={localizedData.pluginUrl}
      />

      {/* Dashboard Review Notice (shown only when install age >= 3 days and >= 5,000 translated chars) */}
      <ReviewNotice
        isVisible={showDashboardReviewNotice}
        className="ts-dashboard-review-notice"
      />

      {/* 2. Notification Banner */}
      {notice && (
        <div className={`ts-notice-banner ${notice.type || 'info'}`}>
          <div style={{ display: 'flex', alignItems: 'center', gap: '8px' }}>
            {notice.type === 'error' ? (
              DashboardIcons.alert({ size: 16 })
            ) : (
              DashboardIcons.check({ size: 16 })
            )}
            <span>{notice.message || notice.text}</span>
          </div>
          <button
            type="button"
            className="ts-notice-close"
            onClick={dismissNotice}
            aria-label={__('Close', 'translatesense')}
          >
            {DashboardIcons.close({ size: 14 })}
          </button>
        </div>
      )}

      {/* 3. Two-Column Layout (Main Area + Right Sidebar) */}
      <div className="ts-dashboard-layout">
        {/* Left Main Column */}
        <main className="ts-main-column">
          {/* Tabs Card */}
          <nav className="ts-tabs-card" aria-label={__('Dashboard Tabs', 'translatesense')}>
            <button
              type="button"
              className={`ts-tab-btn ${activeTab === 'home' ? 'active' : ''}`}
              onClick={() => changeTab('home')}
            >
              <span className="ts-tab-icon" style={{ display: 'inline-flex', marginRight: '6px' }}>
                {DashboardIcons.home({ size: 14 })}
              </span>
              {__('Home', 'translatesense')}
            </button>

            <button
              type="button"
              className={`ts-tab-btn ${activeTab === 'settings' ? 'active' : ''} ${settingsLoading ? 'is-loading' : ''}`}
              aria-busy={settingsLoading || undefined}
              onClick={() => changeTab('settings')}
            >
              {__('General Settings', 'translatesense')}
              {settingsLoading && <span className="ts-tab-loading-spinner" aria-hidden="true" />}
            </button>

            {activeBuilders.gutenberg && (
              <button
                type="button"
                className={`ts-tab-btn ${activeTab === 'gutenberg' ? 'active' : ''} ${widgetsLoading ? 'is-loading' : ''}`}
                aria-busy={widgetsLoading || undefined}
                onClick={() => changeTab('gutenberg')}
              >
                {sprintf( /* translators: %s: Editor brand name. */ __('%s Blocks', 'translatesense'), 'Gutenberg')}
                <span className={`ts-tab-count ${widgetsLoading ? 'is-skeleton' : ''}`}>
                  {widgetsLoading ? '' : (widgetsData.gutenberg ? widgetsData.gutenberg.length : 0)}
                </span>
              </button>
            )}

            {activeBuilders.elementor && (
              <button
                type="button"
                className={`ts-tab-btn ${activeTab === 'elementor' ? 'active' : ''} ${widgetsLoading ? 'is-loading' : ''}`}
                aria-busy={widgetsLoading || undefined}
                onClick={() => changeTab('elementor')}
              >
                {sprintf( /* translators: %s: Page builder brand name. */ __('%s Widgets', 'translatesense'), 'Elementor')}
                <span className={`ts-tab-count ${widgetsLoading ? 'is-skeleton' : ''}`}>
                  {widgetsLoading ? '' : (widgetsData.elementor ? widgetsData.elementor.length : 0)}
                </span>
              </button>
            )}

            <button
              type="button"
              className={`ts-tab-btn ${activeTab === 'cache' ? 'active' : ''} ${settingsLoading ? 'is-loading' : ''}`}
              aria-busy={settingsLoading || undefined}
              onClick={() => changeTab('cache')}
            >
              <span className="ts-tab-icon" style={{ display: 'inline-flex', marginRight: '6px' }}>
                {DashboardIcons.database({ size: 14 })}
              </span>
              {__('Cache', 'translatesense')}
              <span className={`ts-tab-count ${settingsLoading ? 'is-skeleton' : ''}`}>
                {settingsLoading ? '' : totalCacheRecords.toLocaleString()}
              </span>
            </button>
          </nav>

          {/* Active Tab Content */}
          {activeTab === 'home' && (
            <HomeGuidePanel
              onNavigateTab={changeTab}
              activeBuilders={activeBuilders}
              activeProviders={activeProviders}
              languages={languages}
              cacheCounts={cacheCounts}
              polylangActive={localizedData.polylangActive !== false}
              bulkTranslateUrl="edit.php"
            />
          )}

          {activeTab === 'settings' && (
            <SettingsTab
              settings={settings}
              setSettings={setSettings}
              onSave={handleSaveSettings}
              languages={languages}
              showNotice={showNotice}
              activeProviders={activeProviders}
              connectorsUrl={connectorsUrl}
              providerModels={providerModels}
              apiKeyErrors={apiKeyErrors}
              onClearApiKeyError={clearApiKeyError}
            />
          )}

          {(activeTab === 'gutenberg' || activeTab === 'elementor') && (
            <BuilderConfigTab
              key={activeTab}
              activeTab={activeTab}
              widgets={widgetsData[activeTab] || []}
              onOpenXmlModal={handleOpenXmlModal}
              onGenerateSandbox={handleGenerateConfigSandbox}
              isCreatingSandbox={isCreatingSandbox}
            />
          )}

          {activeTab === 'cache' && (
            <CacheTab
              cacheCounts={cacheCounts}
              onRefreshCache={handleRefreshCache}
              isRefreshing={isRefreshingCache}
              onClearCache={handleClearCache}
            />
          )}
        </main>

        {/* Right Sidebar */}
        <RightSidebar
          stats={stats}
          loading={settingsLoading}
          docsUrl={localizedData.docsUrl}
          siteUrl={siteBaseUrl}
        />
      </div>

      {/* 4. Footer Bar */}
      <FooterBar
        activeTab={activeTab}
        onSaveSettings={() => handleSaveSettings(settings)}
        isSaving={isSavingSettings}
        cacheCounts={cacheCounts}
        onRefreshCache={handleRefreshCache}
        isRefreshing={isRefreshingCache}
        onClearCache={handleClearCache}
        pluginUrl={localizedData.pluginUrl}
      />

      {/* XML Configuration Modal */}
      {xmlModal.isOpen && (
        <XmlConfigModal
          widget={xmlModal.widget}
          builder={xmlModal.builder}
          xmlCode={xmlModal.xmlCode}
          onClose={handleCloseXmlModal}
          onSave={handleSaveXml}
        />
      )}
    </div>
  );
}
