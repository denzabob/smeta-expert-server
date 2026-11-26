<template>
  <header class="saas-page-header">
    <div class="saas-page-header__main">
      <nav v-if="breadcrumbs?.length" class="saas-page-header__breadcrumbs" aria-label="Навигационная цепочка">
        <ol>
          <li v-for="(crumb, index) in breadcrumbs" :key="index">
            <router-link v-if="crumb.to" :to="crumb.to">{{ crumb.title }}</router-link>
            <span v-else>{{ crumb.title }}</span>
          </li>
        </ol>
      </nav>
      <div class="saas-page-header__title-row">
        <slot name="prefix" />
        <h1 class="saas-page-header__title">{{ title }}</h1>
        <slot name="title-extra" />
      </div>
      <p v-if="subtitle" class="saas-page-header__subtitle">{{ subtitle }}</p>
    </div>

    <div v-if="$slots.actions" class="saas-page-header__actions">
      <slot name="actions" />
    </div>
  </header>
</template>

<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router'

export interface PageBreadcrumb {
  title: string
  to?: RouteLocationRaw
}

defineProps<{
  title: string
  subtitle?: string
  /** Родительские разделы; текущая страница — это заголовок, в цепочку её не добавляют. */
  breadcrumbs?: PageBreadcrumb[]
}>()
</script>
