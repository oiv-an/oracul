import { useState } from 'react'
import type { Sphere } from '../../shared/api/types'
import { ALL_SPHERE_ID } from './sphereLogic'

interface SphereBarProps {
  spheres: Sphere[]
  activeSphere: string
  disabled: boolean
  /**
   * A conversation is open: the bar starts folded into one line and can be unfolded by hand.
   * The parent remounts the bar (key) when this flips, so a new question always starts
   * unfolded and an opened conversation always starts folded.
   */
  collapsible: boolean
  onSphere: (sphereId: string) => void
  onShuffle: () => void
}

/** Question sphere chips above the table + the 🎲 shuffle button. Logic lives in sphereLogic.ts. */
export function SphereBar({ spheres, activeSphere, disabled, collapsible, onSphere, onShuffle }: SphereBarProps) {
  const [expanded, setExpanded] = useState(!collapsible)

  if (spheres.length === 0) return null

  const active = spheres.find((s) => s.id === activeSphere)
  const activeLabel = active ? `${active.emoji} ${active.title}` : '✨ Все'

  if (collapsible && !expanded) {
    return (
      <div className="sphere-bar sphere-bar-folded" aria-label="Сфера вопроса">
        <span className="sphere-bar-title">
          Сфера: <span className="sphere-folded-value">{activeLabel}</span>
        </span>
        <button
          type="button"
          className="btn sphere-fold-btn"
          onClick={() => setExpanded(true)}
          title="Показать сферы и «Перемешать»"
        >
          ▾ Развернуть
        </button>
      </div>
    )
  }

  return (
    <div className="sphere-bar" aria-label="Сфера вопроса">
      <div className="sphere-bar-head">
        <span className="sphere-bar-title">О чём вопрос? Подберу людей под сферу</span>
        <div className="sphere-bar-actions">
          <button
            type="button"
            className="btn shuffle-btn"
            onClick={onShuffle}
            disabled={disabled}
            title="Перемешать: первый раз меняются люди, дальше — и количество"
          >
            🎲 Перемешать
          </button>
          {collapsible && (
            <button
              type="button"
              className="btn sphere-fold-btn"
              onClick={() => setExpanded(false)}
              title="Свернуть сферы"
            >
              ▴
            </button>
          )}
        </div>
      </div>
      <div className="sphere-chips">
        <button
          type="button"
          className={`sphere-chip ${activeSphere === ALL_SPHERE_ID ? 'active' : ''}`}
          onClick={() => onSphere(ALL_SPHERE_ID)}
          disabled={disabled}
          title="Любые люди из всех сфер"
        >
          ✨ Все
        </button>
        {spheres.map((s) => (
          <button
            key={s.id}
            type="button"
            className={`sphere-chip ${activeSphere === s.id ? 'active' : ''}`}
            onClick={() => onSphere(s.id)}
            disabled={disabled}
            title={`${s.hint} · ${s.people.length} чел.`}
          >
            {s.emoji} {s.title}
          </button>
        ))}
      </div>
      {collapsible && (
        <div className="sphere-locked-hint">Стол этого совета уже собран — «🆕 Новый вопрос», чтобы собрать новый.</div>
      )}
    </div>
  )
}
