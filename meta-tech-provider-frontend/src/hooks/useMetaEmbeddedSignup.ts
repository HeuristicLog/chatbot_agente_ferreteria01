import { useCallback, useEffect, useRef, useState } from 'react';
import { apiRequest, ApiResponsePayload } from '../api/client';

declare global {
  interface Window {
    FB?: {
      init: (params: { appId: string; autoLogAppEvents: boolean; xfbml: boolean; version: string }) => void;
      login: (
        callback: (response: { authResponse?: { code?: string } }) => void,
        options: Record<string, unknown>
      ) => void;
    };
    fbAsyncInit?: () => void;
  }
}

export interface EmbeddedSignupConfig {
  appId: string;
  configId: string;
  graphVersion: string;
}

export interface SessionLogEntry {
  timestamp: string;
  event: string;
  waba_id?: string;
  phone_number_id?: string;
  detail?: string;
}

const ALLOWED_META_ORIGINS = new Set(['https://www.facebook.com', 'https://web.facebook.com']);

/**
 * Hook modular para Meta Embedded Signup v4 con Session Logging obligatorio (Cloud API + Coexistencia).
 * - Carga el Facebook JS SDK bajo demanda (lazy-load).
 * - Valida estrictamente el origen de postMessage contra dominios oficiales de Meta.
 * - Combina el `code` de FB.login con `{ waba_id, phone_number_id }` del evento WA_EMBEDDED_SIGNUP
 *   y completa el onboarding llamando a POST /api/meta/onboarding/complete.
 */
