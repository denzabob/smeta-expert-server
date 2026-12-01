<template>
  <section class="crypto-workspace" aria-labelledby="crypto-workspace-title">
    <header class="workspace-header">
      <div class="workspace-header__main">
        <p class="product-name"><v-icon icon="mdi-shield-key-outline" size="18" /> Призма Крипто</p>
        <h1 id="crypto-workspace-title" class="workspace-header__title">{{ screenTitle }}</h1>
        <p class="workspace-header__subtitle">{{ screenSubtitle }}</p>
      </div>
      <div class="workspace-header__aside">
        <span class="local-chip">
          <v-icon icon="mdi-shield-check-outline" size="16" />
          Файлы не покидают устройство
        </span>
        <div v-if="access.entitlements" class="quota" aria-label="Лимит подписаний">
          <strong>{{ remainingLabel }}</strong>
          <span>{{ periodLabel }}</span>
        </div>
      </div>
    </header>

    <CryptoVerificationProtocol
      v-if="route.name === 'crypto-verify' && protocol"
      :protocol="protocol"
      :busy="busy"
      :content-available="!!extracted"
      :content-disabled="downloadChecking"
      @again="verifyAgain"
      @download-content="extracted && download(extracted)"
    />

    <div v-else class="workspace-grid">
      <div class="workspace-main">
        <template v-if="route.name === 'crypto-sign'">
          <div class="workspace-card">
            <CryptoFileField
              v-model="source"
              label="Документ"
              :max-bytes="MAX_DOCUMENT_BYTES"
              :disabled="busy"
            />
          </div>

          <div class="workspace-card">
            <div class="card-header">
              <h2 class="card-title">Сертификат</h2>
              <v-btn
                variant="text"
                color="primary"
                prepend-icon="mdi-refresh"
                :disabled="busy || !canSign"
                @click="readCertificates"
              >
                Прочитать сертификаты
              </v-btn>
            </div>
            <label class="field-label" for="crypto-certificate">Сертификат подписания</label>
            <div class="select">
              <v-icon class="select__lead" icon="mdi-key-variant" size="20" />
              <select
                id="crypto-certificate"
                v-model="certificateIndex"
                :disabled="busy || !certificates.length"
              >
                <option :value="-1">
                  {{ certificates.length ? 'Выберите сертификат' : 'Прочитайте сертификаты' }}
                </option>
                <option
                  v-for="(certificate, index) in certificates"
                  :key="certificate.reference.thumbprint"
                  :value="index"
                >
                  {{ certificate.subject }} · {{ certificate.reference.thumbprint.slice(-12) }} · до
                  {{ certificate.validTo.toLocaleDateString('ru-RU') }}
                </option>
              </select>
              <v-icon class="select__chevron" icon="mdi-chevron-down" size="20" />
            </div>
          </div>

          <div class="workspace-card">
            <fieldset class="mode-selection" :disabled="busy">
              <legend class="card-title">Вид подписи</legend>
              <div class="segmented">
                <label class="segmented__item">
                  <input v-model="signMode" type="radio" name="crypto-sign-mode" value="detached" />
                  <span>Откреплённая</span>
                </label>
                <label class="segmented__item">
                  <input v-model="signMode" type="radio" name="crypto-sign-mode" value="attached" />
                  <span>Присоединённая</span>
                </label>
              </div>
              <p class="field-hint">
                Откреплённая подпись сохраняется отдельным файлом .sig. Присоединённая включает
                исходный документ.
              </p>
            </fieldset>
          </div>

          <div class="workspace-actions">
            <v-btn
              color="primary"
              size="large"
              prepend-icon="mdi-file-sign"
              :loading="busy"
              :disabled="!canStart"
              @click="sign"
            >
              Подписать
            </v-btn>
          </div>

          <div v-if="signature" class="result-row">
            <span v-if="signatureStale" class="previous-result"
              >Предыдущая подпись: {{ signature.name }}</span
            >
            <v-btn
              color="primary"
              variant="tonal"
              prepend-icon="mdi-download"
              :disabled="downloadChecking"
              @click="download(signature)"
            >
              {{ signatureStale ? 'Скачать предыдущую подпись' : 'Скачать подпись' }}
            </v-btn>
          </div>
        </template>

        <template v-else-if="route.name === 'crypto-verify'">
          <div class="workspace-card">
            <fieldset class="mode-selection" :disabled="busy">
              <legend class="card-title">Вид подписи</legend>
              <div class="segmented">
                <label class="segmented__item">
                  <input
                    v-model="verifyMode"
                    type="radio"
                    name="crypto-verify-mode"
                    value="detached"
                  />
                  <span>Откреплённая</span>
                </label>
                <label class="segmented__item">
                  <input
                    v-model="verifyMode"
                    type="radio"
                    name="crypto-verify-mode"
                    value="attached"
                  />
                  <span>Присоединённая</span>
                </label>
              </div>
            </fieldset>
          </div>

          <div v-if="verifyMode === 'detached'" class="workspace-card">
            <CryptoFileField
              v-model="verifySource"
              label="Исходный документ"
              :max-bytes="MAX_DOCUMENT_BYTES"
              :disabled="busy"
            />
          </div>

          <div class="workspace-card">
            <CryptoFileField
              v-model="verifySignature"
              label="Файл подписи"
              kind="signature"
              :max-bytes="MAX_CMS_BYTES"
              :disabled="busy"
            />
          </div>

          <div class="workspace-actions">
            <v-btn
              color="primary"
              size="large"
              prepend-icon="mdi-shield-check-outline"
              :loading="busy"
              :disabled="
                !canVerify || !verifySignature || (verifyMode === 'detached' && !verifySource)
              "
              @click="verify"
            >
              Проверить подпись
            </v-btn>
          </div>

          <div v-if="extracted" class="result-row">
            <span v-if="verificationStale" class="previous-result"
              >Извлечено при проверке файла {{ extracted.sourceName }}</span
            >
            <v-btn
              color="primary"
              variant="tonal"
              prepend-icon="mdi-download"
              :disabled="downloadChecking"
              @click="download(extracted)"
            >
              {{
                verificationStale
                  ? 'Скачать ранее извлечённый документ'
                  : 'Скачать вложенный документ'
              }}
            </v-btn>
          </div>
        </template>

        <div v-else class="workspace-card">
          <div class="card-header">
            <div>
              <h2 class="card-title">Диагностика КриптоПро</h2>
              <p class="field-hint">
                Проверьте, доступны ли плагин и криптопровайдер в этом браузере.
              </p>
            </div>
            <v-btn
              color="primary"
              prepend-icon="mdi-monitor-dashboard"
              :loading="busy"
              :disabled="!access.available"
              @click="detect"
              >Проверить рабочее место</v-btn
            >
          </div>
        </div>

        <div v-if="message" role="status" class="operation-status" :data-tone="message.tone">
          {{ message.text }}
        </div>
        <div v-if="pending" class="operation-status" data-tone="warning">
          <p>{{ settlementProblem ?? 'Синхронизация учёта подписи…' }}</p>
          <v-btn
            v-if="settlementProblem"
            variant="text"
            color="primary"
            :disabled="busy"
            @click="retrySettlement"
            >Повторить отправку результата</v-btn
          >
        </div>
      </div>

      <aside class="workspace-card help-card" aria-labelledby="crypto-help-title">
        <h2 id="crypto-help-title" class="card-title">Помощь по разделу</h2>
        <details open>
          <summary>Как это работает<v-icon icon="mdi-chevron-down" size="18" /></summary>
          <p>
            Документы и подписи остаются на вашем устройстве. Сервер получает только параметры учёта
            операции.
          </p>
        </details>
        <template v-if="route.name === 'crypto-sign'">
          <details>
            <summary>Как подписать документ<v-icon icon="mdi-chevron-down" size="18" /></summary>
            <ol>
              <li>Выберите файл до 25 МиБ.</li>
              <li>Прочитайте сертификаты и выберите сертификат с закрытым ключом.</li>
              <li>
                Выберите вид подписи и нажмите «Подписать». PIN подтверждается в окне КриптоПро.
              </li>
              <li>Скачайте файл .sig.</li>
            </ol>
          </details>
          <details>
            <summary>
              Откреплённая или присоединённая<v-icon icon="mdi-chevron-down" size="18" />
            </summary>
            <p>
              Откреплённая подпись сохраняется отдельным файлом и проверяется вместе с исходным
              документом. Присоединённая включает исходный документ.
            </p>
          </details>
        </template>
        <template v-else-if="route.name === 'crypto-verify'">
          <details>
            <summary>Как проверить подпись<v-icon icon="mdi-chevron-down" size="18" /></summary>
            <p>
              Для откреплённой подписи выберите исходник и файл подписи. Проверка не расходует
              лимит.
            </p>
          </details>
          <details>
            <summary>Что означает результат<v-icon icon="mdi-chevron-down" size="18" /></summary>
            <p>
              Положительный итог подтверждает техническую целостность CAdES-BES. Статус сертификата
              показан по данным локального КриптоПро. Аккредитация УЦ и полномочия подписанта не
              проверяются.
            </p>
          </details>
        </template>
        <details v-else>
          <summary>Что нужно установить<v-icon icon="mdi-chevron-down" size="18" /></summary>
          <p>Для работы требуется установленный КриптоПро CSP и расширение браузера.</p>
        </details>
      </aside>
    </div>
  </section>
