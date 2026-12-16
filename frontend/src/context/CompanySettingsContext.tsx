import React, { createContext, useCallback, useContext, useEffect, useState } from 'react';
import { companySettingsService } from '../services';
import { useAuth } from './AuthContext';
import { DEFAULT_COMPANY_SETTINGS, type CompanySettings } from '../types';

const STORAGE_KEY = 'mdash_company_settings';

interface CompanySettingsContextValue {
  settings: CompanySettings;
  loading: boolean;
  refreshSettings: () => Promise<CompanySettings | null>;
  applySettings: (next: Partial<CompanySettings>) => void;
}

const CompanySettingsContext = createContext<CompanySettingsContextValue | null>(null);

function readCachedSettings(): CompanySettings {
  try {
    const raw = window.localStorage.getItem(STORAGE_KEY);
    if (!raw) return DEFAULT_COMPANY_SETTINGS;
    const parsed = JSON.parse(raw);
    if (parsed && typeof parsed === 'object') {
      return { ...DEFAULT_COMPANY_SETTINGS, ...parsed };
    }
  } catch {
    // ignore storage read errors
  }
  return DEFAULT_COMPANY_SETTINGS;
}

function writeCachedSettings(next: CompanySettings): void {
  try {
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify(next));
  } catch {
    // ignore storage write errors
  }
}

export const CompanySettingsProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const { authenticated } = useAuth();
  const [settings, setSettings] = useState<CompanySettings>(readCachedSettings);
  const [loading, setLoading] = useState(true);

  const applySettings = useCallback((next: Partial<CompanySettings>) => {
    setSettings((prev) => {
      const merged: CompanySettings = { ...DEFAULT_COMPANY_SETTINGS, ...prev, ...next };
      writeCachedSettings(merged);
      return merged;
    });
  }, []);

  const refreshSettings = useCallback(async () => {
    try {
      const res = await companySettingsService.get();
      if (res?.success && res.data) {
        let merged: CompanySettings = DEFAULT_COMPANY_SETTINGS;
        setSettings((prev) => {
          merged = {
            ...DEFAULT_COMPANY_SETTINGS,
            ...prev,
            ...res.data,
            admin_email: res.data.admin_email ?? '',
          };
          writeCachedSettings(merged);
          return merged;
        });
        return merged;
      }
    } catch {
      // keep cached/default settings if request fails
    } finally {
      setLoading(false);
    }
    return null;
  }, []);

  useEffect(() => {
    refreshSettings();
  }, [refreshSettings, authenticated]);

  // Keep browser tab title and favicon synced with website name & uploaded logo
  useEffect(() => {
    const siteTitle = (settings.website_name || '').trim() || DEFAULT_COMPANY_SETTINGS.website_name;
    document.title = siteTitle;

    const iconHref = (settings.logo_url || '').trim() || '/pics/mgp-clear.png';
    let iconLink = document.querySelector<HTMLLinkElement>('link[rel="icon"]');
    if (!iconLink) {
      iconLink = document.createElement('link');
      iconLink.rel = 'icon';
      document.head.appendChild(iconLink);
    }
    if (iconLink.getAttribute('href') !== iconHref) {
      iconLink.setAttribute('href', iconHref);
    }
  }, [settings.website_name, settings.logo_url]);

  return (
    <CompanySettingsContext.Provider value={{ settings, loading, refreshSettings, applySettings }}>
      {children}
    </CompanySettingsContext.Provider>
  );
};

export function useCompanySettings(): CompanySettingsContextValue {
  const ctx = useContext(CompanySettingsContext);
  if (!ctx) {
    throw new Error('useCompanySettings must be used inside CompanySettingsProvider');
  }
  return ctx;
}