export function useMetaEmbeddedSignup(
  config: EmbeddedSignupConfig | null,
  onCompleted?: (res: ApiResponsePayload) => void
) {
  const [sdkReady, setSdkReady] = useState(false);
  const [launching, setLaunching] = useState(false);
  const [sessionLogs, setSessionLogs] = useState<SessionLogEntry[]>([]);

  const sessionDataRef = useRef<{ waba_id?: string; phone_number_id?: string }>({});
  const pendingCodeRef = useRef<string | null>(null);
  const activeModeRef = useRef<'cloud_api' | 'coexistence'>('cloud_api');
  const completingRef = useRef(false);

  const pushLog = useCallback((entry: Omit<SessionLogEntry, 'timestamp'>) => {
    setSessionLogs((prev) => [
      { ...entry, timestamp: new Date().toLocaleTimeString('es-EC') },
      ...prev.slice(0, 14),
    ]);
  }, []);

  const tryCompleteOnboarding = useCallback(async () => {
    const code = pendingCodeRef.current;
    const { waba_id, phone_number_id } = sessionDataRef.current;
    if (!code || !waba_id || !phone_number_id || completingRef.current) {
      return;
    }

    completingRef.current = true;
    pushLog({
      event: 'BACKEND_ONBOARDING_START',
      waba_id,
      phone_number_id,
      detail: `Completando onboarding en modo ${activeModeRef.current}...`,
    });

    const res = await apiRequest('/meta/onboarding/complete', {
      method: 'POST',
      body: JSON.stringify({
        code,
        waba_id,
        phone_number_id,
        connection_type: activeModeRef.current,
      }),
    });

    completingRef.current = false;
    pendingCodeRef.current = null;
    sessionDataRef.current = {};
    setLaunching(false);

    pushLog({
      event: res.success ? 'ONBOARDING_SUCCESS' : 'ONBOARDING_ERROR',
      waba_id,
      phone_number_id,
      detail: res.message,
    });

    onCompleted?.(res);
  }, [onCompleted, pushLog]);

  // 1. Listener seguro de Session Logging (WA_EMBEDDED_SIGNUP)
  useEffect(() => {
    const handleMessage = (event: MessageEvent) => {
      if (!ALLOWED_META_ORIGINS.has(event.origin)) {
        return;
      }

      try {
        const parsed = typeof event.data === 'string' ? JSON.parse(event.data) : event.data;
        if (!parsed || parsed.type !== 'WA_EMBEDDED_SIGNUP') {
          return;
        }

        const evtName = String(parsed.event || 'UNKNOWN');
        const payload = parsed.data || {};

        if (
          evtName === 'FINISH' ||
          evtName === 'FINISH_ONLY_WABA' ||
          evtName === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING'
        ) {
          sessionDataRef.current = {
            waba_id: payload.waba_id,
            phone_number_id: payload.phone_number_id,
          };
          pushLog({
            event: evtName,
            waba_id: payload.waba_id,
            phone_number_id: payload.phone_number_id,
            detail: 'Session Logging recibido correctamente desde Meta.',
          });
          tryCompleteOnboarding();
        } else if (evtName === 'CANCEL') {
          setLaunching(false);
          pushLog({
            event: 'CANCEL',
            detail: `Usuario canceló en el paso: ${payload.current_step || 'desconocido'}`,
          });
        } else if (evtName === 'ERROR') {
          setLaunching(false);
          pushLog({
            event: 'ERROR',
            detail: payload.error_message || 'Error reportado por Meta Embedded Signup.',
          });
        }
      } catch {
        // Ignorar mensajes postMessage que no sean JSON de Meta
      }
    };

    window.addEventListener('message', handleMessage);
    return () => window.removeEventListener('message', handleMessage);
  }, [pushLog, tryCompleteOnboarding]);

  // 2. Carga perezosa del Facebook JS SDK cuando exista appId válido
  useEffect(() => {
    if (!config?.appId) {
      setSdkReady(false);
      return;
    }

    const initSdk = () => {
      if (window.FB) {
        window.FB.init({
          appId: config.appId,
          autoLogAppEvents: true,
          xfbml: true,
          version: config.graphVersion || 'v21.0',
        });
        setSdkReady(true);
      }
    };

    if (window.FB) {
      initSdk();
      return;
    }

    window.fbAsyncInit = initSdk;

    if (!document.getElementById('facebook-jssdk')) {
      const script = document.createElement('script');
      script.id = 'facebook-jssdk';
      script.src = 'https://connect.facebook.net/en_US/sdk.js';
      script.async = true;
      script.defer = true;
      script.crossOrigin = 'anonymous';
      document.body.appendChild(script);
    }
  }, [config?.appId, config?.graphVersion]);

  // 3. Lanzador oficial de Embedded Signup v4 (Cloud API o Coexistencia)
  const launchSignup = useCallback(
    (mode: 'cloud_api' | 'coexistence'): string | null => {
      if (!config?.appId || !config?.configId) {
        return 'Configura primero App ID y Config ID en la pestaña Configuración y SSL.';
      }
      if (window.location.protocol !== 'https:' && window.location.hostname !== 'localhost') {
        return 'Meta Embedded Signup v4 requiere HTTPS en producción.';
      }
      if (!window.FB || !sdkReady) {
        return 'El SDK de Facebook aún está cargando. Intenta nuevamente en 2 segundos.';
      }

      activeModeRef.current = mode;
      pendingCodeRef.current = null;
      sessionDataRef.current = {};
      setLaunching(true);

      const extras: Record<string, unknown> = {
        sessionInfoVersion: '3',
      };
      if (mode === 'coexistence') {
        extras.featureType = 'whatsapp_business_app_onboarding';
      }

      pushLog({
        event: 'LAUNCH_EMBEDDED_SIGNUP_V4',
        detail: `Abriendo popup Meta (${mode === 'coexistence' ? 'Coexistencia · App + API' : 'Cloud API'}) con sessionInfoVersion: 3`,
      });

      window.FB.login(
        (response) => {
          const code = response?.authResponse?.code;
          if (code) {
            pendingCodeRef.current = code;
            pushLog({ event: 'OAUTH_CODE_RECEIVED', detail: 'Código OAuth recibido; sincronizando con Session Logging...' });
            tryCompleteOnboarding();
          } else {
            setLaunching(false);
            pushLog({ event: 'OAUTH_ABORTED', detail: 'No se recibió código OAuth del popup de Meta.' });
          }
        },
        {
          config_id: config.configId,
          response_type: 'code',
          override_default_response_type: true,
          extras,
        }
      );

      return null;
    },
    [config, pushLog, sdkReady, tryCompleteOnboarding]
  );

  return { sdkReady, launching, sessionLogs, launchSignup };
}