</template>

<script lang="ts">
import { CryptoProProvider } from '../provider/CryptoProProvider'
import { createCryptoProSdkLoader } from '../provider/loadSdk'

const provider = new CryptoProProvider(
  createCryptoProSdkLoader(
    '/crypto-sdk/cadesplugin_api.js',
    'sha256-1Uz+kYbEttvp7XPYPyidMdp7UAALSLo+fCeOggV4CGs=',
  ),
)
let nativeOperation: Promise<unknown> | undefined

function withNativeOperation<T>(execute: () => Promise<T>): Promise<T> {
  if (nativeOperation) return Promise.reject(new Error('Дождитесь завершения операции КриптоПро.'))
  const task = execute()
  nativeOperation = task
  return task.finally(() => {
    if (nativeOperation === task) nativeOperation = undefined
  })
}
</script>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import {
  CryptoError,
  isSigningCertificate,
  MAX_DOCUMENT_BYTES,
  MAX_CMS_BYTES,
  type CertificateSummary,
  type SignatureMode,
  type VerifyInput,
  type VerifyResult,
} from '../provider/CryptoProProvider'
import { cryptoAccountingFor, cryptoAccountChanged, cryptoApiMessage } from '../api'
import { useCryptoEntitlementsStore } from '../entitlements'
import { markCryptoWork, registerCryptoWorkspace } from '../navigation'
import { runCryptoSign, type CryptoPendingSettlement } from '../signOperation'
import CryptoFileField from './CryptoFileField.vue'
import CryptoVerificationProtocol from './CryptoVerificationProtocol.vue'
import type { ProtocolInput } from '../protocol/verdict'

