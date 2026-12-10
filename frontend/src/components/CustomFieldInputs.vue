<script setup>
// Eingabefelder für eigene Felder; Wurzel sind die einzelnen Zellen, damit sie im Raster des Formulars mitlaufen
defineProps({ fields: { type: Array, required: true }, values: { type: Object, required: true } })
</script>

<template>
  <div v-for="f in fields" :key="f.key" :title="f.description || undefined">
    <label class="label">{{ f.label }}<span v-if="f.required" class="text-red-400"> *</span></label>
    <select v-if="f.type === 'select'" v-model="values[f.key]" class="input" :required="f.required">
      <option value="">–</option>
      <option v-for="o in f.options" :key="o" :value="o">{{ o }}</option>
    </select>
    <label v-else-if="f.type === 'bool'" class="flex h-9 items-center gap-2 text-sm text-gray-300"><input v-model="values[f.key]" type="checkbox" /> {{ $t('ja') }}</label>
    <input v-else v-model="values[f.key]" class="input" :type="{ number: 'text', date: 'date', url: 'url' }[f.type] || 'text'" :inputmode="f.type === 'number' ? 'decimal' : undefined" :required="f.required" :placeholder="f.type === 'url' ? 'https://' : ''" />
  </div>
</template>
