<template>
  <v-app>
    <AppRouteProgress />
    <router-view />
    <AppToaster />
    <AppConfirmDialog />
  </v-app>
</template>

<script setup lang="ts">
import AppRouteProgress from '@/components/layout/AppRouteProgress.vue'
import AppToaster from '@/components/layout/AppToaster.vue'
import AppConfirmDialog from '@/components/layout/AppConfirmDialog.vue'
</script>
