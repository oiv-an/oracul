import { withKeysHeader } from './keys'
import type { AuthSession } from './types'

const API_BASE = import.meta.env.VITE_API_URL || ''
const SESSION_STORAGE_KEY = 'oracul_auth_session_v1'

export interface ApiResponse<T = unknown> {
  success: boolean
  data?: T
  error?: string
}

let cachedSession: AuthSession | null = null
let pendingLogin: Promise<AuthSession> | null = null

/**
 * Login failed: `required` = no valid Telegram identity (open the app via the bot),
 * `forbidden` = the account is not on the allowlist.
 */
export class AuthError extends Error {
  readonly kind: 'required' | 'forbidden'

  readonly local: boolean
  readonly bot: string
  constructor(message: string, kind: 'required' | 'forbidden', local=false, bot='') {
    super(message)
    this.kind = kind
    this.local=local
    this.bot=bot
  }
}

interface TelegramWebAppLike {
  initData?: string
  /** android | ios | tdesktop | macos | web | weba | webk | unigram | unknown */
  platform?: string
  ready?: () => void
  expand?: () => void
  openTelegramLink?: (url: string) => void
  /** Opens a link in the external browser (must run inside a user click). */
  openLink?: (url: string, options?: { try_instant_view?: boolean }) => void
}

/** Telegram WebApp object when the page runs inside Telegram (initData is empty in a normal browser). */
export function telegramWebApp(): TelegramWebAppLike | null {
  const tg = (window as unknown as { Telegram?: { WebApp?: TelegramWebAppLike } }).Telegram?.WebApp
  return tg ?? null
}

/** One-time login token from a `/login` link of the bot (`?login=<token>`); removed from the URL. */
function takeLoginToken(): string {
  try {
    const url = new URL(window.location.href)
    const token = url.searchParams.get('login') || ''
    if (token) {
      url.searchParams.delete('login')
      window.history.replaceState(null, '', url.pathname + url.search + url.hash)
    }
    return token
  } catch {
    return ''
  }
}

export async function login(password = ''): Promise<AuthSession> {
  const initData = telegramWebApp()?.initData || ''
  const loginToken = initData ? '' : takeLoginToken()

  const response = await fetch(`${API_BASE}/api/auth/init`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(password ? { password } : initData ? { init_data: initData } : loginToken ? { login_token: loginToken } : {}),
  })

  let json: ApiResponse<AuthSession> & { auth?: string; local?:boolean; bot?:string }
  try {
    json = (await response.json()) as ApiResponse<AuthSession> & { auth?: string; local?:boolean; bot?:string }
  } catch {
    throw new Error(`HTTP ${response.status}: сервер авторизации не ответил`)
  }
  if (!json.success || !json.data) {
    if (json.auth === 'forbidden' || response.status === 403) {
      throw new AuthError(json.error || 'Доступ закрыт', 'forbidden')
    }
    if (json.auth === 'required' || response.status === 401) {
      throw new AuthError(json.error || 'Нужен вход через Telegram', 'required',json.local,json.bot)
    }
    throw new Error(json.error || 'Failed to initialize session')
  }

  cachedSession = json.data
  try {
    localStorage.setItem(SESSION_STORAGE_KEY, JSON.stringify(json.data))
  } catch {
    // Ignore storage write issues
  }

  return json.data
}

export async function ensureAuthSession(): Promise<AuthSession> {
  if (cachedSession) {
    return cachedSession
  }

  // A fresh one-time link always wins over an old stored session
  const hasLoginLink = new URLSearchParams(window.location.search).has('login')
  if (!hasLoginLink) {
    try {
      const raw = localStorage.getItem(SESSION_STORAGE_KEY)
      if (raw) {
        const parsed = JSON.parse(raw) as AuthSession
        if (parsed.user_id && parsed.token && parsed.user_id.startsWith('tg_')) {
          cachedSession = parsed
          return parsed
        }
      }
    } catch {
      // Ignore storage read issues
    }
  }

  if (!pendingLogin) {
    pendingLogin = login().finally(() => {
      pendingLogin = null
    })
  }
  return pendingLogin
}

export function clearAuthSession(): void {
  cachedSession = null
  try {
    localStorage.removeItem(SESSION_STORAGE_KEY)
  } catch {
    // Ignore
  }
}

/**
 * Every failed call is retried 3 times (network glitches, provider hiccups, PHP timeouts).
 * Validation errors (400/401/402/403/404) are final and never retried.
 */
export const MAX_RETRIES = 3

export interface RetryOptions {
  /** Called before every retry; attempt is 1..MAX_RETRIES. */
  onRetry?: (attempt: number, maxRetries: number, reason: string) => void
  /** Return true to stop retrying (e.g. the user pressed Stop). */
  shouldStop?: () => boolean
  /** First backoff pause; doubles on every retry. Default 1500 ms. */
  baseDelayMs?: number
}

/** A failure worth retrying: network error, HTTP 5xx / 408 / 429, broken or empty body. */
class RetryableError extends Error {}

function isRetryableStatus(status: number): boolean {
  return status === 408 || status === 425 || status === 429 || status >= 500
}

function shortReason(err: unknown): string {
  const raw = err instanceof Error ? err.message : String(err)
  const line = raw.split('\n')[0].trim()
  if (/failed to fetch|networkerror|load failed|network/i.test(line)) return 'сетевая ошибка'
  return line.slice(0, 140) || 'неизвестная ошибка'
}

