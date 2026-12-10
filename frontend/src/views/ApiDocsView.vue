<script setup>
import { computed, onMounted, ref } from 'vue'
import { BookOpen, ChevronDown, ChevronRight, Download, Search } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { t } from '../i18n'

const spec = ref(null)
const error = ref('')
const query = ref('')
const open = ref(new Set())

const METHOD_COLORS = {
  get: 'bg-blue-900/60 text-blue-300',
  post: 'bg-green-900/60 text-green-300',
  put: 'bg-amber-900/60 text-amber-300',
  patch: 'bg-amber-900/60 text-amber-300',
  delete: 'bg-red-900/60 text-red-300',
}

async function load() {
  try {
    const { data } = await api.get('/api/openapi.json')
    spec.value = data
  } catch (e) {
    error.value = errorMessage(e)
  }
}

// /v1/... → vollständiger Pfad, wie er aufgerufen wird
const basePath = computed(() => {
  try {
    return new URL(spec.value?.servers?.[0]?.url ?? '/api', location.origin).pathname.replace(/\/$/, '')
  } catch {
    return '/api'
  }
})

const operations = computed(() => {
  if (!spec.value) return []
  const rows = []
  for (const [path, ops] of Object.entries(spec.value.paths)) {
    for (const [method, op] of Object.entries(ops)) {
      if (!METHOD_COLORS[method]) continue
      rows.push({ key: `${method} ${path}`, method, path: basePath.value + path, tag: op.tags?.[0] ?? t('Sonstiges'), op })
    }
  }
  return rows
})

const groups = computed(() => {
  const q = query.value.trim().toLowerCase()
  const map = new Map()
  for (const row of operations.value) {
    const haystack = `${row.method} ${row.path} ${row.tag} ${row.op.summary ?? ''} ${row.op.operationId ?? ''}`.toLowerCase()
    if (q && !q.split(/\s+/).every((w) => haystack.includes(w))) continue
    if (!map.has(row.tag)) map.set(row.tag, [])
    map.get(row.tag).push(row)
  }
  return [...map.entries()].sort(([a], [b]) => a.localeCompare(b))
})

function toggle(key) {
  const next = new Set(open.value)
  next.has(key) ? next.delete(key) : next.add(key)
  open.value = next
}

function resolve(schema) {
  const ref = schema?.$ref
  if (!ref) return schema ?? {}
  return ref.split('/').slice(1).reduce((node, part) => node?.[part], spec.value) ?? {}
}

function typeLabel(schema) {
  const s = resolve(schema)
  if (schema?.$ref) return schema.$ref.split('/').pop()
  let type = Array.isArray(s.type) ? s.type.filter((t) => t !== 'null').join(' | ') : s.type
  if (type === 'array') type = `${typeLabel(s.items) || 'any'}[]`
  if (s.format) type = `${type ?? ''} (${s.format})`
  if (!type && s.anyOf) type = s.anyOf.map(typeLabel).join(' | ')
  return type ?? ''
}

function constraints(schema) {
  const s = resolve(schema)
  const parts = []
  if (Array.isArray(s.type) && s.type.includes('null')) parts.push('nullable')
  if (s.enum) parts.push(s.enum.join(', '))
  if (s.minimum !== undefined) parts.push(`≥ ${s.minimum}`)
  if (s.maximum !== undefined) parts.push(`≤ ${s.maximum}`)
  if (s.minLength !== undefined) parts.push(`min. ${s.minLength} Zeichen`)
  if (s.maxLength !== undefined) parts.push(`max. ${s.maxLength} Zeichen`)
  if (s.maxItems !== undefined) parts.push(t('max. {maxItems} Einträge', { maxItems: s.maxItems }))
  if (s.pattern) parts.push(t('Muster {pattern}', { pattern: s.pattern }))
  return parts.join(' · ')
}

function body(op) {
  const content = op.requestBody?.content
  if (!content) return null
  const [mime, media] = Object.entries(content)[0]
  const schema = resolve(media.schema)
  const required = new Set(schema.required ?? [])
  const fields = Object.entries(schema.properties ?? {}).map(([name, s]) => ({
    name,
    type: typeLabel(s),
    required: required.has(name),
    info: [s.description, constraints(s)].filter(Boolean).join(' · '),
  }))

  return { mime, fields }
}

function download() {
  const blob = new Blob([JSON.stringify(spec.value, null, 2)], { type: 'application/json' })
  const a = document.createElement('a')
  a.href = URL.createObjectURL(blob)
  a.download = 'portflow-openapi.json'
  a.click()
  URL.revokeObjectURL(a.href)
}