type Download = { file: Blob; name: string; sourceName?: string; requested: boolean }
type Message = { text: string; tone: 'info' | 'success' | 'error' | 'warning' }
const auth = useAuthStore()
const route = useRoute()
const access = useCryptoEntitlementsStore()
const owner = computed(() => String(auth.user?.id ?? ''))
const source = shallowRef<File>()
const verifySource = shallowRef<File>()
const verifySignature = shallowRef<File>()
const signMode = ref<SignatureMode>('detached')
const verifyMode = ref<SignatureMode>('detached')
const certificates = shallowRef<CertificateSummary[]>([])
const certificateIndex = ref(-1)
const signature = ref<Download>()
const extracted = ref<Download>()
/** Протокол последней проверки. Хранится только в памяти вкладки. */
const protocol = shallowRef<ProtocolInput>()
const message = shallowRef<Message>()
const pending = shallowRef<CryptoPendingSettlement>()
const settlementProblem = ref<string>()
const busy = ref(false)
const downloadChecking = ref(false)
const signatureStale = ref(false)
const verificationStale = ref(false)
let disposed = false
const closed = ref(false)
let staleOwner = ''

const canSign = computed(() => access.entitlements?.can_sign === true)
const canVerify = computed(() => access.entitlements?.can_verify === true)
const canStart = computed(
  () =>
    canSign.value &&
    access.entitlements?.remaining !== 0 &&
    !busy.value &&
    !!source.value &&
    !!certificates.value[certificateIndex.value] &&
    !pending.value,
)
const hasWork = computed(
  () =>
    !closed.value &&
    (busy.value ||
      !!pending.value ||
      (signature.value !== undefined && !signature.value.requested) ||
      (extracted.value !== undefined && !extracted.value.requested)),
)
const screenTitle = computed(() =>
  route.name === 'crypto-verify'
    ? 'Проверка подписи'
    : route.name === 'crypto-setup'
      ? 'Рабочее место'
      : 'Подписание документа',
)
const remainingLabel = computed(() => {
  const remaining = access.entitlements?.remaining
  return remaining === null ? 'Подписания без лимита' : `Осталось подписаний: ${remaining ?? 0}`
})
const screenSubtitle = computed(() =>
  route.name === 'crypto-verify'
    ? 'Техническая проверка CAdES-BES. Юридический статус и полномочия не оцениваются.'
    : route.name === 'crypto-setup'
      ? 'Проверка расширения, КриптоПро ЭЦП Browser plug-in и CSP в этом браузере.'
      : 'Электронная подпись CAdES-BES через КриптоПро ЭЦП Browser plug-in.',
)
const periodLabel = computed(() => {
  const end = access.entitlements?.period_end
  return end
    ? `Следующий период: ${new Intl.DateTimeFormat('ru-RU', { timeZone: access.entitlements?.timezone }).format(new Date(end))}`
    : ''
})

