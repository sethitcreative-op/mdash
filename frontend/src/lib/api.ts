let _csrfToken = '';
let _onUnauthorized: (() => void) | null = null;

export function setCsrfToken(token: string) {
  _csrfToken = token || '';
}

export function getCsrfToken(): string {
  return _csrfToken;
}

export function setUnauthorizedHandler(fn: (() => void) | null) {
  _onUnauthorized = fn;
}

export class ApiError extends Error {
  status: number;
  payload: unknown;
  constructor(message: string, status = 400, payload: unknown = null) {
    super(message);
    this.status = status;
    this.payload = payload;
  }
}

async function coreRequest<T = any>(
  url: string,
  options: RequestInit & { timeoutMs?: number } = {}
): Promise<T> {
  const timeoutMs = options.timeoutMs ?? 30000;
  const controller = new AbortController();
  const timer = window.setTimeout(() => controller.abort(), timeoutMs);

  const method = (options.method || 'GET').toUpperCase();
  const headers = new Headers(options.headers || {});
  headers.set('Accept', 'application/json');
  headers.set('X-Requested-With', 'XMLHttpRequest');

  if (method !== 'GET' && method !== 'HEAD' && _csrfToken) {
    headers.set('X-CSRF-TOKEN', _csrfToken);
  }

  try {
    const res = await fetch(url, {
      ...options,
      method,
      headers,
      credentials: 'same-origin',
      signal: controller.signal,
    });

    const ct = res.headers.get('content-type') || '';
    const isJson = ct.toLowerCase().includes('application/json');
    let data: any = null;
    if (isJson) {
      const raw = await res.text();
      const cleaned = raw.replace(/^\uFEFF/, '').trim();
      if (cleaned !== '') {
        try {
          data = JSON.parse(cleaned);
        } catch {
          throw new ApiError('Server returned an invalid JSON response.', res.status, raw);
        }
      }
    } else {
      const text = await res.text();
      const cleaned = text.replace(/^\uFEFF/, '').trim();
      if (cleaned.startsWith('{') || cleaned.startsWith('[')) {
        try {
          data = JSON.parse(cleaned);
        } catch {
          data = text;
        }
      } else {
        data = text;
      }
    }

    if (res.status === 401) {
      if (_onUnauthorized) {
        _onUnauthorized();
      }
      throw new ApiError(
        (data && typeof data === 'object' && data.message) || 'Session expired. Please log in again.',
        401,
        data
      );
    }

    if (!res.ok) {
      const msg = (data && typeof data === 'object' && (data.message || data.error)) || `Request failed (${res.status})`;
      throw new ApiError(String(msg), res.status, data);
    }

    if (res.status !== 204 && (typeof data !== 'object' || data === null)) {
      const cleaned = typeof data === 'string' ? data.replace(/^\uFEFF/, '').trim() : '';
      if (cleaned === '') {
        throw new ApiError(`Server returned an empty response (${res.status}).`, res.status, data);
      }
      if (/^(?:<!doctype\s+html|<html[\s>])/i.test(cleaned)) {
        throw new ApiError('Server returned HTML instead of JSON. Please verify the PHP API backend is reachable.', res.status, data);
      }
      throw new ApiError(`Unexpected non-JSON response from server: ${cleaned.slice(0, 300)}`, res.status, data);
    }

    return data as T;
  } catch (err: any) {
    if (err && err.name === 'AbortError') {
      throw new ApiError('Request timed out. Please check your internet connection and retry.', 408);
    }
    if (err instanceof TypeError || (typeof navigator !== 'undefined' && navigator.onLine === false)) {
      throw new ApiError('Unable to reach the server. Please check your network connection and retry.', 0);
    }
    throw err;
  } finally {
    window.clearTimeout(timer);
  }
}

