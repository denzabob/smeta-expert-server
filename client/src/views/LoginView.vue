<template>
  <div class="login-page">
    <!-- Абстрактный фон в цветах темы: размытые пятна primary / secondary / tertiary -->
    <div class="login-bg" aria-hidden="true">
      <span class="login-bg__blob login-bg__blob--a" />
      <span class="login-bg__blob login-bg__blob--b" />
      <span class="login-bg__blob login-bg__blob--c" />
      <span class="login-bg__grid" />
    </div>

    <main class="login-main">
      <div class="login-brand">
        <img :src="brandLogo" alt="" class="login-brand__logo" width="40" height="40" />
        <span class="login-brand__name">ПРИЗМА</span>
      </div>

      <section class="login-card" aria-labelledby="login-title">
        <header class="login-card__head">
          <h1 id="login-title" class="login-card__title">{{ cardTitle }}</h1>
          <p v-if="cardSubtitle" class="login-card__subtitle">{{ cardSubtitle }}</p>
        </header>

        <div class="login-card__body">
          <v-alert
            v-if="topMessage"
            type="success"
            variant="tonal"
            closable
            class="mb-4"
            @click:close="clearTopMessage"
          >
            {{ topMessage }}
          </v-alert>

          <v-alert
            v-if="topError"
            type="error"
            variant="tonal"
            closable
            class="mb-4"
            @click:close="clearTopError"
          >
            {{ topError }}
          </v-alert>

          <div v-if="resolvingAuthMode" class="auth-resolving">
            <v-progress-circular indeterminate size="26" color="primary" class="mb-3" />
            <div class="text-body-2 text-medium-emphasis">Проверяем способ входа...</div>
          </div>

          <!-- PIN-вход (доверенное устройство) -->
          <AuthPinLogin
            v-else-if="mode === 'pin'"
            :user-name="pinUserName"
            :user-email="pinUserEmail"
            @forgot-pin="switchMode('forgot-pin')"
            @switch-account="onSwitchAccount"
          />

          <!-- Основной вход: телефон (он же регистрация) или email; ниже — внешние аккаунты -->
          <template v-else-if="mode === 'phone' || mode === 'login'">
            <v-btn-toggle
              :model-value="mode"
              mandatory
              divided
              variant="outlined"
              color="primary"
              density="comfortable"
              class="login-method mb-4"
              aria-label="Способ входа"
              @update:model-value="onMethodChange"
            >
              <v-btn value="phone" prepend-icon="mdi-phone-outline" class="text-none">Телефон</v-btn>
              <v-btn value="login" prepend-icon="mdi-email-outline" class="text-none">E-mail</v-btn>
            </v-btn-toggle>

            <AuthPhoneLogin v-if="mode === 'phone'" @verified="onPhoneVerified" />
            <AuthLogin
              v-else
              @forgot="switchMode('forgot')"
              @register="switchMode('phone')"
              @login-success="onLoginSuccess"
            />

            <div class="auth-divider md3-auth-separator my-5">
              <span class="md3-auth-separator__label">или через</span>
            </div>

            <div class="login-providers">
              <YandexLoginButton />
              <VkLoginButton />
            </div>
          </template>

          <!-- Onboarding: заполнение профиля -->
          <OnboardingCompletion
            v-else-if="mode === 'onboarding'"
            @completed="onOnboardingCompleted"
            @switch-account="onOnboardingSwitchAccount"
          />

          <!-- Восстановление PIN (ввод пароля → новый PIN) -->
          <AuthLogin
            v-else-if="mode === 'forgot-pin'"
            @forgot="switchMode('forgot')"
            @register="switchMode('phone')"
            @login-success="onLoginSuccess"
          />

          <AuthForgot v-else-if="mode === 'forgot'" @back="switchMode('login')" />
          <AuthRegister v-else @login="switchMode('login')" />
        </div>
      </section>
    </main>

    <!-- PIN Setup dialog (after first login): canonical shared flow -->
      <SetPinDialog
        v-model="showPinSetup"
        :skipable="true"
        :show-trust-device="true"
        @completed="onPinSetupDone"
        @skipped="onPinSetupSkip"
      />

      <v-dialog v-model="showPinTrustDialog" max-width="420" persistent>
        <v-card>
          <v-card-title class="text-h6">
            <v-icon class="mr-2" color="primary">mdi-cellphone-lock</v-icon>
            Доверить это устройство
          </v-card-title>

          <v-card-text>
            <div class="text-body-2 text-medium-emphasis mb-3">
              PIN уже настроен для этого аккаунта. Добавить текущее устройство в доверенные,
              чтобы в следующий раз входить по PIN без логина и пароля?
            </div>

            <v-alert v-if="pinTrustError" type="error" variant="tonal" density="compact">
              {{ pinTrustError }}
            </v-alert>
          </v-card-text>

          <v-card-actions>
            <v-btn variant="text" :disabled="pinTrustLoading" @click="onSkipTrustDevice">
              Не сейчас
            </v-btn>
            <v-spacer />
            <v-btn color="primary" :loading="pinTrustLoading" @click="onTrustDeviceForPin">
              Доверять устройство
            </v-btn>
          </v-card-actions>
        </v-card>
      </v-dialog>
  </div>
