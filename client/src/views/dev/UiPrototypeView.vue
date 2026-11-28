<template>
  <PageContainer max-width="1400px">
    <PageHeader
      title="Прототип оформления"
      subtitle="Сравнение текущего оформления с предлагаемым по концепции (этап 2). Данные демонстрационные, запросы не отправляются."
    >
      <template #actions>
        <div class="ui-proto-controls">
          <v-btn-toggle v-model="variant" mandatory density="compact" variant="outlined" divided>
            <v-btn value="current">Текущее</v-btn>
            <v-btn value="v2">Предлагаемое</v-btn>
          </v-btn-toggle>
          <v-btn-toggle v-model="mode" mandatory density="compact" variant="outlined" divided>
            <v-btn value="light" prepend-icon="mdi-white-balance-sunny">Светлая</v-btn>
            <v-btn value="dark" prepend-icon="mdi-weather-night">Тёмная</v-btn>
          </v-btn-toggle>
        </div>
      </template>
    </PageHeader>

    <v-theme-provider :theme="themeName" with-background class="ui-proto" :class="{ 'ui-proto--v2': isV2 }">
      <v-defaults-provider :defaults="isV2 ? v2Defaults : {}">
        <!-- ── Реестр «Проекты» + правая панель ───────────────────────── -->
        <section class="ui-proto-section">
          <div class="ui-proto-section__head">
            <h2 class="ui-proto-title">Реестр «Проекты»</h2>
            <p class="ui-proto-text">Клик по строке открывает правую панель. В предлагаемом варианте панель стоит рядом с таблицей.</p>
          </div>

          <div class="ui-proto-split" :class="{ 'ui-proto-split--open': Boolean(selected) }">
            <div class="ui-proto-surface">
              <div class="ui-proto-toolbar">
                <v-text-field
                  v-model="search"
                  prepend-inner-icon="mdi-magnify"
                  label="Поиск по номеру дела или адресу"
                  hide-details
                  clearable
                  class="ui-proto-toolbar__search"
                />
                <v-select
                  v-model="statusFilter"
                  :items="statusItems"
                  label="Статус"
                  placeholder="Все статусы"
                  persistent-placeholder
                  hide-details
                  clearable
                  class="ui-proto-toolbar__filter"
                />
                <v-spacer />
                <v-btn color="primary" variant="flat" prepend-icon="mdi-plus">Новый проект</v-btn>
              </div>

              <v-data-table
                :headers="headers"
                :items="filteredRows"
                item-value="id"
                :density="isV2 ? 'compact' : 'comfortable'"
                :row-props="rowProps"
                hover
                class="ui-proto-table"
                @click:row="(_e: Event, { item }: { item: DemoProject }) => (selected = item)"
              >
                <template #[`item.number`]="{ item }">
                  <span class="ui-proto-strong">{{ item.number }}</span>
                </template>
                <template #[`item.status`]="{ item }">
                  <span v-if="isV2" class="ui-proto-status" :class="`ui-proto-status--${statusTone[item.status]}`">
                    <span class="ui-proto-status__dot" aria-hidden="true" />{{ statusLabel[item.status] }}
                  </span>
                  <StatusChip v-else :status="item.status" :label="statusLabel[item.status]" />
                </template>
                <template #[`item.total`]="{ item }">
                  <span class="ui-proto-number">{{ formatMoney(item.total) }}</span>
                </template>
                <template #[`item.actions`]>
                  <v-btn icon="mdi-dots-horizontal" variant="text" size="small" aria-label="Действия" @click.stop />
                </template>
              </v-data-table>
            </div>

            <aside v-if="selected" class="ui-proto-surface ui-proto-panel" aria-label="Детали проекта">
              <header class="ui-proto-panel__head">
                <div>
                  <div class="ui-proto-caption">Проект</div>
                  <h3 class="ui-proto-title">{{ selected.number }}</h3>
                </div>
                <v-btn icon="mdi-close" variant="text" size="small" aria-label="Закрыть панель" @click="selected = null" />
              </header>

              <dl class="ui-proto-meta">
                <div><dt>Адрес</dt><dd>{{ selected.address }}</dd></div>
                <div><dt>Эксперт</dt><dd>{{ selected.expert }}</dd></div>
                <div><dt>Сумма</dt><dd class="ui-proto-number">{{ formatMoney(selected.total) }}</dd></div>
                <div><dt>Обновлён</dt><dd>{{ selected.updated }}</dd></div>
              </dl>

              <div class="ui-proto-panel__body">
                <v-text-field v-model="draft.title" label="Название" />
                <v-select v-model="draft.mode" :items="['По площади', 'По деталям']" label="Режим расчёта" />
                <v-textarea v-model="draft.note" label="Комментарий" rows="3" />
                <v-alert v-if="isV2" type="warning" variant="tonal" density="compact">
                  У двух материалов нет цены — расчёт будет неполным.
                </v-alert>
                <v-alert v-else type="warning" variant="tonal" density="compact">
                  У двух материалов нет цены — расчёт будет неполным.
                </v-alert>
              </div>

              <footer class="ui-proto-panel__foot">
                <span class="ui-proto-caption">Есть несохранённые изменения</span>
                <v-spacer />
                <v-btn variant="text" @click="selected = null">Отмена</v-btn>
                <v-btn color="primary" variant="flat">Сохранить</v-btn>
              </footer>
            </aside>
          </div>
        </section>

        <!-- ── Кнопки, статусы, уведомления ───────────────────────────── -->
        <section class="ui-proto-section ui-proto-grid">
          <div class="ui-proto-surface ui-proto-pad">
            <h2 class="ui-proto-title">Кнопки</h2>
            <div class="ui-proto-row">
              <v-btn color="primary" variant="flat">Сохранить</v-btn>
              <v-btn color="primary" variant="tonal">Добавить</v-btn>
              <v-btn variant="outlined">Экспорт</v-btn>
              <v-btn variant="text">Отмена</v-btn>
              <v-btn color="error" variant="flat">Удалить</v-btn>
              <v-btn color="primary" variant="flat" disabled>Недоступно</v-btn>
            </div>
            <h2 class="ui-proto-title mt-6">Статусы</h2>
            <div class="ui-proto-row">
              <template v-for="status in Object.keys(statusLabel)" :key="status">
                <span v-if="isV2" class="ui-proto-status" :class="`ui-proto-status--${statusTone[status]}`">
                  <span class="ui-proto-status__dot" aria-hidden="true" />{{ statusLabel[status] }}
                </span>
                <StatusChip v-else :status="status" :label="statusLabel[status]" />
              </template>
            </div>
          </div>

          <div class="ui-proto-surface ui-proto-pad">
            <h2 class="ui-proto-title">Уведомления</h2>
            <div class="ui-proto-stack">
              <v-alert type="success" variant="tonal" density="compact">Проект сохранён.</v-alert>
              <v-alert type="info" variant="tonal" density="compact">Расчёт обновляется автоматически.</v-alert>
              <v-alert type="warning" variant="tonal" density="compact">Цена устарела: обновлена 92 дня назад.</v-alert>
              <v-alert type="error" variant="tonal" density="compact">Не удалось загрузить материалы.</v-alert>
            </div>
          </div>

          <div class="ui-proto-surface ui-proto-pad">
            <h2 class="ui-proto-title">Типографика</h2>
            <div class="ui-proto-stack ui-proto-type">
              <div class="ui-proto-type__display">Заголовок страницы · 24</div>
              <div class="ui-proto-type__title">Заголовок секции · 18</div>
              <div class="ui-proto-type__subtitle">Подзаголовок · 15</div>
              <div class="ui-proto-type__body">Основной текст и ячейки таблицы · 14</div>
              <div class="ui-proto-type__small">Вторичный текст, подсказки · 13</div>
              <div class="ui-proto-type__caption">Метаданные, заголовки колонок · 12</div>
              <div class="ui-proto-number">Числа: 1 234 567,89 ₽ · 2 750 × 1 830 мм</div>
            </div>
          </div>

          <div class="ui-proto-surface ui-proto-pad">
            <h2 class="ui-proto-title">Числовые поля</h2>
            <div class="ui-proto-stack">
              <AppNumberField v-model="numbers.width" label="Ширина" suffix="мм" integer :min="1" :max="5000" />
              <AppNumberField v-model="numbers.qty" label="Площадь" suffix="м²" :decimals="3" />
              <AppMoneyField v-model="numbers.price" label="Цена за единицу" required />
              <div class="ui-proto-caption ui-proto-number">
                v-model: {{ numbers.width ?? 'null' }} · {{ numbers.qty ?? 'null' }} · {{ numbers.price ?? 'null' }}
              </div>
              <v-btn variant="outlined" prepend-icon="mdi-dock-right" @click="drawerDemo.open = true">
                Правая панель записи
              </v-btn>
            </div>
          </div>
        </section>
      </v-defaults-provider>
    </v-theme-provider>

    <!-- Стандарт правой панели (блок 4.3): ширины, ←/→, Esc, предупреждение о несохранённом -->
    <AppDetailDrawer
      v-model="drawerDemo.open"
      size="md"
      :title="`Позиция ${drawerDemo.index + 1}`"
      subtitle="←/→ — соседние записи, Esc — закрыть"
      :dirty="drawerDemo.note !== ''"
      :has-prev="drawerDemo.index > 0"
      :has-next="drawerDemo.index < 4"
      :position-label="`${drawerDemo.index + 1} из 5`"
      @prev="drawerDemo.index--"
      @next="drawerDemo.index++"
    >
      <div class="ui-proto-stack">
        <AppNumberField v-model="numbers.width" label="Ширина" suffix="мм" integer :min="1" />
        <AppMoneyField v-model="numbers.price" label="Цена за единицу" />
        <v-textarea v-model="drawerDemo.note" label="Комментарий" rows="3" hint="Если ввести текст, закрытие спросит подтверждение" persistent-hint />
      </div>
      <template #actions="{ close }">
        <v-btn variant="text" @click="close">Отмена</v-btn>
        <v-btn color="primary" variant="flat" @click="drawerDemo.note = ''; drawerDemo.open = false">Сохранить</v-btn>
      </template>
    </AppDetailDrawer>
  </PageContainer>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import PageContainer from '@/components/layout/PageContainer.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import StatusChip from '@/components/layout/StatusChip.vue'
