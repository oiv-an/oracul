import { apiData } from './client'
import type { BillingSummary, MessageCost } from './types'

/** «💰 Расходы»: balance + spending today / month / all time. */
export async function getBillingSummary(): Promise<BillingSummary> {
  return apiData('/api/billing/summary')
}

/** $0.0040 / $0.012 / $1.25 — more digits for small amounts so a cheap speech is not «$0.00». */
export function formatUsd(usd: number): string {
  const abs = Math.abs(usd)
  const digits = abs >= 1 ? 2 : abs >= 0.01 ? 3 : 4
  return (usd < 0 ? '−' : '') + '$' + abs.toFixed(digits)
}

/** 1820 → «1 820» */
export function formatTokens(n: number): string {
  return Math.round(n).toLocaleString('ru-RU').replace(/\u00a0/g, ' ')
}

/** One line under a speech: «~$0.0040 · 4 783 ток. · 🔊 1 200 симв.» */
export function describeCost(cost: MessageCost): string {
  const parts = ['~' + formatUsd(cost.usd)]
  const tokens = cost.tokens_in + cost.tokens_out
  if (tokens > 0) parts.push(`${formatTokens(tokens)} ток.`)
  if (cost.tts_chars > 0) parts.push(`🔊 ${formatTokens(cost.tts_chars)} симв.`)
  if (cost.stt_seconds > 0) parts.push(`🎙 ${Math.max(1, Math.round(cost.stt_seconds))} с`)
  if (cost.searches > 0) parts.push(`🌐 ${cost.searches}`)
  return parts.join(' · ')
}

/** Tooltip with the full breakdown. */
export function costTitle(cost: MessageCost): string {
  const lines = [`Стоимость: ${formatUsd(cost.usd)}`]
  if (cost.tokens_in + cost.tokens_out > 0) {
    lines.push(`Токены: вход ${formatTokens(cost.tokens_in)}, выход ${formatTokens(cost.tokens_out)}`)
  }
  if (cost.tts_chars > 0) lines.push(`Озвучка: ${formatTokens(cost.tts_chars)} символов`)
  if (cost.stt_seconds > 0) lines.push(`Распознавание голоса: ${cost.stt_seconds.toFixed(1)} с`)
  if (cost.searches > 0) lines.push(`Поиск в интернете: ${cost.searches} запр.`)
  return lines.join('\n')
}
