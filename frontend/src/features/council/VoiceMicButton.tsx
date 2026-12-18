import { useState, useRef } from 'react'
import { uploadVoiceForStt } from '../../shared/api/client'

interface VoiceMicButtonProps {
  disabled?: boolean
  onTranscribed: (text: string) => void
  onError: (msg: string) => void
}

export function VoiceMicButton({ disabled, onTranscribed, onError }: VoiceMicButtonProps) {
  const [recording, setRecording] = useState(false)
  const [transcribing, setTranscribing] = useState(false)
  const mediaRecorderRef = useRef<MediaRecorder | null>(null)
  const chunksRef = useRef<BlobPart[]>([])

  async function toggleRecording() {
    if (transcribing || disabled) return

    if (recording && mediaRecorderRef.current) {
      mediaRecorderRef.current.stop()
      setRecording(false)
      return
    }

    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true })
      const preferredMime = MediaRecorder.isTypeSupported('audio/webm;codecs=opus')
        ? 'audio/webm;codecs=opus'
        : MediaRecorder.isTypeSupported('audio/mp4')
          ? 'audio/mp4'
          : ''

      const recorder = preferredMime
        ? new MediaRecorder(stream, { mimeType: preferredMime })
        : new MediaRecorder(stream)

      chunksRef.current = []

      recorder.ondataavailable = (ev) => {
        if (ev.data.size > 0) {
          chunksRef.current.push(ev.data)
        }
      }

      recorder.onstop = async () => {
        stream.getTracks().forEach((t) => t.stop())
        const mime = recorder.mimeType || 'audio/webm'
        const ext = mime.includes('mp4') ? 'm4a' : 'webm'
        const blob = new Blob(chunksRef.current, { type: mime })

        if (blob.size < 400) {
          return
        }

        setTranscribing(true)
        try {
          const text = await uploadVoiceForStt(blob, `voice.${ext}`)
          if (text.trim()) {
            onTranscribed(text.trim())
          }
        } catch (err) {
          onError(err instanceof Error ? err.message : 'Ошибка распознавания голоса')
        } finally {
          setTranscribing(false)
        }
      }

      mediaRecorderRef.current = recorder
      recorder.start()
      setRecording(true)
    } catch {
      onError('Нет доступа к микрофону в браузере')
    }
  }

  return (
    <button
      type="button"
      className={`mic-btn ${recording ? 'recording' : ''}`}
      onClick={() => void toggleRecording()}
      disabled={disabled || transcribing}
      title={recording ? 'Остановить запись' : 'Надиктовать идею голосом'}
    >
      <span>{transcribing ? '⏳' : recording ? '⏹' : '🎙'}</span>
      <span className="mic-label">
        {transcribing ? 'Текст...' : recording ? 'Стоп' : 'Голос'}
      </span>
    </button>
  )
}
