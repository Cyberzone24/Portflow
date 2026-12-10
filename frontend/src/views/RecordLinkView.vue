<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { Check, TriangleAlert } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { useNetworkMeta } from '../utils/network'
import CustomerTabs from '../components/CustomerTabs.vue'
import ErrorBox from '../components/ErrorBox.vue'
import { t } from '../i18n'

const props = defineProps({ id: { type: String, required: true } })
const meta = useNetworkMeta()

const rooms = ref([])
const switches = ref([])
const switchPorts = ref([])
const error = ref('')
const plan = ref(null) // Vorschau des Servers
const done = ref(null)
const busy = ref(false)

const form = reactive({ room_id: '', outlet: '', recorded_port: '', switch_id: '', switch_port: '', with_device: false, device_name: '', device_type: 'notebook', device_mac: '', force: false })

// Gleiche Regeln wie Server und CLI: „G.16“ → Doppeldose „G.15-16“
function outletPorts(text) {
  const t = String(text || '').replace(/\s+/g, '')
  const range = t.match(/^(.*?)(\d+)-(\d+)$/)
  const pad = (prefix, n, width) => `${prefix}${String(n).padStart(width, '0')}`
  if (range) {
    const [, prefix, a, b] = range
    const width = Math.max(a.length, b.length)
    const out = []
    for (let n = +a; +a <= +b ? n <= +b : n >= +b; n += +a <= +b ? 1 : -1) out.push(pad(prefix, n, width))
    return out.length <= 48 ? { caption: t, ports: out } : { caption: t, ports: [t] }
  }
  const single = t.match(/^(.*?)(\d+)$/)
  if (!single) return { caption: t, ports: t ? [t] : [] }
  const [, prefix, num] = single
  const first = +num % 2 === 1 ? +num : +num - 1
  if (first <= 0) return { caption: t, ports: [t] }
  return { caption: `${pad(prefix, first, num.length)}-${pad(prefix, first + 1, num.length)}`, ports: [pad(prefix, first, num.length), pad(prefix, first + 1, num.length)] }
}
const outlet = computed(() => outletPorts(form.outlet))
watch(() => form.outlet, () => {
  const t = form.outlet.replace(/\s+/g, '')
  form.recorded_port = outlet.value.ports.includes(t) ? t : outlet.value.ports[0] || ''
})

watch(() => form.switch_id, async (id) => {
  form.switch_port = ''
  switchPorts.value = id ? (await api.get(`/api/v1/devices/${id}`)).data.data.ports : []
})

const DEVICE_TYPES = computed(() => Object.entries(meta.value?.device_types || {}).filter(([k]) => !['patchpanel', 'net_outlet', 'coupler'].includes(k)))

function body(dryRun) {
  const sw = switches.value.find((s) => s.id === form.switch_id)
  return {
    source: 'ui',
    dry_run: dryRun,
    force: form.force,
    room_id: form.room_id,
    outlet_caption: outlet.value.caption,
    recorded_port: form.recorded_port,
    outlet_ports: outlet.value.ports,
    lldp: sw && form.switch_port ? { sys_name: sw.name, chassis_id: sw.mac_address || undefined, port_id: form.switch_port } : undefined,
    expected_device: form.with_device && form.device_name ? { name: form.device_name, type: form.device_type, mac: form.device_mac || undefined } : undefined,
  }
}