watch(hasWork, (value) => markCryptoWork(value), { flush: 'sync' })
watch(
  owner,
  () => {
    staleOwner = ''
    clearWorkspace()
  },
  { flush: 'sync' },
)
watch(
  () => access.error,
  (error) => {
    if (cryptoAccountChanged(error)) invalidateAccount(owner.value)
  },
  { flush: 'sync' },
)

watch(
  () => route.name,
  () => {
    message.value = undefined
  },
)
watch([source, certificateIndex, signMode], () => {
  if (!current(owner.value)) return
  if (signature.value) signatureStale.value = true
  if (route.name === 'crypto-sign' && !busy.value) message.value = undefined
})
watch([verifySource, verifySignature, verifyMode], () => {
  if (!current(owner.value)) return
  if (extracted.value) verificationStale.value = true
  if (route.name === 'crypto-verify' && !busy.value) message.value = undefined
})

function clearWorkspace() {
  source.value = undefined
  verifySource.value = undefined
  verifySignature.value = undefined
  certificates.value = []
  certificateIndex.value = -1
  signature.value = undefined
  signatureStale.value = false
  extracted.value = undefined
  verificationStale.value = false
  protocol.value = undefined
  pending.value = undefined
  settlementProblem.value = undefined
  message.value = undefined
}

const unregisterWorkspace = registerCryptoWorkspace(() => {
  closed.value = true
  clearWorkspace()
  access.clear()
})

function invalidateAccount(account: string) {
  if (!current(account)) return
  staleOwner = account
  clearWorkspace()
  access.clear()
  message.value = {
    tone: 'error',
    text: 'Аккаунт PrismCore изменился. Обновите страницу для нового сеанса.',
  }
}