async function withRetries<T>(task: () => Promise<T>, opts: RetryOptions = {}): Promise<T> {
  for (let attempt = 0; ; attempt++) {
    try {
      return await task()
    } catch (err) {
      // fetch() rejects with TypeError on network failures
      const retryable = err instanceof RetryableError || err instanceof TypeError
      if (!retryable || attempt >= MAX_RETRIES || opts.shouldStop?.()) {
        if (retryable && attempt > 0) {
          const finalErr = new Error(`${shortReason(err)} (после ${attempt} повторов)`)
          ;(finalErr as Error & { cause?: unknown }).cause = err
          throw finalErr
        }
        throw err
      }
      const next = attempt + 1
      opts.onRetry?.(next, MAX_RETRIES, shortReason(err))
      // Backoff: base, 2x base, 4x base (default ~1.5 s, 3 s, 6 s)
      const base = opts.baseDelayMs ?? 1500
      await new Promise((r) => setTimeout(r, base * 2 ** attempt + Math.random() * 400))
      if (opts.shouldStop?.()) throw err
    }
  }
}

async function readErrorText(response: Response): Promise<string> {
  try {
    const text = await response.text()
    try {
      const parsed = JSON.parse(text) as { error?: string }
      if (parsed.error) return parsed.error
    } catch {
      // Not JSON (e.g. a PHP fatal error page)
    }
    const plain = text.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim()
    return plain ? `HTTP ${response.status}: ${plain.slice(0, 160)}` : `HTTP ${response.status}`
  } catch {
    return `HTTP ${response.status}`
  }
}

async function postJsonOnce<T>(
  url: string,
  body: Record<string, unknown>,
  authRetried = false
): Promise<ApiResponse<T>> {
  const session = await ensureAuthSession()

  const response = await fetch(`${API_BASE}${url}`, {
    method: 'POST',
    // The user's own keys (public install) ride along; the server keeps them in memory only
    headers: withKeysHeader({
      'Content-Type': 'application/json',
    }),
    body: JSON.stringify({
      ...body,
      user_id: session.user_id,
      token: session.token,
    }),
  })

  if (response.status === 401 && !authRetried) {
    clearAuthSession()
    return postJsonOnce<T>(url, body, true)
  }
  if (response.status === 401 || response.status === 403) {
    const text = await readErrorText(response)
    if (response.status === 401) clearAuthSession()
    throw new AuthError(text, response.status === 403 ? 'forbidden' : 'required')
  }

  if (isRetryableStatus(response.status)) {
    throw new RetryableError(await readErrorText(response))
  }

  let json: ApiResponse<T>
  try {
    json = (await response.json()) as ApiResponse<T>
  } catch {
    // Truncated / non-JSON body: the request most likely died mid-way
    throw new RetryableError(`HTTP ${response.status}: ответ сервера оборван`)
  }
  return json
}

/**
 * POST to the backend with automatic retries (3x) on network errors, 5xx, 429 and broken bodies.
 * Non-retryable API errors (e.g. 400) come back as `{ success: false, error }`.
 * Throws after the last failed retry.
 */
export async function apiCall<T = unknown>(
  url: string,
  body: Record<string, unknown> = {},
  opts: RetryOptions = {}
): Promise<ApiResponse<T>> {
  return withRetries(() => postJsonOnce<T>(url, body), opts)
}

/** Same as apiCall but returns `data` or throws the API error text. */
export async function apiData<T>(url: string, body: Record<string, unknown> = {}, opts: RetryOptions = {}): Promise<T> {
  const res = await apiCall<T>(url, body, opts)
  if (!res.success || res.data === undefined) {
    throw new Error(res.error || 'Ошибка сервера')
  }
  return res.data
}

async function requestTts(text: string, voiceId: string, cacheOnly: boolean): Promise<Response> {
  const session = await ensureAuthSession()

  return fetch(`${API_BASE}/api/council/tts`, {
    method: 'POST',
    headers: withKeysHeader({
      'Content-Type': 'application/json',
    }),
    body: JSON.stringify({
      text,
      voice_id: voiceId,
      cache_only: cacheOnly,
      user_id: session.user_id,
      token: session.token,
    }),
  })
}

/**
 * Returns an already generated clip from the backend disk cache, or null when it was never voiced.
 * Never triggers a paid TTS generation.
 */
export async function fetchCachedTtsAudioBlob(text: string, voiceId: string): Promise<Blob | null> {
  const response = await requestTts(text, voiceId, true)
  if (!response.ok) return null
  const blob = await response.blob()
  return blob.size > 0 ? blob : null
}

/**
 * Generates a clip (or returns the cached one) with 3 automatic retries on failures.
 * TTS upstream answers 429 while another long clip is generating, so the default pause is longer.
 */
export async function fetchTtsAudioBlob(
  text: string,
  voiceId: string,
  opts: RetryOptions = {}
): Promise<Blob> {
  return withRetries(async () => {
    const response = await requestTts(text, voiceId, false)

    if (!response.ok) {
      const errText = await readErrorText(response)
      if (isRetryableStatus(response.status)) throw new RetryableError(errText)
      throw new Error(errText)
    }

    const contentType = response.headers.get('content-type') || ''
    const blob = await response.blob()
    if (blob.size === 0 || !contentType.includes('audio')) {
      throw new RetryableError('пустой или битый аудиофайл')
    }
    return blob
  }, { baseDelayMs: 2500, ...opts })
}

export async function uploadVoiceForStt(audioBlob: Blob, filename = 'voice.webm'): Promise<string> {
  const session = await ensureAuthSession()
  const form = new FormData()
  form.append('user_id', session.user_id)
  form.append('token', session.token)
  form.append('file', audioBlob, filename)

  const response = await fetch(`${API_BASE}/api/council/stt`, {
    method: 'POST',
    headers: withKeysHeader(),
    body: form,
  })

  const json = (await response.json()) as ApiResponse<{ text: string }>
  if (!json.success || !json.data) {
    throw new Error(json.error || 'Не удалось распознать голос')
  }

  return json.data.text
}
