import { ref } from 'vue'
import api from './api'

// Stammdaten der Netzwerkdomäne (Typen, Status, Drift-Klassen), einmal je Sitzung geladen
const meta = ref(null)
let loading = null

export function useNetworkMeta() {
  if (!meta.value && !loading) {
    loading = api
      .get('/api/v1/network/meta')
      .then(({ data }) => (meta.value = data.data))
      .finally(() => (loading = null))
  }
  return meta
}

export const DRIFT_LABELS = {
  'speed-mismatch': 'Geschwindigkeit weicht ab',
  'name-mismatch': 'Name weicht ab',
  'pvid-mismatch': 'Untagged-VLAN weicht ab',
  'tagged-vlan-mismatch': 'Tagged-VLANs weichen ab',
  'ip-missing': 'IP fehlt',
  'ip-mismatch': 'IP weicht ab',
  'hostname-mismatch': 'Hostname weicht ab',
  'dhcp-mismatch': 'DHCP weicht ab',
  'oper-down': 'Port ist down',
  'orphaned-port': 'Aktiv, aber nicht dokumentiert',
  'missing-scan-state': 'Noch nie beobachtet',
  'neighbor-mismatch': 'Falscher Nachbar',
  'unexpected-neighbor': 'Unerwarteter Nachbar',
  'neighbor-missing': 'Nachbar fehlt',
}

export const STATE_LABELS = { complete: 'vollständig', partial: 'Teilkette', unlinked: 'ohne Verbindung' }

export const SOURCE_LABELS = { manual: 'manuell', cli: 'CLI', unifi: 'UniFi', snmp: 'SNMP', import: 'Import', ui: 'Oberfläche', api: 'API', mobile: 'Mobil', system: 'System', lldp: 'LLDP', fdb: 'FDB' }

export function label(dict, key) {
  return (dict && dict[key]) || key || '–'
}

// Zeitzone aus dem Konto; null = Browser
let displayTimeZone
export function setDisplayTimeZone(tz) {
  displayTimeZone = tz || undefined
}

export function formatDate(value, withTime = true) {
  if (!value) return '–'
  const d = new Date(value)
  if (Number.isNaN(d.getTime())) return String(value)
  return withTime
    ? d.toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short', timeZone: displayTimeZone })
    : d.toLocaleDateString('de-DE', { timeZone: displayTimeZone })
}

export function formatSpeed(mbit) {
  if (!mbit) return '–'
  return mbit >= 1000 ? `${mbit / 1000} G` : `${mbit} M`
}

/** [{vlan: 10, tagged: false}, …] → „10u 20t“ */
export function formatVlans(vlans) {
  if (!vlans?.length) return '–'
  return vlans.map((v) => `${v.vlan}${v.tagged ? 't' : 'u'}`).join(' ')
}

/** Laravel-Paginierung → {page, last, total} */
export function pageInfo(body) {
  const m = body.meta || body
  return { page: m.current_page, last: m.last_page, total: m.total }
}

export const SEVERITY = {
  critical: { label: 'Kritisch', class: 'bg-red-600 text-white' },
  high: { label: 'Hoch', class: 'bg-red-900/70 text-red-200' },
  medium: { label: 'Mittel', class: 'bg-amber-900/70 text-amber-200' },
  low: { label: 'Niedrig', class: 'bg-sky-900/60 text-sky-200' },
  info: { label: 'Info', class: 'bg-gray-800 text-gray-300' },
}

export const FINDING_STATUS = { open: 'Offen', accepted: 'Akzeptiert', fixed: 'Behoben' }

// VLAN-Farben: eigene Farbe aus „Netze“, sonst fest aus der VLAN-ID abgeleitet (gleiches VLAN = gleiche Farbe)
const VLAN_PALETTE = ['#3b82f6', '#22c55e', '#f59e0b', '#a855f7', '#ec4899', '#14b8a6', '#ef4444', '#84cc16', '#f97316', '#06b6d4', '#6366f1', '#eab308']
export function vlanColor(vid, directory = {}) {
  return directory[vid]?.color || VLAN_PALETTE[(Number(vid) * 7) % VLAN_PALETTE.length]
}

// VLAN-Verzeichnis je Kunde (vid → {name, color}); bei jedem Aufruf neu geladen, bis dahin der letzte Stand
const vlanDirectories = {}
export function useVlanDirectory(customerId) {
  const dir = (vlanDirectories[customerId] ??= ref({}))
  api
    .get(`/api/v1/customers/${customerId}/vlans`)
    .then(({ data }) => {
      const map = {}
      for (const v of data.data) map[v.vid] ??= { name: v.name, color: v.color }
      dir.value = map
    })
    .catch(() => {})
  return dir
}

/** Untagged-VLAN eines Ports: Ist, falls beobachtet, sonst Soll */
export function untaggedVlan(port) {
  const pick = (list) => (list || []).find((v) => !v.tagged)?.vlan ?? null
  const observed = port.observed?.vlans || []
  return observed.length ? pick(observed) : pick(port.expected?.vlans)
}