import AppNumberField from '@/components/layout/AppNumberField.vue'
import AppMoneyField from '@/components/layout/AppMoneyField.vue'
import AppDetailDrawer from '@/components/layout/AppDetailDrawer.vue'

type DemoProject = {
  id: number
  number: string
  address: string
  status: string
  revisions: number
  expert: string
  total: number
  updated: string
}

const variant = ref<'current' | 'v2'>('v2')
const mode = ref<'light' | 'dark'>('light')
const isV2 = computed(() => variant.value === 'v2')
const themeName = computed(() => {
  if (isV2.value) return mode.value === 'dark' ? 'prismDark' : 'prismLight'
  return mode.value === 'dark' ? 'saasDark' : 'saasLight'
})

// Vuetify defaults предлагаемого варианта (этап 2.2): плотнее и без «пилюль»
// `rounded: 0` даёт класс `.rounded-0` (сбрасывает глобальные «пилюли»);
// ниже в области прототипа он перебивается на --radius-md (6px).
const v2Defaults = {
  VBtn: { rounded: 0, density: 'default' },
  VTextField: { density: 'compact', variant: 'outlined', rounded: 0 },
  VSelect: { density: 'compact', variant: 'outlined', rounded: 0 },
  VTextarea: { density: 'compact', variant: 'outlined', rounded: 0 },
  VAlert: { rounded: 0 },
  VBtnToggle: { rounded: 0 },
}

