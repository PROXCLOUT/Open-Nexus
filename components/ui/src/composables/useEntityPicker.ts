import { ref } from 'vue'

/** Value of the "+ Neu …" option: never a real id, never stored in the model. */
export const NEW_VALUE = '__new__'

interface PickerHooks {
  setModel: (value: string) => void
  /** Reloads the options (the new item must be in them before it is selected). */
  reload: () => Promise<void>
  canCreate: () => boolean
}

/**
 * Logic of EntityPicker: choosing "+ Neu" opens the create dialog and leaves the model untouched (so nothing the
 * user already entered is lost); when the dialog reports the new id the options are reloaded and the new item is selected.
 */
export function useEntityPicker(hooks: PickerHooks) {
  const creating = ref(false)
  /** Bumped to reset the native <select> to the current value after "+ Neu" was picked. */
  const resetKey = ref(0)

  function choose(value: string) {
    if (value === NEW_VALUE) {
      resetKey.value++
      if (hooks.canCreate()) creating.value = true
      return
    }
    hooks.setModel(value)
  }

  async function created(id: string) {
    await hooks.reload()
    if (id) hooks.setModel(id)
    creating.value = false
  }

  function open() { if (hooks.canCreate()) creating.value = true }
  function close() { creating.value = false }

  return { creating, resetKey, choose, created, open, close }
}