function accounting(account: string) {
  return cryptoAccountingFor(account, () => invalidateAccount(account))
}

function beforeUnload(event: BeforeUnloadEvent) {
  if (!hasWork.value) return
  event.preventDefault()
  event.returnValue = true
}

onBeforeRouteLeave(
  () =>
    !owner.value ||
    !hasWork.value ||
    window.confirm(
      'В Крипто есть незавершённая операция или результат в памяти. Покинуть страницу?',
    ),
)
onBeforeRouteUpdate((to, from) => to.name === from.name || !busy.value)
function refreshBrowserAccount() {
  if (current(owner.value)) void access.load(owner.value, true)
}
onMounted(() => {
  window.addEventListener('beforeunload', beforeUnload)
  window.addEventListener('focus', refreshBrowserAccount)
})
onBeforeUnmount(() => {
  disposed = true
  unregisterWorkspace()
  markCryptoWork(false)
  window.removeEventListener('beforeunload', beforeUnload)
  window.removeEventListener('focus', refreshBrowserAccount)
})

async function requireAccess(account: string, feature?: 'can_sign' | 'can_verify') {
  const entitlement = await access.load(account, true)
  if (access.error && !entitlement) throw access.error
  if (!entitlement?.enabled || (feature && !entitlement[feature]) || !current(account)) {
    throw new Error('Операция недоступна для этой учётной записи.')
  }
}

function current(account: string): boolean {
  return (
    !disposed && !closed.value && !!account && account === owner.value && account !== staleOwner
  )
}

async function run(action: (account: string) => Promise<void>, label: string) {
  if (busy.value || !current(owner.value)) return
  const account = owner.value
  busy.value = true
  message.value = { tone: 'info', text: label }
  try {
    await action(account)
  } catch (error) {
    if (current(account)) message.value = { tone: 'error', text: errorMessage(error) }
  } finally {
    busy.value = false
  }
}

function readCertificates() {
  void run(async (account) => {
    await requireAccess(account, 'can_sign')
    const list = await withNativeOperation(() => provider.listCertificates())
    if (!current(account)) return
    certificates.value = list.filter((certificate) => isSigningCertificate(certificate))
    certificateIndex.value = -1
    message.value = {
      tone: certificates.value.length ? 'success' : 'warning',
      text: certificates.value.length
        ? 'Выберите сертификат.'
        : 'Нет подходящих сертификатов с закрытым ключом.',
    }
  }, 'Чтение сертификатов…')
}

function sign() {
  const file = source.value
  const certificate = certificates.value[certificateIndex.value]
  const mode = signMode.value
  if (!canStart.value || !file || !certificate || !mayReplace(signature.value)) return
  void run(async (account) => {
    await requireAccess(account, 'can_sign')
    let failure: CryptoPendingSettlement | undefined
    try {
      await runCryptoSign(
        accounting(account),
        crypto.randomUUID(),
        () =>
          withNativeOperation(() =>
            provider.sign({ document: file, certificate: certificate.reference, mode }),
          ),
        () => current(account),
        (result, settlement) => {
          if (!current(account)) return
          signatureStale.value = false
          signature.value = {
            file: result.signature,
            name: `${safeFileName(file.name)}.sig`,
            requested: false,
          }
          pending.value = settlement
          message.value = {
            tone: result.verification.status === 'verified' ? 'success' : 'warning',
            text: `Подпись создана. ${describeVerification(result.verification)}`,
          }
        },
        (settlement) => {
          failure = settlement
        },
      )
    } finally {
      if (current(account)) {
        if (failure) pending.value = failure
        if (pending.value) await flushSettlement(account)
      }
    }
  }, 'КриптоПро подписывает документ…')
}

function retrySettlement() {
  if (busy.value || !pending.value || !owner.value) return
  busy.value = true
  void flushSettlement(owner.value).finally(() => {
    busy.value = false
  })
}

