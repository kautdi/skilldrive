export interface Node {
  id: string
  parent_id: string | null
  name: string
  type: 'folder' | 'file'
  mime: string | null
  size: number
  color?: string | null
  starred: boolean
  created_at: string
  updated_at: string
  deleted_at: string | null
  etag?: string
  trash_root?: string
  sample?: string
}
export interface Account {
  name: string
  email: string
  quota: null
  used: number
  is_admin: boolean
  verified: boolean
  storage?: string
  verification_required?: boolean
}
export interface Upload {
  id: string
  parent_id: string | null
  name: string
  size: number
  status: string
  fingerprint: string
  chunk_size: number
  received: number[]
}
export type Page = 'home' | 'drive' | 'recent' | 'starred' | 'shared' | 'trash' | 'search' | 'settings' | 'admin'
export type Sort = 'name' | 'updated_at' | 'size'
export type ListResult = { items: Node[], path: Pick<Node, 'id' | 'name'>[], cursor: string | null }

export class ApiError extends Error {
  constructor(public status: number, message: string, public retryAfter = 0) { super(message) }
}

function csrf() {
  const value = document.cookie.split('; ').find(cookie => cookie.startsWith('XSRF-TOKEN='))?.slice(11)
  return value ? decodeURIComponent(value) : ''
}

export async function api<T>(path: string, init: RequestInit = {}, keepSession = true): Promise<T> {
  const method = init.method || 'GET'
  const headers = new Headers(init.headers)
  headers.set('Accept', 'application/json')
  if (!['GET', 'HEAD'].includes(method)) {
    if (!csrf()) await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' })
    headers.set('X-XSRF-TOKEN', csrf())
    if (typeof init.body === 'string') headers.set('Content-Type', 'application/json')
  }
  const response = await fetch('/api/v1' + path, { ...init, headers, credentials: 'same-origin' })
  if (response.status === 419 && keepSession) {
    await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' })
    return api(path, init, false)
  }
  if (!response.ok) {
    const failure = await response.json().catch(() => ({}))
    throw new ApiError(response.status, failure.message || 'HTTP ' + response.status, Number(response.headers.get('Retry-After')) || 0)
  }
  if (response.status === 204) return undefined as T
  return response.json()
}

export const json = (body: unknown, method = 'POST'): RequestInit => ({ method, body: JSON.stringify(body) })

function openDemoDb(): Promise<IDBDatabase> {
  return new Promise((resolve, reject) => {
    const request = indexedDB.open('clouddrive-demo', 1)
    request.onupgradeneeded = () => request.result.createObjectStore('files')
    request.onsuccess = () => resolve(request.result)
    request.onerror = () => reject(request.error)
  })
}
async function demoBlobAction<T>(mode: IDBTransactionMode, operation: (store: IDBObjectStore) => IDBRequest<T>): Promise<T> {
  const db = await openDemoDb()
  return new Promise((resolve, reject) => {
    const transaction = db.transaction('files', mode)
    const result = operation(transaction.objectStore('files'))
    transaction.oncomplete = () => { db.close(); resolve(result.result) }
    transaction.onabort = transaction.onerror = () => { db.close(); reject(transaction.error ?? result.error) }
  })
}
export const saveDemoBlob = (id: string, file: Blob) => demoBlobAction('readwrite', store => store.put(file, id))
export const readDemoBlob = (id: string) => demoBlobAction<Blob | undefined>('readonly', store => store.get(id))
export const deleteDemoBlob = (id: string) => demoBlobAction('readwrite', store => store.delete(id))

const folderSamples = [
  ['projects','Проекты','blue'],['documents','Документы','purple'],['media','Медиа','green'],['archive','Архив','orange'],
] as const
const fileSamples = [
  ['brand','Брендбук CloudDrive.pdf','application/pdf',1794,'brand.pdf',null,0],
  ['mood','Пейзаж.png','image/png',5127,'landscape.png',null,1],
  ['notes','Заметки к проекту.txt','text/plain',407,'notes.txt',null,2],
  ['plan','План релиза.csv','text/csv',251,'plan.csv',null,4],
  ['checklist','Чек-лист запуска.txt','text/plain',395,'checklist.txt','projects',5],
] as const
export function sampleNodes(): Node[] {
  const date = (day: number) => new Date(Date.now() - day * 86_400_000).toISOString()
  return [
    ...folderSamples.map(([id, name, color], index): Node => ({
      id, name, color, parent_id: null, type: 'folder', mime: null, size: 0, starred: index === 0,
      created_at: date(30 + index), updated_at: date(index + 4), deleted_at: null,
    })),
    ...fileSamples.map(([id, name, mime, size, sample, parent_id, days]): Node => ({
      id, name, mime, sample, parent_id, size, type: 'file', starred: id === 'brand',
      created_at: date(days + 7), updated_at: date(days), deleted_at: null,
    })),
  ]
}

export function demoNodes(): Node[] {
  try { const stored = localStorage.getItem('cd-demo-nodes'); if (stored) return JSON.parse(stored) } catch { /* start clean */ }
  const nodes = sampleNodes()
  localStorage.setItem('cd-demo-nodes', JSON.stringify(nodes))
  return nodes
}

export async function sha(blob: Blob): Promise<string> {
  const bytes = new Uint8Array(await crypto.subtle.digest('SHA-256', await blob.arrayBuffer()))
  return [...bytes].map(value => value.toString(16).padStart(2, '0')).join('')
}
export async function fingerprint(file: File, signal?: AbortSignal) {
  const digestList = [file.name, ':', String(file.size), ':']
  const length = 4 * 1024 * 1024
  for (let offset = 0; offset < file.size; offset += length) {
    signal?.throwIfAborted()
    digestList.push(await sha(file.slice(offset, offset + length)))
  }
  return sha(new Blob(digestList))
}
