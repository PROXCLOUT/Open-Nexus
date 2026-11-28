<script setup lang="ts">
import { ref, useId } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Monitor, Sun, Moon, BellRing, LogOut, UserRound, Languages, Palette, Layers3, KeyRound } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import { usePrefs, type ThemeChoice } from '@/composables/usePrefs'
import { LOCALES } from '@/i18n'
import { useToasts } from '@/composables/useToasts'
import { errorMessage } from '@/composables/useApi'
import type { Locale } from '@/api/types'
import Switch from '@/components/ui/Switch.vue'

const { t } = useI18n()
const router = useRouter()
const { me, isTechnical, logout, changeLocale } = useAuth()
const { theme, simpleMode } = usePrefs()
const { push } = useToasts()
const open = ref(false)
const id = useId()

const themes: { id: ThemeChoice; icon: typeof Sun }[] = [{ id: 'system', icon: Monitor }, { id: 'light', icon: Sun }, { id: 'dark', icon: Moon }]

async function setLocale(l: Locale) {
  try { await changeLocale(l) } catch (e) { push(errorMessage(e), 'danger') }
}
async function out() {
  open.value = false
  await logout()
  await router.push('/login')
}
// own sign-in security (MFA, passkeys, sessions) for everybody – operators see the security centre under "Sicherheit"
function account() {
  open.value = false
  void router.push('/account/security')
}
function settings() {
  open.value = false
  void router.push('/settings/notifications')
}
</script>

<template>
  <div class="um" @keydown.esc="open = false">
    <button type="button" class="trigger" :aria-expanded="open" :aria-controls="id" @click="open = !open">
      <span class="avatar" aria-hidden="true"><UserRound :size="18" /></span>
      <span class="who"><strong class="truncate">{{ me?.name }}</strong><span class="sr-only"> {{ t('user.menu') }}</span></span>
    </button>
    <div v-if="open" :id="id" class="menu" role="region" :aria-label="t('user.menu')">
      <div class="id"><strong>{{ me?.name }}</strong><span class="muted small truncate">{{ me?.email }}</span></div>

      <div class="group">
        <span class="g-title"><Languages :size="14" aria-hidden="true" /> {{ t('common.language') }}</span>
        <div class="seg" role="group" :aria-label="t('common.language')">
          <button v-for="l in LOCALES" :key="l" type="button" :aria-pressed="me?.locale === l" @click="setLocale(l)">{{ l.toUpperCase() }}</button>
        </div>
      </div>

      <div class="group">
        <span class="g-title"><Palette :size="14" aria-hidden="true" /> {{ t('user.theme') }}</span>
        <div class="seg" role="group" :aria-label="t('user.theme')">
          <button v-for="o in themes" :key="o.id" type="button" :aria-pressed="theme === o.id" @click="theme = o.id">
            <component :is="o.icon" :size="14" aria-hidden="true" /> {{ t(`user.theme_${o.id}`) }}
          </button>
        </div>
      </div>

      <div v-if="isTechnical" class="group">
        <Switch v-model="simpleMode" :label="t('user.simple_view')" :hint="t('user.simple_view_hint')" />
      </div>

      <button type="button" class="item" data-test="usermenu-account-security" @click="account"><KeyRound :size="16" aria-hidden="true" /> {{ t('user.account_security') }}</button>
      <button type="button" class="item" @click="settings"><BellRing :size="16" aria-hidden="true" /> {{ t('settings.notifications.menu') }}</button>
      <button type="button" class="item" @click="out"><LogOut :size="16" aria-hidden="true" /> {{ t('auth.logout') }}</button>
      <p class="ver faint small"><Layers3 :size="12" aria-hidden="true" /> {{ t('app.name') }}</p>
    </div>
  </div>
</template>

<style scoped>
.um { position: relative; }
.trigger { display: inline-flex; align-items: center; gap: var(--sp-2); min-height: var(--touch); padding: 0 var(--sp-2); border: 1px solid transparent; border-radius: var(--radius); background: transparent; cursor: pointer; max-width: 12rem; }
.trigger:hover { background: var(--surface-2); }
.avatar { display: grid; place-items: center; width: 2rem; height: 2rem; border-radius: 50%; background: var(--accent-soft); color: var(--accent); flex: none; }
.who { min-width: 0; display: none; }
@media (min-width: 720px) { .who { display: block; } }
.menu { position: absolute; right: 0; top: calc(100% + 0.4rem); z-index: 60; width: min(20rem, calc(100vw - 1rem)); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-l); box-shadow: var(--shadow-2); padding: var(--sp-2); display: grid; gap: var(--sp-1); }
.id { display: grid; padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); margin-bottom: var(--sp-1); min-width: 0; }
.group { display: grid; gap: var(--sp-1); padding: var(--sp-2) var(--sp-3); }
.g-title { display: flex; align-items: center; gap: 0.35rem; font-size: var(--fs-s); color: var(--text-2); font-weight: 600; }
.seg { display: flex; border: 1px solid var(--border-strong); border-radius: var(--radius); overflow: hidden; }
.seg button { flex: 1; display: inline-flex; gap: 0.3rem; align-items: center; justify-content: center; min-height: 2.25rem; border: 0; border-right: 1px solid var(--border); background: transparent; cursor: pointer; font-size: var(--fs-s); font-weight: 600; }
.seg button:last-child { border-right: 0; }
.seg button[aria-pressed="true"] { background: var(--accent-soft); color: var(--accent); }
.item { display: flex; align-items: center; gap: var(--sp-2); min-height: var(--touch); padding: 0 var(--sp-3); border: 0; background: transparent; border-radius: var(--radius); cursor: pointer; text-align: left; width: 100%; }
.item:hover { background: var(--surface-2); }
.ver { display: flex; align-items: center; gap: 0.3rem; margin: 0; padding: var(--sp-1) var(--sp-3); }
</style>