</template>

<script setup lang="ts">
import { computed, ref, watch, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useTheme } from 'vuetify'
import logoLight from '@/assets/logo.svg'
import logoDark from '@/assets/logo_wh.svg'
import AuthLogin from '@/components/auth/AuthLogin.vue'
import AuthForgot from '@/components/auth/AuthForgot.vue'
import AuthRegister from '@/components/auth/AuthRegister.vue'
import AuthPinLogin from '@/components/auth/AuthPinLogin.vue'
import AuthPhoneLogin from '@/components/auth/AuthPhoneLogin.vue'
import OnboardingCompletion from '@/components/auth/OnboardingCompletion.vue'
import YandexLoginButton from '@/components/auth/YandexLoginButton.vue'
import VkLoginButton from '@/components/auth/VkLoginButton.vue'
import SetPinDialog from '@/components/security/SetPinDialog.vue'
import { pinApi } from '@/api/pin'
import { useAuthStore } from '@/stores/auth'
import type { VerifyCodeResponse } from '@/api/phoneAuth'

type AuthMode = 'login' | 'pin' | 'forgot' | 'forgot-pin' | 'register' | 'phone' | 'onboarding'

const router = useRouter()
// Логотип и название над формой (аудит P2-14); вариант логотипа — под тему
const theme = useTheme()
const brandLogo = computed(() => (theme.global.current.value.dark ? logoDark : logoLight))

const route = useRoute()

const mode = ref<AuthMode>('login')
const resolvingAuthMode = ref(true)
const topMessage = ref('')
const topError = ref('')
const pinStatusChecked = ref(false)
const pinUserName = ref<string | null>(null)
const pinUserEmail = ref<string | null>(null)
const showPinSetup = ref(false)
const showPinTrustDialog = ref(false)
const pinTrustLoading = ref(false)
const pinTrustError = ref('')
const authStore = useAuthStore()

// Данные от логина для решения о PIN setup
const loginResponseData = ref<any>(null)

const cardTitle = computed(() => {
  if (mode.value === 'pin') return 'Быстрый вход'
  if (mode.value === 'forgot') return 'Восстановление пароля'
  if (mode.value === 'forgot-pin') return 'Вход в систему'
  // Телефон — единый путь и для входа, и для регистрации: говорим это прямо в заголовке
  if (mode.value === 'phone') return 'Вход или регистрация'
  if (mode.value === 'onboarding') return 'Завершение регистрации'
  if (mode.value === 'register') return 'Регистрация'
  return 'Вход в систему'
})

const cardSubtitle = computed(() => {
  if (resolvingAuthMode.value) return ''
  if (mode.value === 'phone') return 'Подтверждение бесплатным звонком — пароль не нужен.'
  if (mode.value === 'login') return 'Введите e-mail и пароль от аккаунта.'
  if (mode.value === 'onboarding') return 'Осталось указать данные профиля.'
  return ''
})

const onMethodChange = (value: unknown) => {
  if (value === 'phone' || value === 'login') switchMode(value)
}

