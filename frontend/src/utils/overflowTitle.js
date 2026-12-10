// Zeigt den vollen Text als Tooltip, wenn er per CSS abgeschnitten ist (truncate).
// Ein Listener für die ganze Oberfläche, damit nicht jede Stelle ein :title braucht.
export function installOverflowTitles(root = document) {
  root.addEventListener(
    'mouseover',
    (event) => {
      const el = event.target instanceof Element ? event.target.closest('.truncate') : null
      if (!el || el.hasAttribute('title')) return
      if (el.scrollWidth > el.clientWidth) {
        el.setAttribute('title', el.textContent.trim())
        // Bei Neuberechnung (anderer Inhalt) wieder entfernen
        el.addEventListener('mouseleave', () => el.removeAttribute('title'), { once: true })
      }
    },
    { passive: true },
  )
}