async function flushSettlement(account: string) {
  const settlement = pending.value
  if (!settlement || !current(account)) return
  settlementProblem.value = undefined
  try {
    const result = await accounting(account).settle(settlement.slot, settlement.outcome)
    if (!current(account)) return
    pending.value = undefined
    if (settlement.outcome === 'success' && !result.charged) {
      message.value = {
        tone: 'warning',
        text: 'Подпись готова к скачиванию. Результат пришёл после срока учёта.',
      }
    }
    void access.load(account, true)
  } catch (error) {
    if (current(account))
      settlementProblem.value =
        cryptoApiMessage(error) ?? 'Не удалось передать результат. Повторите отправку.'
  }
}

function verify() {
  const signatureFile = verifySignature.value
  if (!signatureFile || !mayReplace(extracted.value)) return
  const file = verifySource.value
  const mode = verifyMode.value
  const input: VerifyInput | undefined =
    mode === 'attached'
      ? { mode, signature: signatureFile }
      : file && { mode, signature: signatureFile, document: file }
  if (!input) return
  void run(async (account) => {
    await requireAccess(account, 'can_verify')
    const result = await withNativeOperation(() => provider.verify(input))
    if (!current(account)) return
    verificationStale.value = false
    extracted.value =
      result.status === 'verified' && result.content
        ? {
            file: result.content,
            name: 'извлечённый-документ.bin',
            sourceName: signatureFile.name,
            requested: false,
          }
        : undefined
    protocol.value = {
      result,
      mode,
      signature: signatureFile,
      document: mode === 'detached' ? file : undefined,
      checkedAt: new Date(),
    }
    message.value = undefined
  }, 'КриптоПро проверяет подпись…')
}

function verifyAgain() {
  if (busy.value || !mayReplace(extracted.value)) return
  extracted.value = undefined
  verificationStale.value = false
  protocol.value = undefined
  verifySource.value = undefined
  verifySignature.value = undefined
  message.value = undefined
}

function detect() {
  void run(async (account) => {
    await requireAccess(account)
    const environment = await withNativeOperation(() => provider.detect())
    if (!current(account)) return
    message.value = {
      tone: environment.csp ? 'success' : 'warning',
      text: `SDK ${environment.sdk} · Browser plug-in ${environment.plugin} · ${environment.csp ? `CSP ${environment.csp}` : 'версия CSP неизвестна'}`,
    }
  }, 'Подключение к КриптоПро…')
}

function describeVerification(result: VerifyResult): string {
  if (result.status === 'verified') return 'Техническая проверка CAdES-BES прошла.'
  const code = result.code ? ` Код ${result.code}.` : ''
  if (result.status === 'invalid') return `Подпись не соответствует документу.${code}`
  if (result.code === '0x800B010E')
    return `КриптоПро не смог проверить статус отзыва сертификата.${code}`
  return `Техническая проверка не завершена.${code}`
}

function errorMessage(error: unknown): string {
  const apiError = cryptoApiMessage(error)
  if (apiError) return apiError
  if (error instanceof CryptoError) {
    if (error.kind === 'SDK_UNAVAILABLE')
      return 'КриптоПро недоступен. Проверьте SDK и расширение браузера.'
    const code = error.code ? ` Код ${error.code}.` : ''
    return `КриптоПро не завершил операцию.${code}`
  }
  return error instanceof Error ? error.message : 'Операцию не удалось завершить.'
}

function mayReplace(download: Download | undefined): boolean {
  return (
    !download || download.requested || window.confirm('Заменить результат, который ещё не скачан?')
  )
}

async function download(result: Download) {
  const account = owner.value
  if (!current(account) || downloadChecking.value) return
  downloadChecking.value = true
  try {
    await access.load(account, true)
    // An expired session or outage can still download local work; a confirmed replacement cannot.
    if (!current(account) || (signature.value !== result && extracted.value !== result)) return
  } finally {
    downloadChecking.value = false
  }
  const url = URL.createObjectURL(result.file)
  const link = document.createElement('a')
  link.href = url
  link.download = result.name
  link.click()
  result.requested = true
  window.setTimeout(() => URL.revokeObjectURL(url), 10_000)
}