const statusLabel: Record<string, string> = {
  active: 'В работе',
  draft: 'Черновик',
  review: 'На проверке',
  done: 'Завершён',
  error: 'Ошибка расчёта',
}
const statusTone: Record<string, string> = {
  active: 'info',
  draft: 'neutral',
  review: 'warning',
  done: 'success',
  error: 'danger',
}
const statusItems = Object.entries(statusLabel).map(([value, title]) => ({ value, title }))

const rows: DemoProject[] = [
  { id: 1, number: '2-1457/2026', address: 'Краснодар, ул. Северная, 312', status: 'active', revisions: 3, expert: 'Иванова А. С.', total: 184_520.4, updated: '26.11.2026' },
  { id: 2, number: '2-0988/2026', address: 'Сочи, ул. Навагинская, 9', status: 'review', revisions: 5, expert: 'Петров И. К.', total: 92_310, updated: '25.11.2026' },
  { id: 3, number: 'А32-4410/2026', address: 'Анапа, пр. Революции, 14', status: 'done', revisions: 7, expert: 'Иванова А. С.', total: 1_204_880.15, updated: '20.11.2026' },
  { id: 4, number: '—', address: 'Новороссийск, ул. Советов, 40', status: 'draft', revisions: 0, expert: '—', total: 0, updated: '19.11.2026' },
  { id: 5, number: '2-3321/2026', address: 'Краснодар, ул. Красная, 176', status: 'error', revisions: 2, expert: 'Сидорова Е. В.', total: 41_000, updated: '18.11.2026' },
]

