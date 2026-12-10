import { intlLocale } from '../i18n'
// Hilfen für das Statistik-Dashboard (#20)
const SHORT = new Intl.DateTimeFormat(intlLocale(), { day: '2-digit', month: '2-digit' })
const LONG = new Intl.DateTimeFormat(intlLocale(), { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' })

/** 'YYYY-MM-DD' als Kalendertag anzeigen (ohne Zeitzonen-Verschiebung) */
export function formatDay(day, long = false) {
  const [y, m, d] = day.split('-').map(Number)
  return (long ? LONG : SHORT).format(new Date(y, m - 1, d))
}

export const formatNumber = (n) => (n === null || n === undefined ? '–' : new Intl.NumberFormat(intlLocale()).format(n))
export const percent = (n) => (n === null || n === undefined ? '–' : `${new Intl.NumberFormat(intlLocale(), { maximumFractionDigits: 1 }).format(n)} %`)
