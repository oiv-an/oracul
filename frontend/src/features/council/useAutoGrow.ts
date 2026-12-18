import { useCallback, useEffect, useLayoutEffect, useRef } from 'react'
import type { RefObject } from 'react'

/**
 * Grows a textarea together with its text and shrinks it back when the text is cleared
 * (e.g. after sending). Above the cap the textarea stops growing and scrolls inside.
 *
 * The textarea may mount later than the component (loading screen, open room), so the check runs
 * after every render and refits only when the element, the text or the cap changed.
 *
 * @param maxPx fixed cap in px; by default 40% of the window height
 */
export function useAutoGrow(
  ref: RefObject<HTMLTextAreaElement | null>,
  value: string,
  maxPx?: number,
): void {
  const last = useRef<{ el: HTMLTextAreaElement | null; value: string; maxPx?: number }>({
    el: null,
    value: '',
  })

  const fit = useCallback(() => {
    const el = ref.current
    if (!el) return
    const cap = maxPx ?? Math.max(160, Math.round(window.innerHeight * 0.4))
    el.style.height = 'auto'
    // border-box: scrollHeight has no borders, add them back
    const border = el.offsetHeight - el.clientHeight
    const full = el.scrollHeight + border
    el.style.height = `${Math.min(full, cap)}px`
    el.style.overflowY = full > cap ? 'auto' : 'hidden'
  }, [ref, maxPx])

  useLayoutEffect(() => {
    const el = ref.current
    const prev = last.current
    if (el === prev.el && value === prev.value && maxPx === prev.maxPx) return
    last.current = { el, value, maxPx }
    fit()
  })

  // A narrower window wraps the text into more lines
  useEffect(() => {
    window.addEventListener('resize', fit)
    return () => window.removeEventListener('resize', fit)
  }, [fit])
}
