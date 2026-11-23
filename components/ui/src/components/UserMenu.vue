<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { useAuth } from '@/composables/useAuth'
import LocaleSelect from './LocaleSelect.vue'
import Button from './Button.vue'

const { t } = useI18n()
const { me, logout } = useAuth()
</script>

<template>
  <details class="menu">
    <summary class="btn ghost">{{ me?.name || me?.email }}</summary>
    <div class="panel card stack">
      <p class="muted">{{ me?.email }}</p>
      <label>
        <span class="muted">{{ t('common.language') }}</span>
        <LocaleSelect />
      </label>
      <RouterLink to="/settings/notifications">{{ t('settings.notifications.menu') }}</RouterLink>
      <Button @click="logout">{{ t('auth.logout') }}</Button>
    </div>
  </details>
</template>

<style scoped>
.menu { position: relative; }
.menu summary { list-style: none; }
.menu summary::-webkit-details-marker { display: none; }
.panel { position: absolute; right: 0; top: calc(100% + .25rem); min-width: 16rem; z-index: 20; box-shadow: 0 8px 24px rgb(0 0 0 / .2); }
</style>