onMounted(load)
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h1 class="flex items-center gap-2 text-2xl font-semibold"><BookOpen class="h-6 w-6 text-blue-500" /> {{ $t('API-Dokumentation') }}</h1>
      <button v-if="spec" class="btn-secondary" @click="download"><Download class="h-4 w-4" /> {{ $t('openapi.json') }}</button>
    </div>
    <p class="text-sm text-gray-400">
      {{ $t('OpenAPI {openapi} · Version {version} · {length} Endpunkte. Aufrufe mit', { openapi: spec?.openapi, version: spec?.info?.version, length: operations.length }) }} <code class="text-gray-300">Authorization: Bearer &lt;Token&gt;</code>{{ $t(', Tokens unter') }}
      <RouterLink to="/settings/tokens" class="text-blue-400 hover:underline">{{ $t('API-Tokens') }}</RouterLink>{{ $t('. Die JSON-Datei lässt sich in Postman, Bruno oder Swagger Editor importieren.') }}
    </p>
    <p v-if="error" class="text-sm text-red-400">{{ error }}</p>

    <div class="relative max-w-md">
      <Search class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-gray-500" />
      <input v-model="query" class="input pl-9" :placeholder="$t('Filtern, z. B. „post devices“ oder „scene“')" />
    </div>

    <section v-for="[tag, rows] in groups" :key="tag" class="card p-0">
      <h2 class="border-b border-gray-800 px-4 py-2 text-sm font-semibold text-gray-300">{{ tag }}</h2>
      <div v-for="row in rows" :key="row.key" class="border-b border-gray-900 last:border-0">
        <button class="flex w-full items-center gap-3 px-4 py-2 text-left text-sm hover:bg-gray-900/50" @click="toggle(row.key)">
          <component :is="open.has(row.key) ? ChevronDown : ChevronRight" class="h-4 w-4 shrink-0 text-gray-500" />
          <span class="w-16 shrink-0 rounded px-1.5 py-0.5 text-center font-mono text-xs uppercase" :class="METHOD_COLORS[row.method]">{{ row.method }}</span>
          <code class="shrink-0 text-gray-200">{{ row.path }}</code>
          <span class="truncate text-gray-500">{{ row.op.summary?.split('\n')[0] }}</span>
        </button>
        <div v-if="open.has(row.key)" class="space-y-4 bg-gray-950/40 px-4 py-3 pl-11 text-sm">
          <p v-if="row.op.summary || row.op.description" class="whitespace-pre-line text-gray-400">{{ [row.op.summary, row.op.description].filter(Boolean).join('\n\n') }}</p>

          <div v-if="row.op.parameters?.length">
            <h3 class="mb-1 text-xs font-semibold uppercase text-gray-500">{{ $t('Parameter') }}</h3>
            <table class="w-full text-xs">
              <tbody>
                <tr v-for="p in row.op.parameters" :key="p.in + p.name" class="border-b border-gray-900">
                  <td class="py-1 pr-3 font-mono text-gray-200">{{ p.name }}<span v-if="p.required" class="text-red-400">*</span></td>
                  <td class="py-1 pr-3 text-gray-500">{{ p.in }}</td>
                  <td class="whitespace-nowrap py-1 pr-3 text-gray-400">{{ typeLabel(p.schema) }}</td>
                  <td class="py-1 text-gray-500">{{ [p.description, constraints(p.schema)].filter(Boolean).join(' · ') }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <div v-if="body(row.op)">
            <h3 class="mb-1 text-xs font-semibold uppercase text-gray-500">{{ $t('Body ({p0})', { p0: body(row.op).mime }) }}</h3>
            <table v-if="body(row.op).fields.length" class="w-full text-xs">
              <tbody>
                <tr v-for="f in body(row.op).fields" :key="f.name" class="border-b border-gray-900">
                  <td class="py-1 pr-3 font-mono text-gray-200">{{ f.name }}<span v-if="f.required" class="text-red-400">*</span></td>
                  <td class="whitespace-nowrap py-1 pr-3 text-gray-400">{{ f.type }}</td>
                  <td class="py-1 text-gray-500">{{ f.info }}</td>
                </tr>
              </tbody>
            </table>
            <p v-else class="text-xs text-gray-500">{{ $t('Keine Felder.') }}</p>
          </div>

          <div>
            <h3 class="mb-1 text-xs font-semibold uppercase text-gray-500">{{ $t('Antworten') }}</h3>
            <div class="flex flex-wrap gap-2">
              <span v-for="(r, code) in row.op.responses" :key="code" class="rounded bg-gray-900 px-2 py-0.5 text-xs text-gray-400" :title="resolve(r).description">
                <span :class="String(code).startsWith('2') ? 'text-green-400' : 'text-amber-400'">{{ code }}</span>
                {{ resolve(r).description }}
              </span>
            </div>
          </div>
        </div>
      </div>
    </section>
    <p v-if="spec && !groups.length" class="text-sm text-gray-500">{{ $t('Kein Endpunkt passt zum Filter.') }}</p>
  </div>
</template>
