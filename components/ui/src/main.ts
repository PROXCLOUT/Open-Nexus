import { createApp, watch } from 'vue'
import App from './App.vue'
import { router } from './router'
import { i18n, initI18n } from './i18n'
import { useAuth } from './composables/useAuth'
import './composables/usePrefs'
import './styles/tokens.css'
import './styles/base.css'

// Session ended (logout or expired token): back to login.
watch(useAuth().token, (token) => { if (!token) void router.push('/login') })

void initI18n().then(() => createApp(App).use(router).use(i18n).mount('#app'))