function safeFileName(name: string): string {
  return (
    name
      .replace(/[/\\:*?"<>|\p{Cc}]/gu, '_')
      .slice(0, 180)
      .replace(/^[. ]+|[. ]+$/g, '') || 'документ'
  )
}
</script>

<style scoped>
.crypto-workspace {
  margin: 0 auto;
  max-width: 1180px;
  padding: 28px clamp(16px, 3vw, 32px) 48px;
}

.workspace-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 24px;
}

.workspace-header__main {
  min-width: 0;
}

.product-name {
  display: flex;
  align-items: center;
  gap: 6px;
  margin: 0 0 8px;
  color: rgb(var(--v-theme-primary));
  font-size: 0.8125rem;
  font-weight: 700;
}

.workspace-header__title {
  margin: 0;
  font-size: 1.5rem;
  font-weight: 700;
  line-height: 1.15;
  letter-spacing: -0.02em;
}

.workspace-header__subtitle {
  margin: 8px 0 0;
  max-width: 62ch;
  color: var(--ds-text-secondary);
  font-size: 0.95rem;
  line-height: 1.45;
}

.workspace-header__aside {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.local-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-height: 32px;
  padding: 4px 12px;
  border-radius: 999px;
  background: rgba(var(--v-theme-success), 0.1);
  color: rgb(var(--v-theme-success));
  font-size: 0.8125rem;
  font-weight: 600;
  white-space: nowrap;
}

.quota {
  display: grid;
  gap: 2px;
  padding: 6px 12px;
  border-radius: var(--radius-lg, 10px);
  background: rgb(var(--v-theme-primary-container));
  color: rgb(var(--v-theme-on-primary-container));
  font-size: 0.875rem;
}

.quota span {
  font-size: 0.75rem;
  opacity: 0.8;
}

.workspace-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(260px, 340px);
  align-items: start;
  gap: 24px;
}

.workspace-main {
  display: flex;
  flex-direction: column;
  gap: 16px;
  min-width: 0;
}

.workspace-card {
  min-width: 0;
  padding: 16px;
  border: 1px solid rgba(var(--v-theme-outline-variant), 0.75);
  border-radius: var(--radius-lg, 10px);
  background: rgb(var(--v-theme-surface));
}

.card-header {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px 16px;
  margin-bottom: 12px;
}

.card-title {
  margin: 0;
  padding: 0;
  font-size: 1.05rem;
  font-weight: 700;
  line-height: 1.35;
}

.field-label {
  display: block;
  margin-bottom: 6px;
  color: var(--ds-text-secondary);
  font-size: 0.8125rem;
  font-weight: 600;
}

.field-hint {
  margin: 8px 0 0;
  color: var(--ds-text-tertiary);
  font-size: 0.8125rem;
  line-height: 1.4;
}

.select {
  position: relative;
  display: flex;
  align-items: center;
}

.select select {
  width: 100%;
  min-height: 44px;
  padding: 8px 40px 8px 42px;
  border: 1px solid rgb(var(--v-theme-outline));
  border-radius: var(--radius-md, 6px);
  background: rgb(var(--v-theme-surface));
  color: rgb(var(--v-theme-on-surface));
  appearance: none;
  cursor: pointer;
  text-overflow: ellipsis;
}

.select select:hover:enabled {
  border-color: rgba(var(--v-theme-on-surface), 0.4);
}

.select select:focus-visible {
  outline: none;
  border-color: rgb(var(--v-theme-primary));
  box-shadow: 0 0 0 1px rgb(var(--v-theme-primary));
}

.select select:disabled {
  color: var(--ds-text-disabled);
  cursor: default;
}

.select option {
  color: rgb(var(--v-theme-on-surface));
  background: rgb(var(--v-theme-surface));
}

