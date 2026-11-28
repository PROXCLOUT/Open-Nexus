import { createSSRApp, h } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'

const post = vi.fn()
const del = vi.fn()
vi.mock('../api/client', async (importOriginal) => ({ ...(await importOriginal<typeof import('../api/client')>()), api: { POST: (...a: unknown[]) => post(...a), DELETE: (...a: unknown[]) => del(...a), GET: vi.fn() } }))

import { i18n, setLocale } from '../i18n'
import EnvironmentResetDialog from '../views/projects/EnvironmentResetDialog.vue'
import EnvironmentProductionDeleteDialog from '../views/projects/EnvironmentProductionDeleteDialog.vue'
import { deleteProductionRequest, resetRequest } from '../views/projects/useEnvironmentActions'
import type { S } from '../api/types'

const env = (over: Partial<S['Environment']> = {}) => ({ id: 'e1', projectId: 'p1', kind: 'production', name: 'production', status: 'active', ...over }) as S['Environment']

describe('Umgebung zurücksetzen und Produktion löschen: Anfragen', () => {
  beforeEach(() => { vi.clearAllMocks() })

  it('reset sends both options (default off) to the reset operation, plan first', async () => {
    await resetRequest(env(), { deleteVariables: false, wipeFiles: false })(false)
    expect(post).toHaveBeenLastCalledWith('/environments/{environmentId}/reset', { params: { path: { environmentId: 'e1' } }, body: { confirm: false, deleteVariables: false, wipeFiles: false } })
    await resetRequest(env(), { deleteVariables: true, wipeFiles: true })(true)
    expect(post).toHaveBeenLastCalledWith('/environments/{environmentId}/reset', { params: { path: { environmentId: 'e1' } }, body: { confirm: true, deleteVariables: true, wipeFiles: true } })
  })

  it('deleting production names the successor', async () => {
    await deleteProductionRequest(env(), 'e2')(false)
    expect(del).toHaveBeenLastCalledWith('/environments/{environmentId}', { params: { path: { environmentId: 'e1' } }, body: { confirm: false, successorId: 'e2' } })
  })
})

describe('Dialoge', () => {
  beforeAll(async () => { await setLocale('de') })
  const render = (component: unknown, props: Record<string, unknown>) => renderToString(createSSRApp({ render: () => h(component as never, props) }).use(i18n))

  for (const [lang, reset, files, only] of [
    ['de', 'Umgebung production zurücksetzen', 'Auch alle Dateien unter /srv/project löschen', 'Neue Produktion'],
    ['en', 'Reset environment production', 'Also delete all files under /srv/project', 'New production'],
    ['fr', 'Réinitialiser l\'environnement production', 'Supprimer aussi tous les fichiers sous /srv/project', 'Nouvelle production'],
    ['es', 'Restablecer el entorno production', 'Eliminar también todos los archivos bajo /srv/project', 'Nueva producción'],
  ] as const) {
    it(`reset dialog (both options off) and successor choice in ${lang}`, async () => {
      await setLocale(lang)
      const html = await render(EnvironmentResetDialog, { env: env() })
      expect(html).toContain(reset.replace(/'/g, '&#39;'))
      expect(html).toContain(files)
      expect(html.match(/aria-checked="false"/g)).toHaveLength(2) // deleteVariables and wipeFiles start off
      const choose = await render(EnvironmentProductionDeleteDialog, { env: env(), candidates: [env({ id: 'e2', kind: 'staging', name: 'staging' }), env({ id: 'e3', kind: 'preview', name: 'pr-7' })] })
      expect(choose).toContain(only)
      expect(choose).toContain('staging')
      expect(choose).toContain('pr-7')
    })
  }
})
