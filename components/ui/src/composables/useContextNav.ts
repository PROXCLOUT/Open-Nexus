import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuth } from './useAuth'
import { useObjectState } from './useObjectContext'
import { CONTEXTS, activeSection, backTarget, contextOfRoute, visibleSections, type ObjectRef } from '@/navContext'

/** Everything the contextual sidebar, the mobile top bar and the mobile back button derive from the current route. */
export function useContextNav(pinned?: () => ObjectRef) {
  const { t } = useI18n()
  const route = useRoute()
  const { can, simple, capabilities, isOperator, modules } = useAuth()
  const { object, access } = useObjectState()

  // `pinned`: the sidebar keeps showing its own object while it animates out after the route has moved on.
  const context = computed(() => pinned?.() ?? contextOfRoute(route))
  const config = computed(() => (context.value ? CONTEXTS[context.value.type] : null))
  const sections = computed(() => (context.value ? visibleSections(context.value.type, { can, simple: simple.value, access: access.value, operator: isOperator.value, offers: object.value?.offers, modules: modules.value }).filter((s) => !object.value?.hidden?.includes(s.id)) : []))
  const current = computed(() => activeSection(route, sections.value.map((s) => s.id)))
  const back = computed(() => (context.value ? backTarget(context.value.type, object.value?.parent, capabilities.value) : null))
  const backLabel = computed(() => {
    const b = back.value
    if (!b) return ''
    const what = b.list ? t(b.list) : t('nav.ctx.named', { kind: t(b.kind ?? ''), name: b.name ?? '' }).trim()
    return t('nav.ctx.back', { what })
  })
  /** "Projekt Shop · Services": where you are, for the mobile top bar */
  const location = computed(() => {
    if (!context.value || !config.value) return ''
    const name = object.value?.name ?? t(config.value.kind)
    const sec = sections.value.length > 1 && current.value !== sections.value[0]?.id ? t(`${config.value.labelPrefix}.${current.value}`) : ''
    return sec ? `${name} · ${sec}` : name
  })
  return { context, config, sections, current, back, backLabel, location, object }
}
