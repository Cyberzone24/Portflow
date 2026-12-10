import { ref } from 'vue'
import api from './api'
import { intlLocale, t } from '../i18n'

// Eigene Felder (#59): Definitionen je Kunde (globale + kundeneigene), einmal je Sitzung geladen
const cache = ref({})
const pending = {}

export function loadCustomFields(customerId, force = false) {
  if (!customerId) return Promise.resolve([])
  if (!force && cache.value[customerId]) return Promise.resolve(cache.value[customerId])
  if (!force && pending[customerId]) return pending[customerId]
  pending[customerId] = api
    .get('/api/v1/custom-fields', { params: { customer_id: customerId } })
    .then(({ data }) => (cache.value = { ...cache.value, [customerId]: data.data }) && data.data)
    .catch(() => [])
    .finally(() => delete pending[customerId])
  return pending[customerId]
}

/** Nach Änderungen in den Einstellungen: beim nächsten Zugriff neu laden */
export function forgetCustomFields() {
  cache.value = {}
}

/** Felder einer Objektart für einen Kunden (reaktiv, lädt bei Bedarf) */
export function fieldsFor(customerId, entity) {
  if (customerId && !cache.value[customerId]) loadCustomFields(customerId)
  return (cache.value[customerId] || []).filter((f) => f.entity === entity)
}

/** Formularwerte aus den gespeicherten Werten (Ja/Nein als Checkbox, sonst Text) */
export function customForm(fields, values) {
  return Object.fromEntries(fields.map((f) => [f.key, values?.[f.key] ?? (f.type === 'bool' ? false : '')]))
}

/** Nutzlast: nur definierte Felder, leer → null (entfernt den Wert) */
export function customPayload(fields, form) {
  return Object.fromEntries(fields.map((f) => [f.key, f.type === 'bool' ? (form[f.key] ? true : null) : form[f.key] === '' || form[f.key] === undefined ? null : form[f.key]]))
}

export function formatCustom(field, value) {
  if (value === null || value === undefined || value === '') return null
  if (field.type === 'bool') return value ? t('Ja') : t('Nein')
  if (field.type === 'date') return new Date(`${value}T00:00:00`).toLocaleDateString(intlLocale(), { day: '2-digit', month: '2-digit', year: 'numeric' })
  if (field.type === 'number') return Number(value).toLocaleString(intlLocale())
  return String(value)
}
