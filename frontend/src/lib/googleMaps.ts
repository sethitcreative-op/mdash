export type MapsProvider = 'geoapify' | 'google';

export interface ParsedGoogleAddress {
  street: string;
  line2: string;
  city: string;
  state: string;
  postalCode: string;
  country: string;
  formattedAddress: string;
}

export interface AddressSuggestion {
  id: string;
  mainText: string;
  secondaryText: string;
  fullText: string;
  mode: 'geoapify' | 'new' | 'legacy';
  raw: any;
  parsed?: ParsedGoogleAddress;
}

declare global {
  interface Window {
    google?: any;
    gm_authFailure?: () => void;
  }
}

let activeApiKey = '';
let loadPromise: Promise<any> | null = null;
let authFailureMessage = '';
const authListeners = new Set<(msg: string) => void>();

export function onGoogleMapsAuthError(cb: (msg: string) => void): () => void {
  authListeners.add(cb);
  if (authFailureMessage) cb(authFailureMessage);
  return () => {
    authListeners.delete(cb);
  };
}

function notifyAuthFailure(msg: string): void {
  authFailureMessage = msg;
  authListeners.forEach((cb) => cb(msg));
}

export function loadGoogleMapsPlaces(apiKey: string): Promise<any> {
  const cleanKey = apiKey.trim();
  if (!cleanKey) {
    return Promise.reject(new Error('Google Maps API key is not configured.'));
  }

  if (typeof window === 'undefined') {
    return Promise.reject(new Error('Window is unavailable.'));
  }

  window.gm_authFailure = () => {
    notifyAuthFailure(
      'Google Maps API rejected this key or referrer. Check key restrictions, billing, and Places API in Google Cloud Console.'
    );
  };

  if (window.google?.maps?.importLibrary && activeApiKey === cleanKey) {
    return window.google.maps.importLibrary('places');
  }

  if (loadPromise && activeApiKey === cleanKey) {
    return loadPromise;
  }

  if (activeApiKey !== cleanKey) {
    const existingScript = document.querySelector('script[data-mdash-gmaps="1"]');
    if (existingScript && !window.google?.maps) {
      existingScript.remove();
    }
    authFailureMessage = '';
    loadPromise = null;
    activeApiKey = cleanKey;
  }

  loadPromise = new Promise((resolve, reject) => {
    const initPlaces = async () => {
      try {
        if (window.google?.maps?.importLibrary) {
          const placesLib = await window.google.maps.importLibrary('places');
          resolve(placesLib);
        } else if (window.google?.maps?.places) {
          resolve(window.google.maps.places);
        } else {
          reject(new Error('Google Maps Places library failed to initialize.'));
        }
      } catch (err) {
        reject(err);
      }
    };

    if (window.google?.maps) {
      initPlaces();
      return;
    }

    const script = document.createElement('script');
    script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(cleanKey)}&libraries=places&v=weekly&loading=async`;
    script.async = true;
    script.defer = true;
    script.dataset.mdashGmaps = '1';
    script.onload = () => {
      initPlaces();
    };
    script.onerror = () => {
      loadPromise = null;
      reject(new Error('Failed to load Google Maps script. Check your network connection or API key.'));
    };
    document.head.appendChild(script);
  });

  return loadPromise;
}

export async function createSessionToken(apiKey: string, provider: MapsProvider): Promise<any | undefined> {
  if (provider !== 'google') return undefined;
  const places = await loadGoogleMapsPlaces(apiKey);
  if (places?.AutocompleteSessionToken) {
    return new places.AutocompleteSessionToken();
  }
  return undefined;
}

function parseGeoapifyResult(r: any): ParsedGoogleAddress {
  const streetJoined = [r?.housenumber, r?.street].filter(Boolean).join(' ').trim();
  const street =
    streetJoined ||
    String(r?.address_line1 || '').trim() ||
    String(r?.formatted || '').split(',')[0]?.trim() ||
    '';
  const city = String(r?.city || r?.town || r?.village || r?.hamlet || r?.suburb || r?.county || '').trim();
  const state = String(r?.state_code || r?.state || '').trim();
  const postalCode = String(r?.postcode || '').trim();
  const rawCountry = String(r?.country || '').trim();
  const country =
    rawCountry === 'United States of America'
      ? 'United States'
      : rawCountry || 'United States';

  return {
    street,
    line2: '',
    city,
    state,
    postalCode,
    country,
    formattedAddress: String(r?.formatted || '').trim(),
  };
}

async function fetchGeoapifySuggestions(
  apiKey: string,
  input: string,
  signal?: AbortSignal
): Promise<{ suggestions: AddressSuggestion[]; token: undefined; error?: string }> {
  const url =
    `https://api.geoapify.com/v1/geocode/autocomplete` +
    `?text=${encodeURIComponent(input)}&format=json&limit=6&apiKey=${encodeURIComponent(apiKey.trim())}`;

  const resp = await fetch(url, { signal });
  if (!resp.ok) {
    let errDetail = '';
    try {
      const body = await resp.json();
      errDetail = String(body?.message || body?.error || '').trim();
    } catch {
      // ignore non-JSON body
    }
    if (resp.status === 401 || resp.status === 403) {
      return {
        suggestions: [],
        token: undefined,
        error: errDetail || 'Geoapify API key was rejected. Verify your API key in Geoapify.',
      };
    }
    if (resp.status === 429) {
      return {
        suggestions: [],
        token: undefined,
        error: 'Geoapify quota/rate limit reached. Please try again shortly or enter address manually.',
      };
    }
    return {
      suggestions: [],
      token: undefined,
      error: errDetail || `Geoapify lookup failed (HTTP ${resp.status}).`,
    };
  }

  const data = await resp.json();
  const list = Array.isArray(data?.results) ? data.results : [];
  const suggestions: AddressSuggestion[] = list.map((r: any, idx: number) => {
    const parsed = parseGeoapifyResult(r);
    const mainText = String(r?.address_line1 || parsed.street || r?.formatted || '').trim();
    const secondaryText =
      String(r?.address_line2 || '').trim() ||
      [parsed.city, parsed.state, parsed.postalCode, parsed.country].filter(Boolean).join(', ');
    const fullText = String(r?.formatted || [mainText, secondaryText].filter(Boolean).join(', ')).trim();
    return {
      id: String(r?.place_id || `geo-${idx}-${mainText}`),
      mainText,
      secondaryText,
      fullText,
      mode: 'geoapify' as const,
      raw: r,
      parsed,
    };
  });

  return { suggestions, token: undefined };
}

export async function fetchAddressSuggestions(
  apiKey: string,
  input: string,
  sessionToken?: any,
  provider: MapsProvider = 'geoapify',
  signal?: AbortSignal
): Promise<{ suggestions: AddressSuggestion[]; token: any; error?: string }> {
  const trimmed = input.trim();
  if (trimmed.length < 3) {
    return { suggestions: [], token: sessionToken };
  }

  if (provider === 'geoapify') {
    return fetchGeoapifySuggestions(apiKey, trimmed, signal);
  }

  if (authFailureMessage) {
    return { suggestions: [], token: sessionToken, error: authFailureMessage };
  }

  const places = await loadGoogleMapsPlaces(apiKey);

  // Primary: Places API (New) — AutocompleteSuggestion
  if (places?.AutocompleteSuggestion?.fetchAutocompleteSuggestions) {
    const token = sessionToken || (places.AutocompleteSessionToken ? new places.AutocompleteSessionToken() : undefined);
    try {
      const req: Record<string, any> = { input: trimmed };
      if (token) req.sessionToken = token;
      const resp = await places.AutocompleteSuggestion.fetchAutocompleteSuggestions(req);
      const list = Array.isArray(resp?.suggestions) ? resp.suggestions : [];
      const mapped: AddressSuggestion[] = list
        .filter((item: any) => item?.placePrediction)
        .map((item: any, idx: number) => {
          const pred = item.placePrediction;
          const main = pred.mainText?.text || pred.text?.text || '';
          const secondary = pred.secondaryText?.text || '';
          const full = pred.text?.text || [main, secondary].filter(Boolean).join(', ');
          return {
            id: pred.placeId || `gmap-${idx}-${main}`,
            mainText: main,
            secondaryText: secondary,
            fullText: full,
            mode: 'new' as const,
            raw: pred,
          };
        });
      return { suggestions: mapped, token };
    } catch (err: any) {
      if (!places?.AutocompleteService) {
        return {
          suggestions: [],
          token,
          error: err?.message || 'Unable to fetch Google Maps address suggestions.',
        };
      }
    }
  }

  // Fallback: Legacy AutocompleteService (for older GCP projects)
  if (places?.AutocompleteService) {
    const service = new places.AutocompleteService();
    const token = sessionToken || (places.AutocompleteSessionToken ? new places.AutocompleteSessionToken() : undefined);
    return new Promise((resolve) => {
      service.getPlacePredictions(
        { input: trimmed, sessionToken: token },
        (predictions: any[] | null, status: string) => {
          if (status !== 'OK' && status !== 'ZERO_RESULTS') {
            resolve({
              suggestions: [],
              token,
              error: `Google Places status: ${status}`,
            });
            return;
          }
          const mapped: AddressSuggestion[] = (predictions || []).map((p: any, idx: number) => ({
            id: p.place_id || `leg-${idx}`,
            mainText: p.structured_formatting?.main_text || p.description || '',
            secondaryText: p.structured_formatting?.secondary_text || '',
            fullText: p.description || '',
            mode: 'legacy' as const,
            raw: p,
          }));
          resolve({ suggestions: mapped, token });
        }
      );
    });
  }

  return {
    suggestions: [],
    token: sessionToken,
    error: 'Google Maps Places autocomplete is unavailable.',
  };
}

function parseAddressComponents(
  components: any[],
  formattedAddress: string,
  fallbackMainText: string,
  isNewApi: boolean
): ParsedGoogleAddress {
  const getLong = (c: any) => (isNewApi ? c?.longText : c?.long_name) || '';
  const getShort = (c: any) => (isNewApi ? c?.shortText : c?.short_name) || '';
  const findByType = (type: string) =>
    components.find((c: any) => Array.isArray(c?.types) && c.types.includes(type));

  const streetNum = getLong(findByType('street_number'));
  const route = getLong(findByType('route'));
  const premise = getLong(findByType('premise'));
  const subpremise = getLong(findByType('subpremise'));

  const cityComp =
    findByType('locality') ||
    findByType('sublocality_level_1') ||
    findByType('sublocality') ||
    findByType('postal_town') ||
    findByType('administrative_area_level_3') ||
    findByType('administrative_area_level_2');
  const city = getLong(cityComp);

  const stateComp = findByType('administrative_area_level_1');
  const state = getShort(stateComp) || getLong(stateComp);

  const zipComp = findByType('postal_code');
  const postalCode = getLong(zipComp) || getShort(zipComp);

  const countryComp = findByType('country');
  const country = getLong(countryComp) || 'United States';

  let street = [streetNum, route].filter(Boolean).join(' ').trim();
  if (!street) {
    street = premise || formattedAddress.split(',')[0]?.trim() || fallbackMainText;
  }

  let line2 = subpremise.trim();
  if (line2 && /^[a-z0-9-]+$/i.test(line2)) {
    line2 = `#${line2}`;
  }

  return {
    street,
    line2,
    city,
    state,
    postalCode,
    country,
    formattedAddress,
  };
}

export async function resolveAddressSelection(
  apiKey: string,
  suggestion: AddressSuggestion,
  sessionToken?: any
): Promise<ParsedGoogleAddress> {
  if (suggestion.mode === 'geoapify' && suggestion.parsed) {
    return suggestion.parsed;
  }

  const places = await loadGoogleMapsPlaces(apiKey);

  if (suggestion.mode === 'new' && typeof suggestion.raw?.toPlace === 'function') {
    const place = suggestion.raw.toPlace();
    await place.fetchFields({ fields: ['addressComponents', 'formattedAddress'] });
    const comps = Array.isArray(place.addressComponents) ? place.addressComponents : [];
    const formatted = String(place.formattedAddress || suggestion.fullText || '');
    return parseAddressComponents(comps, formatted, suggestion.mainText, true);
  }

  if (places?.PlacesService) {
    const svc = new places.PlacesService(document.createElement('div'));
    return new Promise((resolve, reject) => {
      svc.getDetails(
        {
          placeId: suggestion.raw?.place_id || suggestion.id,
          fields: ['address_components', 'formatted_address'],
          sessionToken,
        },
        (result: any, status: string) => {
          if (status !== 'OK' || !result) {
            reject(new Error(`Unable to retrieve address details (${status}).`));
            return;
          }
          const comps = Array.isArray(result.address_components) ? result.address_components : [];
          const formatted = String(result.formatted_address || suggestion.fullText || '');
          resolve(parseAddressComponents(comps, formatted, suggestion.mainText, false));
        }
      );
    });
  }

  return {
    street: suggestion.mainText || suggestion.fullText,
    line2: '',
    city: '',
    state: '',
    postalCode: '',
    country: 'United States',
    formattedAddress: suggestion.fullText,
  };
}
