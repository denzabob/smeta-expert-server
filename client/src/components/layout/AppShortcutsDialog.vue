<template>
  <!-- Справка по горячим клавишам (блок 4.4): открывается по «?» -->
  <v-dialog
    :model-value="modelValue"
    max-width="720"
    scrollable
    @update:model-value="emit('update:modelValue', $event)"
  >
    <v-card class="shortcuts" aria-labelledby="shortcuts-title">
      <header class="shortcuts__head">
        <h2 id="shortcuts-title" class="shortcuts__title">Горячие клавиши</h2>
        <v-btn icon="mdi-close" variant="text" size="small" aria-label="Закрыть" @click="emit('update:modelValue', false)" />
      </header>

      <div class="shortcuts__body">
        <section v-for="group in groups" :key="group.id" class="shortcuts__group">
          <h3 class="shortcuts__group-title">{{ group.title }}</h3>
          <dl class="shortcuts__list">
            <div v-for="item in group.items" :key="item.description" class="shortcuts__row">
              <dt class="shortcuts__keys">
                <template v-for="(combo, comboIndex) in item.combos" :key="comboIndex">
                  <span v-if="comboIndex > 0" class="shortcuts__or">или</span>
                  <template v-for="(key, keyIndex) in combo" :key="key">
                    <span v-if="keyIndex > 0" class="shortcuts__plus" aria-hidden="true">+</span>
                    <kbd class="shortcuts__kbd">{{ keyLabel(key) }}</kbd>
                  </template>
                </template>
              </dt>
              <dd class="shortcuts__desc">{{ item.description }}</dd>
            </div>
          </dl>
        </section>
      </div>
    </v-card>
  </v-dialog>
</template>

<script setup lang="ts">
import { SHORTCUT_GROUPS, keyLabel } from './shortcuts'

defineProps<{ modelValue: boolean }>()
const emit = defineEmits<{ (e: 'update:modelValue', value: boolean): void }>()

const groups = SHORTCUT_GROUPS
</script>

<style scoped>
.shortcuts__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 16px 16px 8px 20px;
}

.shortcuts__title {
  margin: 0;
  font-size: var(--font-size-title);
  font-weight: 700;
}

.shortcuts__body {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px 28px;
  padding: 4px 20px 20px;
  overflow-y: auto;
}

.shortcuts__group-title {
  margin: 12px 0 6px;
  color: rgba(var(--v-theme-on-surface), 0.6);
  font-size: var(--font-size-caption);
  font-weight: 600;
  letter-spacing: 0.03em;
  text-transform: uppercase;
}

.shortcuts__list {
  margin: 0;
}

.shortcuts__row {
  display: flex;
  align-items: baseline;
  gap: 12px;
  padding: 6px 0;
  border-bottom: 1px solid rgba(var(--v-theme-on-surface), 0.06);
}

.shortcuts__keys {
  display: inline-flex;
  flex: none;
  flex-wrap: wrap;
  align-items: center;
  gap: 3px;
  min-width: 108px;
}

.shortcuts__desc {
  margin: 0;
  color: rgb(var(--v-theme-on-surface));
  font-size: var(--font-size-small);
  line-height: 1.4;
}

.shortcuts__kbd {
  display: inline-flex;
  align-items: center;
  min-width: 22px;
  height: 22px;
  padding: 0 6px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.16);
  border-bottom-width: 2px;
  border-radius: 5px;
  background: rgba(var(--v-theme-on-surface), 0.04);
  font-family: inherit;
  font-size: var(--font-size-caption);
  line-height: 1;
}

.shortcuts__plus,
.shortcuts__or {
  color: rgba(var(--v-theme-on-surface), 0.5);
  font-size: var(--font-size-caption);
}

.shortcuts__or {
  margin: 0 3px;
}

@media (max-width: 600px) {
  .shortcuts__body {
    grid-template-columns: 1fr;
  }
}
</style>
