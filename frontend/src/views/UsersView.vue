<script setup>
import { computed, onMounted, ref } from 'vue'
import { Plus, Save, ShieldCheck, Trash2, Users } from '@lucide/vue'
import api, { errorMessage } from '../utils/api'
import { useAuthStore } from '../stores/auth'
import { formatDate } from '../utils/network'
import ErrorBox from '../components/ErrorBox.vue'

const auth = useAuthStore()
const tab = ref('users')
const users = ref([])
const customers = ref([])
const roles = ref([])
const catalog = ref({})
const error = ref('')
const notice = ref('')
const search = ref('')
const edit = ref(null)
const create = ref(null)
const customerFilter = ref('')
const newRole = ref(null)
const loaded = ref(false)

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  return q ? users.value.filter((u) => [u.name, u.username, u.email, ...u.roles].some((v) => v?.toLowerCase().includes(q))) : users.value
})
const roleGrants = (names, permission) => roles.value.some((r) => names.includes(r.name) && r.permissions.includes(permission))
const visibleCustomers = computed(() => {
  const q = customerFilter.value.trim().toLowerCase()
  return q ? customers.value.filter((c) => `${c.customer_number || ''} ${c.name}`.toLowerCase().includes(q)) : customers.value
})

async function load() {
  error.value = ''
  try {
    const [u, r] = await Promise.all([api.get('/api/v1/users'), api.get('/api/v1/roles')])
    users.value = u.data.data
    customers.value = u.data.meta.customers
    roles.value = r.data.data.map((role) => ({ ...role, draft: [...role.permissions], draftName: role.name }))
    catalog.value = r.data.meta.permissions
    loaded.value = true
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function reset() {
  error.value = ''
  notice.value = ''
}
function open(u) {
  reset()
  create.value = null
  customerFilter.value = ''
  edit.value = {
    user: u, name: u.name, email: u.email || '', password: '', roles: [...u.roles], customer_ids: (u.customers || []).map((c) => c.id),
    is_active: u.is_active, is_local_login_allowed: u.is_local_login_allowed,
  }
}
async function saveUser() {
  reset()
  const f = edit.value
  const payload = { roles: f.roles, customer_ids: f.customer_ids, is_active: f.is_active }
  if (f.user.is_ldap) payload.is_local_login_allowed = f.is_local_login_allowed
  else Object.assign(payload, { name: f.name, email: f.email || null })
  if (f.password) payload.password = f.password
  try {
    const { data } = await api.patch(`/api/v1/users/${f.user.id}`, payload)
    users.value = users.value.map((u) => (u.id === data.data.id ? data.data : u))
    edit.value = null
    notice.value = `${data.data.name} gespeichert.`
  } catch (e) {
    error.value = errorMessage(e)
  }
}
function startCreate() {
  reset()
  edit.value = null
  customerFilter.value = ''
  create.value = { username: '', name: '', email: '', password: '', roles: ['Leser'], customer_ids: [] }
}
async function saveCreate() {
  reset()
  const f = create.value
  try {
    const { data } = await api.post('/api/v1/users', { ...f, email: f.email || null })
    users.value = [...users.value, data.data].sort((a, b) => a.name.localeCompare(b.name))
    create.value = null
    notice.value = `Lokales Konto ${data.data.username} angelegt.`
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function saveRole(role) {
  reset()
  try {
    const { data } = await api.put(`/api/v1/roles/${encodeURIComponent(role.name)}`, { name: role.draftName, permissions: role.draft })
    await load()
    notice.value = `Rolle ${data.data.name} gespeichert.`
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function deleteRole(role) {
  reset()
  if (!confirm(`Rolle „${role.name}“ löschen?`)) return
  try {
    await api.delete(`/api/v1/roles/${encodeURIComponent(role.name)}`)
    await load()
    notice.value = `Rolle ${role.name} gelöscht.`
  } catch (e) {
    error.value = errorMessage(e)
  }
}
async function saveNewRole() {
  reset()
  try {
    await api.post('/api/v1/roles', newRole.value)
    newRole.value = null
    await load()
    notice.value = 'Rolle angelegt.'
  } catch (e) {
    error.value = errorMessage(e)
  }
}
const dirty = (role) => role.draftName !== role.name || [...role.draft].sort().join() !== [...role.permissions].sort().join()

onMounted(load)
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h1 class="flex items-center gap-2 text-2xl font-semibold"><Users class="h-6 w-6 text-blue-500" /> Benutzer und Rollen</h1>
      <div class="flex gap-1 rounded-lg border border-gray-800 p-1 text-sm">
        <button v-for="[k, l] in [['users', 'Benutzer'], ['roles', 'Rollen']]" :key="k" class="rounded-md px-3 py-1" :class="tab === k ? 'bg-gray-800 text-white' : 'text-gray-400 hover:text-white'" @click="tab = k">{{ l }}</button>
      </div>
    </div>
    <ErrorBox :message="error" />
    <p v-if="notice" class="text-sm text-green-400">{{ notice }}</p>

    <template v-if="tab === 'users'">
      <div class="flex flex-wrap items-center gap-2">
        <input v-model="search" class="input min-w-48 flex-1" placeholder="Name, Benutzername, Mail, Rolle" />
        <button class="btn-secondary" @click="startCreate"><Plus class="h-4 w-4" /> Lokales Konto</button>
      </div>
      <p class="text-xs text-gray-500">Mitarbeiter melden sich mit ihrem FreeIPA-Konto an und erscheinen hier nach der ersten Anmeldung oder dem Verzeichnisabgleich. Name, Mail und Passwort pflegt FreeIPA, ebenso die Zwei-Faktor-Anmeldung (OTP). Lokale Konten haben keinen zweiten Faktor und sind für den Notfall oder Installationen ohne FreeIPA gedacht.</p>

      <form v-if="create" class="card space-y-3" @submit.prevent="saveCreate">
        <h2 class="font-semibold">Lokales Konto anlegen</h2>
        <div class="grid gap-3 md:grid-cols-4">
          <div><label class="label">Benutzername</label><input v-model="create.username" class="input" required pattern="[A-Za-z0-9._\-]{2,64}" placeholder="z. B. admin-notfall" /></div>
          <div><label class="label">Name</label><input v-model="create.name" class="input" required /></div>
          <div><label class="label">Mail</label><input v-model="create.email" type="email" class="input" placeholder="optional" /></div>
          <div><label class="label">Passwort</label><input v-model="create.password" type="password" autocomplete="new-password" minlength="12" class="input" required placeholder="mind. 12 Zeichen" /></div>
        </div>
        <div>
          <label class="label">Rollen</label>
          <div class="flex flex-wrap gap-4 text-sm text-gray-300">
            <label v-for="r in roles" :key="r.name" class="flex items-center gap-2"><input v-model="create.roles" type="checkbox" :value="r.name" /> {{ r.name }}</label>
          </div>
        </div>
        <div class="flex justify-end gap-2">
          <button type="button" class="btn-secondary" @click="create = null">Abbrechen</button>
          <button class="btn-primary">Anlegen</button>
        </div>
      </form>

      <div class="card overflow-x-auto p-0">
        <table class="w-full text-sm">
          <thead class="table-head">
            <tr><th class="px-4 py-2">Name</th><th class="px-4 py-2">Anmeldung</th><th class="px-4 py-2">Rollen</th><th class="px-4 py-2">Kunden</th><th class="px-4 py-2">Status</th><th class="px-4 py-2">Zuletzt angemeldet</th></tr>
          </thead>
          <tbody class="divide-y divide-gray-800">
            <template v-for="u in filtered" :key="u.id">
              <tr class="cursor-pointer hover:bg-gray-900/50" :class="edit?.user.id === u.id && 'bg-gray-900/50'" @click="edit?.user.id === u.id ? (edit = null) : open(u)">
                <td class="px-4 py-2"><div class="font-medium">{{ u.name }}</div><div class="text-xs text-gray-500">{{ u.username }}<template v-if="u.email"> · {{ u.email }}</template></div></td>
                <td class="px-4 py-2 text-gray-400">{{ u.is_ldap ? 'FreeIPA' : 'lokal' }}<span v-if="u.is_ldap && u.is_local_login_allowed" class="ml-1 rounded bg-amber-900/40 px-1.5 text-xs text-amber-400">Notfall-Login</span></td>
                <td class="px-4 py-2 text-gray-400">{{ u.roles.join(', ') || '–' }}</td>
                <td class="px-4 py-2 text-gray-400">{{ roleGrants(u.roles, 'customers.view-all') ? 'alle' : u.customers?.length || 'keine' }}</td>
                <td class="px-4 py-2"><span :class="u.is_active ? 'text-green-400' : 'text-red-400'">{{ u.is_active ? 'aktiv' : 'gesperrt' }}</span></td>
                <td class="px-4 py-2 text-gray-400">{{ formatDate(u.last_login_at) }}</td>
              </tr>
              <tr v-if="edit?.user.id === u.id">
                <td colspan="6" class="bg-gray-900/30 px-4 py-4">
                  <form class="space-y-4" @submit.prevent="saveUser">
                    <div v-if="!u.is_ldap" class="grid gap-3 md:grid-cols-3">
                      <div><label class="label">Name</label><input v-model="edit.name" class="input" required /></div>
                      <div><label class="label">Mail</label><input v-model="edit.email" type="email" class="input" /></div>
                      <div><label class="label">Neues Passwort</label><input v-model="edit.password" type="password" autocomplete="new-password" minlength="12" class="input" placeholder="leer = unverändert" /></div>
                    </div>
                    <div class="flex flex-wrap gap-6 text-sm text-gray-300">
                      <label class="flex items-center gap-2"><input v-model="edit.is_active" type="checkbox" :disabled="u.id === auth.user.id" /> aktiv</label>
                      <label v-if="u.is_ldap" class="flex items-center gap-2" title="Anmeldung mit lokalem Passwort, wenn FreeIPA nicht erreichbar ist"><input v-model="edit.is_local_login_allowed" type="checkbox" /> Notfall-Login mit lokalem Passwort</label>
                    </div>
                    <div v-if="u.is_ldap && edit.is_local_login_allowed" class="md:w-1/3">
                      <label class="label">Notfall-Passwort</label><input v-model="edit.password" type="password" autocomplete="new-password" minlength="12" class="input" placeholder="leer = unverändert" />
                    </div>
                    <div>
                      <label class="label">Rollen</label>
                      <div class="flex flex-wrap gap-4 text-sm text-gray-300">
                        <label v-for="r in roles" :key="r.name" class="flex items-center gap-2"><input v-model="edit.roles" type="checkbox" :value="r.name" /> {{ r.name }}</label>
                      </div>
                      <p v-if="u.is_ldap" class="mt-1 text-xs text-gray-500">Rollen aus FreeIPA-Gruppen setzt der Verzeichnisabgleich neu.</p>
                    </div>
                    <div>
                      <label class="label">Kunden</label>
                      <p v-if="roleGrants(edit.roles, 'customers.view-all')" class="text-sm text-gray-400">Sieht über die Rolle alle Kunden.</p>
                      <template v-else>
                        <div class="mb-2 flex items-center gap-2">
                          <input v-model="customerFilter" class="input md:w-1/3" placeholder="Kunde suchen" />
                          <span class="text-xs text-gray-500">{{ edit.customer_ids.length }} zugeordnet</span>
                        </div>
                        <div class="grid max-h-56 gap-1 overflow-y-auto text-sm text-gray-300 md:grid-cols-3">
                          <label v-for="c in visibleCustomers" :key="c.id" class="flex items-center gap-2"><input v-model="edit.customer_ids" type="checkbox" :value="c.id" /> <span class="text-gray-500">{{ c.customer_number }}</span> {{ c.name }}</label>
                        </div>
                      </template>
                    </div>
                    <div class="flex justify-end gap-2">
                      <button type="button" class="btn-secondary" @click="edit = null">Abbrechen</button>
                      <button class="btn-primary"><Save class="h-4 w-4" /> Speichern</button>
                    </div>
                  </form>
                </td>
              </tr>
            </template>
            <tr v-if="loaded && !filtered.length"><td colspan="6" class="px-4 py-3 text-gray-500">Keine Benutzer.</td></tr>
          </tbody>
        </table>
      </div>
    </template>

    <template v-else>
      <div class="flex justify-end">
        <button class="btn-secondary" @click="newRole = newRole ? null : { name: '', permissions: [] }"><Plus class="h-4 w-4" /> Rolle</button>
      </div>
      <form v-if="newRole" class="card flex flex-wrap items-end gap-3" @submit.prevent="saveNewRole">
        <div class="flex-1"><label class="label">Name der neuen Rolle</label><input v-model="newRole.name" class="input" required maxlength="40" placeholder="z. B. Auszubildende" /></div>
        <button type="button" class="btn-secondary" @click="newRole = null">Abbrechen</button>
        <button class="btn-primary">Anlegen</button>
      </form>
      <div class="card overflow-x-auto p-0">
        <table class="w-full text-sm">
          <thead class="table-head">
            <tr>
              <th class="px-4 py-2">Recht</th>
              <th v-for="r in roles" :key="r.name" class="px-3 py-2 text-center normal-case">
                <input v-if="!r.is_default" v-model="r.draftName" class="input w-32 text-center text-xs" />
                <span v-else class="inline-flex items-center gap-1"><ShieldCheck class="h-3.5 w-3.5 text-gray-500" />{{ r.name }}</span>
                <div class="mt-1 text-[11px] font-normal text-gray-500">{{ r.users_count }} Benutzer</div>
              </th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-800">
            <tr v-for="(text, perm) in catalog" :key="perm">
              <td class="px-4 py-2"><div class="text-gray-300">{{ text }}</div><div class="font-mono text-xs text-gray-500">{{ perm }}</div></td>
              <td v-for="r in roles" :key="r.name" class="px-3 py-2 text-center">
                <input v-model="r.draft" type="checkbox" :value="perm" :disabled="r.is_default" />
              </td>
            </tr>
            <tr>
              <td class="px-4 py-2 text-xs text-gray-500">Standardrollen sind fest und werden bei Updates neu gesetzt.</td>
              <td v-for="r in roles" :key="r.name" class="px-3 py-2 text-center">
                <div v-if="!r.is_default" class="flex justify-center gap-1">
                  <button class="btn-primary px-2 py-1 text-xs" :disabled="!dirty(r)" title="Speichern" aria-label="Speichern" @click="saveRole(r)"><Save class="h-3.5 w-3.5" /></button>
                  <button class="btn-secondary px-2 py-1 text-xs" :disabled="r.users_count > 0" :title="r.users_count ? 'Noch Benutzern zugeordnet' : 'Löschen'" :aria-label="r.users_count ? 'Noch Benutzern zugeordnet' : 'Löschen'" @click="deleteRole(r)"><Trash2 class="h-3.5 w-3.5" /></button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>
  </div>
</template>