const headers = [
  { title: '№ дела', key: 'number' },
  { title: 'Адрес', key: 'address' },
  { title: 'Статус', key: 'status' },
  { title: 'Рев.', key: 'revisions', align: 'end' as const },
  { title: 'Сумма', key: 'total', align: 'end' as const },
  { title: 'Обновлён', key: 'updated' },
  { title: '', key: 'actions', sortable: false, align: 'end' as const },
]

const search = ref('')
const statusFilter = ref<string | null>(null)
const selected = ref<DemoProject | null>(null)
const draft = reactive({ title: 'Экспертиза мебели по делу 2-1457/2026', mode: 'По деталям', note: '' })
const drawerDemo = reactive({ open: false, index: 0, note: '' })
const numbers = reactive<{ width: number | null; qty: number | null; price: number | null }>({ width: 1830, qty: 2.5, price: 1234.5 })

const filteredRows = computed(() => {
  const term = (search.value || '').trim().toLowerCase()
  return rows.filter((row) => {
    if (statusFilter.value && row.status !== statusFilter.value) return false
    if (!term) return true
    return row.number.toLowerCase().includes(term) || row.address.toLowerCase().includes(term)
  })
})

const rowProps = ({ item }: { item: DemoProject }) => ({
  class: { 'ui-proto-row--selected': selected.value?.id === item.id },
  style: { cursor: 'pointer' },
})

