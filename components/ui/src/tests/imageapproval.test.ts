import { createSSRApp, h, ref } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { readFileSync } from 'node:fs'
import { beforeAll, describe, expect, it, vi } from 'vitest'
import { i18n, setLocale } from '../i18n'

// BC-04: the panel shows where an image template is approved and the command to run on the server. It can only read.
const KEY = `registry.gitlab.com/crafty-controller/crafty-4@sha256:${'a'.repeat(64)}`
const status = {
  itemId: 'local.crafty', version: '1.0.0', image: { name: 'registry.gitlab.com/crafty-controller/crafty-4', digest: `sha256:${'a'.repeat(64)}`, key: KEY },
  command: `sudo opennexus images approve '${KEY}'`, complete: false,
  nodes: [{ id: 'n1', name: 'local', state: 'approved' }, { id: 'n2', name: 'worker', state: 'pending' }, { id: 'n3', name: 'old', state: 'insecure' }, { id: 'n4', name: 'far', state: 'unreachable' }],
}

vi.mock('@/composables/useApi', () => ({
  api: { GET: vi.fn() },
  unwrap: (x: unknown) => x,
  errorMessage: (e: unknown) => String(e),
  useLoad: () => ({ data: ref(status), loading: ref(false), error: ref(''), reload: vi.fn() }),
}))

import ImageApprovalCard from '../views/store-admin/ImageApprovalCard.vue'

beforeAll(async () => { await setLocale('de') })

async function render() {
  const app = createSSRApp({ render: () => h(ImageApprovalCard, { itemId: 'local.crafty' }) })
  app.use(i18n)
  return renderToString(app)
}

describe('image approval card', () => {
  it('shows the command, the explanation and every node with its state', async () => {
    const html = await render()
    expect(html).toContain('data-test="image-approval"')
    expect(html).toContain('Auf Server freigeben')
    expect(html).toContain('data-test="approval-command"')
    expect(html).toContain(`sudo opennexus images approve &#39;${KEY}&#39;`)
    expect(html).toContain('Was ist das')
    for (const s of ['approved', 'pending', 'insecure', 'unreachable']) expect(html).toContain(`data-test="approval-node-${s}"`)
    expect(html).toContain('Noch nicht überall freigegeben')
    expect(html).toContain('data-test="approval-copy"')
    expect(html).toContain('data-test="approval-recheck"')
  })

  it('shows numbered steps naming the exact servers that still need the command, and looks again by itself', async () => {
    const html = await render()
    expect(html).toContain('data-test="approval-steps"')
    expect(html).toContain('1. Melden Sie sich auf dem Server an')
    expect(html).toContain('Betroffene Server: worker, old, far')
    const src = readFileSync(new URL('../views/store-admin/ImageApprovalCard.vue', import.meta.url), 'utf8')
    expect(src).toMatch(/setInterval/)
    expect(src).toMatch(/emit\('complete'/)
    const page = readFileSync(new URL('../views/store-admin/StoreItemEditView.vue', import.meta.url), 'utf8')
    expect(page, 'publish is blocked while the approval is missing').toMatch(/!approvalMissing\.value/)
  })

  it('has no way to approve: the card only reads', () => {
    const src = readFileSync(new URL('../views/store-admin/ImageApprovalCard.vue', import.meta.url), 'utf8')
    expect(src).toMatch(/api\.GET\('\/system\/store\/items\/\{storeItemId\}\/image-approval'/)
    expect(src).not.toMatch(/api\.(POST|PUT|PATCH|DELETE)/)
  })
})

describe('texts', () => {
  const need = [
    'image.not_approved', 'plan.store_publish_image_approval', 'storeadmin.approval.title', 'storeadmin.approval.intro', 'storeadmin.approval.help', 'storeadmin.approval.example',
    'storeadmin.approval.command', 'storeadmin.approval.copy', 'storeadmin.approval.copied', 'storeadmin.approval.recheck', 'storeadmin.approval.complete',
    'storeadmin.approval.incomplete', 'storeadmin.approval.no_nodes', 'storeadmin.approval.state.approved', 'storeadmin.approval.state.pending',
    'storeadmin.approval.state.insecure', 'storeadmin.approval.state.unreachable', 'storeadmin.approval.step_login', 'storeadmin.approval.step_login_where',
    'storeadmin.approval.step_command', 'storeadmin.approval.step_check', 'storeadmin.approval.publish_blocked', 'image.template_required',
  ]
  it.each(['de', 'en', 'fr', 'es'] as const)('every key of the approval step exists in %s', async (lang) => {
    await setLocale(lang)
    for (const key of need) expect(i18n.global.te(key), `${lang}: ${key}`).toBe(true)
    await setLocale('de')
  })
})
