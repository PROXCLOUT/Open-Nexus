import { describe, expect, it } from 'vitest'
import {
  canDropInto, clickSelection, DRAG_MIME, duplicateName, fileIconKey, isDesktopDrag, modeToSymbolic, moveCursor, relativeTime, resolveShortcut, splitExt, totalSize,
} from '../views/files/fileUi'
import { ancestors, flattenTree, type TreeNode } from '../views/files/fileTree'
import { bitsToMode, isValidMode, modeToBits, normalizePath, parentPath, joinPath, rangeSelection, toggleAll } from '../views/files/filePath'

describe('duplicate naming', () => {
  it('splits extensions, including tar.gz and dotfiles', () => {
    expect(splitExt('report.txt')).toEqual(['report', '.txt'])
    expect(splitExt('site.tar.gz')).toEqual(['site', '.tar.gz'])
    expect(splitExt('.env')).toEqual(['.env', ''])
    expect(splitExt('Makefile')).toEqual(['Makefile', ''])
    expect(splitExt('trailing.')).toEqual(['trailing.', ''])
  })
  it('appends - Kopie and numbers on collisions', () => {
    expect(duplicateName('report.txt', ['report.txt'])).toBe('report - Kopie.txt')
    expect(duplicateName('report.txt', ['report.txt', 'report - Kopie.txt'])).toBe('report - Kopie 2.txt')
    expect(duplicateName('report.txt', ['report.txt', 'report - Kopie.txt', 'report - Kopie 2.txt'])).toBe('report - Kopie 3.txt')
  })
  it('does not stack suffixes when duplicating a copy', () => {
    expect(duplicateName('report - Kopie.txt', ['report.txt', 'report - Kopie.txt'])).toBe('report - Kopie 2.txt')
    expect(duplicateName('report - Kopie 2.txt', ['report - Kopie.txt', 'report - Kopie 2.txt'])).toBe('report - Kopie 3.txt')
  })
  it('works for folders, archives, dotfiles and other words', () => {
    expect(duplicateName('images', ['images'])).toBe('images - Kopie')
    expect(duplicateName('site.tar.gz', [])).toBe('site - Kopie.tar.gz')
    expect(duplicateName('.env', [])).toBe('.env - Kopie')
    expect(duplicateName('a.md', ['a.md'], 'copy')).toBe('a - copy.md')
  })
})

describe('permissions octal and rwx', () => {
  it('converts both ways and stays in sync', () => {
    for (const m of ['0644', '0755', '0600', '0777', '0000', '0640']) expect(bitsToMode(modeToBits(m))).toBe(m)
    expect(bitsToMode(modeToBits('644'))).toBe('0644')
    expect(modeToBits('0750')).toEqual({ owner: { r: true, w: true, x: true }, group: { r: true, w: false, x: true }, other: { r: false, w: false, x: false } })
  })
  it('validates the octal field and renders the symbolic form', () => {
    expect(isValidMode('0644')).toBe(true)
    expect(isValidMode('644')).toBe(true)
    expect(isValidMode('0888')).toBe(false)
    expect(isValidMode('4755')).toBe(false)
    expect(modeToSymbolic('0644')).toBe('-rw-r--r--')
    expect(modeToSymbolic('0755', 'dir')).toBe('drwxr-xr-x')
    expect(modeToSymbolic('0777', 'symlink')).toBe('lrwxrwxrwx')
    expect(modeToSymbolic('garbage')).toBe('----------')
  })
})

