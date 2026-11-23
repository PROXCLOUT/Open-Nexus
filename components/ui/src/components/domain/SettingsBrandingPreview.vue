<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Hexagon, CheckCircle2, AlertTriangle } from 'lucide-vue-next'
import { contrastRatio } from '@/utils/settingsForm'

/** Live preview of the branding (name, logo, accent colour) with the contrast check the server also enforces. */
const props = defineProps<{ name?: string | null; logoUrl?: string | null; accent?: string | null }>()
const { t, n } = useI18n()

const accent = computed(() => (props.accent && /^#[0-9a-f]{6}$/i.test(props.accent) ? props.accent : '#2563eb'))
const logoOk = ref(true)
watch(() => props.logoUrl, () => { logoOk.value = true })
const ratio = computed(() => contrastRatio(accent.value, '#ffffff'))
const good = computed(() => (ratio.value ?? 0) >= 4.5)
const safeLogo = computed(() => (props.logoUrl && /^https:\/\//i.test(props.logoUrl) ? props.logoUrl : ''))
</script>

<template>
  <div class="bp" :style="{ '--brand': accent }" data-test="branding-preview">
    <p class="cap">{{ t('settings.preview.title') }}</p>
    <div class="bar">
      <img v-if="safeLogo && logoOk" :src="safeLogo" alt="" class="logo" @error="logoOk = false" />
      <Hexagon v-else :size="22" aria-hidden="true" />
      <strong>{{ name || t('app.name') }}</strong>
      <span class="btn" aria-hidden="true">{{ t('settings.preview.button') }}</span>
    </div>
    <p class="contrast" :class="{ bad: !good }" role="status">
      <component :is="good ? CheckCircle2 : AlertTriangle" :size="16" aria-hidden="true" />
      {{ ratio === null ? t('settings.preview.contrast_unknown') : good ? t('settings.preview.contrast_ok', { ratio: n(ratio, 'decimal') }) : t('settings.preview.contrast_low', { ratio: n(ratio, 'decimal') }) }}
    </p>
    <p v-if="logoUrl && !safeLogo" class="contrast bad" role="status"><AlertTriangle :size="16" aria-hidden="true" /> {{ t('settings.preview.logo_https') }}</p>
  </div>
</template>

<style scoped>
.bp { display: grid; gap: var(--sp-2); padding: var(--sp-3) var(--sp-4); border: 1px dashed var(--border-strong); border-radius: var(--radius); background: var(--surface-2); }
.cap { margin: 0; font-size: var(--fs-s); font-weight: 650; color: var(--text-2); }
.bar { display: flex; align-items: center; gap: var(--sp-3); padding: var(--sp-2) var(--sp-3); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); color: var(--brand); }
.logo { height: 1.75rem; max-width: 8rem; object-fit: contain; }
.btn { margin-left: auto; background: var(--brand); color: #fff; padding: 0.3rem 0.8rem; border-radius: var(--radius); font-weight: 600; font-size: var(--fs-s); }
.contrast { margin: 0; display: flex; gap: var(--sp-2); align-items: center; font-size: var(--fs-s); color: var(--ok); }
.contrast.bad { color: var(--danger); }
</style>
