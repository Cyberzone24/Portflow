import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'

// Entwicklung: Backend läuft unter http://localhost:8000 (php artisan serve).
// Im Docker-Abbild liegen Frontend und Backend unter derselben Adresse (VITE_API_URL=same-origin).
const backend = process.env.PORTFLOW_BACKEND || 'http://localhost:8000'

export default defineConfig({
  plugins: [vue(), tailwindcss()],
  // Three.js (3D-Ansicht, ~550 kB) wird nur auf dieser Seite nachgeladen
  build: { chunkSizeWarningLimit: 600 },
  server: {
    proxy: Object.fromEntries(
      ['/api', '/sanctum', '/login-spa', '/logout-spa', '/up'].map((p) => [p, { target: backend, changeOrigin: false }]),
    ),
  },
})
