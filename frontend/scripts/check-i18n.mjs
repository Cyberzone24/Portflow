// Prüft die Übersetzungen (#11): kein fester Text in Vorlagen, jeder Schlüssel hat eine englische Fassung,
// keine verwaisten Einträge. Läuft in der CI: npm run check:i18n  (--missing gibt fehlende Schlüssel als JSON aus)
import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { parse } from '@vue/compiler-sfc'

const en = JSON.parse(readFileSync('src/i18n/en.json', 'utf8'))
const files = []
const collect = (dir) => {
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    const path = join(dir, entry.name)
    if (entry.isDirectory()) collect(path)
    else if (/\.(vue|js)$/.test(entry.name) && !path.includes('i18n')) files.push(path)
  }
}
collect('src')

const LETTERS = /[A-Za-zÄÖÜäöüß]{2,}/
const ATTRS = new Set(['title', 'placeholder', 'aria-label', 'alt', 'label'])
const SKIP = new Set(['pre', 'code', 'kbd', 'textarea', 'svg'])
// Deutsche Wörter in Zeichenketten der Skripte, die nicht übersetzt sind
const GERMAN = /\b(und|oder|der|die|das|den|dem|des|eine?n?|nicht|mit|ohne|für|auf|von|vom|zum|zur|ist|sind|wird|kein|keine|neu|alle|nur|noch|jetzt|bei|nach|seit|bis|wartet|läuft|fertig|gespeichert|gelöscht|vorgemerkt|unbekannt|bitte|lokal)\b|[äöüÄÖÜß„“]/i
const CALL = /(?<![\w$.])\$?tn?\(\s*'((?:\\.|[^'\\])*)'(?:\s*,\s*'((?:\\.|[^'\\])*)')?/g
const unescape = (s) => s.replace(/\\'/g, "'").replace(/\\\\/g, '\\')

// Eigennamen und Komponenten, die nicht übersetzt werden
const NAMES = new Set(['RouterLink', 'Cybertools', 'FreeIPA', 'UniFi'])
const problems = []
// Deutsche Zeichenketten in Ausdrücken der Vorlage (z. B. {{ x ? 'Neu' : … }}) ohne $t()
// shown = true: der Ausdruck wird angezeigt ({{ … }}, title, placeholder …), dann zählt jedes Wort außerhalb von Vergleichen.
function scanExpr(expr, where, shown) {
  for (const m of expr.matchAll(/(['`])((?:\\.|(?!\1)[^\\\n])*)\1/g)) {
    const before = expr.slice(0, m.index)
    const after = expr.slice(m.index + m[0].length)
    if (/\$?tn?\(\s*$/.test(before) || /\$?tn\(\s*'(?:\\.|[^'\\])*'\s*,\s*$/.test(before) || NAMES.has(m[2]) || /^(\/|https?:)/.test(m[2])) continue
    // In Vorlagen-Zeichenketten zählt nur der feste Teil; die ${…}-Ausdrücke werden für sich geprüft.
    const text = m[1] === '`' ? m[2].replace(/\$\{([^}]*)\}/g, (_, inner) => (scanExpr(inner, where, shown), ' ')) : m[2]
    const compared = /[=!]==?\s*$/.test(before) || /^\s*[=!]==?/.test(after) || /\b(includes|has|startsWith)\(\s*$/.test(before)
    if (GERMAN.test(text) || /(^|[\s(])[A-ZÄÖÜ][a-zäöüß]{2,}|\([a-zäöüß]{3,}/.test(text) || (shown && !compared && /[a-zäöüß]{3,}/.test(text) && !/^[a-z0-9]+([_.:/-][a-z0-9]+)+$/.test(text)))
      problems.push(`${where} Ausdruck mit festem Text: ${m[0].slice(0, 70)}`)
  }
}
const keys = new Set()
for (const file of files) {
  const src = readFileSync(file, 'utf8')
  for (const m of src.matchAll(CALL)) {
    keys.add(unescape(m[1]))
    if (m[2] !== undefined && /^\$?tn\(/.test(m[0])) keys.add(unescape(m[2]))
  }
  let script = src
  if (file.endsWith('.vue')) {
    const { descriptor } = parse(src, { filename: file })
    script = (descriptor.scriptSetup || descriptor.script)?.content || ''
    const walk = (n) => {
      if (n.type === 2 && LETTERS.test(n.content)) problems.push(`${file}:${n.loc.start.line} Text ohne $t(): „${n.content.trim().slice(0, 60)}“`)
      if (n.type === 5) scanExpr(n.content.loc.source, `${file}:${n.loc.start.line}`, true)
      if (n.type === 1) {
        for (const p of n.props) {
          if (p.type === 7 && p.exp) scanExpr(p.exp.loc.source, `${file}:${p.loc.start.line}`, ATTRS.has(p.arg?.content))
          if (p.type === 6 && ATTRS.has(p.name) && p.value && LETTERS.test(p.value.content)) problems.push(`${file}:${p.loc.start.line} ${p.name}="${p.value.content}" ohne $t()`)
        }
        if (SKIP.has(n.tag)) return
      }
      for (const c of n.children || []) walk(c)
      for (const b of n.branches || []) walk(b)
    }
    if (descriptor.template) walk(descriptor.template.ast)
  }
  script.split('\n').forEach((line, i) => {
    if (/^\s*(import|\/\/|\*|\/\*)/.test(line)) return
    for (const m of line.matchAll(/(['"`])((?:\\.|(?!\1)[^\\\n])*)\1/g)) {
      const before = line.slice(0, m.index)
      if (/\$?tn?\(\s*$/.test(before) || /,\s*$/.test(before) && /\$?tn\(\s*'[^']*'\s*,\s*$/.test(before)) continue
      if (/^[a-z0-9_.:/-]*$/.test(m[2]) || /^(\/|https?:)/.test(m[2])) continue
      if (GERMAN.test(m[2])) problems.push(`${file} Skript, Zeile ${i + 1}: ${m[0].slice(0, 70)} ohne t()`)
    }
  })
}

const missing = [...keys].filter((k) => !(k in en)).sort()
const unused = Object.keys(en).filter((k) => !keys.has(k))
if (process.argv.includes('--missing')) {
  console.log(JSON.stringify(missing, null, 1))
  process.exit(0)
}
for (const k of missing) problems.push(`Keine englische Übersetzung: „${k}“`)
for (const k of unused) problems.push(`Nicht mehr verwendet (aus en.json entfernen): „${k}“`)
// Platzhalter müssen in beiden Sprachen gleich sein
for (const [k, v] of Object.entries(en)) {
  const ph = (s) => [...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort().join(',')
  if (ph(k) !== ph(v)) problems.push(`Platzhalter passen nicht: „${k}“ → „${v}“`)
}

if (problems.length) {
  console.error(problems.join('\n'))
  console.error(`\n${problems.length} Problem(e).`)
  process.exit(1)
}
console.log(`${files.length} Dateien, ${keys.size} Texte, alle übersetzt.`)
