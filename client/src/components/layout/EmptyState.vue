<template>
  <!-- Тонкая обёртка: единый вид состояний задаёт AppStateBlock (дорожная карта, блок 2.4) -->
  <AppStateBlock :icon="icon" :title="title" :description="description">
    <template v-if="$slots.actions" #actions>
      <slot name="actions" />
    </template>
  </AppStateBlock>
</template>

<script setup lang="ts">
import AppStateBlock from './AppStateBlock.vue'

withDefaults(
  defineProps<{
    icon?: string
    title: string
    description?: string
  }>(),
  {
    icon: 'mdi-inbox-outline',
    description: undefined,
  }
)
</script>
