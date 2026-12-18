import { useCallback, useEffect, useRef, useState } from 'react'
import { apiData, telegramWebApp } from '../../shared/api/client'

/**
 * "Open in browser" offer for the Telegram WebApp: desktop Telegram → a bar at the top,
 * mobile → a button at the very bottom.
 *
 * The external browser has no Telegram initData, so the link carries a one-time login token
 * (`/?login=<token>`, 15 min). The link is fetched in advance and refreshed before it expires,
 * because `openLink` must be called synchronously inside the click.
 * Browser-mode keys are not transferred: they stay in the browser where they were entered.
 */

type Placement = 'top' | 'bottom'

const MOBILE_PLATFORMS = new Set(['android', 'android_x', 'ios'])
const REFRESH_BEFORE_MS = 60_000
const DISMISS_KEY = 'oracul_open_in_browser_hidden_v1'

interface BrowserLink {
  url: string
  expires_in: number
}

/** Where to show the offer, or null outside the Telegram WebApp (a normal browser). */
function detectPlacement(): Placement | null {
  const tg = telegramWebApp()
  if (!tg?.initData) return null
  const platform = (tg.platform || '').toLowerCase()
  if (MOBILE_PLATFORMS.has(platform)) return 'bottom'
  if (platform && platform !== 'unknown') return 'top'
  // Unknown platform: decide by the screen
  return window.matchMedia('(pointer: coarse)').matches ? 'bottom' : 'top'
}

/**
 * Mount it in both spots: it renders only where it belongs on this device
 * (desktop Telegram → `top`, mobile → `bottom`) and never in a normal browser.
 */
export function OpenInBrowser({ placement }: { placement: Placement }) {
  const [detected] = useState<Placement | null>(() => detectPlacement())
  if (detected !== placement) return null
  return <OpenInBrowserOffer placement={placement} />
}

function OpenInBrowserOffer({ placement }: { placement: Placement }) {
  const [url, setUrl] = useState('')
  const [error, setError] = useState('')
  const [hidden, setHidden] = useState(() => {
    try {
      return sessionStorage.getItem(DISMISS_KEY) === '1'
    } catch {
      return false
    }
  })
  // Bumping the nonce fetches a new link (first load, after a click, before expiry, on retry)
  const [nonce, setNonce] = useState(0)
  const refresh = useCallback(() => setNonce((n) => n + 1), [])

  useEffect(() => {
    if (hidden) return
    let cancelled = false
    let timer: number | null = null
    apiData<BrowserLink>('/api/auth/browser-link')
      .then((link) => {
        if (cancelled) return
        setUrl(link.url)
        setError('')
        const ttlMs = Math.max(30_000, link.expires_in * 1000 - REFRESH_BEFORE_MS)
        timer = window.setTimeout(() => setNonce((n) => n + 1), ttlMs)
      })
      .catch((err: unknown) => {
        if (cancelled) return
        setUrl('')
        setError(err instanceof Error ? err.message : 'не удалось получить ссылку')
      })
    return () => {
      cancelled = true
      if (timer !== null) window.clearTimeout(timer)
    }
  }, [hidden, nonce])

  // Single-use token: never hand the same link out twice
  const usedRef = useRef('')

  if (hidden) return null

  const open = () => {
    if (!url || usedRef.current === url) {
      refresh()
      return
    }
    usedRef.current = url
    const target = url
    const tg = telegramWebApp()
    if (tg?.openLink) tg.openLink(target)
    else window.open(target, '_blank', 'noopener')
    setUrl('')
    refresh()
  }

  const dismiss = () => {
    setHidden(true)
    try {
      sessionStorage.setItem(DISMISS_KEY, '1')
    } catch {
      // Ignore
    }
  }

  const label = url ? '🌐 Открыть в браузере' : error ? '🔄 Повторить' : '⏳ Готовлю ссылку…'

  if (placement === 'top') {
    return (
      <div className="open-in-browser open-in-browser-top">
        <span className="open-in-browser-text">
          На компьютере удобнее в браузере: шире экран, тот же аккаунт и та же история.
        </span>
        <button type="button" className="btn btn-primary" onClick={open}>
          {label}
        </button>
        <button type="button" className="btn open-in-browser-close" onClick={dismiss} title="Скрыть">
          ✕
        </button>
      </div>
    )
  }

  return (
    <div className="open-in-browser open-in-browser-bottom">
      <button type="button" className="btn btn-primary open-in-browser-main" onClick={open}>
        {label}
      </button>
      <span className="open-in-browser-text">Тот же аккаунт и история. Ссылка одноразовая.</span>
    </div>
  )
}