.select__lead,
.select__chevron {
  position: absolute;
  color: var(--ds-text-secondary);
  pointer-events: none;
}

.select__lead {
  left: 12px;
}

.select__chevron {
  right: 12px;
}

.mode-selection {
  min-width: 0;
  margin: 0;
  padding: 0;
  border: 0;
}

.mode-selection legend {
  margin-bottom: 12px;
}

.segmented {
  display: inline-flex;
  padding: 3px;
  border-radius: var(--radius-md, 6px);
  background: rgb(var(--v-theme-surface-container));
}

.segmented__item {
  position: relative;
}

.segmented__item input {
  position: absolute;
  opacity: 0;
  pointer-events: none;
}

.segmented__item span {
  display: inline-flex;
  align-items: center;
  min-height: 32px;
  padding: 0 14px;
  border-radius: var(--radius-sm, 4px);
  color: var(--ds-text-secondary);
  font-size: 0.875rem;
  font-weight: 600;
  cursor: pointer;
  transition:
    background-color 120ms ease,
    color 120ms ease;
}

.segmented__item span:hover {
  color: var(--ds-text-primary);
}

.segmented__item input:checked + span {
  background: rgb(var(--v-theme-surface));
  color: rgb(var(--v-theme-primary));
  box-shadow: 0 1px 3px rgba(16, 18, 27, 0.1);
}

.segmented__item input:focus-visible + span {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: 1px;
}

.segmented__item input:disabled + span {
  color: var(--ds-text-disabled);
  cursor: default;
}

.workspace-actions,
.result-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 12px;
}

.previous-result {
  color: var(--ds-text-secondary);
  font-size: 0.875rem;
  overflow-wrap: anywhere;
}

.operation-status {
  --tone: var(--v-theme-info);
  position: relative;
  padding: 12px 14px 12px 38px;
  border: 1px solid rgba(var(--tone), 0.22);
  border-radius: var(--radius-lg, 10px);
  background: rgba(var(--tone), 0.07);
  font-size: 0.875rem;
  line-height: 1.45;
  overflow-wrap: anywhere;
}

.operation-status::before {
  content: '';
  position: absolute;
  top: 17px;
  left: 15px;
  width: 10px;
  height: 10px;
  border-radius: 999px;
  background: rgb(var(--tone));
  box-shadow: 0 0 0 3px rgba(var(--tone), 0.18);
}

.operation-status p {
  margin: 0;
}

.operation-status[data-tone='success'] {
  --tone: var(--v-theme-success);
}

.operation-status[data-tone='warning'] {
  --tone: var(--v-theme-warning);
}

.operation-status[data-tone='error'] {
  --tone: var(--v-theme-error);
}

.help-card {
  position: sticky;
  top: 24px;
  padding: 8px;
}

.help-card .card-title {
  margin: 8px 8px 4px;
}

.help-card details + details {
  border-top: 1px solid var(--ds-divider);
}

.help-card summary {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 12px 8px;
  border-radius: var(--radius-md, 6px);
  font-size: 0.875rem;
  font-weight: 600;
  cursor: pointer;
  list-style: none;
}

.help-card summary::-webkit-details-marker {
  display: none;
}

.help-card summary:hover {
  background: var(--ds-surface-hover);
}

.help-card summary :deep(.v-icon) {
  color: var(--ds-text-tertiary);
  transition: transform 180ms cubic-bezier(0.2, 0, 0, 1);
}

.help-card details[open] summary :deep(.v-icon) {
  transform: rotate(180deg);
}

.help-card details p,
.help-card details ol {
  margin: 0;
  padding: 0 8px 12px;
  color: var(--ds-text-secondary);
  font-size: 0.8125rem;
  line-height: 1.5;
}

.help-card details ol {
  padding-left: 26px;
}

@media (max-width: 1080px) {
  .workspace-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .help-card {
    position: static;
  }
}

@media (max-width: 600px) {
  .workspace-actions .v-btn {
    width: 100%;
  }
}
</style>