// Проверить PIN-статус при загрузке страницы
onMounted(async () => {
  const queryMode = typeof route.query.mode === 'string' ? route.query.mode : ''

  // Keep onboarding route stable and prevent switching back to PIN on trusted devices.
  if (queryMode === 'onboarding') {
    mode.value = 'onboarding'
    resolvingAuthMode.value = false
    return
  }

  try {
    const status = await pinApi.getStatus()
    pinStatusChecked.value = true

    if (status.trusted_device_present && status.pin_enabled) {
      mode.value = 'pin'
      pinUserName.value = status.user_name
      pinUserEmail.value = status.user_email
      return
    }

    // Если нет PIN — показываем режим из query
    if (queryMode === 'onboarding') {
      mode.value = 'onboarding'
    } else if (queryMode === 'forgot') {
      mode.value = 'forgot'
    } else if (queryMode === 'login') {
      mode.value = 'login'
    } else {
      // По умолчанию — телефонная авторизация
      mode.value = 'phone'
    }
  } catch {
    if (queryMode === 'onboarding') {
      mode.value = 'onboarding'
    } else if (queryMode === 'forgot') {
      mode.value = 'forgot'
    } else if (queryMode === 'login') {
      mode.value = 'login'
    } else {
      mode.value = 'phone'
    }
  } finally {
    resolvingAuthMode.value = false
  }
})

watch(
  () => route.query.mode,
  (newMode) => {
    if (resolvingAuthMode.value) return
    const m = typeof newMode === 'string' ? newMode : ''
    if (mode.value === 'pin' && m !== 'onboarding') return // Keep PIN mode unless onboarding is explicitly requested
    if (['forgot', 'login', 'register', 'phone', 'onboarding'].includes(m)) {
      mode.value = m as AuthMode
    }
  }
)

watch(
  () => route.query.message,
  (val) => {
    if (val === 'password-reset') {
      topMessage.value = 'Пароль изменён'
    } else if (val === 'session-terminated') {
      topMessage.value = 'Сеанс завершён: выполнен вход на другом устройстве'
    }
  },
  { immediate: true }
)

watch(
  () => [route.query.error, route.query.provider],
  ([errorRaw, providerRaw]) => {
    const error = typeof errorRaw === 'string' ? errorRaw : ''
    const provider = typeof providerRaw === 'string' ? providerRaw : ''

    if (!error) {
      topError.value = ''
      return
    }

    const providerLabel = provider === 'yandex' ? 'Яндекса' : provider === 'vk' ? 'VK ID' : 'провайдера'
    const providerActionLabel = provider === 'yandex' ? 'Яндекс' : provider === 'vk' ? 'VK ID' : 'внешний аккаунт'

    const messages: Record<string, string> = {
      oauth_state_mismatch: `Сессия авторизации устарела. Попробуйте вход через ${providerActionLabel} ещё раз.`,
      oauth_no_code: `${providerActionLabel} не передал код авторизации. Повторите попытку.`,
      oauth_token_failed: `Не удалось подтвердить вход через ${providerActionLabel}. Попробуйте позже.`,
      oauth_profile_failed: `Не удалось получить профиль ${providerLabel}. Попробуйте позже.`,
      oauth_link_required: `Этот аккаунт ${providerLabel} не подключен. Войдите по телефону или email и подключите его в настройках.`,
      already_linked_to_other_user: `Этот аккаунт ${providerLabel} уже подключён к другому пользователю.`,
      provider_already_connected: `К вашему профилю уже подключён другой аккаунт ${providerLabel}. Сначала отключите текущий.`,
      account_deleted: 'Ваша учетная запись удалена. Обратитесь к администратору для восстановления.',
      account_blocked: 'Ваша учетная запись заблокирована. Обратитесь к администратору.',
    }

    topError.value = messages[error] || 'Не удалось выполнить вход через внешний аккаунт.'
  },
  { immediate: true }
)

const clearTopMessage = async () => {
  topMessage.value = ''
  const query = { ...route.query }
  delete (query as any).message
  await router.replace({ query })
}

const clearTopError = async () => {
  topError.value = ''
  const query = { ...route.query }
  delete (query as any).error
  delete (query as any).provider
  await router.replace({ query })
}

