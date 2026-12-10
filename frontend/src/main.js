import { createApp } from 'vue'
import { createPinia } from 'pinia'
import './input.css'
import App from './App.vue'
import router from './router'
import { applyStoredTheme } from './utils/preferences'
import { installOverflowTitles } from './utils/overflowTitle'
import i18n from './i18n'

applyStoredTheme()
installOverflowTitles()

// Pinia vor dem Router, weil der Router-Schutz den Auth-Store nutzt
createApp(App).use(i18n).use(createPinia()).use(router).mount('#app')
