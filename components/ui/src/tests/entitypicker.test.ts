import { describe, expect, it, vi } from 'vitest'
import { NEW_VALUE, useEntityPicker } from '../composables/useEntityPicker'
import { CREATE_CAPABILITY, dialogProps, idOfCreated } from '../components/ui/entityKinds'

function setup(canCreate = true) {
  const state = { model: 'sub-1', options: ['sub-1'] }
  const reload = vi.fn(async () => { state.options.push('sub-new') })
  const picker = useEntityPicker({ setModel: (v) => { state.model = v }, reload, canCreate: () => canCreate })
  return { state, reload, picker }
}

describe('EntityPicker: "+ Neu" -> create -> select', () => {
  it('choosing "+ Neu" opens the dialog and keeps the current value', () => {
    const { state, picker } = setup()
    picker.choose(NEW_VALUE)
    expect(picker.creating.value).toBe(true)
    expect(state.model).toBe('sub-1')
    expect(picker.resetKey.value).toBe(1) // the native select is reset to the real value
  })

  it('after creation the options are reloaded first, then the new item is selected and the dialog closes', async () => {
    const { state, reload, picker } = setup()
    picker.choose(NEW_VALUE)
    await picker.created('sub-new')
    expect(reload).toHaveBeenCalledTimes(1)
    expect(state.options).toContain('sub-new')
    expect(state.model).toBe('sub-new')
    expect(picker.creating.value).toBe(false)
  })

  it('cancelling the dialog changes nothing', () => {
    const { state, reload, picker } = setup()
    picker.choose(NEW_VALUE)
    picker.close()
    expect(picker.creating.value).toBe(false)
    expect(state.model).toBe('sub-1')
    expect(reload).not.toHaveBeenCalled()
  })

  it('a normal choice just sets the model', () => {
    const { state, picker } = setup()
    picker.choose('sub-2')
    expect(state.model).toBe('sub-2')
    expect(picker.creating.value).toBe(false)
  })

  it('without the capability "+ Neu" never opens a dialog', () => {
    const { picker } = setup(false)
    picker.choose(NEW_VALUE)
    picker.open()
    expect(picker.creating.value).toBe(false)
  })

  it('an empty id (environment created, id unknown) reloads but keeps the selection', async () => {
    const { state, picker } = setup()
    await picker.created('')
    expect(state.model).toBe('sub-1')
  })
})

describe('EntityPicker registry', () => {
  it('reads the id from created(id) and saved(entity)', () => {
    expect(idOfCreated('abc')).toBe('abc')
    expect(idOfCreated({ id: 'c1', name: 'x' })).toBe('c1')
    expect(idOfCreated(undefined)).toBe('')
  })

  it('every kind needs its own create capability (customers: operators only)', () => {
    expect(CREATE_CAPABILITY).toEqual({ customer: 'customer.create', subscription: 'subscription.create', project: 'project.create', environment: 'project.manage' })
  })

  it('hands the parent scope to the dialog', () => {
    expect(dialogProps('subscription', { customerId: 'c1' })).toEqual({ customerId: 'c1' })
    expect(dialogProps('project', { subscriptionId: 's1' })).toEqual({ subscriptionId: 's1' })
    const done = vi.fn()
    expect(dialogProps('environment', { projectId: 'p1' }, done)).toEqual({ projectId: 'p1', onDone: done })
    expect(dialogProps('customer', {})).toEqual({})
  })
})
