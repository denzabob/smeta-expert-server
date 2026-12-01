<template>
  <div class="protocol">
    <div class="protocol__toolbar">
      <v-btn
        variant="text"
        color="primary"
        prepend-icon="mdi-arrow-left"
        :disabled="busy"
        @click="emit('again')"
      >
        Проверить другой файл
      </v-btn>
    </div>

    <article class="protocol__sheet" :data-tone="tone" aria-labelledby="crypto-protocol-title">
      <header class="protocol__header">
        <p class="protocol__overline">Призма Крипто</p>
        <h2 id="crypto-protocol-title" ref="heading" class="protocol__title" tabindex="-1">
          Протокол проверки
        </h2>
        <p class="protocol__meta">Сформирован {{ formatMoscow(protocol.checkedAt) }}</p>
      </header>

      <p class="protocol__verdict" role="status">
        <v-icon :icon="toneIcon" size="22" />
        <span>{{ verdict.banner }}</span>
      </p>

      <div class="protocol__files">
        <div>
          <span class="protocol__label">Документ</span>
          <div class="file-chip">
            <span class="file-chip__icon" aria-hidden="true">{{ documentChip.ext }}</span>
            <span class="file-chip__info">
              <span class="file-chip__name" :title="documentChip.name">{{
                documentChip.name
              }}</span>
              <span class="file-chip__meta">{{ documentChip.meta }}</span>
            </span>
          </div>
        </div>
        <div>
          <span class="protocol__label">Подпись</span>
          <div class="file-chip">
            <span class="file-chip__icon file-chip__icon--seal" aria-hidden="true">
              <v-icon icon="mdi-certificate-outline" size="24" />
            </span>
            <span class="file-chip__info">
              <span class="file-chip__name" :title="protocol.signature.name">{{
                protocol.signature.name
              }}</span>
              <span class="file-chip__meta">{{ formatFileSize(protocol.signature.size) }}</span>
            </span>
          </div>
        </div>
      </div>

      <div class="protocol__signers">
        <section v-for="(signer, index) in signers" :key="index" class="signer">
          <div class="signer__details">
            <h3 class="signer__heading">Владелец</h3>
            <template v-if="signer">
              <p class="signer__name">{{ signer.name }}</p>
              <p class="signer__line">{{ signer.title }}</p>
              <p v-if="signer.organization" class="signer__line">{{ signer.organization }}</p>
              <p v-if="signer.ids" class="signer__line signer__line--muted">{{ signer.ids }}</p>

              <h3 class="signer__heading signer__heading--spaced">Сертификат</h3>
              <p class="signer__badge" :data-state="signer.qualifiedState">
                {{ signer.qualified }}
              </p>
              <dl class="signer__facts">
                <div>
                  <dt>Выдан</dt>
                  <dd>{{ signer.issuer }}</dd>
                </div>
                <div>
                  <dt>Действует</dt>
                  <dd>{{ signer.validity }}</dd>
                </div>
                <div>
                  <dt>Алгоритм</dt>
                  <dd>{{ signer.algorithm }}</dd>
                </div>
                <div>
                  <dt>Статус</dt>
                  <dd :data-state="signer.statusState">{{ signer.status }}</dd>
                </div>
                <div v-if="signer.thumbprint">
                  <dt>Отпечаток</dt>
                  <dd class="signer__mono">{{ signer.thumbprint }}</dd>
                </div>
              </dl>
            </template>
            <template v-else>
              <p class="signer__name">Сведения о подписанте недоступны</p>
              <p class="signer__line">КриптоПро не вернул сертификат из подписи.</p>
            </template>
          </div>

          <div class="signer__verdict">
            <v-icon class="signer__verdict-icon" :icon="toneIcon" size="32" />
            <p class="signer__verdict-title">{{ verdict.title }}</p>
            <p class="signer__verdict-text">{{ verdict.text }}</p>
            <p v-if="signer?.signingTime" class="signer__time">
              <span>{{ signer.signingTime }}</span>
              <span class="signer__time-note">Время указано подписантом и не проверено.</span>
            </p>
            <svg v-if="tone === 'success'" class="stamp" viewBox="0 0 160 160" aria-hidden="true">
              <defs>
                <path :id="arcId" d="M80 80m-63 0a63 63 0 1 1 126 0a63 63 0 1 1-126 0" />
              </defs>
              <circle cx="80" cy="80" r="74" class="stamp__outer" />
              <circle cx="80" cy="80" r="52" />
              <text>
                <textPath :href="`#${arcId}`" textLength="392" lengthAdjust="spacing">
                  ПРИЗМА КРИПТО · ТЕХНИЧЕСКАЯ ПРОВЕРКА ·
                </textPath>
              </text>
              <path class="stamp__mark" d="M80 56 61 94h38z M80 56v38" />
              <text class="stamp__label" x="80" y="112">ПРОВЕРЕНО</text>
            </svg>
          </div>
        </section>
      </div>

      <p class="protocol__disclaimer">
        Техническая проверка электронной подписи CAdES-BES выполнена на устройстве пользователя
        средствами КриптоПро. Файлы на сервер не передавались. Юридическая сила документа,
        полномочия подписанта и аккредитация удостоверяющего центра не оценивались.
      </p>
    </article>

    <div class="protocol__actions">
      <v-btn variant="outlined" prepend-icon="mdi-download" @click="downloadProtocol">
        Скачать протокол
      </v-btn>
      <v-btn variant="outlined" prepend-icon="mdi-printer-outline" @click="print">
        Печать или PDF
      </v-btn>
      <v-btn
        v-if="contentAvailable"
        variant="tonal"
        color="primary"
        prepend-icon="mdi-download"
        :disabled="contentDisabled"
        @click="emit('download-content')"
      >
        Скачать вложенный документ
      </v-btn>
    </div>

    <Teleport to="body">
      <div ref="printRoot" class="crypto-report-print" />
    </Teleport>
  </div>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue'