describe('selection (explorer semantics)', () => {
  const order = ['a', 'b', 'c', 'd', 'e']
  it('plain click selects only the target and sets the anchor', () => {
    const r = clickSelection(order, new Set(['a', 'b']), 'a', 'c', {})
    expect([...r.selected]).toEqual(['c'])
    expect(r.anchor).toBe('c')
  })
  it('ctrl/cmd toggles', () => {
    const r = clickSelection(order, new Set(['a']), 'a', 'c', { ctrl: true })
    expect([...r.selected].sort()).toEqual(['a', 'c'])
    expect([...clickSelection(order, r.selected, 'c', 'a', { ctrl: true }).selected]).toEqual(['c'])
  })
  it('shift selects the range from the anchor, in either direction, and keeps the anchor', () => {
    const r = clickSelection(order, new Set(['b']), 'b', 'd', { shift: true })
    expect([...r.selected]).toEqual(['b', 'c', 'd'])
    expect(r.anchor).toBe('b')
    expect([...clickSelection(order, new Set(['d']), 'd', 'b', { shift: true }).selected].sort()).toEqual(['b', 'c', 'd'])
    expect([...clickSelection(order, new Set(), null, 'c', { shift: true }).selected]).toEqual(['c'])
  })
  it('select all toggles between all and none', () => {
    expect(toggleAll(order, new Set()).size).toBe(5)
    expect(toggleAll(order, new Set(order)).size).toBe(0)
    expect(rangeSelection(order, 'a', 'zzz').size).toBe(0)
  })
  it('moves the cursor and clamps at both ends', () => {
    expect(moveCursor(order, null, 1)).toBe('a')
    expect(moveCursor(order, null, -1)).toBe('e')
    expect(moveCursor(order, 'b', 1)).toBe('c')
    expect(moveCursor(order, 'e', 1)).toBe('e')
    expect(moveCursor(order, 'a', -1)).toBe('a')
    expect(moveCursor(order, 'c', Infinity)).toBe('e')
    expect(moveCursor(order, 'c', -Infinity)).toBe('a')
    expect(moveCursor([], 'a', 1)).toBeNull()
  })
})

describe('keyboard shortcuts', () => {
  it('maps the explorer keys', () => {
    expect(resolveShortcut({ key: 'Enter' })).toBe('open')
    expect(resolveShortcut({ key: 'F2' })).toBe('rename')
    expect(resolveShortcut({ key: 'Delete' })).toBe('delete')
    expect(resolveShortcut({ key: 'Backspace' })).toBe('up')
    expect(resolveShortcut({ key: 'Escape' })).toBe('clear')
    expect(resolveShortcut({ key: 'F5' })).toBe('refresh')
  })
  it('treats Ctrl and Cmd alike', () => {
    for (const mod of [{ ctrl: true }, { meta: true }]) {
      expect(resolveShortcut({ key: 'c', ...mod })).toBe('copy')
      expect(resolveShortcut({ key: 'x', ...mod })).toBe('cut')
      expect(resolveShortcut({ key: 'v', ...mod })).toBe('paste')
      expect(resolveShortcut({ key: 'd', ...mod })).toBe('duplicate')
      expect(resolveShortcut({ key: 'a', ...mod })).toBe('selectAll')
      expect(resolveShortcut({ key: 'n', ...mod })).toBe('newFile')
      expect(resolveShortcut({ key: 'N', shift: true, ...mod })).toBe('newFolder')
    }
  })
  it('ignores everything else (and Alt combinations)', () => {
    expect(resolveShortcut({ key: 'c' })).toBeNull()
    expect(resolveShortcut({ key: 'z', ctrl: true })).toBeNull()
    expect(resolveShortcut({ key: 'c', ctrl: true, shift: true })).toBeNull()
    expect(resolveShortcut({ key: 'Enter', alt: true })).toBeNull()
  })
})

