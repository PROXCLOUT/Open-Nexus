<script setup lang="ts">
import { nextTick, onMounted, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { useToasts } from '@/composables/useToasts'

/**
 * Renders the pre-built handbook HTML. The HTML is produced at build time from the repository's own
 * Markdown (raw HTML in Markdown is escaped there); it is set via innerHTML on this one element,
 * not via a template directive, so server data (logs, AI output) stays plain text.
 */
const props = defineProps<{ html: string; hash: string }>()
const { t } = useI18n()
const router = useRouter()
const { push } = useToasts()
const root = useTemplateRef<HTMLElement>('root')

function enhance(el: HTMLElement) {
  for (const pre of el.querySelectorAll('pre.doc-code')) {
    const b = document.createElement('button')
    b.type = 'button'
    b.className = 'copy-code'
    b.textContent = t('docs.copyCode')
    pre.appendChild(b)
  }
  for (const h of el.querySelectorAll('h2[id], h3[id], h4[id]')) {
    const b = document.createElement('button')
    b.type = 'button'
    b.className = 'copy-link'
    b.dataset.slug = h.id
    b.setAttribute('aria-label', t('docs.copyLink'))
    b.title = t('docs.copyLink')
    b.textContent = '#'
    h.appendChild(b)
  }
}

async function copy(text: string, ok: string) {
  try {
    await navigator.clipboard.writeText(text)
    push(ok)
  } catch {
    push(t('docs.copyFailed'), 'danger')
  }
}

function scrollToHash() {
  if (!props.hash) { window.scrollTo?.({ top: 0 }); return }
  const el = root.value?.querySelector(`[id="${CSS.escape(props.hash)}"]`)
  el?.scrollIntoView?.({ block: 'start' })
}

async function render() {
  if (!root.value) return
  root.value.innerHTML = props.html
  enhance(root.value)
  await nextTick()
  scrollToHash()
}
onMounted(render)
watch(() => props.html, render)
watch(() => props.hash, scrollToHash)

function onClick(e: MouseEvent) {
  const target = e.target as HTMLElement
  const code = target.closest<HTMLElement>('.copy-code')
  if (code) { void copy(code.parentElement?.querySelector('code')?.textContent ?? '', t('docs.codeCopied')); return }
  const link = target.closest<HTMLElement>('.copy-link')
  if (link) {
    const url = `${location.origin}${location.pathname}#${link.dataset.slug}`
    void copy(url, t('docs.linkCopied'))
    history.replaceState(null, '', `#${link.dataset.slug}`)
    return
  }
  const a = target.closest<HTMLAnchorElement>('a[data-doc]')
  if (a && !e.metaKey && !e.ctrlKey && !e.shiftKey && e.button === 0) {
    e.preventDefault()
    void router.push(a.getAttribute('href') ?? '/docs')
  }
}
</script>

<template>
  <article ref="root" class="docs-prose" @click="onClick" />
</template>

<style>
/* Unscoped: the content is created dynamically. */
.docs-prose { max-width: 72ch; line-height: 1.7; font-size: 1rem; color: var(--text); overflow-wrap: break-word; }
.docs-prose h1 { font-size: 1.75rem; line-height: 1.25; margin: 0 0 var(--sp-3); }
.docs-prose h2 { font-size: 1.3rem; margin: var(--sp-6) 0 var(--sp-2); padding-top: var(--sp-2); border-top: 1px solid var(--border); line-height: 1.3; }
.docs-prose h3 { font-size: 1.1rem; margin: var(--sp-5) 0 var(--sp-2); }
.docs-prose h4 { font-size: 1rem; margin: var(--sp-4) 0 var(--sp-1); }
.docs-prose h2, .docs-prose h3, .docs-prose h4 { scroll-margin-top: calc(var(--topbar-h) + var(--sp-4)); }
.docs-prose p, .docs-prose ul, .docs-prose ol { margin: 0 0 var(--sp-3); }
.docs-prose li { margin: 0.2rem 0; }
.docs-prose a { color: var(--accent); text-underline-offset: 2px; }
.docs-prose a:focus-visible, .docs-prose button:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
.docs-prose .doc-ref { text-decoration: underline dotted; text-underline-offset: 3px; cursor: help; }
.docs-prose code { font-family: var(--mono); font-size: 0.875em; background: var(--surface-2); border: 1px solid var(--border); border-radius: 4px; padding: 0.05em 0.35em; overflow-wrap: anywhere; }
.docs-prose pre { position: relative; margin: 0 0 var(--sp-4); padding: var(--sp-3) var(--sp-4); background: var(--surface-2); border: 1px solid var(--border); border-radius: var(--radius); overflow-x: auto; line-height: 1.5; }
.docs-prose pre code { background: none; border: 0; padding: 0; font-size: 0.8125rem; overflow-wrap: normal; }
.docs-prose .copy-code { position: absolute; top: var(--sp-2); right: var(--sp-2); padding: 0.2rem 0.55rem; font: inherit; font-size: var(--fs-xs); background: var(--surface); color: var(--text-2); border: 1px solid var(--border-strong); border-radius: var(--radius-s); cursor: pointer; opacity: 0; transition: opacity var(--ease); }
.docs-prose pre:hover .copy-code, .docs-prose .copy-code:focus-visible { opacity: 1; }
.docs-prose .copy-link { margin-left: 0.4rem; border: 0; background: transparent; color: var(--text-3); font: inherit; cursor: pointer; opacity: 0; }
.docs-prose :is(h2, h3, h4):hover .copy-link, .docs-prose .copy-link:focus-visible { opacity: 1; }
.docs-prose blockquote { margin: 0 0 var(--sp-3); padding: var(--sp-2) var(--sp-4); border-left: 3px solid var(--accent); background: var(--accent-soft); border-radius: 0 var(--radius-s) var(--radius-s) 0; }
.docs-prose blockquote > :last-child { margin-bottom: 0; }
.docs-prose .doc-table { overflow-x: auto; margin: 0 0 var(--sp-4); }
.docs-prose table { border-collapse: collapse; font-size: var(--fs-s); min-width: 100%; }
.docs-prose th, .docs-prose td { border: 1px solid var(--border); padding: var(--sp-2) var(--sp-3); text-align: left; vertical-align: top; }
.docs-prose th { background: var(--surface-2); }
.docs-prose hr { border: 0; border-top: 1px solid var(--border); margin: var(--sp-5) 0; }
@media print {
  .docs-prose { max-width: none; }
  .docs-prose .copy-code, .docs-prose .copy-link { display: none; }
  .docs-prose pre { white-space: pre-wrap; break-inside: avoid; }
  .docs-prose a[href^="http"]::after { content: " (" attr(href) ")"; font-size: 0.8em; }
}
</style>
