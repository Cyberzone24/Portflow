<script setup>
import { t } from '../i18n'
// Leistungsmerkmale aus aktiven Cybertools-Verträgen
defineProps({ features: { type: Array, default: () => [] } })

const labels = {
  monitoring: t('Monitoring'),
  network_scan: t('Netzwerk-Scan'),
  vulnerability_scan: t('Schwachstellen-Scan'),
  network_documentation: t('Netzwerkdoku'),
  backup: 'Backup',
  patch_management: t('Patch-Mgmt'),
  remote_support: t('Fernwartung'),
  onsite_support: t('Vor-Ort'),
}
</script>

<template>
  <div class="flex flex-wrap gap-1">
    <span v-for="f in features" :key="f" class="rounded bg-blue-950/60 px-1.5 py-0.5 text-xs text-blue-300">{{ labels[f] || f }}</span>
    <span v-if="!features.length" class="text-gray-600">–</span>
  </div>
</template>
