<template>
  <header class="expert-project-header">
    <!-- На телефоне — подписанная кнопка, чтобы её не путали с меню приложения -->
    <v-btn
      v-if="compact"
      variant="tonal"
      prepend-icon="mdi-view-list-outline"
      class="expert-project-header__sections"
      @click="$emit('open-navigation')"
    >
      Разделы
    </v-btn>
    <div class="expert-project-header__identity">
      <nav class="expert-project-header__crumbs" aria-label="Навигационная цепочка">
        <router-link :to="{ name: 'expert-dashboard' }">Эксперт</router-link>
        <span aria-hidden="true">/</span>
        <router-link :to="{ name: 'expert-projects' }">Проекты</router-link>
      </nav>
      <div class="expert-project-header__title">{{ project.title }}</div>
      <div class="expert-project-header__meta">{{ project.direction }} · {{ project.workType }}</div>
    </div>
    <div class="expert-project-header__actions">
      <v-chip v-if="projectMode === 'demo'" size="small" variant="tonal" prepend-icon="mdi-auto-fix">Пример</v-chip>
      <v-chip size="small" color="primary" variant="tonal" prepend-icon="mdi-circle-medium">{{ project.status }}</v-chip>
    </div>
  </header>
</template>

<script setup lang="ts">
import type { ExpertProject, ExpertProjectMode } from '../types'

defineProps<{ project: ExpertProject; compact: boolean; projectMode: ExpertProjectMode }>()
defineEmits<{ (event: 'open-navigation'): void }>()
</script>

<style scoped>
.expert-project-header { display: flex; align-items: center; gap: 14px; min-height: 72px; padding: 12px 18px; border-bottom: 1px solid rgba(var(--v-theme-outline-variant), .65); background: rgba(var(--v-theme-surface), .94); backdrop-filter: blur(14px); }
.expert-project-header__identity { min-width: 0; flex: 1; }
.expert-project-header__crumbs { display: flex; align-items: center; gap: 6px; margin-bottom: 2px; color: rgba(var(--v-theme-on-surface), .66); font-size: var(--font-size-caption); }
.expert-project-header__crumbs a { color: inherit; border-radius: 4px; }
.expert-project-header__crumbs a:hover { color: rgb(var(--v-theme-primary)); text-decoration: underline; }
.expert-project-header__crumbs a:focus-visible { outline: 2px solid rgb(var(--v-theme-primary)); outline-offset: 2px; }
.expert-project-header__title { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: var(--font-size-subtitle); font-weight: 700; color: rgb(var(--v-theme-on-surface)); }
.expert-project-header__meta { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; margin-top: 2px; color: rgba(var(--v-theme-on-surface), .66); font-size: var(--font-size-caption); }
.expert-project-header__actions { display: flex; align-items: center; gap: 8px; }
@media (max-width: 700px) { .expert-project-header { min-height: 64px; padding: 8px 10px; } .expert-project-header__meta { display: none; } .expert-project-header__actions .v-chip:first-child { display: none; } }
</style>