describe('drag and drop rules', () => {
  it('forbids dropping into itself, below itself or where it already is', () => {
    expect(canDropInto(['/a/b'], '/a/b')).toBe(false)
    expect(canDropInto(['/a/b'], '/a/b/c')).toBe(false)
    expect(canDropInto(['/a/b'], '/a')).toBe(false)
    expect(canDropInto(['/a/b'], '/x')).toBe(true)
    expect(canDropInto(['/a/b', '/a/c'], '/')).toBe(true)
    expect(canDropInto(['/a/b', '/x/y'], '/a')).toBe(false)
    expect(canDropInto([], '/x')).toBe(false)
    expect(canDropInto(['/ab'], '/ab2')).toBe(true) // prefix of the name is not "inside"
  })
  it('tells desktop files from our own entries', () => {
    expect(isDesktopDrag(['Files'])).toBe(true)
    expect(isDesktopDrag(['Files', DRAG_MIME])).toBe(false)
    expect(isDesktopDrag(['text/plain'])).toBe(false)
    expect(isDesktopDrag(undefined)).toBe(false)
  })
})

describe('icons, sizes and times', () => {
  it('picks the icon family by extension', () => {
    const f = (name: string, type: 'file' | 'dir' | 'symlink' = 'file') => fileIconKey({ name, type })
    expect(f('x', 'dir')).toBe('folder')
    expect(f('x', 'symlink')).toBe('link')
    expect(f('logo.PNG')).toBe('image')
    expect(f('a.tar.gz')).toBe('archive')
    expect(f('composer.json')).toBe('json')
    expect(f('deploy.sh')).toBe('shell')
    expect(f('.env')).toBe('config')
    expect(f('.env.local')).toBe('config')
    expect(f('index.php')).toBe('code')
    expect(f('style.scss')).toBe('web')
    expect(f('data.csv')).toBe('sheet')
    expect(f('dump.sql')).toBe('database')
    expect(f('id.pem')).toBe('key')
    expect(f('README.md')).toBe('text')
    expect(f('Makefile')).toBe('file')
  })
  it('sums file sizes without folders', () => {
    expect(totalSize([{ type: 'file', size: 10 }, { type: 'dir', size: 4096 }, { type: 'file', size: 5 }])).toBe(15)
  })
  it('formats relative times and tolerates garbage', () => {
    const now = Date.parse('2026-06-10T12:00:00Z')
    expect(relativeTime('2026-06-10T11:00:00Z', 'en', now)).toBe('1 hour ago')
    expect(relativeTime('2026-06-08T12:00:00Z', 'en', now)).toBe('2 days ago')
    expect(relativeTime('2026-06-10T12:00:00Z', 'en', now)).toBe('now')
    expect(relativeTime('nope', 'en', now)).toBe('–')
  })
})

describe('tree', () => {
  const node = (path: string, dirs: string[] | null): TreeNode => ({ path, name: path.split('/').pop() ?? '', dirs, loading: false, error: '' })
  it('lists the ancestors including the root', () => {
    expect(ancestors('/')).toEqual(['/'])
    expect(ancestors('/a')).toEqual(['/'])
    expect(ancestors('/a/b/c')).toEqual(['/', '/a', '/a/b'])
  })
  it('flattens only below expanded nodes', () => {
    const nodes = { '/': node('/', ['a', 'b']), '/a': node('/a', ['x']), '/a/x': node('/a/x', []) }
    expect(flattenTree(nodes, new Set(['/'])).map((r) => r.path)).toEqual(['/', '/a', '/b'])
    const rows = flattenTree(nodes, new Set(['/', '/a']))
    expect(rows.map((r) => `${r.depth}:${r.path}`)).toEqual(['0:/', '1:/a', '2:/a/x', '1:/b'])
    expect(rows[1].expanded).toBe(true)
    expect(rows[3].empty).toBeNull() // /b has not been loaded
    expect(flattenTree(nodes, new Set(['/', '/a', '/a/x'])).find((r) => r.path === '/a/x')?.empty).toBe(true)
  })
  it('keeps joined paths consistent with the helpers', () => {
    expect(joinPath('/a', 'b')).toBe('/a/b')
    expect(parentPath('/a/b')).toBe('/a')
    expect(normalizePath('/a//b/../c')).toBe('/a/c')
  })
})
