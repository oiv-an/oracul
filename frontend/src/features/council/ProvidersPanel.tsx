import { useEffect, useState } from 'react'
import { apiData, login } from '../../shared/api/client'
import { endpoints, loadOwnKeys, saveOwnKeys, STT_DEFAULT, type OwnKeys, type Provider } from '../../shared/api/keys'

export function Login() {
  const [error,setError] = useState('')
  return <main className="oracul-shell"><form className="panel empty-hint" onSubmit={async e=>{
    e.preventDefault()
    try { await login(String(new FormData(e.currentTarget).get('password'))); location.reload() }
    catch { setError('Не удалось войти. Проверьте пароль.') }
  }}>
    <h2>Оракул · Вход</h2>
    <input className="text-field" required name="password" type="password" placeholder="Пароль владельца" autoComplete="current-password" />
    <button className="btn btn-primary">Войти</button><p role="alert">{error}</p>
  </form></main>
}

function localConfig(): OwnKeys {
  const {llm,...config} = loadOwnKeys() ?? {}
  return llm ? {...config,providers:[{...llm,id:'legacy',name:'Legacy'}]} : config
}

export function ProvidersPanel({browser,onSaved,onClose}:{browser:boolean;onSaved:()=>void;onClose:()=>void}) {
  const [config,set] = useState<OwnKeys|null>(()=>browser ? localConfig() : null)
  const [note,status] = useState('')
  const [busy,lock] = useState(false)
  useEffect(()=>{
    if (!browser) void apiData<OwnKeys>('/api/providers/get').then(set).catch(e=>status(e.message))
  },[browser])
  if (!config) return <div className="panel">{note || 'Загрузка настроек…'} <button onClick={onClose}>Закрыть</button></div>
  const rows=config.providers ?? []
  const patch=(changes:Partial<OwnKeys>)=>set({...config,...changes})
  const change=(p:Provider,values:Partial<Provider>)=>patch({providers:rows.map(r=>r.id===p.id?{...r,...values}:r)})
  async function submit(test?:Provider) {
    if (!config) return
    lock(true);status('')
    try {
      if (test) {
        const result=await apiData<{count:number}>('/api/providers/test',{config:{providers:[test]}})
        status(`Каталог ${test.name}: ${result.count} моделей`)
      } else {
        if (browser) {
          if (rows.some(p=>!p.key || !p.base.startsWith('https://'))) throw Error('Введите ключ и HTTPS-адрес для каждого провайдера')
          if (new TextEncoder().encode(JSON.stringify(config)).length>5500) throw Error('Сократите списки моделей')
          await apiData('/api/providers/validate',{config})
          saveOwnKeys(config)
        } else await apiData('/api/providers/save',{config})
        onSaved();onClose()
      }
    } catch (e) {status(e instanceof Error?e.message:'Ошибка сохранения')}
    finally {lock(false)}
  }
  return <section className="panel keys-panel">
    <div className="keys-head"><h2>Провайдеры</h2><button className="btn" onClick={onClose}>Закрыть</button></div>
    <p className="keys-notice">{browser?'Ключи хранятся в этом браузере и передаются серверу с запросами. Для продолжения обсуждения держите страницу открытой.':'Ключи шифруются на вашем сервере. Пустое поле оставляет сохранённый ключ для того же адреса.'}</p>
    {rows.map(p=><div key={p.id} className="keys-block">
      <label className="keys-field">Название<input className="text-field" value={p.name} onChange={e=>change(p,{name:e.target.value})}/></label>
      <label className="keys-field">OpenAI-совместимый URL<input className="text-field" value={p.base} onChange={e=>change(p,{base:e.target.value,key:''})}/></label>
      <label className="keys-field">API-ключ<input className="text-field" autoComplete="off" type="password" value={p.key} onChange={e=>change(p,{key:e.target.value})}/></label>
      <label className="keys-field">Модели · по одной в строке или пусто для автозагрузки<textarea className="text-field" value={p.models.join('\n')} onChange={e=>change(p,{models:e.target.value.split('\n')})} onBlur={()=>change(p,{models:p.models.map(m=>m.trim()).filter(Boolean)})}/></label>
      <button className="btn" disabled={busy} onClick={()=>void submit(p)}>Проверить каталог</button>
      <button className="btn" onClick={()=>patch({providers:rows.filter(r=>r!==p)})}>Удалить</button>
    </div>)}
    <div className="keys-presets">{Object.entries({...endpoints,'Свой URL':''}).map(([name,base])=><button key={name} className="toggle-pill" disabled={rows.length>=10} onClick={()=>patch({providers:[...rows,{name,base,key:'',models:[],id:crypto.getRandomValues(new Uint32Array(3)).join('-')}]})}>+ {name}</button>)}</div>
    <h3>Дополнительно</h3>
    {(['tts','stt','exa','parallel'] as const).map(k=>{
      const entry=config[k]
      const value=typeof entry==='string'?entry:entry?.key
      return <div key={k} className="keys-block"><label className="keys-field">{{tts:'ElevenLabs · озвучка',stt:'Groq · распознавание',exa:'Exa',parallel:'Parallel'}[k]}
        <input type="password" autoComplete="off" className="text-field" placeholder={entry===undefined?'API-ключ':'Сохранён · введите для замены'} value={value??''} onChange={e=>{
          const key=e.target.value
          patch({[k]:k==='tts'?{key}:k==='stt'?{...STT_DEFAULT,...config.stt,key}:key})
        }}/></label>
        {entry!==undefined && <button className="btn" onClick={()=>patch({[k]:undefined})}>Удалить</button>}
      </div>
    })}
    <button className="btn btn-primary" disabled={busy} onClick={()=>void submit()}>Сохранить</button><p role="status">{note}</p>
  </section>
}
