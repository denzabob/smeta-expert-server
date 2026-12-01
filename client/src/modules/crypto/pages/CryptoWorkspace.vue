<template>
  <section class="crypto-workspace" aria-labelledby="crypto-workspace-title">
    <header class="workspace-header">
      <div>
        <p class="product-name"><v-icon icon="mdi-shield-key-outline" size="20" /> Призма Крипто</p>
        <h1 id="crypto-workspace-title">{{ screenTitle }}</h1>
      </div>
      <div v-if="access.entitlements" class="quota" aria-label="Лимит подписаний">
        <strong>{{ remainingLabel }}</strong>
        <span>{{ periodLabel }}</span>
      </div>
    </header>

    <div class="workspace-grid">
      <section class="workspace-card">
        <template v-if="route.name === 'crypto-sign'">
          <CryptoFileField
            v-model="source"
            label="Документ"
            :max-bytes="MAX_DOCUMENT_BYTES"
            :disabled="busy"
          />
          <div class="field-stack">
            <label for="crypto-certificate">Сертификат подписания</label>
            <div class="certificate-row">
              <select
                id="crypto-certificate"
                v-model="certificateIndex"
                :disabled="busy || !certificates.length"
              >
                <option :value="-1">Выберите сертификат</option>
                <option
                  v-for="(certificate, index) in certificates"
                  :key="certificate.reference.thumbprint"
                  :value="index"
                >
                  {{ certificate.subject }} · {{ certificate.reference.thumbprint.slice(-12) }} · до
                  {{ certificate.validTo.toLocaleDateString('ru-RU') }}
                </option>
              </select>
              <v-btn
                variant="tonal"
                color="primary"
                :disabled="busy || !canSign"
                @click="readCertificates"
              >
                Прочитать сертификаты
              </v-btn>
            </div>
          </div>
          <fieldset class="mode-selection" :disabled="busy">
            <legend>Вид подписи</legend>
            <label><input v-model="signMode" type="radio" value="detached" /> Откреплённая</label>
            <label><input v-model="signMode" type="radio" value="attached" /> Присоединённая</label>
          </fieldset>
          <v-btn
            color="primary"
            prepend-icon="mdi-file-sign"
            :loading="busy"
            :disabled="!canStart"
            @click="sign"
          >
            Подписать
          </v-btn>
          <span v-if="signature && signatureStale" class="previous-result"
            >Предыдущая подпись: {{ signature.name }}</span
          >
          <v-btn
            v-if="signature"
            color="primary"
            variant="tonal"
            prepend-icon="mdi-download"
            :disabled="downloadChecking"
            @click="download(signature)"
          >
            {{ signatureStale ? 'Скачать предыдущую подпись' : 'Скачать подпись' }}
          </v-btn>
        </template>

        <template v-else-if="route.name === 'crypto-verify'">
          <fieldset class="mode-selection" :disabled="busy">
            <legend>Вид подписи</legend>
            <label><input v-model="verifyMode" type="radio" value="detached" /> Откреплённая</label>
            <label
              ><input v-model="verifyMode" type="radio" value="attached" /> Присоединённая</label
            >
          </fieldset>
          <CryptoFileField
            v-if="verifyMode === 'detached'"
            v-model="verifySource"
            label="Исходный документ"
            :max-bytes="MAX_DOCUMENT_BYTES"
            :disabled="busy"
          />
          <CryptoFileField
            v-model="verifySignature"
            label="Файл подписи"
            :max-bytes="MAX_CMS_BYTES"
            :disabled="busy"
          />
          <v-btn
            color="primary"
            prepend-icon="mdi-shield-check-outline"
            :loading="busy"
            :disabled="
              !canVerify || !verifySignature || (verifyMode === 'detached' && !verifySource)
            "
            @click="verify"
          >
            Проверить подпись
          </v-btn>
          <span v-if="extracted && verificationStale" class="previous-result"
            >Извлечено при проверке файла {{ extracted.sourceName }}</span
          >
          <v-btn
            v-if="extracted"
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
        </template>

        <template v-else>
          <h2>КриптоПро Browser plug-in</h2>
          <p>Проверьте, доступны ли плагин и криптопровайдер в этом браузере.</p>
          <v-btn color="primary" :loading="busy" :disabled="!access.available" @click="detect"
            >Проверить рабочее место</v-btn
          >
        </template>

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
      </section>

      <aside class="workspace-card help-card">
        <h2>Как это работает</h2>
        <p>
          Документы и подписи остаются на вашем устройстве. Сервер получает только параметры учёта
          операции.
        </p>
        <p v-if="route.name === 'crypto-sign'">
          Откреплённая подпись сохраняется отдельным файлом. Присоединённая включает исходный
          документ.
        </p>
        <p v-else-if="route.name === 'crypto-verify'">
          Для откреплённой подписи выберите исходник и файл подписи. Проверка не расходует лимит.
        </p>
        <p v-else>Для работы требуется установленный КриптоПро CSP и расширение браузера.</p>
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
    message.value = {
      tone: result.status === 'verified' ? 'success' : 'warning',
      text: describeVerification(result),
    }
  }, 'КриптоПро проверяет подпись…')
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
  max-width: 1120px;
  padding: 30px clamp(14px, 3vw, 44px);
}
.workspace-header {
  display: flex;
  justify-content: space-between;
  align-items: end;
  gap: 18px;
  margin-bottom: 20px;
}
.product-name {
  display: flex;
  align-items: center;
  gap: 7px;
  color: rgb(var(--v-theme-primary));
  font-weight: 700;
}
h1 {
  font-size: clamp(24px, 4vw, 36px);
  letter-spacing: -0.035em;
  line-height: 1.15;
}
.quota {
  display: grid;
  gap: 2px;
  padding: 9px 13px;
  border-radius: 12px;
  background: rgba(var(--v-theme-primary), 0.1);
}
.quota span {
  font-size: 13px;
}
.workspace-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(230px, 290px);
  gap: 16px;
  align-items: start;
}
.workspace-card {
  min-width: 0;
  display: grid;
  gap: 15px;
  padding: clamp(15px, 3vw, 26px);
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-theme-on-surface), 0.12);
  border-radius: 18px;
}
.workspace-card h2 {
  font-size: 18px;
}
.workspace-card > .v-btn {
  justify-self: start;
  max-width: 100%;
}
.help-card {
  gap: 8px;
}
.field-stack {
  display: grid;
  gap: 7px;
}
.certificate-row {
  display: flex;
  flex-wrap: wrap;
  align-items: stretch;
  gap: 8px;
}
.certificate-row select {
  min-width: 150px;
  flex: 1;
  padding: 7px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.22);
  border-radius: 8px;
}
.certificate-row option {
  color: rgb(var(--v-theme-on-surface));
  background: rgb(var(--v-theme-surface));
}
.mode-selection {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
  border: 0;
  margin: 0;
  padding: 0;
}
.mode-selection legend {
  font-weight: 700;
  margin-bottom: 7px;
}
.mode-selection label {
  display: flex;
  align-items: center;
  gap: 5px;
  padding: 7px 10px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.18);
  border-radius: 9px;
}
.mode-selection label:has(input:checked) {
  background: rgba(var(--v-theme-primary), 0.12);
  border-color: rgb(var(--v-theme-primary));
}
.mode-selection input {
  accent-color: rgb(var(--v-theme-primary));
}
.previous-result {
  overflow-wrap: anywhere;
}
.operation-status {
  padding: 9px 12px;
  border-radius: 8px;
  background: rgba(var(--v-theme-primary), 0.09);
  overflow-wrap: anywhere;
}
.operation-status[data-tone='warning'] {
  background: rgba(var(--v-theme-warning), 0.15);
}
.operation-status[data-tone='error'] {
  background: rgba(var(--v-theme-error), 0.12);
  color: rgb(var(--v-theme-error));
}
@media (max-width: 900px) {
  .workspace-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
@media (max-width: 560px) {
  .workspace-header {
    align-items: start;
    flex-direction: column;
  }
}
</style>