const switchMode = async (newMode: AuthMode) => {
  mode.value = newMode
  await router.replace({ query: { ...route.query, mode: newMode } })
}

const onSwitchAccount = async () => {
  try {
    await pinApi.forgetDevice()
  } catch {
    // ignore
  }
  mode.value = 'login'
}

/**
 * Вызывается после успешного логина по паролю.
 * Проверяет, нужно ли предложить настройку PIN.
 */
const onLoginSuccess = (data: any) => {
  loginResponseData.value = data

  // Если PIN ещё не настроен → предложить
  if (data?.should_offer_pin_enable) {
    showPinSetup.value = true
    return
  }

  // PIN уже есть, но устройство не доверено → предложить доверить устройство.
  if (data?.should_offer_pin_setup) {
    pinTrustError.value = ''
    showPinTrustDialog.value = true
    return
  }

  // Иначе — сразу на главную
  navigateAfterLogin()
}

const onPinSetupDone = () => {
  showPinSetup.value = false
  navigateAfterLogin()
}

const onPinSetupSkip = () => {
  showPinSetup.value = false
  navigateAfterLogin()
}

/**
 * Вызывается после успешной верификации кода по телефону.
 */
const onPhoneVerified = async (data: VerifyCodeResponse) => {
  await authStore.checkAuth(true) // Обновляем состояние после серверного логина

  if (data.status === 'needs_onboarding' || data.need_profile_completion) {
    mode.value = 'onboarding'
    await router.replace({ query: { ...route.query, mode: 'onboarding' } })
    return
  }

  loginResponseData.value = data
  if (data.should_offer_pin_enable) {
    showPinSetup.value = true
    return
  }
  if (data.should_offer_pin_setup) {
    pinTrustError.value = ''
    showPinTrustDialog.value = true
    return
  }
  navigateAfterLogin()
}

/**
 * Вызывается после завершения onboarding (заполнение профиля).
 */
const onOnboardingCompleted = async (data: any) => {
  await authStore.checkAuth(true)

  loginResponseData.value = data
  if (data.should_offer_pin_enable) {
    showPinSetup.value = true
    return
  }
  if (data.should_offer_pin_setup) {
    pinTrustError.value = ''
    showPinTrustDialog.value = true
    return
  }
  navigateAfterLogin()
}

const onTrustDeviceForPin = async () => {
  if (pinTrustLoading.value) return

  pinTrustLoading.value = true
  pinTrustError.value = ''
  try {
    await pinApi.trustCurrentDevice()
    showPinTrustDialog.value = false
    navigateAfterLogin()
  } catch (e: any) {
    pinTrustError.value = e?.response?.data?.message || 'Не удалось доверить устройство.'
  } finally {
    pinTrustLoading.value = false
  }
}

const onSkipTrustDevice = () => {
  showPinTrustDialog.value = false
  navigateAfterLogin()
}

const onOnboardingSwitchAccount = async () => {
  await authStore.logout()
  mode.value = 'login'
  const query = { ...route.query }
  delete (query as any).mode
  await router.replace({ query })
}

const navigateAfterLogin = async () => {
  const intendedRaw = route.query.intended
  const intended = typeof intendedRaw === 'string' ? intendedRaw : ''

  if (intended && intended.startsWith('/')) {
    await router.replace(intended)
  } else {
      await router.push({ name: 'projects' })
  }
}
</script>

<style scoped>
/* ===== Страница и абстрактный фон ===== */
.login-page {
  position: relative;
  min-height: 100vh;
  min-height: 100dvh;
  overflow: hidden;
  isolation: isolate;
  background: rgb(var(--v-theme-background));
}

.login-bg {
  position: absolute;
  inset: 0;
  z-index: -1;
  pointer-events: none;
}

/* Цветные пятна под сильным размытием — сквозь стеклянную карточку видны мягкие переливы */
.login-bg__blob {
  position: absolute;
  border-radius: 50%;
  filter: blur(80px);
  opacity: 0.55;
  will-change: transform;
}

.login-bg__blob--a {
  top: -12%;
  left: -8%;
  width: 52vmax;
  height: 52vmax;
  background: rgb(var(--v-theme-primary));
  opacity: 0.32;
  animation: login-drift-a 26s ease-in-out infinite alternate;
}