async function blobRequest(
  url: string,
  init: RequestInit,
  defaultFilename = 'download.pdf'
): Promise<{ blob: Blob; filename: string }> {
  const controller = new AbortController();
  const timer = window.setTimeout(() => controller.abort(), 45000);
  try {
    const res = await fetch(url, {
      ...init,
      credentials: 'same-origin',
      signal: controller.signal,
    });

    if (res.status === 401) {
      if (_onUnauthorized) _onUnauthorized();
      throw new ApiError('Session expired. Please log in again.', 401);
    }

    if (!res.ok) {
      const text = await res.text().catch(() => '');
      let parsed: any = null;
      try {
        parsed = JSON.parse(text.replace(/^\uFEFF/, '').trim());
      } catch {
        parsed = null;
      }
      const msg = (parsed && (parsed.message || parsed.error)) || `Request failed (${res.status})`;
      throw new ApiError(String(msg), res.status, parsed || text);
    }

    const blob = await res.blob();
    const disp = res.headers.get('Content-Disposition') || '';
    const match = disp.match(/filename="?([^";\n]+)"?/i);
    return {
      blob,
      filename: (match ? match[1] : defaultFilename).trim(),
    };
  } catch (err: any) {
    if (err && err.name === 'AbortError') {
      throw new ApiError('Request timed out. Please check your internet connection and retry.', 408);
    }
    if (err instanceof TypeError || (typeof navigator !== 'undefined' && navigator.onLine === false)) {
      throw new ApiError('Unable to reach the server. Please check your network connection and retry.', 0);
    }
    throw err;
  } finally {
    window.clearTimeout(timer);
  }
}

export function apiGetBlob(
  url: string,
  defaultFilename = 'download'
): Promise<{ blob: Blob; filename: string }> {
  return blobRequest(
    url,
    {
      method: 'GET',
      headers: new Headers({ 'X-Requested-With': 'XMLHttpRequest' }),
    },
    defaultFilename
  );
}

export async function apiPostBlob(
  url: string,
  body: unknown,
  defaultFilename = 'download.pdf'
): Promise<{ blob: Blob; filename: string }> {
  const headers = new Headers({
    'Content-Type': 'application/json; charset=UTF-8',
    'X-Requested-With': 'XMLHttpRequest',
  });
  if (_csrfToken) {
    headers.set('X-CSRF-TOKEN', _csrfToken);
  }
  return blobRequest(
    url,
    {
      method: 'POST',
      headers,
      body: JSON.stringify(body),
    },
    defaultFilename
  );
}

export function apiGet<T = any>(url: string, params?: Record<string, string | number | boolean | null | undefined>): Promise<T> {
  if (!params) {
    return coreRequest<T>(url, { method: 'GET' });
  }
  const sp = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v !== undefined && v !== null && String(v) !== '') {
      sp.append(k, String(v));
    }
  });
  const qs = sp.toString();
  const fullUrl = qs ? `${url}${url.includes('?') ? '&' : '?'}${qs}` : url;
  return coreRequest<T>(fullUrl, { method: 'GET' });
}

export function apiPostJson<T = any>(url: string, body: unknown, timeoutMs?: number): Promise<T> {
  return coreRequest<T>(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json; charset=UTF-8' },
    body: JSON.stringify(body),
    ...(timeoutMs ? { timeoutMs } : {}),
  });
}

export function apiPostFormUrlEncoded<T = any>(url: string, fields: Record<string, string | number | boolean | null | undefined>): Promise<T> {
  const sp = new URLSearchParams();
  Object.entries(fields).forEach(([k, v]) => {
    if (v !== undefined && v !== null) {
      sp.append(k, String(v));
    }
  });
  if (_csrfToken && !sp.has('csrf_token')) {
    sp.append('csrf_token', _csrfToken);
  }
  return coreRequest<T>(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
    body: sp.toString(),
  });
}

export function apiPostFormData<T = any>(url: string, formData: FormData, timeoutMs?: number): Promise<T> {
  if (_csrfToken && !formData.has('csrf_token')) {
    formData.append('csrf_token', _csrfToken);
  }
  return coreRequest<T>(url, {
    method: 'POST',
    body: formData,
    ...(timeoutMs ? { timeoutMs } : {}),
  });
}