async function preview() {
  error.value = ''
  done.value = null
  busy.value = true
  try {
    plan.value = (await api.post(`/api/v1/customers/${props.id}/links`, body(true))).data.data
    form.force = false
  } catch (e) {
    plan.value = null
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function save() {
  error.value = ''
  busy.value = true
  try {
    done.value = (await api.post(`/api/v1/customers/${props.id}/links`, body(false))).data.data
    plan.value = null
    // Nächste Dose im selben Raum: Raum und Switch bleiben stehen
    Object.assign(form, { outlet: '', recorded_port: '', switch_port: '', with_device: false, device_name: '', device_mac: '', force: false })
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

watch(() => ({ ...form, force: undefined }), () => (plan.value = null), { deep: true })

onMounted(async () => {
  try {
    const [l, d] = await Promise.all([
      api.get(`/api/v1/customers/${props.id}/locations`, { params: { type: 'room' } }),
      api.get(`/api/v1/customers/${props.id}/devices`, { params: { type: 'switch,router,firewall,gateway', per_page: 500 } }),
    ])
    rooms.value = l.data.data
    switches.value = d.data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
})
</script>

<template>
  <div>
    <CustomerTabs :customer-id="id" />
    <div class="mx-auto max-w-xl space-y-4">
      <ErrorBox :message="error" />
      <p v-if="done" class="flex items-start gap-2 rounded-lg border border-green-900 bg-green-950/40 px-3 py-2 text-sm text-green-300">
        <Check class="mt-0.5 h-4 w-4 shrink-0" /> {{ $t('Gespeichert: {summary}', { summary: done.summary }) }}
      </p>

      <form class="card space-y-4" @submit.prevent="plan ? save() : preview()">
        <div>
          <label class="label">{{ $t('Raum') }}</label>
          <select v-model="form.room_id" class="input text-base" required>
            <option value="" disabled>{{ $t('Raum wählen') }}</option>
            <option v-for="r in rooms" :key="r.id" :value="r.id">{{ r.path }}</option>
          </select>
        </div>
        <div>
          <label class="label">{{ $t('Dose / Port') }}</label>
          <input v-model="form.outlet" class="input text-base" placeholder="z. B. 1.4/G.15" autocapitalize="off" autocomplete="off" required />
          <div v-if="outlet.ports.length > 1" class="mt-2 flex flex-wrap items-center gap-3 text-sm text-gray-400">
            <span>{{ $t('Dose {caption}, aufgenommen:', { caption: outlet.caption }) }}</span>
            <label v-for="p in outlet.ports" :key="p" class="flex items-center gap-1"><input v-model="form.recorded_port" type="radio" :value="p" /> {{ p }}</label>
          </div>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="label">{{ $t('Switch (optional)') }}</label>
            <select v-model="form.switch_id" class="input text-base">
              <option value="">{{ $t('– ohne –') }}</option>
              <option v-for="s in switches" :key="s.id" :value="s.id">{{ s.name }}</option>
            </select>
          </div>
          <div>
            <label class="label">{{ $t('Switch-Port') }}</label>
            <select v-model="form.switch_port" class="input text-base" :disabled="!form.switch_id">
              <option value="">–</option>
              <option v-for="p in switchPorts" :key="p.id" :value="p.name">{{ p.name }}</option>
            </select>
          </div>
        </div>
        <label class="flex items-center gap-2 text-sm text-gray-300"><input v-model="form.with_device" type="checkbox" /> {{ $t('Endgerät an dieser Dose') }}</label>
        <div v-if="form.with_device" class="grid grid-cols-2 gap-3">
          <select v-model="form.device_type" class="input text-base"><option v-for="[k, t] in DEVICE_TYPES" :key="k" :value="k">{{ t }}</option></select>
          <input v-model="form.device_name" class="input text-base" :placeholder="$t('Name')" required />
          <input v-model="form.device_mac" class="input col-span-2 text-base" :placeholder="$t('MAC (optional)')" autocapitalize="off" />
        </div>

        <div v-if="plan" class="space-y-2 rounded-lg border border-gray-800 bg-gray-900 p-3 text-sm">
          <div class="text-gray-300">{{ $t('Vorschau: {summary}', { summary: plan.summary }) }}</div>
          <template v-if="plan.conflicts?.length">
            <div v-for="c in plan.conflicts" :key="c.connection_id" class="flex items-start gap-2 text-amber-400">
              <TriangleAlert class="mt-0.5 h-4 w-4 shrink-0" /> {{ $t('ersetzt: {p0}', { p0: c.between.join(' ↔ ') }) }}
            </div>
            <label class="flex items-center gap-2 text-gray-300"><input v-model="form.force" type="checkbox" /> {{ $t('Bestehende Verbindungen ersetzen') }}</label>
          </template>
        </div>

        <div class="flex gap-2">
          <button v-if="plan" type="button" class="btn-secondary flex-1 justify-center py-3" @click="plan = null">{{ $t('Ändern') }}</button>
          <button class="btn-primary flex-1 justify-center py-3 text-base" :disabled="busy || (plan?.conflicts?.length && !form.force)">
            {{ plan ? $t('Speichern') : $t('Prüfen') }}
          </button>
        </div>
      </form>
      <p class="text-xs text-gray-500">{{ $t('Vor Ort mit LLDP geht es schneller mit dem CLI (') }}<code>pfcli record</code>{{ $t('), das Switch und Port selbst erkennt.') }}</p>
    </div>
  </div>
</template>