import { buildReport, buildReportFile } from '../protocol/report'
import '../protocol/report.css'
import { fileExtension, formatFileSize, presentSigner } from '../protocol/signer'
import { describeVerdict, formatMoscow, verdictTone, type ProtocolInput } from '../protocol/verdict'

const props = defineProps<{
  protocol: ProtocolInput
  busy: boolean
  contentAvailable: boolean
  contentDisabled: boolean
}>()
const emit = defineEmits<{ again: []; 'download-content': [] }>()

const heading = ref<HTMLElement>()
const printRoot = ref<HTMLElement>()
const arcId = `crypto-stamp-arc-${useId()}`

const tone = computed(() => verdictTone(props.protocol.result))
const verdict = computed(() => describeVerdict(props.protocol))
const toneIcon = computed(() =>
  tone.value === 'success'
    ? 'mdi-check-circle-outline'
    : tone.value === 'error'
      ? 'mdi-close-circle-outline'
      : 'mdi-alert-circle-outline',
)
const signers = computed(() => {
  const list = props.protocol.result.signers ?? []
  return list.length
    ? list.map((signer) => presentSigner(signer, props.protocol.checkedAt))
    : [undefined]
})
const documentChip = computed(() => {
  const { protocol } = props
  if (protocol.mode === 'detached' && protocol.document) {
    return {
      name: protocol.document.name,
      ext: fileExtension(protocol.document.name),
      meta: formatFileSize(protocol.document.size),
    }
  }
  const content = protocol.result.status === 'verified' ? protocol.result.content : undefined
  return {
    name: 'Внутри подписи',
    ext: 'FILE',
    meta: content
      ? `Присоединённая подпись · ${formatFileSize(content.size)}`
      : 'Присоединённая подпись',
  }
})

// Печатная версия строится DOM API: значения из сертификата попадают в неё только как текст.
watch(
  [() => props.protocol, printRoot],
  ([protocol, root]) => root?.replaceChildren(buildReport(protocol)),
  { immediate: true },
)

