<script setup>
// Leistungsmerkmale aus aktiven Cybertools-Verträgen
defineProps({ features: { type: Array, default: () => [] } })

const labels = {
  monitoring: 'Monitoring',
  network_scan: 'Netzwerk-Scan',
  vulnerability_scan: 'Schwachstellen-Scan',
  network_documentation: 'Netzwerkdoku',
  backup: 'Backup',
  patch_management: 'Patch-Mgmt',
  remote_support: 'Fernwartung',
  onsite_support: 'Vor-Ort',
}
</script>

<template>
  <div class="flex flex-wrap gap-1">
    <span v-for="f in features" :key="f" class="rounded bg-blue-950/60 px-1.5 py-0.5 text-xs text-blue-300">{{ labels[f] || f }}</span>
    <span v-if="!features.length" class="text-gray-600">–</span>
  </div>
</template>
