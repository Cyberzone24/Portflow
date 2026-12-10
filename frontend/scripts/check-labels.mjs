// Prüft, dass jeder Knopf und Link, der nur ein Symbol zeigt, einen Tooltip (title)
// und eine Beschriftung für Screenreader (aria-label) hat. Läuft in der CI: npm run check:labels
import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { parse } from '@vue/compiler-sfc'

const TAGS = new Set(['button', 'a', 'RouterLink'])
const files = []
const collect = (dir) => {
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    const path = join(dir, entry.name)
    if (entry.isDirectory()) collect(path)
    else if (entry.name.endsWith('.vue')) files.push(path)
  }
}
collect('src')

// Sichtbarer Text? Komponenten (Symbole) zählen nicht, RouterLink-Inhalt schon.
const hasText = (n) => {
  if (n.type === 2) return n.content.trim() !== ''
  if (n.type === 5) return true
  if (n.type === 1) return (!/^[A-Z]/.test(n.tag) || n.tag === 'RouterLink') && (n.children || []).some(hasText)
  if (n.type === 9) return n.branches.some((b) => b.children.some(hasText))
  if (n.type === 11) return n.children.some(hasText)
  return false
}
const hasProp = (n, name) =>
  n.props.some((p) => (p.type === 6 && p.name === name) || (p.type === 7 && p.name === 'bind' && p.arg?.content === name))

const missing = []
const walk = (n, file) => {
  if (n.type === 1 && TAGS.has(n.tag) && !hasText(n)) {
    const lacks = ['title', 'aria-label'].filter((a) => !hasProp(n, a))
    if (lacks.length) missing.push(`${file}:${n.loc.start.line} <${n.tag}> ohne ${lacks.join(' und ')}`)
  }
  for (const c of n.children || []) walk(c, file)
  for (const b of n.branches || []) walk(b, file)
}
for (const file of files) {
  const { descriptor } = parse(readFileSync(file, 'utf8'), { filename: file })
  if (descriptor.template) walk(descriptor.template.ast, file)
}

if (missing.length) {
  console.error(`Symbol-Knöpfe ohne Beschriftung:\n${missing.join('\n')}`)
  process.exit(1)
}
console.log(`${files.length} Dateien geprüft, alle Symbol-Knöpfe beschriftet.`)