onMounted(() => heading.value?.focus({ preventScroll: true }))
onBeforeUnmount(() => printRoot.value?.replaceChildren())

function downloadProtocol() {
  const url = URL.createObjectURL(buildReportFile(props.protocol))
  const link = document.createElement('a')
  link.href = url
  link.download = `Протокол проверки — ${safeFileName(props.protocol.signature.name)}.html`
  link.click()
  window.setTimeout(() => URL.revokeObjectURL(url), 10_000)
}

function print() {
  window.print()
}

function safeFileName(name: string): string {
  return (
    name
      .replace(/[/\\:*?"<>|\p{Cc}]/gu, '_')
      .slice(0, 180)
      .replace(/^[. ]+|[. ]+$/g, '') || 'подпись'
  )
}
</script>

<style scoped>
.protocol__toolbar {
  margin: -8px 0 12px -8px;
}

.protocol__sheet {
  --tone: var(--v-theme-success);
  padding: 28px 32px 24px;
  border: 1px solid rgba(var(--v-theme-outline-variant), 0.75);
  border-radius: var(--radius-lg, 10px);
  background: rgb(var(--v-theme-surface));
}

.protocol__sheet[data-tone='error'] {
  --tone: var(--v-theme-error);
}

.protocol__sheet[data-tone='warning'] {
  --tone: var(--v-theme-warning);
}

.protocol__header {
  display: grid;
  gap: 4px;
  margin-bottom: 20px;
}

.protocol__overline {
  margin: 0 0 8px;
  color: rgb(var(--v-theme-primary));
  font-size: 0.8125rem;
  font-weight: 700;
}

.protocol__title {
  margin: 0;
  font-size: 1.5rem;
  font-weight: 700;
  line-height: 1.15;
  letter-spacing: -0.02em;
}

.protocol__title:focus {
  outline: none;
}

.protocol__meta {
  margin: 0;
  color: var(--ds-text-tertiary);
  font-size: 0.8125rem;
}

.protocol__verdict {
  display: flex;
  align-items: center;
  gap: 10px;
  margin: 0;
  padding: 14px 16px;
  border-radius: var(--radius-lg, 10px);
  background: rgba(var(--tone), 0.08);
  font-weight: 600;
}

.protocol__verdict :deep(.v-icon) {
  color: rgb(var(--tone));
}

.protocol__files {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 16px 24px;
  margin: 24px 0;
}

.protocol__label {
  display: block;
  margin-bottom: 8px;
  color: var(--ds-text-tertiary);
  font-size: 0.8125rem;
  font-weight: 600;
}

.file-chip {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 0;
}

.file-chip__icon {
  display: grid;
  flex: none;
  place-items: center;
  width: 44px;
  height: 52px;
  border: 1.5px solid rgba(var(--v-theme-primary), 0.35);
  border-radius: var(--radius-md, 6px) 14px var(--radius-md, 6px) var(--radius-md, 6px);
  background: rgb(var(--v-theme-primary-container));
  color: rgb(var(--v-theme-primary));
  font-size: 0.7rem;
  font-weight: 800;
}

.file-chip__icon--seal {
  width: 48px;
  height: 48px;
  border-radius: 999px;
}

.file-chip__info {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.file-chip__name {
  overflow: hidden;
  font-weight: 600;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.file-chip__meta {
  color: var(--ds-text-tertiary);
  font-size: 0.8125rem;
}

.protocol__signers {
  display: grid;
  gap: 16px;
}

.signer {
  display: grid;
  grid-template-columns: minmax(0, 1.1fr) minmax(0, 1fr);
  overflow: hidden;
  border: 1.5px solid rgba(var(--tone), 0.55);
  border-radius: 14px;
}

.signer__details,
.signer__verdict {
  padding: 24px 28px;
}

.signer__verdict {
  position: relative;
  min-height: 230px;
  border-left: 1px solid var(--ds-divider);
  background: rgba(var(--tone), 0.03);
}

.signer p {
  margin: 0;
}

.signer__heading {
  margin: 0 0 8px;
  color: var(--ds-text-tertiary);
  font-size: 0.75rem;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
}

.signer__heading--spaced {
  margin-top: 24px;
}

.signer__name {
  font-size: 1.05rem;
  font-weight: 700;
}

.signer__line {
  color: var(--ds-text-secondary);
  font-size: 0.875rem;
}

.signer__line--muted {
  margin-top: 4px !important;
  color: var(--ds-text-tertiary);
  font-size: 0.8125rem;
}

.signer__badge {
  display: inline-block;
  margin-bottom: 12px !important;
  padding: 6px 10px;
  border-radius: var(--radius-md, 6px);
  background: rgb(var(--v-theme-surface-container));
  color: var(--ds-text-secondary);
  font-size: 0.8125rem;
  font-weight: 600;
  line-height: 1.4;
}

.signer__badge[data-state='true'] {
  background: rgb(var(--v-theme-primary-container));
  color: rgb(var(--v-theme-on-primary-container));
}

.signer__facts {
  display: grid;
  gap: 8px;
  margin: 0;
  font-size: 0.875rem;
}

.signer__facts > div {
  display: grid;
  grid-template-columns: 96px minmax(0, 1fr);
  gap: 12px;
}

.signer__facts dt {
  color: var(--ds-text-tertiary);
}

.signer__facts dd {
  margin: 0;
  overflow-wrap: anywhere;
}

.signer__facts dd[data-state='valid'] {
  color: rgb(var(--v-theme-success));
}

.signer__facts dd[data-state='invalid'] {
  color: rgb(var(--v-theme-error));
}

.signer__mono {
  font-family: ui-monospace, 'Cascadia Mono', Consolas, monospace;
  font-size: 0.8125rem;
}

.signer__verdict-icon {
  color: rgb(var(--tone));
}

.signer__verdict-title {
  margin-top: 8px !important;
  font-size: 1.15rem;
  font-weight: 700;
}

.signer__verdict-text,
.signer__time {
  position: relative;
  z-index: 1;
  max-width: 40ch;
  font-size: 0.875rem;
}

.signer__verdict-text {
  margin-top: 8px !important;
  color: var(--ds-text-secondary);
}

.signer__time {
  display: grid;
  margin-top: 16px !important;
  max-width: 34ch;
}

.signer__time-note {
  color: var(--ds-text-tertiary);
  font-size: 0.8125rem;
}

.stamp {
  position: absolute;
  right: 20px;
  bottom: 16px;
  width: 132px;
  height: 132px;
  color: rgb(var(--v-theme-success));
  opacity: 0.8;
  transform: rotate(-12deg);
  fill: none;
  stroke: currentColor;
  stroke-width: 2;
  stroke-linejoin: round;
  pointer-events: none;
}

.stamp__outer {
  stroke-width: 2.5;
}

.stamp text {
  fill: currentColor;
  stroke: none;
  font-size: 12.5px;
  font-weight: 700;
  letter-spacing: 0.06em;
}

.stamp .stamp__label {
  font-size: 11px;
  letter-spacing: 0.14em;
  text-anchor: middle;
}

.stamp__mark {
  stroke-width: 3;
}

.protocol__disclaimer {
  margin: 20px 0 0;
  color: var(--ds-text-tertiary);
  font-size: 0.75rem;
  line-height: 1.5;
}

.protocol__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 16px;
}

@media (max-width: 760px) {
  .protocol__sheet {
    padding: 20px 16px;
  }

  .protocol__files,
  .signer {
    grid-template-columns: minmax(0, 1fr);
  }

  .signer__details,
  .signer__verdict {
    padding: 20px;
  }

  .signer__verdict {
    border-top: 1px solid var(--ds-divider);
    border-left: 0;
  }

  .stamp {
    width: 104px;
    height: 104px;
  }
}
</style>
