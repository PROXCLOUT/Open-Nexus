<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { changed, lineDiff, listDiff, PHASES, type VersionView } from './storeAdmin'

/**
 * What changed between two versions of a Store entry: rights and network targets first (growing rights need explicit consent from customers),
 * then inputs and each script as a line diff. Text only, never HTML.
 */
const props = defineProps<{ from: VersionView; to: VersionView }>()
const { t } = useI18n()

const perms = computed(() => listDiff(props.from.permissions ?? [], props.to.permissions ?? []))
const egress = computed(() => listDiff(props.from.egress ?? [], props.to.egress ?? []))
const inputs = computed(() => listDiff(props.from.inputs.map((i) => `${i.key} (${i.type})`), props.to.inputs.map((i) => `${i.key} (${i.type})`)))
const scripts = computed(() => PHASES.map((p) => ({ phase: p, lines: lineDiff(props.from.scripts[p] ?? '', props.to.scripts[p] ?? '') })).filter((s) => changed(s.lines)))
const same = computed(() => !perms.value.added.length && !perms.value.removed.length && !egress.value.added.length && !egress.value.removed.length && !inputs.value.added.length && !inputs.value.removed.length && !scripts.value.length && props.from.timeoutSeconds === props.to.timeoutSeconds)
const growth = computed(() => perms.value.added.length > 0 || egress.value.added.length > 0)
const sign = { add: '+', del: '-', same: ' ' } as const
</script>

<template>
  <div class="diff stack">
    <p v-if="same" class="muted">{{ t('storeadmin.diff.same') }}</p>
    <p v-if="growth" class="warn" role="note">{{ t('storeadmin.diff.growth') }}</p>
    <section v-for="[key, d] in ([['permissions', perms], ['egress', egress], ['inputs', inputs]] as const)" :key="key">
      <template v-if="d.added.length || d.removed.length">
        <h4>{{ t(`storeadmin.diff.${key}`) }}</h4>
        <ul class="plain chips">
          <li v-for="x in d.added" :key="`a${x}`" class="add"><span aria-hidden="true">+ </span><span class="sr-only">{{ t('storeadmin.diff.added') }}</span> <code>{{ x }}</code></li>
          <li v-for="x in d.removed" :key="`r${x}`" class="del"><span aria-hidden="true">- </span><span class="sr-only">{{ t('storeadmin.diff.removed') }}</span> <code>{{ x }}</code></li>
        </ul>
      </template>
    </section>
    <p v-if="from.timeoutSeconds !== to.timeoutSeconds">{{ t('storeadmin.diff.timeout', { from: from.timeoutSeconds, to: to.timeoutSeconds }) }}</p>
    <section v-for="s in scripts" :key="s.phase">
      <h4>{{ t(`storeadmin.phase.${s.phase}`) }}</h4>
      <pre class="code" tabindex="0" :aria-label="t('storeadmin.diff.script_label', { phase: t(`storeadmin.phase.${s.phase}`) })"><span v-for="(l, i) in s.lines" :key="i" class="ln" :class="l.kind"><span class="sg" aria-hidden="true">{{ sign[l.kind] }}</span>{{ l.text }}
</span></pre>
    </section>
  </div>
</template>

<style scoped>
h4 { margin: 0 0 var(--sp-1); }
.chips { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
.add { color: var(--ok); }
.del { color: var(--danger); }
.warn { margin: 0; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--warn); border-radius: var(--radius); color: var(--warn); font-weight: 600; background: color-mix(in srgb, var(--warn) 8%, var(--surface)); }
.code { margin: 0; padding: var(--sp-2) 0; overflow: auto; max-height: 24rem; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface-2); font-family: var(--mono); font-size: var(--fs-s); }
.ln { display: block; padding: 0 var(--sp-3); white-space: pre-wrap; }
.sg { display: inline-block; width: 1.5ch; color: var(--text-3); user-select: none; }
.ln.add { background: color-mix(in srgb, var(--ok) 14%, transparent); color: var(--text); }
.ln.del { background: color-mix(in srgb, var(--danger) 14%, transparent); color: var(--text); }
</style>
