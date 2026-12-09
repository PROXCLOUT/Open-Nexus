import { createSSRApp, h, type Component } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { describe, expect, it } from 'vitest'
import { i18n } from '../i18n'
import NodeAdmissionPanel from '../views/system/NodeAdmissionPanel.vue'
import { fingerprintBlocks } from '../views/system/fingerprint'

async function render(component: Component, props: Record<string, unknown>) {
  const app = createSSRApp({ render: () => h(component, props) })
  app.use(i18n)
  return renderToString(app)
}

const FP = 'a1b2c3d4e5f60718293a4b5c6d7e8f90' + '0'.repeat(32)
const PANEL = 'ffeeddccbbaa99887766554433221100' + '1'.repeat(32)
const base = { id: 'n1', name: 'worker-1', status: 'pending_approval', roles: ['web'], local: false, fingerprint: FP, panelFingerprint: PANEL, baseline: { ok: true, checkedAt: '2026-12-06T10:00:00Z', failed: [] } }

describe('Aufnahme eines Workers', () => {
  it('zeigt Fingerabdrücke in Vierergruppen (32 Hex)', () => {
    expect(fingerprintBlocks(FP)).toBe('a1b2 c3d4 e5f6 0718 293a 4b5c 6d7e 8f90')
    expect(fingerprintBlocks(null)).toBe('')
  })

  it('verlangt den Vergleich: beide Fingerabdrücke, Kästchen und Aufnahme-Knopf (deaktiviert bis zum Haken)', async () => {
    const html = await render(NodeAdmissionPanel, { node: base })
    expect(html).toContain('a1b2 c3d4 e5f6 0718 293a 4b5c 6d7e 8f90')
    expect(html).toContain('ffee ddcc bbaa 9988 7766 5544 3322 1100')
    expect(html).toContain('data-test="fp-match"')
    expect(html).toMatch(/data-test="admit"[^>]*disabled|disabled[^>]*data-test="admit"/)
    expect(html).toContain('data-test="revoke"')
  })

  it('sperrt die Aufnahme bei roter Basisprüfung und nennt den Grund', async () => {
    const html = await render(NodeAdmissionPanel, { node: { ...base, baseline: { ok: false, checkedAt: '2026-12-06T10:00:00Z', failed: ['transport.hybrid_only'] } } })
    expect(html).toContain('data-test="baseline-failed"')
    expect(html).toContain('transport.hybrid_only')
    expect(html).toContain('role="alert"')
  })

  it('zeigt bei einem gesperrten Server keinen Sperr- und keinen Aufnahme-Knopf', async () => {
    const html = await render(NodeAdmissionPanel, { node: { ...base, status: 'revoked' } })
    expect(html).not.toContain('data-test="revoke"')
    expect(html).not.toContain('data-test="admit"')
  })

  it('bietet bei einem aufgenommenen Worker Update und Schlüsseltausch an (MN-31, MN-32)', async () => {
    const online = await render(NodeAdmissionPanel, { node: { ...base, status: 'online' } })
    expect(online).toContain('data-test="update"')
    expect(online).toContain('data-test="rekey"')
    const offline = await render(NodeAdmissionPanel, { node: { ...base, status: 'offline' } })
    expect(offline).toContain('data-test="rekey"') // after `opennexus node rekey` the server shows as offline (key mismatch)
    expect(offline).not.toContain('data-test="update"')
    const pending = await render(NodeAdmissionPanel, { node: base })
    expect(pending).not.toContain('data-test="rekey"')
  })

  it('zeigt nach dem Sperren die Checkliste der zu tauschenden Geheimnisse (MN-33)', async () => {
    const html = await render(NodeAdmissionPanel, { node: { ...base, status: 'revoked' } })
    expect(html).toContain('data-test="revoke-checklist"')
    expect(html).not.toContain('data-test="rekey"')
  })

  it('der Hauptserver hat kein Aufnahme-Feld', async () => {
    expect(await render(NodeAdmissionPanel, { node: { ...base, local: true, status: 'online' } })).not.toContain('node-admission')
  })
})
