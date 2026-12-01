import axios from 'axios';
import type { Router } from 'vue-router'
import { getDevVisualApiMock, isDevVisualAuthEnabled, updateDevVisualPosition } from '@/dev/visualAcceptance'
import { isTechnicalMessage, messageForStatus } from './userMessage'
import { hasCryptoWork, isCryptoPath, safeIntended } from '@/modules/crypto/navigation'

// Диагностические логи запросов — только в режиме разработки.
const debugLog: (...args: unknown[]) => void = import.meta.env.DEV ? console.log.bind(console) : () => {}

// All repository API calls already use absolute '/api/...' paths.
// Keep axios rooted at '/' so '/api' is not duplicated when VITE_API_URL='/api'.
const configuredBaseURL = import.meta.env.VITE_API_URL || '/'
const normalizedBaseURL =
  configuredBaseURL === '/api' || configuredBaseURL === '/api/'
    ? '/'
    : configuredBaseURL
const baseURL = normalizedBaseURL;

debugLog('[AXIOS] Initializing with baseURL:', baseURL);
debugLog('[AXIOS] Current origin:', window.location.origin);
debugLog('[AXIOS] Current href:', window.location.href);

const api = axios.create({
  baseURL: baseURL,
  withCredentials: true,  // Отправляет/принимает куки
  timeout: 30000, // 30 секунд
  headers: {
    'Accept': 'application/json',
    'Content-Type': 'application/json',
  }
});

// Sanctum CSRF must always hit /sanctum/* directly and must not inherit /api baseURL.
const csrfClient = axios.create({
  withCredentials: true,
  timeout: 5000,
  headers: {
    'Accept': 'application/json',
  }
});

export function ensureCsrfCookie(timeout = 5000) {
  return csrfClient.get('/sanctum/csrf-cookie', { timeout });
}

// Инициализируем CSRF токен при запуске
debugLog('[AXIOS] Initializing CSRF token...');
ensureCsrfCookie()
  .then(() => {
    debugLog('[AXIOS] ✅ CSRF token initialized successfully');
  })
  .catch(err => {
    console.warn('[AXIOS] ⚠️ CSRF cookie initialization warning:', err.message);
    console.warn('[AXIOS] This may be normal if XSRF-TOKEN is already in cookies');
  });

export type AxiosAuthInterceptorOptions = {
  router: Router
  onUnauthorized: () => void | Promise<void>
}

let interceptorsInstalled = false

export function setupAxiosInterceptors(options: AxiosAuthInterceptorOptions) {
  if (interceptorsInstalled) return
  interceptorsInstalled = true

  const { router, onUnauthorized } = options

  // Request interceptor для логирования
  api.interceptors.request.use(
    config => {
      const csrfToken = document.cookie
        .split('; ')
        .find(row => row.startsWith('XSRF-TOKEN='))
        ?.split('=')[1];
      
      debugLog('[AXIOS REQUEST]', {
        method: config.method?.toUpperCase(),
        url: config.url,
        baseURL: config.baseURL,
        fullURL: (config.baseURL || '') + (config.url || ''),
        withCredentials: config.withCredentials,
        hasCsrfToken: !!csrfToken,
      });
      
      const demoPosition = updateDevVisualPosition(config.method, config.url, config.data)
      if (demoPosition) {
        config.adapter = async request => ({
          data: demoPosition,
          status: 200,
          statusText: 'OK',
          headers: {},
          config: request,
        })
      }
      return config;
    },
    error => {
      console.error('[AXIOS REQUEST ERROR]', error);
      return Promise.reject(error);
    }
  );

  api.interceptors.response.use(
    response => {
      debugLog('[AXIOS RESPONSE]', {
        status: response.status,
        url: response.config.url,
        headers: response.headers
      });
      return response;
    },
    async (error) => {
      sanitizeErrorResponseMessage(error)

      // Логируем сетевые ошибки
      if (error.code === 'ERR_NETWORK' || error.message === 'Network Error') {
        console.error('❌ Network error:', {
          message: error.message,
          baseURL: api.defaults.baseURL,
          url: error.config?.url,
          fullUrl: baseURL
        });
      }

      const status = error.response?.status
      const config = error.config || {}
      const url = typeof config.url === 'string' ? config.url : ''
      const currentPath = router.currentRoute.value.path
      const preservePage = config.preservePageOnAuthFailure === true ||
        (isCryptoPath(currentPath) && hasCryptoWork())
      const devMockData = getDevVisualApiMock(config.method, url, config.data)

      if (devMockData !== undefined) {
        console.warn('[AXIOS] DEV visual API mock response:', config.method?.toUpperCase(), url)
        return Promise.resolve({
          data: devMockData,
          status: 200,
          statusText: 'OK',
          headers: {},
          config,
        })
      }

      // Обработка 419 (CSRF expired): один refresh и один retry
      if (status === 419 && !config._csrfRetry) {
        config._csrfRetry = true
        try {
          await ensureCsrfCookie()
          return api.request(config)
        } catch (csrfError) {
          if (preservePage) return Promise.reject(csrfError)
          try {
            await onUnauthorized()
          } catch {}

          const current = router.currentRoute.value
          if (current.name !== 'login') {
            await router.replace({ name: 'login', query: { intended: safeIntended(current.fullPath) } })
          }
          return Promise.reject(csrfError)
        }
      }

      // 401: чистим auth state и уводим на login (кроме auth-эндпоинтов)
      if (status === 401 && !isDevVisualAuthEnabled && !preservePage) {
        const isAuthEndpoint =
          url.includes('/api/login') ||
          url.includes('/api/logout') ||
          url.includes('/api/forgot-password') ||
          url.includes('/api/reset-password') ||
          url.includes('/api/me') ||
          url.includes('/api/auth/pin/') ||
          url.includes('/api/auth/phone/') ||
          url.includes('/api/auth/yandex/') ||
          url.includes('/api/register/complete');  // Phone/Yandex/onboarding auth endpoints

        if (!isAuthEndpoint && !config._handled401) {
          config._handled401 = true

          // Проверяем причину завершения сеанса
          const reason = error.response?.data?.reason
          const sessionTerminated = reason === 'session_terminated'

          debugLog('[AXIOS] 401 Unauthorized, redirecting to login',
            sessionTerminated ? '(session terminated by another device)' : ''
          );

          try {
            await onUnauthorized()
          } catch {}

          const current = router.currentRoute.value
          if (current.name !== 'login') {
            const query: any = { intended: safeIntended(current.fullPath) }
            if (sessionTerminated) {
              query.message = 'session-terminated'
            }
            await router.replace({ name: 'login', query })
          }
        } else {
          debugLog('[AXIOS] 401 on auth endpoint or /api/me, not redirecting');
        }
      }

      return Promise.reject(error)
    }
  )
}

/**
 * Подменяет технический текст ошибки сервера (SQL, пути, классы исключений)
 * на безопасное сообщение до того, как его прочитает любой экран.
 * Исходный текст доступен в DEV-консоли.
 */
function sanitizeErrorResponseMessage(error: { response?: { status?: number; data?: unknown } }) {
  const data = error?.response?.data
  if (!data || typeof data !== 'object') return
  const payload = data as { message?: unknown }
  if (!isTechnicalMessage(payload.message)) return
  if (import.meta.env.DEV) {
    console.warn('[AXIOS] Технический текст ошибки скрыт от пользователя:', payload.message)
  }
  payload.message = messageForStatus(error.response?.status)
}

export default api;
