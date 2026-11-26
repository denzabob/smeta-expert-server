<template>
  <v-app>
    <router-view />
    <AppToaster />
    <AppConfirmDialog />
  </v-app>
</template>

<script setup lang="ts">
import AppToaster from '@/components/layout/AppToaster.vue'
import AppConfirmDialog from '@/components/layout/AppConfirmDialog.vue'
</script>
