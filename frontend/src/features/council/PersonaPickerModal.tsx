import { useState } from 'react'
import { apiCall } from '../../shared/api/client'
import type { Persona } from '../../shared/api/types'

interface PersonaPickerModalProps {
  seatIndex: number
  currentPersonaId: string
  presets: Persona[]
  customPersonas: Persona[]
  helperModel: string
  onPick: (persona: Persona, isNewCustom?: boolean) => void
  onClose: () => void
}

export function PersonaPickerModal({
  seatIndex,
  currentPersonaId,
  presets,
  customPersonas,
  helperModel,
  onPick,
  onClose,
}: PersonaPickerModalProps) {
  const [customQuery, setCustomQuery] = useState('')
  const [building, setBuilding] = useState(false)
  const [error, setError] = useState('')
  const [activeCategory, setActiveCategory] = useState<string>('Все')
  const [search, setSearch] = useState('')

  const allPersonas = [...customPersonas, ...presets]
  const categories = ['Все', ...Array.from(new Set(allPersonas.map((p) => p.category)))]

  const needle = search.trim().toLowerCase()
  const filtered = allPersonas.filter(
    (p) =>
      (activeCategory === 'Все' || p.category === activeCategory) &&
      (needle === '' ||
        `${p.name} ${p.era} ${p.tagline} ${p.category}`.toLowerCase().includes(needle)),
  )

  async function handleBuildCustom() {
    const trimmed = customQuery.trim()
    if (!trimmed || building) return

    setBuilding(true)
    setError('')
    try {
      const res = await apiCall<{ persona: Persona }>('/api/council/persona/generate', {
        name: trimmed,
        model: helperModel,
      })
      if (!res.success || !res.data?.persona) {
        throw new Error(res.error || 'Не удалось собрать профиль личности')
      }
      onPick(res.data.persona, true)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Ошибка генерации гостя')
    } finally {
      setBuilding(false)
    }
  }

  return (
    <div className="modal-backdrop" onClick={onClose}>
      <div className="modal-window" onClick={(e) => e.stopPropagation()}>
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
          <div>
            <div style={{ fontSize: '16px', fontWeight: 800 }}>
              Кресло #{seatIndex + 1} — Выбор личности
            </div>
            <div style={{ fontSize: '12px', color: 'var(--text-muted)' }}>
              Выбери из пресетов или позови любого реального/исторического человека через веб-поиск
            </div>
          </div>
          <button type="button" className="btn" onClick={onClose}>
            ✕
          </button>
        </div>

        {/* Invite Anyone via Live Search */}
        <div className="custom-guest-box">
          <div style={{ fontSize: '12.5px', fontWeight: 700, color: '#c7d2fe' }}>
            ✨ Позвать любого человека за стол (ИИ сам найдёт биографию, взгляды и манеру речи)
          </div>
          <div className="custom-guest-row">
            <input
              type="text"
              className="text-field"
              placeholder="Например: Нассим Талеб, Сергей Королёв, Олег Тиньков, Сенека..."
              value={customQuery}
              onChange={(e) => setCustomQuery(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === 'Enter') {
                  e.preventDefault()
                  void handleBuildCustom()
                }
              }}
              disabled={building}
            />
            <button
              type="button"
              className="btn btn-primary"
              onClick={() => void handleBuildCustom()}
              disabled={building || !customQuery.trim()}
            >
              {building ? 'Ищу в сети...' : 'Позвать'}
            </button>
          </div>
          {error && <div className="error-banner">{error}</div>}
        </div>

        {/* Name search over presets */}
        <input
          type="search"
          className="text-field"
          placeholder={`🔎 Поиск среди ${allPersonas.length} личностей: имя, эпоха, идея...`}
          value={search}
          onChange={(e) => setSearch(e.target.value)}
        />

        {/* Category Filter */}
        <div style={{ display: 'flex', flexWrap: 'wrap', gap: '6px' }}>
          {categories.map((cat) => (
            <button
              key={cat}
              type="button"
              className={`toggle-pill ${activeCategory === cat ? 'active' : ''}`}
              onClick={() => setActiveCategory(cat)}
            >
              {cat}
            </button>
          ))}
        </div>

        {filtered.length === 0 && (
          <div className="empty-hint">
            Никого не нашлось — позови этого человека через поле «✨ Позвать любого» выше.
          </div>
        )}

        {/* Presets Grid */}
        <div className="preset-grid">
          {filtered.map((p) => {
            const isSelected = p.id === currentPersonaId
            return (
              <div
                key={p.id}
                className="preset-card"
                style={{
                  borderColor: isSelected ? p.color : undefined,
                }}
                onClick={() => onPick(p, false)}
              >
                <div style={{ display: 'flex', alignItems: 'center', gap: '8px' }}>
                  <div
                    style={{
                      width: '30px',
                      height: '30px',
                      borderRadius: '50%',
                      border: `2px solid ${p.color}`,
                      display: 'grid',
                      placeItems: 'center',
                      fontWeight: 800,
                      fontSize: '11px',
                      flexShrink: 0,
                    }}
                  >
                    {p.initials}
                  </div>
                  <div style={{ minWidth: 0 }}>
                    <div style={{ fontWeight: 700, fontSize: '13.5px' }}>{p.name}</div>
                    <div style={{ fontSize: '10.5px', color: 'var(--text-muted)' }}>{p.era}</div>
                  </div>
                </div>
                <div style={{ fontSize: '12px', color: '#cbd5e1', lineHeight: 1.4 }}>{p.tagline}</div>
              </div>
            )
          })}
        </div>
      </div>
    </div>
  )
}
