<script setup>
// Technische Angaben im Expertenmodus (#39): IDs zum Kopieren und die Rohdaten der API als JSON
import { computed, ref } from 'vue'
import { Check, Copy, Wrench } from '@lucide/vue'
import { t } from '../i18n'

const props = defineProps({
  title: { type: String, default: t('Technische Details') },
  ids: { type: Array, default: () => [] }, // [[Bezeichnung, Wert], …]; leere Werte entfallen
  raw: { type: Object, default: null },
  compact: { type: Boolean, default: false },
})

const rows = computed(() => props.ids.filter(([, v]) => v !== null && v !== undefined && v !== ''))
const json = computed(() => (props.raw ? JSON.stringify(props.raw, null, 2) : ''))
const copied = ref(null)

async function copy(key, text) {
  try {
    await navigator.clipboard.writeText(String(text))
    copied.value = key
    setTimeout(() => copied.value === key && (copied.value = null), 1500)
  } catch {
    /* ohne Zwischenablage (http) bleibt der Text markierbar */
  }
}
</script>

<template>
  <div :class="compact ? 'space-y-2 rounded-lg border border-dashed border-gray-800 p-3' : 'card space-y-3 border-dashed'" data-testid="expert-details">
    <div class="flex items-center gap-2 text-xs font-medium uppercase tracking-wide text-gray-500"><Wrench class="h-3.5 w-3.5" /> {{ title }}</div>
    <dl v-if="rows.length" class="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2 lg:grid-cols-3">
      <div v-for="[k, v] in rows" :key="k" class="min-w-0">
        <dt class="text-xs text-gray-500">{{ k }}</dt>
        <dd class="flex items-center gap-1.5">
          <span class="truncate font-mono text-xs text-gray-300 select-all">{{ v }}</span>
          <button type="button" class="shrink-0 text-gray-500 hover:text-white" :title="$t('{name} kopieren', { name: k })" :aria-label="$t('{name} kopieren', { name: k })" @click.stop="copy(k, v)">
            <component :is="copied === k ? Check : Copy" class="h-3.5 w-3.5" />
          </button>
        </dd>
      </div>
    </dl>
    <details v-if="raw" class="text-sm">
      <summary class="cursor-pointer select-none text-gray-400 hover:text-white">{{ $t('Rohdaten (JSON)') }}</summary>
      <div class="relative mt-2">
        <button type="button" class="btn-secondary absolute right-2 top-2 px-2 py-1 text-xs" @click="copy('json', json)">
          <component :is="copied === 'json' ? Check : Copy" class="h-3.5 w-3.5" /> {{ copied === 'json' ? $t('Kopiert') : $t('Kopieren') }}
        </button>
        <pre class="max-h-96 overflow-auto rounded-lg bg-gray-900 p-3 font-mono text-xs leading-relaxed text-gray-300">{{ json }}</pre>
      </div>
    </details>
  </div>
</template>
