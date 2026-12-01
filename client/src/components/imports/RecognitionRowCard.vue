<template>
  <article
    :class="[
      'recognition-row',
      `recognition-row--${row.decision}`,
      { 'recognition-row--flagged': flagged },
    ]"
    :aria-label="`Строка: ${row.final.name}`"
    @focusin="emit('focus-source')"
    @click="emit('focus-source')"
  >
    <header class="recognition-row__head">
      <StatusChip :label="verificationLabel(row.verification, sourceKind)" :color="verificationColor(row.verification)" size="x-small" />
      <StatusChip v-if="row.decision === 'accepted'" label="Принято" color="success" icon="mdi-check" size="x-small" />
      <StatusChip v-else-if="row.decision === 'rejected'" label="Отклонено" color="grey" icon="mdi-close" size="x-small" />
      <span v-if="sourceLabel" class="recognition-row__where">{{ sourceLabel }}</span>
      <span v-if="row.source_line !== null" class="recognition-row__where">строка {{ row.source_line }}</span>
    </header>

    <div class="recognition-row__fields">
      <v-text-field
        class="recognition-row__name"
        :model-value="draft.name"
        label="Название"
        variant="outlined"
        density="compact"
        hide-details
        :disabled="locked"
        @update:model-value="update({ name: String($event ?? '') })"
      />
      <AppNumberField
        :model-value="draft.price"
        label="Цена"
        suffix="₽"
        :decimals="4"
        :min="0"
        variant="outlined"
        density="compact"
        hide-details
        :disabled="locked"
        @update:model-value="update({ price: $event })"
      />
      <v-text-field
        :model-value="draft.unit"
        label="Ед."
        variant="outlined"
        density="compact"
        hide-details
        :disabled="locked"
        @update:model-value="update({ unit: String($event ?? '') })"
      />
    </div>

    <div class="recognition-row__source">
      <span>В источнике: «{{ row.price_text }}»</span>
      <span v-if="row.source_excerpt" class="recognition-row__excerpt">{{ row.source_excerpt }}</span>
      <span v-if="row.note">Примечание: {{ row.note }}</span>
    </div>

    <p v-if="row.correction_note" class="recognition-row__correction">{{ row.correction_note }}</p>
    <p v-if="vouching && row.decision !== 'rejected'" class="recognition-row__warning">
      Проверка не нашла эту цену в указанной строке. Сверьте с {{ sourceKind === 'url' ? 'снимком страницы' : 'файлом' }}:
      приняв строку, вы подтверждаете цену сами.
    </p>
    <p v-if="problem" class="recognition-row__error" role="alert">{{ problem }}</p>

    <footer class="recognition-row__actions">
      <template v-if="row.decision === 'rejected'">
        <v-btn variant="text" size="small" :loading="busy" @click.stop="decide('pending')">Вернуть</v-btn>
      </template>
      <template v-else>
        <v-btn
          v-if="row.decision === 'pending'"
          :color="vouching ? 'warning' : 'primary'"
          variant="tonal"
          size="small"
          prepend-icon="mdi-check"
          :disabled="Boolean(problem)"
          :loading="busy"
          @click.stop="decide('accepted')"
        >
          {{ vouching ? 'Сверено, принять' : 'Принять' }}
        </v-btn>
        <v-btn
          v-else-if="changed"
          :color="vouching ? 'warning' : 'primary'"
          variant="tonal"
          size="small"
          prepend-icon="mdi-content-save-outline"
          :disabled="Boolean(problem)"
          :loading="busy"
          @click.stop="decide('accepted')"
        >
          {{ vouching ? 'Сверено, сохранить' : 'Сохранить изменения' }}
        </v-btn>
        <v-btn
          v-if="row.decision === 'accepted'"
          variant="text"
          size="small"
          :disabled="busy"
          @click.stop="decide('pending')"
        >
          Отменить решение
        </v-btn>
        <v-btn variant="text" size="small" :disabled="busy" @click.stop="decide('rejected')">Отклонить</v-btn>
      </template>
    </footer>
  </article>
</template>

<script setup lang="ts">
import { computed } from 'vue'

import type { ExtractionRow, RowChange, RowDecision, SourceKind } from '@/api/priceExtractions'
import AppNumberField from '@/components/layout/AppNumberField.vue'
import StatusChip from '@/components/layout/StatusChip.vue'
import {
  changeFor,
  draftOf,
  draftProblem,
  isDraftChanged,
  needsVouching,
  verificationColor,
  verificationLabel,
  type RowDraft,
} from './recognition'

const props = defineProps<{
  row: ExtractionRow
  draft: RowDraft
  busy?: boolean
  /** Сервер назвал эту строку причиной отказа. */
  flagged?: boolean
  sourceLabel?: string | null
  sourceKind?: SourceKind
}>()

const emit = defineEmits<{
  (event: 'update:draft', draft: RowDraft): void
  (event: 'decide', change: RowChange): void
  (event: 'focus-source'): void
}>()

const locked = computed(() => props.row.decision === 'rejected')
const changed = computed(() => isDraftChanged(props.row, props.draft))
const vouching = computed(() => needsVouching(props.row, props.draft))
const problem = computed(() => (locked.value ? null : draftProblem(props.draft)))

function update(patch: Partial<RowDraft>): void {
  emit('update:draft', { ...props.draft, ...patch })
}

function decide(decision: RowDecision): void {
  // Отклонение и возврат не должны записывать правки из полей.
  const values = decision === 'accepted' ? props.draft : draftOf(props.row)
  emit('decide', changeFor(props.row, values, decision, decision === 'accepted' && vouching.value))
}
</script>

<style scoped>
.recognition-row {
  display: grid;
  gap: var(--space-2);
  padding: var(--space-3);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-surface);
}

.recognition-row--accepted {
  border-color: var(--color-success);
}

.recognition-row--rejected {
  background: var(--color-surface-subtle);
}

.recognition-row--flagged {
  border-color: var(--color-danger);
  background: var(--color-danger-subtle);
}

.recognition-row__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-2);
}

.recognition-row__where {
  color: var(--color-text-secondary);
  font-size: var(--font-size-caption);
}

.recognition-row__fields {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 150px 96px;
  gap: var(--space-2);
}

.recognition-row__source {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-1) var(--space-3);
  color: var(--color-text-secondary);
  font-size: var(--font-size-caption);
}

.recognition-row__excerpt {
  overflow-wrap: anywhere;
}

.recognition-row__correction,
.recognition-row__warning,
.recognition-row__error {
  margin: 0;
  font-size: var(--font-size-small);
}

.recognition-row__correction {
  color: var(--color-text-secondary);
}

.recognition-row__warning {
  color: var(--color-warning);
}

.recognition-row__error {
  color: var(--color-danger);
}

.recognition-row__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2);
}

@media (max-width: 600px) {
  .recognition-row__fields {
    grid-template-columns: minmax(0, 1fr) minmax(0, 96px);
  }

  .recognition-row__name {
    grid-column: 1 / -1;
  }
}
</style>
