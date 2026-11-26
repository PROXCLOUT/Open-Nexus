<script setup lang="ts">
import { ExternalLink } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { isHttpsUrl, type InputLink } from './storeAdmin'

/** Help links under an input of a Store entry (where to create a token …). Only `https`; opens in a new tab without referrer or opener. */
defineProps<{ links?: InputLink[] | null }>()
const { t } = useI18n()
</script>

<template>
  <ul v-if="links?.length" class="links" :aria-label="t('storeadmin.links.title')">
    <template v-for="l in links" :key="l.url">
      <li v-if="isHttpsUrl(l.url)">
        <a :href="l.url" target="_blank" rel="noopener noreferrer"><ExternalLink :size="14" aria-hidden="true" />{{ l.label }}<span class="sr-only"> {{ t('storeadmin.links.new_tab') }}</span></a>
      </li>
    </template>
  </ul>
</template>

<style scoped>
.links { list-style: none; margin: calc(var(--sp-1) * -1) 0 0; padding: 0; display: grid; gap: var(--sp-1); font-size: var(--fs-s, 0.875rem); }
.links a { display: inline-flex; align-items: center; gap: var(--sp-1); }
</style>
