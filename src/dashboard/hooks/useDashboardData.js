import { useState, useEffect, useCallback, useRef } from '@wordpress/element';
import * as dashboardService from '../services/dashboardService';
import { __ } from '@wordpress/i18n';

export function useDashboardData() {
  const localizedData =
    (typeof window !== 'undefined' && window.TranslateSenseData) || {};

  const getInitialTab = () => {
    if (typeof window === 'undefined') return 'home';
    const params = new URLSearchParams(window.location.search);
    const urlTab = params.get('tab');
    if (urlTab === 'translatesense') return 'home';
    const validTabs = ['home', 'settings', 'gutenberg', 'elementor', 'cache'];
    return urlTab && validTabs.includes(urlTab) ? urlTab : 'home';
  };

  const [activeTab, setActiveTab] = useState(getInitialTab);
  const [activeBuilders, setActiveBuilders] = useState(
    localizedData.activeBuilders || { gutenberg: true, elementor: false }
  );
  const [widgetsData, setWidgetsData] = useState({ gutenberg: [], elementor: [] });
  const noticeTimerRef = useRef(null);
  const [settings, setSettings] = useState({
    openai_api_key: '',
    openai_model: 'gpt-4o-mini',
    gemini_api_key: '',
    gemini_model: 'gemini-2.0-flash',
    deepseek_api_key: '',
    deepseek_model: 'deepseek-chat',
    claude_model: '',
    enabled_providers: ['chrome_ai', 'google_translate', 'openai', 'gemini', 'deepseek', 'claude'],
    translation_context: '',
    enable_string_translation: true,
    admin_string_translation: false,
    frontend_string_translation: false,
    menu_sync: false,
  });
  const [languages, setLanguages] = useState(localizedData.languages || {});
  const [stats, setStats] = useState({});
  const [activeProviders, setActiveProviders] = useState(localizedData.activeProviders || {});
  const [providerModels, setProviderModels] = useState(localizedData.providerModels || {});
  const [connectorsUrl] = useState(localizedData.connectorsUrl || 'options-connectors.php');
  const [widgetsLoading, setWidgetsLoading] = useState(true);
  const [settingsLoading, setSettingsLoading] = useState(true);
  const loading = widgetsLoading || settingsLoading;
  const [notice, setNotice] = useState(null);
  const [cacheCounts, setCacheCounts] = useState({
    strings: 0,
    translations: 0,
    logs: 0,
    packages: 0,
  });

  const showNotice = useCallback((message, type = 'success', duration = 5000) => {
    if (noticeTimerRef.current) {
      clearTimeout(noticeTimerRef.current);
      noticeTimerRef.current = null;
    }
    setNotice({ message, type });
    if (duration > 0) {
      noticeTimerRef.current = setTimeout(() => {
        noticeTimerRef.current = null;
        setNotice((current) => (current && current.message === message ? null : current));
      }, duration);
    }
  }, []);

  useEffect(() => {
    return () => {
      if (noticeTimerRef.current) {
        clearTimeout(noticeTimerRef.current);
      }
    };
  }, []);

  const dismissNotice = useCallback(() => setNotice(null), []);

  const changeTab = useCallback((tab) => {
    setActiveTab(tab);
    if (typeof window !== 'undefined' && window.history && window.history.replaceState) {
      const url = new URL(window.location.href);
      url.searchParams.set('tab', tab);
      window.history.replaceState({}, '', url);
    }
  }, []);

  const applySettingsResponse = useCallback((settingsData) => {
    if (!settingsData) return;

    if (settingsData.settings) {
      setSettings((prev) => ({ ...prev, ...settingsData.settings }));
    }
    if (settingsData.languages) {
      setLanguages(settingsData.languages);
    }
    if (settingsData.activeBuilders || settingsData.active_builders) {
      setActiveBuilders(settingsData.activeBuilders || settingsData.active_builders);
    }
    if (settingsData.active_providers) {
      setActiveProviders(settingsData.active_providers);
    }
    if (settingsData.provider_models) {
      setProviderModels(settingsData.provider_models);
    }
    if (settingsData.cache_counts) {
      setCacheCounts(settingsData.cache_counts);
    }
    if (settingsData.stats) {
      setStats(settingsData.stats);
    }
  }, []);

  const syncCacheCounts = useCallback((counts, clearedType = null) => {
    if (!counts) return;

    setCacheCounts(counts);
    setStats((prev) => {
      if (!prev || Object.keys(prev).length === 0) return prev;
      const next = { ...prev };
      if (counts.packages !== undefined) {
        next.total_packages = counts.packages;
      }
      if (
        (clearedType === 'translations' || clearedType === 'all') &&
        counts.translations !== undefined
      ) {
        next.cached_results = counts.translations;
      }
      return next;
    });
  }, []);

  const refreshSettings = useCallback(async () => {
    const res = await dashboardService.fetchSettings();
    applySettingsResponse(res);
    return res;
  }, [applySettingsResponse]);

  const refreshWidgets = useCallback(async () => {
    const res = await dashboardService.fetchWidgets();
    if (res) {
      setWidgetsData(res);
    }
    return res;
  }, []);

  const refreshCacheStats = useCallback(async () => {
    const res = await dashboardService.fetchCacheStats();
    if (res && res.counts) {
      syncCacheCounts(res.counts);
    }
    return res;
  }, [syncCacheCounts]);

  const refreshCurrentTab = useCallback(
    async (tab = activeTab) => {
      if (tab === 'gutenberg' || tab === 'elementor') {
        return refreshWidgets();
      }
      if (tab === 'cache') {
        return refreshCacheStats();
      }
      return refreshSettings();
    },
    [activeTab, refreshWidgets, refreshCacheStats, refreshSettings]
  );

  const loadData = useCallback(async () => {
    const widgetsPromise = dashboardService
      .fetchWidgets()
      .then((res) => {
        if (res) {
          setWidgetsData(res);
        }
      })
      .catch((err) => {
        console.warn('[TranslateSense] Dashboard widgets fetch error:', err);
      })
      .finally(() => {
        setWidgetsLoading(false);
      });

    const settingsPromise = dashboardService
      .fetchSettings()
      .then((res) => {
        if (res) {
          applySettingsResponse(res);
          if (!res.cache_counts) {
            refreshCacheStats().catch(() => {});
          }
        }
      })
      .catch((err) => {
        showNotice(__( 'Something went wrong while fetching the data.', 'translatesense' ), 'error');
        console.warn('[TranslateSense] Dashboard settings fetch error:', err);
      })
      .finally(() => {
        setSettingsLoading(false);
      });

    await Promise.allSettled([widgetsPromise, settingsPromise]);
  }, [applySettingsResponse, refreshCacheStats, showNotice]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  return {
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
    setCacheCounts,
    loading,
    widgetsLoading,
    settingsLoading,
    notice,
    showNotice,
    dismissNotice,
    loadData,
    applySettingsResponse,
    syncCacheCounts,
    refreshSettings,
    refreshWidgets,
    refreshCacheStats,
    refreshCurrentTab,
  };
}

