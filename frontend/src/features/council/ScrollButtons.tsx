import { useEffect, useState } from 'react'

/**
 * Floating ⬆ / ⬇ buttons: one tap jumps to the top or the bottom of the page.
 * Each button shows only when there is somewhere to go (more than EDGE_PX away from that edge).
 */

const EDGE_PX = 300

function pageMetrics() {
  const doc = document.documentElement
  const top = window.scrollY || doc.scrollTop
  const bottomGap = doc.scrollHeight - (top + window.innerHeight)
  return { canUp: top > EDGE_PX, canDown: bottomGap > EDGE_PX }
}

export function ScrollButtons() {
  const [state, setState] = useState(() => ({ canUp: false, canDown: false }))

  useEffect(() => {
    let frame = 0
    const update = () => {
      if (frame) return
      frame = window.requestAnimationFrame(() => {
        frame = 0
        const next = pageMetrics()
        setState((prev) => (prev.canUp === next.canUp && prev.canDown === next.canDown ? prev : next))
      })
    }
    update()
    window.addEventListener('scroll', update, { passive: true })
    window.addEventListener('resize', update)
    // New messages make the page taller without any scroll event
    const observer = new ResizeObserver(update)
    observer.observe(document.body)
    return () => {
      window.removeEventListener('scroll', update)
      window.removeEventListener('resize', update)
      observer.disconnect()
      if (frame) window.cancelAnimationFrame(frame)
    }
  }, [])

  if (!state.canUp && !state.canDown) return null

  const go = (where: 'top' | 'bottom') => {
    const target = where === 'top' ? 0 : document.documentElement.scrollHeight
    window.scrollTo({ top: target, behavior: 'smooth' })
  }

  return (
    <div className="scroll-buttons" aria-label="Прокрутка страницы">
      {state.canUp && (
        <button type="button" className="scroll-btn" onClick={() => go('top')} title="Наверх" aria-label="Наверх">
          ⬆
        </button>
      )}
      {state.canDown && (
        <button type="button" className="scroll-btn" onClick={() => go('bottom')} title="Вниз" aria-label="Вниз">
          ⬇
        </button>
      )}
    </div>
  )
}
