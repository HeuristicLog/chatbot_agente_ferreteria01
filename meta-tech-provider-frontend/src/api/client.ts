export interface ApiResponsePayload<T = unknown> {
  success: boolean;
  status: 'ok' | 'error';
  http_code: number;
  error_code: string | null;
  source: 'meta' | 'meta_timeout' | 'network' | 'ssl' | 'auth' | 'validation' | 'server' | string;
  message: string;
  action_hint: string | null;
  meta_raw_code: string | null;
  duration_ms: number | null;
  errors?: Record<string, string[]>;
  data: T;
}

const API_BASE = import.meta.env.VITE_API_BASE || 'http://localhost:8095/api';
const TOKEN_KEY = 'meta_tp_sanctum_token';

export function getAuthToken(): string | null {
  return localStorage.getItem(TOKEN_KEY);
}

export function setAuthToken(token: string | null): void {
  if (token) {
    localStorage.setItem(TOKEN_KEY, token);
  } else {
    localStorage.removeItem(TOKEN_KEY);
  }
}

export async function apiRequest<T = unknown>(
  path: string,
  options: RequestInit = {},
  timeoutMs = 20000
): Promise<ApiResponsePayload<T>> {
  const controller = new AbortController();
  const timer = window.setTimeout(() => controller.abort(), timeoutMs);
  const start = performance.now();

  try {
    const token = getAuthToken();
    const headers: Record<string, string> = {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      ...(options.headers as Record<string, string> | undefined),
    };

    if (token) {
      headers.Authorization = `Bearer ${token}`;
    }

    const res = await fetch(`${API_BASE}${path}`, {
      ...options,
      headers,
      signal: controller.signal,
    });

    const elapsed = Math.round(performance.now() - start);
    const json = (await res.json().catch(() => null)) as ApiResponsePayload<T> | null;

    if (res.status === 401 && path !== '/auth/login') {
      setAuthToken(null);
    }

    if (json && typeof json.success === 'boolean') {
      return {
        ...json,
        duration_ms: json.duration_ms ?? elapsed,
      };
    }

    return {
      success: res.ok,
      status: res.ok ? 'ok' : 'error',
      http_code: res.status,
      error_code: res.ok ? null : `HTTP_${res.status}`,
      source: 'server',
      message: res.ok
        ? 'Operación completada.'
        : `El servidor respondió con código HTTP ${res.status}.`,
      action_hint: res.ok ? null : 'Verifica los logs del backend Laravel.',
      meta_raw_code: null,
      duration_ms: elapsed,
      data: (json as T) ?? (null as T),
    };
  } catch (err: unknown) {
    const elapsed = Math.round(performance.now() - start);
    if (err instanceof DOMException && err.name === 'AbortError') {
      return {
        success: false,
        status: 'error',
        http_code: 504,
        error_code: 'CLIENT_TIMEOUT',
        source: 'meta_timeout',
        message: 'La solicitud excedió el tiempo máximo de espera (20s). El servidor o Meta tardaron demasiado.',
        action_hint: 'Verifica el monitor de colas o intenta nuevamente.',
        meta_raw_code: null,
        duration_ms: elapsed,
        data: null as T,
      };
    }

    return {
      success: false,
      status: 'error',
      http_code: 0,
      error_code: 'BACKEND_UNREACHABLE',
      source: 'network',
      message: 'No se pudo conectar con el servidor backend (http://localhost:8095).',
      action_hint: 'Verifica que el contenedor Docker meta-tp-laravel-app esté encendido.',
      meta_raw_code: null,
      duration_ms: elapsed,
      data: null as T,
    };
  } finally {
    window.clearTimeout(timer);
  }
}
