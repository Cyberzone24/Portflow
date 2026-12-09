import { createApp } from 'vue'
import { createPinia } from 'pinia'
import './input.css'
import App from './App.vue'
import router from './router'
import { applyStoredTheme } from './utils/preferences'

applyStoredTheme()

// Pinia vor dem Router, weil der Router-Schutz den Auth-Store nutzt
createApp(App).use(createPinia()).use(router).mount('#app')