const moneyFormatter = new Intl.NumberFormat('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const formatMoney = (value: number) => `${moneyFormatter.format(value)} ₽`
</script>

<style scoped>
.ui-proto-controls {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.ui-proto {
  border-radius: 12px;
  padding: 20px;
}

.ui-proto-section + .ui-proto-section {
  margin-top: 24px;
}

.ui-proto-section__head {
  margin-bottom: 12px;
}

.ui-proto-title {
  margin: 0;
  font-size: 1.05rem;
  font-weight: 600;
}

.ui-proto-text,
.ui-proto-caption {
  margin: 4px 0 0;
  color: rgba(var(--v-theme-on-surface), 0.66);
  font-size: 0.8125rem;
}

.ui-proto-caption {
  margin: 0;
  font-size: 0.75rem;
}

.ui-proto-surface {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 16px;
  background: rgb(var(--v-theme-surface));
  min-width: 0;
}

.ui-proto-pad {
  padding: 20px;
}

.ui-proto-split {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 16px;
  align-items: start;
}

/* Панель рядом с таблицей — только на широких экранах (концепция §4.8, xl ≥ 1440) */
@media (min-width: 1440px) {
  .ui-proto-split--open {
    grid-template-columns: minmax(0, 1fr) 380px;
  }
}

.ui-proto-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  padding: 16px;
}

.ui-proto-toolbar__search {
  flex: 1 1 260px;
  max-width: 360px;
}

.ui-proto-toolbar__filter {
  flex: 0 1 200px;
  min-width: 180px;
}

.ui-proto-strong {
  font-weight: 600;
}

.ui-proto-number {
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.ui-proto-panel {
  display: flex;
  flex-direction: column;
}

.ui-proto-panel__head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  padding: 16px 16px 8px 20px;
}

.ui-proto-meta {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px 16px;
  margin: 0;
  padding: 8px 20px 16px;
}

.ui-proto-meta dt {
  color: rgba(var(--v-theme-on-surface), 0.66);
  font-size: 0.75rem;
}

.ui-proto-meta dd {
  margin: 2px 0 0;
  font-size: 0.875rem;
}

.ui-proto-panel__body {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 0 20px 16px;
}

.ui-proto-panel__foot {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 12px 16px;
  border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.ui-proto-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
  gap: 16px;
}

.ui-proto-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 12px;
}

.ui-proto-stack {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin-top: 12px;
}

.ui-proto-type__display { font-size: 1.5rem; font-weight: 700; }
.ui-proto-type__title { font-size: 1.125rem; font-weight: 600; }
.ui-proto-type__subtitle { font-size: 0.9375rem; font-weight: 600; }
.ui-proto-type__body { font-size: 0.875rem; }
.ui-proto-type__small { font-size: 0.8125rem; color: rgba(var(--v-theme-on-surface), 0.72); }
.ui-proto-type__caption { font-size: 0.75rem; font-weight: 500; color: rgba(var(--v-theme-on-surface), 0.66); }

/* ── Предлагаемый вариант: токены v2 (UI_UX_CONCEPT.md §4) ───────────── */
.ui-proto--v2 {
  background: var(--color-bg);
  color: var(--color-text);
  font-family: var(--font-sans);
}

.ui-proto--v2 .ui-proto-surface {
  border-color: var(--color-border);
  border-radius: var(--radius-lg);
  background: var(--color-surface);
}

.ui-proto--v2 .ui-proto-title { font: var(--text-title); }
.ui-proto--v2 .ui-proto-text { font: var(--text-small); color: var(--color-text-secondary); }
.ui-proto--v2 .ui-proto-caption { font: var(--text-caption); color: var(--color-text-tertiary); }
.ui-proto--v2 .ui-proto-meta dt { font: var(--text-caption); color: var(--color-text-tertiary); }
.ui-proto--v2 .ui-proto-meta dd { font: var(--text-body); }
.ui-proto--v2 .ui-proto-toolbar { padding: var(--space-3) var(--space-4); border-bottom: 1px solid var(--color-border); }
.ui-proto--v2 .ui-proto-panel__foot { border-top-color: var(--color-border); background: var(--color-surface-subtle); }

.ui-proto--v2 .ui-proto-type__display { font: var(--text-display); }
.ui-proto--v2 .ui-proto-type__title { font: var(--text-title); }
.ui-proto--v2 .ui-proto-type__subtitle { font: var(--text-subtitle); }
.ui-proto--v2 .ui-proto-type__body { font: var(--text-body); }
.ui-proto--v2 .ui-proto-type__small { font: var(--text-small); color: var(--color-text-secondary); }
.ui-proto--v2 .ui-proto-type__caption { font: var(--text-caption); color: var(--color-text-tertiary); }

/* Кнопки и поля: 36px, скругление 6px, единый фокус */
.ui-proto--v2 :deep(.v-btn.rounded-0),
.ui-proto--v2 :deep(.v-btn-toggle.rounded-0),
.ui-proto--v2 :deep(.v-field.rounded-0),
.ui-proto--v2 :deep(.v-alert.rounded-0) {
  border-radius: var(--radius-md) !important;
}

