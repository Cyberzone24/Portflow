/**
 * Übersetzungen (#11). Der deutsche Text im Code ist zugleich der Schlüssel (wie gettext):
 *   t('Gerät löschen') bzw. in Vorlagen $t('Gerät löschen')                      → „Delete device“ auf Englisch
 *   t('{n} Ports aktiv', { n: 3 })          → Platzhalter in geschweiften Klammern
 *   tn('{n} Gerät', '{n} Geräte', count)     → Einzahl/Mehrzahl
 * Fehlt eine Übersetzung, erscheint der deutsche Text. Ein Sprachwechsel lädt die Seite neu, damit auch
 * einmalig berechnete Texte (Konstanten in Modulen) stimmen. Prüfung: npm run check:i18n
 */
import en from './en.json'

export const LOCALES = { de: 'Deutsch', en: 'English' }
const catalogs = { en }
const STORAGE_KEY = 'portflow.locale'

export function browserLocale() {
  const langs = typeof navigator !== 'undefined' ? navigator.languages || [navigator.language] : []
  for (const l of langs) {
    const short = String(l || '').slice(0, 2).toLowerCase()
    if (short in LOCALES) return short
  }
  return 'de'
}

function storedChoice() {
  try {
    return localStorage.getItem(STORAGE_KEY)
  } catch {
    return null
  }
}

/** Gewählte Sprache: Konto (zuletzt gemerkt) oder Browser; beim Laden des Moduls festgelegt */
export let locale = resolve(storedChoice())

function resolve(choice) {
  return choice && choice in LOCALES ? choice : browserLocale()
}

/** Intl-Locale für Datum und Zahlen */
export const intlLocale = () => (locale === 'en' ? 'en-GB' : 'de-DE')

/**
 * Sprache aus dem Konto übernehmen (null = Browser). Weicht sie von der aktuellen ab, lädt die Seite neu.
 * @returns {boolean} true, wenn neu geladen wird
 */
export function applyLocale(choice) {
  try {
    if (choice) localStorage.setItem(STORAGE_KEY, choice)
    else localStorage.removeItem(STORAGE_KEY)
  } catch {
    /* privater Modus */
  }
  const next = resolve(choice)
  if (next === locale) return false
  locale = next
  window.location.reload()
  return true
}

function interpolate(text, params) {
  return params ? text.replace(/\{(\w+)\}/g, (m, k) => (k in params ? String(params[k] ?? '') : m)) : text
}

export function t(text, params) {
  const msg = (locale !== 'de' && catalogs[locale]?.[text]) || text
  return interpolate(msg, params)
}

export function tn(one, other, n, params = {}) {
  return t(n === 1 ? one : other, { n, ...params })
}

export default {
  install(app) {
    // In Vorlagen $t/$tn, damit Schleifenvariablen wie „t“ nichts überdecken
    app.config.globalProperties.$t = t
    app.config.globalProperties.$tn = tn
    if (typeof document !== 'undefined') document.documentElement.lang = locale
  },
}
