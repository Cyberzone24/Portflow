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
