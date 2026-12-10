<script setup>
defineProps({ message: { type: String, default: '' } })
</script>

<template>
  <p v-if="message" class="appear rounded-lg border border-red-900 bg-red-950/50 px-3 py-2 text-sm text-red-300">{{ message }}</p>
</template>