.login-bg__blob--b {
  right: -14%;
  bottom: -18%;
  width: 56vmax;
  height: 56vmax;
  background: rgb(var(--v-theme-primary));
  opacity: 0.18;
  animation: login-drift-b 32s ease-in-out infinite alternate;
}

.login-bg__blob--c {
  top: 18%;
  right: 8%;
  width: 30vmax;
  height: 30vmax;
  background: rgb(var(--v-theme-tertiary-container));
  animation: login-drift-c 22s ease-in-out infinite alternate;
}

/* Тонкая сетка, затухающая к краям, — «рабочая» фактура вместо пустого фона */
.login-bg__grid {
  position: absolute;
  inset: 0;
  background-image:
    linear-gradient(rgba(var(--v-theme-on-surface), 0.045) 1px, transparent 1px),
    linear-gradient(90deg, rgba(var(--v-theme-on-surface), 0.045) 1px, transparent 1px);
  background-size: 48px 48px;
  mask-image: radial-gradient(ellipse 70% 60% at 50% 45%, black 20%, transparent 75%);
}

:global(.v-theme--dark) .login-bg__blob { opacity: 0.22; }
:global(.v-theme--dark) .login-bg__blob--a { opacity: 0.3; }

@keyframes login-drift-a { to { transform: translate(8vw, 6vh) scale(1.08); } }
@keyframes login-drift-b { to { transform: translate(-6vw, -8vh) scale(1.12); } }
@keyframes login-drift-c { to { transform: translate(-10vw, 12vh) scale(0.9); } }

@media (prefers-reduced-motion: reduce) {
  .login-bg__blob { animation: none; }
}

/* ===== Колонка: бренд над карточкой ===== */
.login-main {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 24px;
  min-height: 100vh;
  min-height: 100dvh;
  padding: 32px 16px;
}

.login-brand {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
}

.login-brand__logo {
  width: 40px;
  height: 40px;
}

.login-brand__name {
  color: rgb(var(--v-theme-on-surface));
  font-size: var(--font-size-title);
  font-weight: 700;
  letter-spacing: 0.04em;
}

/* ===== Стеклянная карточка ===== */
.login-card {
  width: min(420px, 100%);
  padding: 28px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  border-radius: 24px;
  background: rgba(var(--v-theme-surface), 0.72);
  backdrop-filter: blur(24px) saturate(160%);
  box-shadow:
    0 1px 2px rgba(var(--v-theme-on-surface), 0.04),
    0 24px 64px -24px rgba(var(--v-theme-primary), 0.28);
}

:global(.v-theme--dark) .login-card {
  background: rgba(var(--v-theme-surface), 0.62);
  border-color: rgba(var(--v-theme-on-surface), 0.1);
}

.login-card__head {
  margin-bottom: 20px;
}

.login-card__title {
  margin: 0;
  color: rgb(var(--v-theme-on-surface));
  font-size: var(--font-size-display);
  font-weight: 700;
  line-height: 1.25;
  letter-spacing: -0.01em;
}

.login-card__subtitle {
  margin: 6px 0 0;
  color: rgba(var(--v-theme-on-surface), 0.66);
  font-size: var(--font-size-body);
  line-height: 1.45;
}

/* Переключатель способа: два равных сегмента на всю ширину */
.login-method {
  display: flex;
  width: 100%;
}

.login-method :deep(.v-btn) {
  flex: 1 1 0;
}

/* Внешние аккаунты — в ряд, одинакового веса */
.login-providers {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.login-providers :deep(.v-btn) {
  justify-content: center;
}

.auth-resolving {
  min-height: 220px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  text-align: center;
}

.auth-divider {
  display: flex;
  align-items: center;
}

@media (max-width: 600px) {
  .login-main {
    justify-content: flex-start;
    gap: 20px;
    padding: 24px 16px;
  }

  .login-card {
    padding: 20px;
    border-radius: 20px;
  }
}

@media (max-width: 360px) {
  .login-providers {
    grid-template-columns: 1fr;
  }
}
</style>
