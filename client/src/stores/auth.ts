// src/stores/auth.ts
import { ref, computed } from 'vue'
import { defineStore } from 'pinia'
import api, { ensureCsrfCookie } from '@/api/axios'  // твой Axios с withCredentials: true
import { devVisualUser, isDevVisualAuthEnabled } from '@/dev/visualAcceptance'

export const useAuthStore = defineStore('auth', () => {
  const user = ref<any>(null)
  const isAuthenticated = ref(false)
  const authChecked = ref(false)  // флаг: авторизация уже проверена
  const isRussiaIp = ref(true)  // флаг: используется ли РФ IP (по умолчанию true для безопасности)

  /** Пользователь авторизован, но не завершил onboarding */
  const needsOnboarding = computed(() => {
    return isAuthenticated.value && user.value && !user.value.registration_completed_at
  })

  // Проверка текущего пользователя
  async function checkAuth(force = false) {
    if (isDevVisualAuthEnabled) {
      user.value = devVisualUser
      isRussiaIp.value = true
      isAuthenticated.value = true
      authChecked.value = true
      console.warn('[AUTH] DEV visual auth is enabled. Production auth flow is bypassed locally only.')
      return
    }

    if (authChecked.value && !force) {
      console.log('[AUTH] Already checked, skipping (use force=true to recheck)');
      return;
    }

    console.log('[AUTH] Checking authentication...');

    try {
      // Обновляем CSRF-cookie параллельно, не задерживая /api/me: для GET-запроса CSRF не нужен,
      // а до ответа /api/me приложение ничего не рисует. POST-запросы защищены отдельно:
      // вход сам запрашивает cookie, а на 419 перехватчик axios получает её и повторяет запрос.
      void ensureCsrfCookie(2000)
        .then(() => console.log('[AUTH] CSRF token refreshed'))
        .catch((e: unknown) => {
          // Это не критично, может быть offline или уже есть токен
          console.debug('[AUTH] CSRF cookie note:', e instanceof Error ? e.message : e)
        })

      // Проверяем авторизацию
      console.log('[AUTH] Requesting /api/me...');
      const response = await api.get('/api/me', { timeout: 5000 })
      user.value = response.data
      isRussiaIp.value = response.data.is_russia_ip ?? true  // Сохраняем флаг IP
      isAuthenticated.value = true
      console.log('[AUTH] ✅ Authenticated as:', response.data.email || response.data.id, '| RU IP:', isRussiaIp.value)
    } catch (error: any) {
      console.log('[AUTH] ❌ Not authenticated:', error.response?.status || error.message)
      user.value = null
      isAuthenticated.value = false
    } finally {
      authChecked.value = true
      console.log('[AUTH] Check complete. Authenticated:', isAuthenticated.value)
    }
  }

  // Logout
  async function logout(options?: { skipApi?: boolean }) {
    try {
      if (!options?.skipApi) {
        await api.post('/api/logout')
      }
    } catch (error) {
      console.error('Ошибка при logout:', error)
    } finally {
      user.value = null
      isAuthenticated.value = false
      authChecked.value = false
      isRussiaIp.value = true  // Сбросить флаг при выходе
    }
  }

  return { user, isAuthenticated, authChecked, needsOnboarding, isRussiaIp, checkAuth, logout }
})
