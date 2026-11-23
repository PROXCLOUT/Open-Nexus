import { computed, reactive } from 'vue'

/**
 * Pan and zoom state for a canvas: wheel pans, Ctrl/Cmd+wheel (and trackpad pinch) zooms at the pointer,
 * dragging the background pans, two touch pointers pinch. Bind the handlers to the viewport element and
 * `style` to the transformed plane (`transform-origin: 0 0`).
 */
export function usePanZoom(limits = { min: 0.3, max: 2 }) {
  const view = reactive({ x: 0, y: 0, k: 1 })
  const pointers = new Map<number, { x: number; y: number }>()
  let pinch = 0

  const clamp = (k: number) => Math.min(limits.max, Math.max(limits.min, k))
  const style = computed(() => ({ transform: `translate(${view.x}px, ${view.y}px) scale(${view.k})` }))

  /** Zoom by factor `f` keeping the viewport point (cx, cy) fixed. */
  function zoomAt(f: number, cx: number, cy: number) {
    const k = clamp(view.k * f)
    const r = k / view.k
    view.x = cx - (cx - view.x) * r
    view.y = cy - (cy - view.y) * r
    view.k = k
  }
  /** Zoom around the viewport centre (toolbar buttons). */
  function zoomBy(f: number, el: HTMLElement | null) {
    if (el) zoomAt(f, el.clientWidth / 2, el.clientHeight / 2)
  }
  /** Scale the content (w x h) to fit the viewport and centre it. */
  function fit(w: number, h: number, el: HTMLElement | null, pad = 24) {
    if (!el || !w || !h) return
    const k = clamp(Math.min(1, (el.clientWidth - 2 * pad) / w, (el.clientHeight - 2 * pad) / h))
    view.k = k
    view.x = (el.clientWidth - w * k) / 2
    view.y = Math.max(pad, (el.clientHeight - h * k) / 2)
  }

  function onWheel(e: WheelEvent) {
    e.preventDefault()
    const el = e.currentTarget as HTMLElement
    if (e.ctrlKey || e.metaKey) {
      const r = el.getBoundingClientRect()
      zoomAt(Math.exp(-e.deltaY * 0.01), e.clientX - r.left, e.clientY - r.top)
    } else {
      view.x -= e.deltaX
      view.y -= e.deltaY
    }
  }
  function onPointerDown(e: PointerEvent) {
    // Only the background starts a pan; nodes and buttons keep their own behaviour.
    if (e.target !== e.currentTarget && !(e.target as HTMLElement).dataset.pan) return
    ;(e.currentTarget as HTMLElement).setPointerCapture(e.pointerId)
    pointers.set(e.pointerId, { x: e.clientX, y: e.clientY })
    pinch = 0
  }
  function onPointerMove(e: PointerEvent) {
    const p = pointers.get(e.pointerId)
    if (!p) return
    const el = e.currentTarget as HTMLElement
    if (pointers.size === 2) {
      pointers.set(e.pointerId, { x: e.clientX, y: e.clientY })
      const [a, b] = [...pointers.values()]
      const d = Math.hypot(a.x - b.x, a.y - b.y)
      if (pinch) {
        const r = el.getBoundingClientRect()
        zoomAt(d / pinch, (a.x + b.x) / 2 - r.left, (a.y + b.y) / 2 - r.top)
      }
      pinch = d
      return
    }
    view.x += e.clientX - p.x
    view.y += e.clientY - p.y
    pointers.set(e.pointerId, { x: e.clientX, y: e.clientY })
  }
  function onPointerUp(e: PointerEvent) {
    pointers.delete(e.pointerId)
    pinch = 0
  }

  return { view, style, zoomBy, fit, handlers: { onWheel, onPointerDown, onPointerMove, onPointerUp } }
}
