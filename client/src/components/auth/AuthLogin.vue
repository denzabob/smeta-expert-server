<template>
  <div>
    <v-alert
      v-if="errorMessage"
      type="error"
      variant="tonal"
      closable
      class="mb-4"
      @click:close="errorMessage = ''"
    >
      {{ errorMessage }}
    </v-alert>

    <v-form ref="formRef" v-model="formValid" class="md3-auth-form" @submit.prevent="submit">
      <v-text-field
        ref="emailRef"
        v-model="form.email"
        label="E-mail"
        type="email"
        autocomplete="email"
        :rules="[rules.required, rules.email]"
        class="md3-auth-form__field"
      />

      <v-text-field
        v-model="form.password"
        label="Пароль"
        :type="showPassword ? 'text' : 'password'"
        autocomplete="current-password"
        :rules="[rules.required]"
        class="md3-auth-form__field"
      >
        <template #append-inner>
          <v-btn
            :icon="showPassword ? 'mdi-eye-off' : 'mdi-eye'"
            variant="text"
            size="small"
            density="comfortable"
            :aria-label="showPassword ? 'Скрыть пароль' : 'Показать пароль'"
            :aria-pressed="showPassword"
            @click="showPassword = !showPassword"
          />
        </template>
      </v-text-field>

      <!-- «Забыли пароль?» — рядом с полем пароля, где его ищут -->
      <div class="auth-login__forgot">
        <v-btn
          variant="text"
          color="primary"
          size="small"
          class="text-none"
          @click="emit('forgot')"
        >
          Забыли пароль?
        </v-btn>
      </div>

      <div class="md3-auth-form__actions">
        <v-btn
          color="primary"
          class="text-none"
          block
          :loading="loading"
          :disabled="!formValid"
          type="submit"
          size="large"
        >
          Войти
        </v-btn>

        <div class="auth-login__register">
          Нет аккаунта?
          <v-btn
            variant="text"
            color="primary"
            size="small"
            class="text-none"
            @click="emit('register')"
          >
            Зарегистрироваться
          </v-btn>
        </div>
      </div>
    </v-form>
  </div>
</template>

<script setup lang="ts">
import { ref, onMounted, nextTick } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import api, { ensureCsrfCookie } from '@/api/axios'
import { useAuthStore } from '@/stores/auth'

const emit = defineEmits<{ (e: 'forgot'): void; (e: 'register'): void; (e: 'login-success', data: any): void }>()

const authStore = useAuthStore()
const router = useRouter()
const route = useRoute()

const form = ref({
  email: '',
  password: '',
})

const formRef = ref<any>()
const formValid = ref(false)
const emailRef = ref<any>()

const loading = ref(false)
const errorMessage = ref('')
const showPassword = ref(false)

const rules = {
  required: (v: string) => (!!v && v.trim() !== '') || 'Обязательное поле',
  email: (v: string) => /.+@.+\..+/.test(v) || 'Некорректный e-mail',
}

onMounted(async () => {
  await nextTick()
  emailRef.value?.focus?.()
})

const submit = async () => {
  const { valid } = (await formRef.value?.validate()) ?? { valid: false }
  if (!valid) return

  loading.value = true
  errorMessage.value = ''

  try {
    await ensureCsrfCookie()

    const response = await api.post('/api/login', {
      email: form.value.email,
      password: form.value.password,
    })

    await authStore.checkAuth(true)

    // Emit login-success, позволяя родителю решить нужно ли показать PIN setup
    emit('login-success', response.data)

    // Если родитель не обработал (нет слушателя) — навигация по умолчанию
    // LoginView обрабатывает этот emit и управляет навигацией
  } catch (e: any) {
    const status = e.response?.status
    const data = e.response?.data
    if (status === 403) {
      errorMessage.value = data?.message || 'Ваша учетная запись деактивирована. Обратитесь к администратору.'
    } else {
      errorMessage.value = 'Неверные учетные данные'
    }
  } finally {
    loading.value = false
  }
}
</script>

<style scoped>
.text-none {
  text-transform: none;
}

.auth-login__forgot {
  display: flex;
  justify-content: flex-end;
  margin-top: -8px;
}

.auth-login__register {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 2px;
  color: rgba(var(--v-theme-on-surface), 0.66);
  font-size: var(--font-size-small);
}
</style>