/* Vuetify расширяет левый отступ у полей с классом rounded-*; возвращаем обычный */
.ui-proto--v2 :deep(.v-field--variant-outlined .v-field__outline__start) {
  flex-basis: 12px;
}

.ui-proto--v2 :deep(.v-btn:not(.v-btn--icon)) {
  height: var(--control-height);
  min-height: var(--control-height);
  font-weight: 600;
  letter-spacing: 0;
  text-transform: none;
}

.ui-proto--v2 :deep(.v-btn:focus-visible),
.ui-proto--v2 :deep(.v-field--focused) {
  outline: 2px solid var(--color-focus-ring);
  outline-offset: 2px;
}

.ui-proto--v2 :deep(.v-input--density-compact) {
  --v-input-control-height: var(--control-height);
}

.ui-proto--v2 :deep(.v-input--density-compact .v-field) {
  --v-field-input-padding-top: 6px;
  --v-field-input-padding-bottom: 6px;
}

.ui-proto--v2 :deep(.v-field) {
  background: var(--color-surface) !important;
  font: var(--text-body);
}

.ui-proto--v2 :deep(.v-field__outline) {
  --v-field-border-opacity: 1;
  color: var(--color-border-strong);
}

/* Подпись поля не должна наследовать бледный цвет рамки */
.ui-proto--v2 :deep(.v-field-label) {
  color: var(--color-text-secondary);
  opacity: 1;
}

.ui-proto--v2 :deep(.v-field--focused .v-field__outline),
.ui-proto--v2 :deep(.v-field--focused .v-field-label) {
  color: var(--color-primary);
}

.ui-proto--v2 :deep(.v-alert) {
  font: var(--text-small);
}

/* Таблица: строки 36px, шапка на subtle-фоне, выбранная строка */
.ui-proto--v2 :deep(.ui-proto-table) {
  background: transparent !important;
  font: var(--text-small);
}

.ui-proto--v2 :deep(.ui-proto-table thead th) {
  height: var(--row-height-compact) !important;
  background: var(--color-surface-subtle) !important;
  color: var(--color-text-secondary) !important;
  font: var(--text-caption) !important;
  border-bottom: 1px solid var(--color-border) !important;
}

.ui-proto--v2 :deep(.ui-proto-table tbody td) {
  height: var(--row-height-compact) !important;
  border-bottom: 1px solid var(--color-border) !important;
  background: var(--color-surface) !important;
  color: var(--color-text) !important;
}

.ui-proto--v2 :deep(.ui-proto-table .v-data-table-footer) {
  background: var(--color-surface);
  color: var(--color-text-secondary);
}

.ui-proto--v2 :deep(.ui-proto-table tbody tr:hover > td) {
  background: linear-gradient(var(--color-surface-hover), var(--color-surface-hover)), var(--color-surface) !important;
}

.ui-proto--v2 :deep(.ui-proto-table tbody tr.ui-proto-row--selected > td) {
  background: var(--color-surface-selected) !important;
}

/* Статус: точка + текст на tonal-фоне (цвет всегда с подписью) */
.ui-proto-status {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 2px 8px;
  border-radius: var(--radius-sm);
  font: var(--text-caption);
  white-space: nowrap;
}

.ui-proto-status__dot {
  width: 6px;
  height: 6px;
  border-radius: var(--radius-full);
  background: currentColor;
}

.ui-proto-status--success { color: var(--color-success); background: var(--color-success-subtle); }
.ui-proto-status--warning { color: var(--color-warning); background: var(--color-warning-subtle); }
.ui-proto-status--danger { color: var(--color-danger); background: var(--color-danger-subtle); }
.ui-proto-status--info { color: var(--color-info); background: var(--color-info-subtle); }
.ui-proto-status--neutral { color: var(--color-neutral); background: var(--color-neutral-subtle); }
</style>
