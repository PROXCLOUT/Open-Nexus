<script setup lang="ts">
import { useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { Download } from 'lucide-vue-next'
import { docsAsset } from './docsData'

const { t } = useI18n()
const h = useId()
const assets = { skill: docsAsset('opennexus-skill.zip'), llms: docsAsset('llms.txt'), full: docsAsset('llms-full.txt') }
</script>

<template>
  <section class="ai" :aria-labelledby="h">
    <h2 :id="h">{{ t('docs.ai.title') }}</h2>
    <p>{{ t('docs.ai.hint') }}</p>
    <ul>
      <li><a class="dl" :href="assets.skill" download><Download :size="14" aria-hidden="true" />{{ t('docs.skill.download') }}</a><span class="note">{{ t('docs.skill.hint') }}</span></li>
      <li><a :href="assets.llms" target="_blank" rel="noopener">{{ t('docs.llms') }}</a><span class="note">{{ t('docs.llms.hint') }}</span></li>
      <li><a :href="assets.full" target="_blank" rel="noopener">{{ t('docs.llmsFull') }}</a><span class="note">{{ t('docs.llmsFull.hint') }}</span></li>
    </ul>
  </section>
</template>

<style scoped>
.ai { margin-top: var(--sp-5); padding: var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); font-size: var(--fs-s); }
h2 { margin: 0 0 var(--sp-2); font-size: var(--fs-xs); text-transform: uppercase; letter-spacing: 0.06em; color: var(--text-3); }
ul { list-style: none; margin: 0; padding: 0; }
p { margin: 0 0 var(--sp-2); color: var(--text-2); }
li { margin-bottom: var(--sp-2); display: flex; flex-direction: column; gap: 2px; }
a { color: var(--accent); }
a:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
.dl { display: inline-flex; align-items: center; gap: 0.4rem; font-weight: 650; }
.note { color: var(--text-3); font-size: var(--fs-xs); }
</style>
