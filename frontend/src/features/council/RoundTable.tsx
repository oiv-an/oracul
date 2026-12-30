import type { CSSProperties } from 'react'
import type { CouncilSeat, SeatStatus } from '../../shared/api/types'

interface RoundTableProps {
  seats: CouncilSeat[]
  seatStatuses: Record<string, SeatStatus>
  phaseTitle: string
  centerPrompt: string
  onSelectSeat: (index: number) => void
}

export function RoundTable({
  seats,
  seatStatuses,
  phaseTitle,
  centerPrompt,
  onSelectSeat,
}: RoundTableProps) {
  const total = seats.length
  const radiusPct = 40

  return (
    <div className="table-stage">
      {/* Subtle schematic connection spokes */}
      <svg
        viewBox="0 0 100 100"
        style={{ position: 'absolute', inset: 0, width: '100%', height: '100%', pointerEvents: 'none' }}
      >
        {seats.map((seat, index) => {
          const angle = -Math.PI / 2 + (index * 2 * Math.PI) / total
          const x = 50 + radiusPct * Math.cos(angle)
          const y = 50 + radiusPct * Math.sin(angle)
          const st = seatStatuses[seat.seat_id] || 'idle'
          const active = st === 'thinking' || st === 'speaking'
          const hand = st === 'hand'

          return (
            <line
              key={seat.seat_id}
              x1="50"
              y1="50"
              x2={x}
              y2={y}
              stroke={active ? seat.persona.color : hand ? '#f59e0b' : '#1e293b'}
              strokeWidth={active ? '0.9' : hand ? '0.7' : '0.45'}
              strokeDasharray={active ? undefined : '1.6 1.6'}
            />
          )
        })}
      </svg>

      {/* Center Schematic Table Circle */}
      <div className="table-ring">
        <div className="table-phase-badge">{phaseTitle}</div>
        <div className="table-center-text">
          {centerPrompt || 'Посади личностей за стол, назначь модели и задай вопрос'}
        </div>
      </div>

      {/* Seat Circles around the Table */}
      {seats.map((seat, index) => {
        const angle = -Math.PI / 2 + (index * 2 * Math.PI) / total
        const leftPct = 50 + radiusPct * Math.cos(angle)
        const topPct = 50 + radiusPct * Math.sin(angle)
        const status = seatStatuses[seat.seat_id] || 'idle'

        const statusIcons: Partial<Record<SeatStatus, string>> = {
          thinking: '🌐',
          speaking: '🔊',
          done: '✓',
          error: '!',
          bidding: '…',
          hand: '✋',
          waiting: '⏳',
          passed: '🤐',
        }
        const statusIcon = statusIcons[status] ?? ''

        const customStyle = {
          left: `${leftPct}%`,
          top: `${topPct}%`,
          '--seat-color': seat.persona.color,
        } as CSSProperties

        return (
          <div
            key={seat.seat_id}
            className={`seat-node ${status}`}
            style={customStyle}
            onClick={() => onSelectSeat(index)}
            title={`${seat.persona.name} (${seat.model}${seat.reasoning_effort ? ` · 🧠 ${seat.reasoning_effort}` : ''}) — нажмите, чтобы сменить гостя`}
          >
            <div className="seat-circle">
              <span>{seat.persona.initials}</span>
              {statusIcon && <span className="seat-status-dot">{statusIcon}</span>}
            </div>
            <div className="seat-name">{seat.persona.name}</div>
            <div className="seat-model-tag">
              {seat.model}
              {seat.reasoning_effort ? ` · 🧠 ${seat.reasoning_effort}` : ''}
            </div>
          </div>
        )
      })}
    </div>
  )
}
