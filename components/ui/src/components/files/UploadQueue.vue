<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertCircle, Check, X } from 'lucide-vue-next'
import { formatBytes } from '@/utils/format'

export interface UploadItem { id: number; name: string; size: number; progress: number; state: 'queued' | 'running' | 'done' | 'error' | 'cancelled'; error: string }

/** Upload progress per file with cancel; collapses to a summary line when everything is done. */
const props = defineProps<{ items: UploadItem[] }>()
const emit = defineEmits<{ cancel: [id: number]; cancelAll: []; dismiss: [] }>()
const { t } = useI18n()
const active = computed(() => props.items.filter((i) => i.state === 'queued' || i.state === 'running').length)
const pct = (i: UploadItem) => Math.round(i.progress * 100)
</script>

<template>
  <section class="uq" role="region" :aria-label="t('files.uploads')">
    <header>
      <strong>{{ active > 0 ? t('files.uploads_running', { count: active }) : t('files.uploads_done') }}</strong>
      <span class="grow" />
      <button v-if="active > 0" type="button" class="lnk" @click="emit('cancelAll')">{{ t('files.cancel_all') }}</button>
      <button v-else type="button" class="x" :aria-label="t('common.close')" @click="emit('dismiss')"><X :size="16" aria-hidden="true" /></button>
    </header>
    <ul>
      <li v-for="i in items" :key="i.id" :class="i.state">
        <span class="n" :title="i.name">{{ i.name }}</span>
        <span class="muted s">{{ formatBytes(i.size) }}</span>
        <template v-if="i.state === 'running' || i.state === 'queued'">
          <progress :value="i.progress" max="1" :aria-label="t('files.upload_progress', { name: i.name })" />
          <span class="p" aria-hidden="true">{{ i.state === 'queued' ? '…' : `${pct(i)} %` }}</span>
          <button type="button" class="x" :aria-label="t('files.cancel_upload', { name: i.name })" @click="emit('cancel', i.id)"><X :size="14" aria-hidden="true" /></button>
        </template>
        <span v-else-if="i.state === 'done'" class="st ok"><Check :size="14" aria-hidden="true" /> {{ t('files.upload_ok') }}</span>
        <span v-else-if="i.state === 'cancelled'" class="st muted">{{ t('files.upload_cancelled') }}</span>
        <span v-else class="st bad" :title="i.error"><AlertCircle :size="14" aria-hidden="true" /> {{ i.error || t('files.upload_failed') }}</span>
      </li>
    </ul>
  </section>
</template>

<style scoped>
.uq { position: fixed; right: var(--sp-4); bottom: var(--sp-4); z-index: 60; width: min(24rem, calc(100vw - 2rem)); border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface); box-shadow: var(--shadow-2); overflow: hidden; }
header { display: flex; align-items: center; gap: var(--sp-2); padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); background: var(--surface-2); font-size: var(--fs-s); }
.grow { flex: 1; }
ul { list-style: none; margin: 0; padding: 0; max-height: 14rem; overflow: auto; }
li { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 2px var(--sp-2); align-items: center; padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); font-size: var(--fs-s); }
li:last-child { border-bottom: 0; }
.n { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.s { text-align: right; }
progress { grid-column: 1; width: 100%; height: 6px; accent-color: var(--accent); }
.p { font-variant-numeric: tabular-nums; grid-column: 2; grid-row: 2; text-align: right; }
li > .x { grid-column: 2; grid-row: 1; justify-self: end; }
.st { grid-column: 1 / -1; display: inline-flex; gap: 4px; align-items: center; }
.st.ok { color: var(--ok); }
.st.bad { color: var(--danger); }
.x { all: unset; cursor: pointer; display: grid; place-items: center; width: 1.6rem; height: 1.6rem; border-radius: var(--radius-s); color: var(--text-2); }
.x:hover { background: var(--surface-3); }
.x:focus-visible, .lnk:focus-visible { outline: 2px solid var(--focus); }
.lnk { all: unset; cursor: pointer; color: var(--accent); }
@media (max-width: 720px) { .uq { right: var(--sp-2); left: var(--sp-2); bottom: var(--sp-2); width: auto; } }
</style>
