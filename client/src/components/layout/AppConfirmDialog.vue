<template>
  <v-dialog
    :model-value="Boolean(request)"
    max-width="480"
    @update:model-value="(open: boolean) => !open && settleConfirm(false)"
  >
    <v-card v-if="request" class="app-confirm" role="alertdialog" :aria-labelledby="titleId" :aria-describedby="request.text ? textId : undefined">
      <v-card-title :id="titleId" class="app-confirm__title">{{ request.title }}</v-card-title>
      <v-card-text v-if="request.text" :id="textId" class="app-confirm__text">{{ request.text }}</v-card-text>
      <v-card-actions class="app-confirm__actions">
        <v-btn variant="text" @click="settleConfirm(false)">{{ request.cancelText }}</v-btn>
        <v-btn
          :color="request.tone === 'danger' ? 'error' : 'primary'"
          variant="flat"
          @click="settleConfirm(true)"
        >
          {{ request.confirmText }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { confirmState, settleConfirm } from '@/composables/useConfirm'

const request = computed(() => confirmState.current)
const titleId = 'app-confirm-title'
const textId = 'app-confirm-text'
</script>

<style scoped>
.app-confirm__title {
  padding: 20px 24px 8px;
  font-size: var(--font-size-title);
  font-weight: 600;
  line-height: 1.4;
  white-space: normal;
}

.app-confirm__text {
  padding: 0 24px 8px;
  color: var(--ds-text-secondary, rgba(var(--v-theme-on-surface), 0.72));
  font-size: var(--font-size-body);
  line-height: 1.5;
  white-space: pre-line;
}

.app-confirm__actions {
  justify-content: flex-end;
  gap: 8px;
  padding: 12px 24px 20px;
}
</style>
