<template>
  <v-main class="not-found">
    <div class="not-found__inner">
      <div class="not-found__brand">
        <img :src="brandLogo" alt="" width="32" height="32" />
        <span>ПРИЗМА</span>
      </div>

      <v-card tag="section" flat border class="not-found__card" aria-labelledby="not-found-title">
        <div>
          <h1 id="not-found-title" class="not-found__title">Страница не найдена</h1>
          <p class="not-found__description">
            Проверьте адрес или перейдите к списку проектов.
          </p>
          <v-btn
            :to="{ name: 'projects' }"
            color="primary"
            variant="flat"
            prepend-icon="mdi-folder-outline"
            class="not-found__action text-none"
          >
            К проектам
          </v-btn>
        </div>
        <div class="not-found__code">404</div>
      </v-card>
    </div>
  </v-main>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useTheme } from 'vuetify'
import logoLight from '@/assets/logo.svg'
import logoDark from '@/assets/logo_wh.svg'

const theme = useTheme()
const brandLogo = computed(() => (theme.global.current.value.dark ? logoDark : logoLight))
</script>

<style scoped>
.not-found {
  display: grid;
  place-items: center;
  padding: clamp(var(--ds-space-16), 5vw, var(--ds-space-48));
  background: var(--ds-surface-page-muted);
}

.not-found__inner {
  width: min(100%, 860px);
}

.not-found__brand {
  display: flex;
  align-items: center;
  gap: var(--ds-space-12);
  margin-bottom: var(--ds-space-24);
  color: var(--ds-text-primary);
  font-weight: 750;
  letter-spacing: 0.06em;
}

.not-found__card {
  display: grid;
  grid-template-columns: minmax(0, 3fr) minmax(0, 2fr);
  align-items: center;
  gap: var(--ds-space-32);
  padding: clamp(var(--ds-space-20), 5vw, var(--ds-space-48));
  background: var(--ds-surface-card);
}

.not-found__title {
  margin: 0;
  color: var(--ds-text-primary);
  font-size: clamp(1.75rem, 4vw, 2.5rem);
  line-height: 1.15;
  letter-spacing: -0.035em;
}

.not-found__description {
  margin-top: var(--ds-space-12);
  color: var(--ds-text-secondary);
}

.not-found__action {
  min-height: 44px;
  margin-top: var(--ds-space-24);
}

.not-found__code {
  display: grid;
  place-items: center;
  min-height: 176px;
  border-radius: var(--ds-radius-16);
  background: rgb(var(--v-theme-primary-container));
  color: rgb(var(--v-theme-on-primary-container));
  font-size: clamp(4.5rem, 11vw, 8rem);
  font-weight: 800;
  letter-spacing: -0.07em;
  line-height: 1;
  font-variant-numeric: tabular-nums;
}

@media (max-width: 640px) {
  .not-found__card {
    grid-template-columns: 1fr;
    gap: var(--ds-space-24);
  }

  .not-found__code {
    grid-row: 1;
    min-height: 120px;
  }
}
</style>
