<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import {
  Activity, ArrowDownToLine, ArrowLeft, ArrowRight, ArrowUpDown, Check, ChevronDown, ChevronRight, ChevronUp,
  Cloud, CloudUpload, Ellipsis, ExternalLink, File, FileImage, FileSpreadsheet, FileText, Folder, FolderOpen, FolderPlus,
  HardDrive, House, Info, LayoutGrid, Link2, List, LoaderCircle, LockKeyhole, Menu, Music2, PanelRight, Pause,
  Play, Plus, RotateCcw, Search, Settings, ShieldCheck, SlidersHorizontal, Star, Trash2, Users, X, Clock3, Film,
} from 'lucide-vue-next'
import { ApiError, api, json, demoNodes, saveDemoBlob, readDemoBlob, deleteDemoBlob, fingerprint, sha } from '~/lib/drive'
import type { Account, ListResult, Node, Page, Sort, Upload } from '~/lib/drive'
import { useWorkspace } from '~/stores/workspace'

const route = useRoute()
const router = useRouter()
const state = useWorkspace()
const { t, locale } = useI18n()
const nav = [
  { id: 'home', icon: House, path: '/home' }, { id: 'drive', icon: HardDrive, path: '/drive' },
  { id: 'recent', icon: Clock3, path: '/recent' }, { id: 'starred', icon: Star, path: '/starred' },
  { id: 'shared', icon: Users, path: '/shared' }, { id: 'trash', icon: Trash2, path: '/trash' },
] as const
const segment = computed(() => route.path.split('/').filter(Boolean))
const page = computed<Page>(() => {
  if (segment.value[0] === 'drive' || segment.value[0] === 'preview' || !segment.value[0]) return 'drive'
  return segment.value[0] as Page
})
const authMode = computed(() => ['login','register','forgot','reset-password'].includes(segment.value[0] || '') ? segment.value[0] : null)
const publicToken = computed(() => segment.value[0] === 's' ? segment.value[1] : null)
const previewId = computed(() => segment.value[0] === 'preview' ? segment.value[1] : null)
const folderId = computed(() => segment.value[0] === 'drive' && segment.value[1] === 'folder' ? segment.value[2] || null : null)
const knownPage = computed(() => ['home','drive','recent','starred','shared','trash','search','settings','admin'].includes(page.value))
const isDirectory = computed(() => page.value === 'home' || page.value === 'drive')
const selectedIds = ref<string[]>([])
const selected = computed(() => state.nodes.find(item => item.id === selectedIds.value[0]))
const breadcrumbs = ref<Pick<Node,'id'|'name'>[]>([])
const cursor = ref<string|null>(null)
const searchText = ref('')
const displayTitle = computed(() => t(page.value === 'search' ? 'search' : page.value))
const sort = ref<Sort>('updated_at')
const direction = ref<'asc'|'desc'>('desc')
const filter = ref('all')
const error = ref('')
const loading = ref(true)
const initialized = ref(false)
const accountUnavailable = ref(false)
const offline = ref(false)
const notice = ref('')
let noticeTimer: ReturnType<typeof setTimeout>
const storageUsed = computed(() => state.demo ? demoItems.value.filter(item => !item.sample).reduce((sum, item) => sum + item.size, 0) : state.account?.used || 0)
const demoItems = ref<Node[]>([])
const folders = computed(() => state.nodes.filter(item => item.type === 'folder'))
const files = computed(() => state.nodes.filter(item => item.type === 'file'))
const split = computed(() => isDirectory.value && filter.value === 'all')
const accountForm = reactive({ name: '', email: '', password: '' })
const accountStatus = ref('')
const accountBusy = ref(false)
const verifyRequired = computed(() => !!state.account?.verification_required && !state.account.verified)
const showSidebar = ref(false)
const showTransfers = ref(false)
const dragDepth = ref(0)
const searchInput = ref<HTMLInputElement>()
const fileInput = ref<HTMLInputElement>()
const folderInput = ref<HTMLInputElement>()
const originalInput = ref<HTMLInputElement>()
const originalFor = ref<Transfer>()
const mediaQuery = ref<MediaQueryList>()
const tiny = ref(false)

type Transfer = { key: string, name: string, progress: number, state: 'queued'|'running'|'paused'|'error'|'done'|'degraded'|'cancelling', file?: File, upload?: Upload, error?: string, parent: string | null, speed?: number }
const transfers = ref<Transfer[]>([])
const activeCount = computed(() => transfers.value.filter(item => ['queued','running','paused','error','cancelling'].includes(item.state)).length)
const adminData = ref<{ providers: Record<string,string>, users: number, logical_bytes: number, physical_bytes: number, pending: number, degraded: number, cleanup: number, audit: { id: number, action: string, created_at: string }[] }>()
const publicData = ref<{ name?: string, size?: number, downloadable?: boolean, locked: boolean }>()
const publicPassword = ref('')
const preview = ref<Node>()
const previewUrl = ref('')
const previewText = ref('')
const previewError = ref('')
const previewFrom = ref('/drive')
const previewBusy = ref(false)
const previewOpen = computed({ get: () => !!previewId.value, set: value => { if (!value) void router.push(previewFrom.value) } })
let previewRequest = 0
let objectUrl = ''

type Operation = 'folder'|'rename'|'move'|'delete'|'purge'|'share'
const operation = ref<Operation|null>(null)
const dialogOpen = computed({ get: () => !!operation.value, set: value => { if (!value) operation.value = null } })
const operationNode = ref<Node>()
const operationNodes = ref<Node[]>([])
const operationValue = ref('')
const operationColor = ref('blue')
const destinations = ref<Pick<Node,'id'|'name'|'parent_id'>[]>([])
const operationBusy = ref(false)
const operationError = ref('')
const shareForm = reactive({ password:'', expiry:'', max:null as number|null })
const shareLinks = ref<{ id:string, expires_at:string|null, downloads:number }[]>([])
const shareUrl = ref('')

type MenuState = { type: 'new'|'sort'|'account'|'item', x: number, y: number, reverse: boolean, item?: Node }
const menu = ref<MenuState>()
function showMenu(event: MouseEvent, type: MenuState['type'], item?: Node, context = false) {
  if (menu.value?.type === type && menu.value?.item?.id === item?.id && !context) { menu.value = undefined; return }
  const box = (event.currentTarget as HTMLElement).getBoundingClientRect()
  const x = context ? event.clientX : type === 'new' ? box.left : box.right - 220
  const y = context ? event.clientY : box.bottom + 7
  const reverse = y > innerHeight - (type === 'item' ? 330 : 185)
  menu.value = { type, item, x: Math.min(innerWidth - 232, Math.max(10, x)), y: reverse ? innerHeight - (context ? y : box.top) + 6 : y, reverse }
  nextTick(() => document.querySelector<HTMLElement>('.pop-menu button')?.focus())
}
function menuKey(event: KeyboardEvent) {
  const buttons = [...(event.currentTarget as HTMLElement).querySelectorAll('button')]
  if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return
  event.preventDefault()
  const offset = event.key === 'ArrowDown' ? 1 : -1
  const index = buttons.indexOf(document.activeElement as HTMLButtonElement)
  buttons[(index + offset + buttons.length) % buttons.length]?.focus()
}
function say(message: string) {
  notice.value = message; clearTimeout(noticeTimer)
  noticeTimer = setTimeout(() => { notice.value = '' }, 3900)
}
function err(failure: unknown) { return failure instanceof TypeError ? t('networkError') : failure instanceof Error ? failure.message : t('error') }
function refreshOnline() { offline.value = !navigator.onLine }
function syncMedia() { tiny.value = window.matchMedia('(pointer: coarse)').matches; applyTheme() }
function applyTheme() {
  document.documentElement.dataset.theme = state.theme === 'system' ? (mediaQuery.value?.matches ? 'dark' : 'light') : state.theme
  document.documentElement.dataset.opaque = String(state.reducedTransparency)
}
function rememberDemo() { localStorage.setItem('cd-demo-nodes', JSON.stringify(demoItems.value)) }
function isFileType(node: Node, kind: string) {
  if (kind === 'all') return true
  if (kind === 'folder' || kind === 'file') return node.type === kind
  if (kind === 'image') return node.mime?.startsWith('image/')
  if (kind === 'media') return /^(audio|video)\//.test(node.mime || '')
  return /^(application|text)\//.test(node.mime || '')
}
function inDemo(id: string) { return demoItems.value.find(item => item.id === id) }
function folderRoute(id: string | null) { return id ? '/drive/folder/' + id : '/drive' }
function demoList(): ListResult {
  const area = page.value
  let found = demoItems.value.filter(item => area === 'trash' ? item.trash_root === item.id : !item.deleted_at)
  if (area === 'drive' || area === 'home') found = found.filter(item => item.parent_id === folderId.value)
  if (area === 'recent') found = found.filter(item => item.type === 'file')
  if (area === 'starred') found = found.filter(item => item.starred)
  if (area === 'shared') found = []
  const path: ListResult['path'] = []
  for (let folder = folderId.value; folder;) {
    const node = inDemo(folder)
    if (!node || node.deleted_at) throw new Error(t('missing'))
    path.unshift({ id: node.id, name: node.name }); folder = node.parent_id
  }
  const query = area === 'search' ? String(route.query.q || '').trim().toLocaleLowerCase() : ''
  found = found.filter(item => isFileType(item, filter.value) && item.name.toLocaleLowerCase().includes(query))
  found = [...found].sort((a,b) => {
    const result = sort.value === 'size' ? a.size - b.size : String(a[sort.value]).localeCompare(String(b[sort.value]), locale.value)
    return result * (direction.value === 'asc' ? 1 : -1)
  })
  return { items: found, path, cursor: null }
}
let scan = 0
async function load(append = false) {
  const generation = ++scan
  if (authMode.value || publicToken.value || previewId.value || !knownPage.value || page.value === 'settings' || verifyRequired.value || accountUnavailable.value) { loading.value = false; return }
  loading.value = true; error.value = ''
  if (!append) selectedIds.value = []
  try {
    if (page.value === 'admin') {
      if (!state.account?.is_admin) { error.value = t('unavailable'); return }
      const status = await api<NonNullable<typeof adminData.value>>('/admin/health')
      if (generation === scan) adminData.value = status
      return
    }
    const params = new URLSearchParams({ view: page.value, sort: sort.value, direction: direction.value })
    if (folderId.value) params.set('parent_id', folderId.value)
    if (page.value === 'search') params.set('q', String(route.query.q || ''))
    if (filter.value !== 'all') params.set('type', filter.value)
    if (append && cursor.value) params.set('cursor', cursor.value)
    const result = state.demo ? demoList() : await api<ListResult>('/nodes?' + params)
    if (generation !== scan) return
    state.nodes = append ? [...state.nodes, ...result.items] : result.items
    breadcrumbs.value = result.path
    cursor.value = result.cursor
  } catch (failure) {
    if (generation === scan) {
      error.value = err(failure)
      if (failure instanceof ApiError && failure.status === 401) await router.push('/login')
    }
  } finally { if (generation === scan) loading.value = false }
}
async function readAccount() {
  try {
    state.account = await api<Account>('/auth/me')
    state.demo = false
    accountUnavailable.value = false
    localStorage.setItem('cd-session', '1')
  } catch (failure) {
    state.account = null
    if (failure instanceof ApiError && failure.status === 401) localStorage.removeItem('cd-session')
    accountUnavailable.value = localStorage.getItem('cd-session') === '1'
    state.demo = !accountUnavailable.value
  }
}
async function readTransfers() {
  if (state.demo) return
  try {
    const pending = await api<Upload[]>('/uploads')
    transfers.value = pending.map(upload => ({ key: upload.id, name: upload.name, progress: transferPercent(upload), state: 'paused', upload, parent: upload.parent_id }))
  } catch { /* Drive list reports unavailable API. */ }
}
async function signOut() {
  menu.value = undefined
  try { await api('/auth/logout', json({})); transfers.value = []; state.account = null; state.demo = true; localStorage.removeItem('cd-session'); await router.push('/login') } catch (failure) { say(err(failure)) }
}
async function submitAccount() {
  accountBusy.value = true; accountStatus.value = ''
  try {
    if (authMode.value === 'forgot') {
      await api('/auth/forgot', json({ email: accountForm.email })); say(t('resetSent')); await router.push('/login')
    } else if (authMode.value === 'reset-password') {
      await api('/auth/reset', json({ ...accountForm, token: segment.value[1] })); say(t('passwordSaved')); await router.push('/login')
    } else {
      const action = authMode.value === 'register' ? 'register' : 'login'
      state.account = await api<Account>('/auth/' + action, json(accountForm))
      state.demo = false
      accountUnavailable.value = false
      localStorage.setItem('cd-session', '1')
      await readTransfers()
      await router.push('/drive')
    }
  } catch (failure) { accountStatus.value = err(failure) }
  finally { accountBusy.value = false; accountForm.password = '' }
}
async function enterDemo() { state.demo = true; state.account = null; accountUnavailable.value = false; await router.push('/drive') }
async function resend() {
  try { await api('/auth/verify/send', json({})); say(t('done')) } catch (failure) { say(err(failure)) }
}
async function saveProfile() {
  try { state.account = await api<Account>('/auth/me', json({ name: accountForm.name }, 'PATCH')); say(t('done')) } catch (failure) { say(err(failure)) }
}
function submitSearch() {
  if (searchText.value.trim()) void router.push({ path: '/search', query: { q: searchText.value.trim() } })
  else if (page.value === 'search') void router.push('/drive')
}
function pickSort(value: Sort) {
  direction.value = sort.value === value ? (direction.value === 'asc' ? 'desc' : 'asc') : value === 'updated_at' ? 'desc' : 'asc'
  sort.value = value; menu.value = undefined; void load()
}
function select(node: Node, event: MouseEvent) {
  if (event.metaKey || event.ctrlKey || event.shiftKey) {
    selectedIds.value = selectedIds.value.includes(node.id) ? selectedIds.value.filter(id => id !== node.id) : [...selectedIds.value, node.id]
  } else {
    selectedIds.value = [node.id]
    if (tiny.value && page.value !== 'trash') open(node)
  }
}
function open(node: Node) {
  if (page.value === 'trash') return
  if (node.type === 'folder') void router.push(folderRoute(node.id))
  else { previewFrom.value = route.fullPath; void router.push('/preview/' + node.id) }
}
function displayDate(value?: string | null) {
  if (!value) return '—'
  return new Intl.DateTimeFormat(locale.value, { day:'numeric', month:'short', year:'numeric' }).format(new Date(value))
}
function bytes(value: number) {
  if (!value) return '0 ' + (locale.value === 'ru' ? 'Б' : 'B')
  const unit = Math.min(3, Math.floor(Math.log(value) / Math.log(1024)))
  const names = locale.value === 'ru' ? ['Б','КБ','МБ','ГБ'] : ['B','KB','MB','GB']
  return new Intl.NumberFormat(locale.value, { maximumFractionDigits: unit ? 1 : 0 }).format(value / 1024 ** unit) + ' ' + names[unit]
}
function tone(node: Node) {
  if (node.type === 'folder') return node.color || 'blue'
  if (node.mime === 'application/pdf') return 'red'
  if (node.mime?.startsWith('image/')) return 'purple'
  if (node.mime?.includes('csv') || node.mime?.includes('spreadsheet')) return 'green'
  if (node.mime?.startsWith('video/') || node.mime?.startsWith('audio/')) return 'orange'
  return 'blue'
}
function fileIcon(node: Node) {
  if (node.type === 'folder') return Folder
  if (node.mime?.startsWith('image/')) return FileImage
  if (node.mime?.includes('csv') || node.mime?.includes('spreadsheet')) return FileSpreadsheet
  if (node.mime?.startsWith('video/')) return Film
  if (node.mime?.startsWith('audio/')) return Music2
  return FileText
}
function fileLabel(node: Node) {
  if (node.type === 'folder') return t('folder')
  const dot = node.name.lastIndexOf('.')
  return dot > 0 && node.name.length - dot < 10 ? node.name.slice(dot + 1).toUpperCase() : t('file')
}
async function patch(node: Node, values: Partial<Node>) {
  if (state.demo) { Object.assign(inDemo(node.id)!, values, { updated_at: new Date().toISOString() }); rememberDemo() }
  else await api('/nodes/' + node.id, { ...json(values, 'PATCH'), headers: node.etag ? { 'If-Match': node.etag } : {} })
}
async function star(node: Node) {
  menu.value = undefined
  try { await patch(node, { starred: !node.starred }); await load() } catch (failure) { say(err(failure)) }
}
function descendants(id: string, active: boolean): Node[] {
  const root = inDemo(id)
  if (!root) return []
  return [root, ...demoItems.value.filter(item => item.parent_id === id && (!active || !item.deleted_at)).flatMap(item => descendants(item.id, active))]
}
function validName(name: string, parent: string|null, except?: string) {
  if (!name || name === '.' || name === '..' || /[/\\\x00-\x1f]/.test(name)) throw new Error(t('error'))
  if (demoItems.value.some(item => item.id !== except && !item.deleted_at && item.parent_id === parent && item.name.toLocaleLowerCase() === name.toLocaleLowerCase())) throw new Error(t('sameName'))
}
async function makeFolder(name: string, parent: string|null, color = 'blue'): Promise<string> {
  if (!state.demo) return (await api<Node>('/folders', json({ name, parent_id: parent, color }))).id
  validName(name, parent)
  const id = crypto.randomUUID()
  const now = new Date().toISOString()
  demoItems.value.push({ id, name, parent_id: parent, color, type:'folder', mime:null, size:0, starred:false, created_at:now, updated_at:now, deleted_at:null })
  rememberDemo()
  return id
}
async function findDestinations(exclude: Node | undefined) {
  if (state.demo) {
    const excluded = new Set(exclude ? descendants(exclude.id, false).map(item => item.id) : [])
    return demoItems.value.filter(item => item.type === 'folder' && !item.deleted_at && !excluded.has(item.id))
  }
  const result: Node[] = []
  let after: string|null = null
  do {
    const listing: ListResult = await api('/nodes?view=search&type=folder&sort=name' + (after ? '&cursor=' + after : ''))
    result.push(...listing.items); after = listing.cursor
  } while (after)
  return result.filter(item => {
    if (!exclude) return true
    for (let folder: string | null = item.id; folder; folder = result.find(node => node.id === folder)?.parent_id || null) {
      if (folder === exclude.id) return false
    }
    return true
  })
}
async function startOperation(kind: Operation, item?: Node) {
  menu.value = undefined
  operationNode.value = item
  operationNodes.value = item ? [item] : state.nodes.filter(node => selectedIds.value.includes(node.id))
  operationValue.value = kind === 'rename' ? item?.name || '' : kind === 'move' ? item?.parent_id || '' : ''
  operationColor.value = 'blue'
  operationError.value = ''
  operation.value = kind
  shareUrl.value = ''; shareLinks.value = []; shareForm.password = ''; shareForm.expiry = ''; shareForm.max = null
  try {
    if (kind === 'move') destinations.value = await findDestinations(item)
    if (kind === 'share' && item && !state.demo) shareLinks.value = await api('/nodes/' + item.id + '/share-links')
  } catch (failure) { operationError.value = err(failure) }
}
async function remove(node: Node, permanent = false) {
  if (!state.demo) {
    await api((permanent ? '/trash/' : '/nodes/') + node.id, { method:'DELETE' })
  } else {
    const group = descendants(node.id, !permanent)
    if (permanent) {
      const removed = new Set(group.map(item => item.id))
      for (const item of group) if (!item.sample && item.type === 'file') await deleteDemoBlob(item.id)
      demoItems.value = demoItems.value.filter(item => !removed.has(item.id))
    } else {
      for (const item of group) { item.deleted_at = new Date().toISOString(); item.trash_root = node.id }
    }
    rememberDemo()
  }
}
async function restore(node: Node) {
  menu.value = undefined
  try {
    if (state.demo) {
      if (node.parent_id && inDemo(node.parent_id)?.deleted_at) throw new Error(t('unavailable'))
      validName(node.name, node.parent_id, node.id)
      for (const item of demoItems.value.filter(item => item.trash_root === node.id)) { item.deleted_at = null; item.trash_root = undefined }
      rememberDemo()
    } else await api('/nodes/' + node.id + '/restore', json({}))
    await load(); say(t('done'))
  } catch (failure) { say(err(failure)) }
}
async function saveOperation() {
  operationBusy.value = true; operationError.value = ''
  try {
    const item = operationNode.value
    switch (operation.value) {
      case 'folder': await makeFolder(operationValue.value.trim(), folderId.value, operationColor.value); break
      case 'rename':
        if (!item) return
        if (state.demo) validName(operationValue.value.trim(), item.parent_id, item.id)
        await patch(item, { name: operationValue.value.trim() }); break
      case 'move':
        if (!item) return
        if (state.demo) validName(item.name, operationValue.value || null, item.id)
        await patch(item, { parent_id: operationValue.value || null }); break
      case 'delete':
      case 'purge':
        for (const node of operationNodes.value) await remove(node, operation.value === 'purge')
        await updateUsage(); break
      case 'share': {
        if (!item || state.demo) return
        const result = await api<{ id: string, path: string }>('/nodes/' + item.id + '/share-links', json({
          password: shareForm.password || null, expires_at: shareForm.expiry ? new Date(shareForm.expiry).toISOString() : null, max_downloads: shareForm.max,
        }))
        shareUrl.value = location.origin + result.path
        shareLinks.value = await api('/nodes/' + item.id + '/share-links')
        return
      }
    }
    operation.value = null; await load(); say(t('done'))
  } catch (failure) { operationError.value = err(failure) }
  finally { operationBusy.value = false }
}
async function revoke(id: string) {
  if (!operationNode.value) return
  try {
    await api('/nodes/' + operationNode.value.id + '/share-links/' + id, { method:'DELETE' })
    shareLinks.value = shareLinks.value.filter(link => link.id !== id); shareUrl.value = ''; say(t('done'))
  } catch (failure) { operationError.value = err(failure) }
}
async function copyLink() {
  try { await navigator.clipboard.writeText(shareUrl.value); say(t('copied')) } catch (failure) { say(err(failure)) }
}
async function updateUsage() { if (!state.demo) state.account = await api<Account>('/auth/me') }
function mediaType(node: Node) {
  if (/^image\/(png|jpeg|gif|webp|avif|bmp)$/.test(node.mime || '')) return 'image'
  if (/^video\/(mp4|webm|ogg)$/.test(node.mime || '')) return 'video'
  if (/^audio\/(mpeg|wav|ogg|mp4|flac)$/.test(node.mime || '')) return 'audio'
  if (node.mime === 'application/pdf') return 'pdf'
  if (node.mime?.startsWith('text/') || ['image/svg+xml','application/json'].includes(node.mime || '')) return 'text'
  return 'other'
}
async function demoContent(node: Node): Promise<Blob|undefined> {
  if (!node.sample) return readDemoBlob(node.id)
  const response = await fetch('/samples/' + node.sample)
  if (!response.ok) throw new Error(t('unavailable'))
  return response.blob()
}
async function loadPreview(id: string | null | undefined) {
  const generation = ++previewRequest
  if (objectUrl) { URL.revokeObjectURL(objectUrl); objectUrl = '' }
  preview.value = undefined; previewText.value = ''; previewUrl.value = ''; previewError.value = ''
  if (!id) return
  previewBusy.value = true
  try {
    const node = state.demo ? inDemo(id) : await api<Node>('/nodes/' + id)
    if (!node || node.deleted_at) throw new Error(t('unavailable'))
    if (generation !== previewRequest) return
    preview.value = node
    if (previewFrom.value === '/drive' && node.parent_id) previewFrom.value = folderRoute(node.parent_id)
    const kind = mediaType(node)
    if (kind === 'other') return
    const url = '/api/v1/nodes/' + node.id + '/preview'
    const blob = state.demo ? await demoContent(node) : undefined
    if (generation !== previewRequest) return
    if (kind === 'text') {
      if (blob) previewText.value = await blob.slice(0, 512 * 1024).text()
      else if (node.size) {
        const result = await fetch(url, { headers: { Range: 'bytes=0-524287' } })
        if (!result.ok) throw new Error(t('noPreview'))
        const value = await result.text()
        if (generation === previewRequest) previewText.value = value
      }
    } else if (blob) {
      objectUrl = URL.createObjectURL(blob); previewUrl.value = objectUrl
    } else previewUrl.value = url
  } catch (failure) { if (generation === previewRequest) previewError.value = err(failure) }
  finally { if (generation === previewRequest) previewBusy.value = false }
}
async function download(node: Node) {
  menu.value = undefined
  try {
    const anchor = document.createElement('a')
    anchor.download = node.name
    if (state.demo) {
      const blob = await demoContent(node)
      if (!blob) throw new Error(t('unavailable'))
      const url = URL.createObjectURL(blob)
      anchor.href = url; setTimeout(() => URL.revokeObjectURL(url), 15000)
    } else anchor.href = '/api/v1/nodes/' + node.id + '/download'
    anchor.click()
  } catch (failure) { say(err(failure)) }
}
function adjacentPreview(direction: number) {
  const index = files.value.findIndex(item => item.id === previewId.value)
  const next = files.value[index + direction]
  if (index !== -1 && next) void router.replace('/preview/' + next.id)
}
async function loadPublic() {
  if (!publicToken.value) return
  loading.value = true; error.value = ''; publicData.value = undefined
  try { publicData.value = await api('/public/' + publicToken.value) }
  catch (failure) { error.value = err(failure) }
  finally { loading.value = false }
}
async function unlock() {
  try { publicData.value = await api('/public/' + publicToken.value + '/unlock', json({ password: publicPassword.value })); publicPassword.value = ''; error.value = '' }
  catch (failure) { error.value = err(failure) }
}
function transferPercent(upload: Upload) { return upload.size ? Math.min(98, Math.round(upload.received.length * upload.chunk_size / upload.size * 100)) : 95 }
function addTransfer(file: File, parent = folderId.value) {
  transfers.value.push({ key: crypto.randomUUID(), name: file.name, file, progress: 0, state:'queued', parent })
  showTransfers.value = true; void processQueue()
}
let busy = false
let currentTransfer: Transfer | undefined
let controller: AbortController | undefined
async function processQueue() {
  if (busy) return
  busy = true
  try {
    for (let transfer = transfers.value.find(item => item.state === 'queued'); transfer; transfer = transfers.value.find(item => item.state === 'queued')) {
      await pushFile(transfer)
    }
  } finally { busy = false }
}
async function pushFile(transfer: Transfer) {
  const file = transfer.file
  if (!file) { transfer.state = 'paused'; return }
  transfer.state = 'running'; transfer.error = ''; currentTransfer = transfer
  controller = new AbortController()
  const signal = controller.signal
  const started = performance.now()
  let sent = 0
  try {
    if (state.demo) {
      validName(file.name, transfer.parent)
      const id = crypto.randomUUID()
      await saveDemoBlob(id, file)
      if (signal.aborted) { await deleteDemoBlob(id); return }
      const now = new Date().toISOString()
      demoItems.value.push({ id, name:file.name, size:file.size, type:'file', mime:file.type || 'application/octet-stream', parent_id:transfer.parent, starred:false, created_at:now, updated_at:now, deleted_at:null })
      rememberDemo()
    } else {
      const digest = await fingerprint(file, signal)
      if (transfer.upload && transfer.upload.fingerprint !== digest) throw new Error(t('wrongOriginal'))
      signal.throwIfAborted()
      const upload = await (transfer.upload ? api<Upload>('/uploads/' + transfer.upload.id) : api<Upload>('/uploads', json({
        name:file.name, size:file.size, mime: file.type.split(';')[0] || null, parent_id:transfer.parent, fingerprint:digest,
      })))
      transfer.upload = upload
      signal.throwIfAborted()
      const partCount = Math.ceil(file.size / upload.chunk_size)
      for (let index = 0; index < partCount; index++) {
        if (upload.received.includes(index)) { transfer.progress = transferPercent(upload); continue }
        signal.throwIfAborted()
        const part = file.slice(index * upload.chunk_size, (index + 1) * upload.chunk_size)
        const hash = await sha(part)
        for (let attempt = 0;; attempt++) {
          signal.throwIfAborted()
          try {
            await api('/uploads/' + upload.id + '/chunks/' + index, {
              method:'PUT', body:part, signal, headers: { 'Content-Type':'application/octet-stream', 'X-Chunk-Sha256':hash, 'Idempotency-Key':upload.id + '-' + index },
            })
            break
          } catch (failure) {
            if (attempt >= 2 || signal.aborted || !(failure instanceof TypeError || failure instanceof ApiError && [409,429,502,503,504].includes(failure.status))) throw failure
            await new Promise(resolve => setTimeout(resolve, Math.min(30000, Math.max(1000 * (attempt + 1), failure instanceof ApiError ? failure.retryAfter * 1000 : 0))))
          }
        }
        upload.received.push(index)
        transfer.progress = transferPercent(upload)
        sent += part.size
        transfer.speed = sent / ((performance.now() - started) / 1000)
      }
      signal.throwIfAborted()
      const result = await api<{status:string}>('/uploads/' + upload.id + '/complete', json({}))
      transfer.state = result.status === 'degraded' ? 'degraded' : 'done'
    }
    transfer.progress = 100
    if (transfer.state !== 'degraded') transfer.state = 'done'
    transfer.file = undefined
    await Promise.allSettled([load(), updateUsage()])
    say(t(transfer.state === 'degraded' ? 'uploadDegraded' : 'uploaded'))
  } catch (failure) {
    if (!signal.aborted) { transfer.state = 'error'; transfer.error = err(failure) }
  } finally {
    controller = undefined; currentTransfer = undefined
  }
}
function pause(transfer: Transfer) {
  if (currentTransfer === transfer) controller?.abort()
  transfer.state = 'paused'
}
function resume(transfer: Transfer) {
  if (transfer.file) { transfer.state = 'queued'; void processQueue() }
  else { originalFor.value = transfer; originalInput.value?.click() }
}
async function cancelTransfer(transfer: Transfer) {
  if (currentTransfer === transfer) controller?.abort()
  transfer.state = 'cancelling'
  try {
    while (currentTransfer === transfer) await new Promise(resolve => setTimeout(resolve, 100))
    if (['done', 'degraded'].includes(transfer.state)) return
    if (transfer.upload) await api('/uploads/' + transfer.upload.id, { method:'DELETE' })
    transfers.value = transfers.value.filter(item => item.key !== transfer.key)
  } catch (failure) { transfer.state = 'error'; transfer.error = err(failure) }
}
async function onFiles(event: Event, folder = false) {
  const input = event.currentTarget as HTMLInputElement
  const chosen = [...(input.files || [])]
  input.value = ''
  if (!folder) { chosen.forEach(file => addTransfer(file)); return }
  const mapped = new Map<string, string | null>([['',folderId.value]])
  try {
    for (const file of chosen) {
      const path = file.webkitRelativePath.split('/').slice(0,-1)
      let key = ''
      for (const name of path) {
        const next = key + '/' + name
        if (!mapped.has(next)) mapped.set(next, await makeFolder(name, mapped.get(key) || null))
        key = next
      }
      addTransfer(file, mapped.get(key) || null)
    }
    await load()
  } catch (failure) { say(err(failure)) }
}
async function onOriginal(event: Event) {
  const input = event.currentTarget as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  const transfer = originalFor.value
  if (!file || !transfer) return
  try {
    if (transfer.upload && await fingerprint(file) !== transfer.upload.fingerprint) throw new Error(t('wrongOriginal'))
    transfer.file = file; resume(transfer)
  } catch (failure) { transfer.error = err(failure); transfer.state = 'error' }
}
function chooseFiles(folder = false) { menu.value = undefined; (folder ? folderInput : fileInput).value?.click() }
function dragEnter(event: DragEvent) {
  if (!isDirectory.value || verifyRequired.value || !event.dataTransfer?.types.includes('Files')) return
  event.preventDefault(); dragDepth.value++
}
function dragOver(event: DragEvent) { if (dragDepth.value && event.dataTransfer) { event.preventDefault(); event.dataTransfer.dropEffect = 'copy' } }
function dragLeave() { dragDepth.value = Math.max(0, dragDepth.value - 1) }
function drop(event: DragEvent) {
  event.preventDefault(); dragDepth.value = 0
  if (isDirectory.value && !verifyRequired.value) [...(event.dataTransfer?.files || [])].forEach(file => addTransfer(file))
}
function onKey(event: KeyboardEvent) {
  const isInput = (event.target as HTMLElement)?.closest('input,select,textarea,button,[contenteditable=true]')
  if (event.key === 'Escape') {
    if (menu.value) menu.value = undefined
    else if (showSidebar.value) showSidebar.value = false
    else if (!previewId.value && !operation.value) selectedIds.value = []
  }
  if (authMode.value || publicToken.value || operation.value || previewId.value || verifyRequired.value) return
  if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') { event.preventDefault(); searchInput.value?.focus(); return }
  if (isInput) return
  if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'a') { event.preventDefault(); selectedIds.value = state.nodes.map(item => item.id) }
  if (event.key === 'F2' && selected.value && page.value !== 'trash') { event.preventDefault(); void startOperation('rename', selected.value) }
  if (event.key === 'Delete' && selected.value) { event.preventDefault(); void startOperation(page.value === 'trash' ? 'purge' : 'delete') }
  if ((event.key === ' ' || event.key === 'Enter') && selected.value) { event.preventDefault(); open(selected.value) }
}
const emptyTitle = computed(() => ({
  trash:'trashEmpty', starred:'starredEmpty', shared:'sharedEmpty', recent:'recentEmpty', search:'noResults',
} as Record<string,string>)[page.value] || (folderId.value ? 'folderEmpty' : 'empty'))
const emptyDesc = computed(() => ({
  trash:'trashDesc', starred:'starredDesc', shared:'sharedDesc', recent:'recentDesc', search:'',
} as Record<string,string>)[page.value] ?? 'emptyDesc')
const sectionIcon = computed(() => nav.find(item => item.id === page.value)?.icon || Search)
const filterOptions = ['all','folder','document','image','media','file'] as const
const folderColors = ['blue','purple','green','orange']
const transferLabel = (transfer: Transfer) => t(({queued:'loading',running:'uploadActive',paused:'uploadPaused',error:'uploadError',done:'uploadDone',degraded:'uploadDegraded',cancelling:'loading'} as const)[transfer.state])

watch(() => route.fullPath, async () => {
  if (!initialized.value) return
  menu.value = undefined; showSidebar.value = false
  if (publicToken.value) return loadPublic()
  if (previewId.value) return loadPreview(previewId.value)
  await loadPreview(null)
  searchText.value = page.value === 'search' ? String(route.query.q || '') : ''
  filter.value = 'all'
  if (page.value === 'settings') accountForm.name = state.account?.name || ''
  await load()
})
watch(() => [state.theme, state.reducedTransparency], () => {
  localStorage.setItem('cd-theme', state.theme); localStorage.setItem('cd-opacity', String(state.reducedTransparency)); applyTheme()
})
watch(() => state.view, value => localStorage.setItem('cd-view', value))
watch(locale, value => { localStorage.setItem('cd-language', value); document.documentElement.lang = value })
watch(filter, () => { if (initialized.value) void load() })
onMounted(async () => {
  state.preferences(); demoItems.value = demoNodes()
  document.documentElement.lang = locale.value
  mediaQuery.value = matchMedia('(prefers-color-scheme: dark)')
  mediaQuery.value.addEventListener('change', syncMedia)
  syncMedia(); refreshOnline()
  window.addEventListener('online', refreshOnline); window.addEventListener('offline', refreshOnline)
  window.addEventListener('keydown', onKey)
  await readAccount()
  initialized.value = true
  if (publicToken.value) await loadPublic()
  else if (previewId.value) await loadPreview(previewId.value)
  else {
    searchText.value = String(route.query.q || '')
    accountForm.name = state.account?.name || ''
    await load()
    await readTransfers()
  }
})
onUnmounted(() => {
  clearTimeout(noticeTimer)
  window.removeEventListener('online', refreshOnline); window.removeEventListener('offline', refreshOnline)
  window.removeEventListener('keydown', onKey)
  mediaQuery.value?.removeEventListener('change', syncMedia)
  if (objectUrl) URL.revokeObjectURL(objectUrl)
})
</script>

<template>
  <div v-if="authMode || publicToken" class="entry">
    <NuxtLink to="/drive" class="brand entry-brand"><span class="brand-icon"><Cloud aria-hidden="true" /></span><span>CloudDrive</span></NuxtLink>
    <main class="entry-card">
      <template v-if="publicToken">
        <div class="entry-symbol"><component :is="publicData?.locked ? LockKeyhole : Link2" /></div>
        <p class="eyebrow">{{ t('publicTitle') }}</p>
        <h1>{{ loading ? t('loading') : publicData?.name || (publicData?.locked ? t('restricted') : t('unavailable')) }}</h1>
        <p v-if="error" class="form-error" role="alert">{{ error }}</p>
        <form v-if="publicData?.locked" class="form-stack" @submit.prevent="unlock">
          <label>{{ t('password') }}<input v-model="publicPassword" type="password" required /></label>
          <UButton type="submit" block color="primary">{{ t('unlock') }}</UButton>
        </form>
        <template v-else-if="publicData">
          <p>{{ bytes(publicData.size || 0) }}</p>
          <UButton v-if="publicData.downloadable" :to="'/api/v1/public/' + publicToken + '/download'" external block><ArrowDownToLine :size="16" /> {{ t('download') }}</UButton>
          <p v-else>{{ t('depleted') }}</p>
        </template>
      </template>
      <template v-else>
        <div class="entry-symbol"><Cloud /></div>
        <h1>{{ t(authMode === 'register' ? 'createAccount' : authMode === 'login' ? 'enterAccount' : 'reset') }}</h1>
        <p>{{ t('accountSubtitle') }}</p>
        <form class="form-stack" @submit.prevent="submitAccount">
          <label v-if="authMode === 'register'">{{ t('displayName') }}<input v-model="accountForm.name" autocomplete="name" maxlength="120" required /></label>
          <label>{{ t('email') }}<input v-model="accountForm.email" type="email" autocomplete="email" required /></label>
          <label v-if="authMode !== 'forgot'">{{ t('password') }}<input v-model="accountForm.password" type="password" :autocomplete="authMode === 'login' ? 'current-password' : 'new-password'" :minlength="authMode === 'login' ? undefined : 8" maxlength="72" required /></label>
          <p v-if="accountStatus" class="form-error" role="alert">{{ accountStatus }}</p>
          <UButton type="submit" block :loading="accountBusy">{{ t(authMode === 'register' ? 'createAccount' : authMode === 'login' ? 'signIn' : 'reset') }}</UButton>
        </form>
        <div class="entry-links">
          <NuxtLink v-if="authMode === 'login'" to="/register">{{ t('register') }}</NuxtLink>
          <NuxtLink v-if="authMode === 'login'" to="/forgot">{{ t('forgot') }}</NuxtLink>
          <NuxtLink v-else to="/login">{{ t('signIn') }}</NuxtLink>
          <button @click="enterDemo">{{ t('demoEnter') }}</button>
        </div>
      </template>
    </main>
  </div>

  <div v-else class="workspace" @dragenter="dragEnter" @dragover="dragOver" @dragleave="dragLeave" @drop="drop">
    <button v-if="showSidebar" class="mobile-scrim" :aria-label="t('close')" @click="showSidebar = false"></button>
    <aside class="sidebar glass" :class="{ 'mobile-shown': showSidebar }">
      <NuxtLink to="/drive" class="brand"><span class="brand-icon"><Cloud aria-hidden="true" /></span><span>CloudDrive<small>{{ t('personal') }}</small></span></NuxtLink>
      <UButton class="create-button" size="lg" @click="showMenu($event, 'new')"><Plus :size="20" /> {{ t('new') }} <ChevronDown :size="15" class="create-chevron" /></UButton>
      <p class="side-label">{{ t('workspace') }}</p>
      <nav class="side-nav" :aria-label="t('workspace')">
        <NuxtLink v-for="item in nav" :key="item.id" :to="item.path" :class="{ active: page === item.id }">
          <component :is="item.icon" :size="19" /> <span>{{ t(item.id) }}</span>
        </NuxtLink>
      </nav>
      <div class="sidebar-lower">
        <NuxtLink v-if="state.account?.is_admin" to="/admin" class="settings-link" :class="{ active: page === 'admin' }"><Activity :size="19" /> {{ t('admin') }}</NuxtLink>
        <NuxtLink to="/settings" class="settings-link" :class="{ active: page === 'settings' }"><Settings :size="19" /> {{ t('settings') }}</NuxtLink>
        <div class="storage-card">
          <div class="storage-top"><span class="storage-icon"><HardDrive :size="16" /></span><span>{{ t('storage') }}</span></div>
          <div class="storage-caption"><span>{{ t('storageUsed') }}</span><strong>{{ bytes(storageUsed) }}</strong></div>
        </div>
        <div class="sidebar-footer"><i></i><span>{{ state.demo ? t('demo') : state.account?.storage === 'telegram' ? t('telegramStorage') : 'CloudDrive' }}</span></div>
      </div>
    </aside>

    <div class="workspace-body">
      <header class="topbar glass">
        <div class="location">
          <button class="icon-button mobile-menu" :aria-label="t('workspace')" @click="showSidebar = !showSidebar"><Menu :size="22" /></button>
          <button v-if="breadcrumbs.length && !previewId" class="icon-button back" :aria-label="t('back')" @click="router.push(folderRoute(breadcrumbs.at(-2)?.id || null))"><ArrowLeft :size="18" /></button>
          <template v-if="isDirectory">
            <NuxtLink to="/drive" class="crumb"><HardDrive :size="16" /> <span>{{ t('root') }}</span></NuxtLink>
            <template v-for="folder in breadcrumbs" :key="folder.id"><ChevronRight :size="15" /><NuxtLink :to="folderRoute(folder.id)" class="crumb">{{ folder.name }}</NuxtLink></template>
          </template>
          <span v-else class="crumb"><component :is="sectionIcon" :size="17" /> {{ displayTitle }}</span>
        </div>
        <form class="search-box" role="search" @submit.prevent="submitSearch">
          <Search :size="18" /><input ref="searchInput" v-model="searchText" :placeholder="t('searchHint')" :aria-label="t('searchHint')" type="search" />
          <kbd v-if="!searchText">⌘ K</kbd>
          <button v-else type="submit" :aria-label="t('search')"><ChevronRight :size="16" /></button>
        </form>
        <div class="top-actions">
          <button class="icon-button transfer-trigger" :class="{ chosen: showTransfers }" :aria-label="t('transfers')" @click="showTransfers = !showTransfers"><ArrowDownToLine :size="19" /><i v-if="activeCount"></i></button>
          <button class="avatar" :aria-label="t('account')" @click="showMenu($event, 'account')">{{ state.account?.name.charAt(0).toUpperCase() || 'CD' }}</button>
        </div>
      </header>

      <main class="content" :class="{ 'inspector-open': state.inspector }">
        <div v-if="offline" class="offline-banner" role="status">{{ t('offline') }}</div>
        <div v-if="accountUnavailable" class="empty"><Info :size="36" /><h2>{{ t('networkError') }}</h2><UButton @click="async () => { await readAccount(); await load(); await readTransfers() }">{{ t('retry') }}</UButton></div>
        <div v-else-if="verifyRequired" class="empty"><ShieldCheck :size="38" /><h2>{{ t('verify') }}</h2><UButton @click="resend">{{ t('resend') }}</UButton></div>
        <div v-else-if="!knownPage" class="empty"><Folder :size="38" /><h2>{{ t('missing') }}</h2><UButton to="/drive">{{ t('drive') }}</UButton></div>
        <template v-else>
          <div class="main-column">
            <button v-if="breadcrumbs.length && isDirectory" class="text-button mobile-parent" @click="router.push(folderRoute(breadcrumbs.at(-2)?.id || null))"><ArrowLeft :size="16" /> {{ breadcrumbs.at(-2)?.name || t('root') }}</button>
            <div class="page-heading">
              <div><div v-if="isDirectory && !folderId" class="eyebrow"><span class="eyebrow-dot"></span>{{ t('personal') }}</div>
              <h1>{{ breadcrumbs.at(-1)?.name && isDirectory ? breadcrumbs.at(-1)?.name : displayTitle }}</h1>
              <p v-if="isDirectory && !folderId">{{ t('subtitle') }}</p><p v-if="page === 'search' && route.query.q">«{{ route.query.q }}»</p></div>
              <div v-if="page !== 'settings' && page !== 'admin'" class="heading-actions">
                <UButton v-if="isDirectory && folderId" class="secondary-button top-upload" color="neutral" variant="outline" @click="chooseFiles()"><CloudUpload :size="18" /> {{ t('upload') }}</UButton>
                <button class="icon-button inspector-toggle" :class="{ chosen: state.inspector }" :aria-label="t('details')" :aria-pressed="state.inspector" @click="state.inspector = !state.inspector"><PanelRight :size="19" /></button>
              </div>
            </div>

            <template v-if="page === 'settings'">
              <section class="settings-card"><h2>{{ t('profile') }}</h2>
                <form v-if="state.account && !state.demo" class="form-stack" @submit.prevent="saveProfile">
                  <label>{{ t('displayName') }}<input v-model="accountForm.name" required maxlength="120" /></label>
                  <label>{{ t('email') }}<input :value="state.account.email" disabled /></label>
                  <UButton type="submit">{{ t('save') }}</UButton>
                </form>
                <template v-else><p>{{ t('demoOnly') }}</p><UButton to="/login">{{ t('signIn') }}</UButton></template>
              </section>
              <section class="settings-card"><h2>{{ t('appearance') }}</h2>
                <label class="setting-line"><span>{{ t('theme') }}</span><select v-model="state.theme"><option v-for="mode in ['light','dark','system']" :key="mode" :value="mode">{{ t(mode) }}</option></select></label>
                <label class="setting-line"><span>{{ t('language') }}</span><select v-model="locale"><option value="ru">Русский</option><option value="en">English</option></select></label>
                <label class="setting-line"><span>{{ t('transparency') }}</span><input v-model="state.reducedTransparency" type="checkbox" /></label>
              </section>
            </template>

            <template v-else-if="page === 'admin'">
              <div v-if="loading" class="loading"><LoaderCircle :size="21" /> {{ t('loading') }}</div>
              <div v-else-if="error" class="empty"><Info :size="34" /><h2>{{ error }}</h2><UButton @click="load()">{{ t('retry') }}</UButton></div>
              <template v-else-if="adminData">
                <section class="settings-card"><h2>{{ t('storage') }}</h2>
                  <div v-for="(status, provider) in adminData.providers" :key="provider" class="setting-line"><strong>{{ provider }}</strong><span class="provider-state" :class="status">{{ t(status === 'online' ? 'connected' : status === 'offline' ? 'disconnected' : 'disabled') }}</span></div>
                  <div class="setting-line"><span>{{ t('users') }}</span><strong>{{ adminData.users }}</strong></div>
                  <div class="setting-line"><span>{{ t('logical') }}</span><strong>{{ bytes(adminData.logical_bytes) }}</strong></div>
                  <div class="setting-line"><span>{{ t('physical') }}</span><strong>{{ bytes(adminData.physical_bytes) }}</strong></div>
                  <div class="setting-line"><span>{{ t('queue') }}</span><strong>{{ adminData.pending }}</strong></div>
                </section>
                <section class="settings-card"><h2>{{ t('audit') }}</h2><div v-for="item in adminData.audit" :key="item.id" class="setting-line"><span>{{ item.action }}</span><span>{{ displayDate(item.created_at) }}</span></div></section>
              </template>
            </template>

            <template v-else>
              <section v-if="isDirectory && !folderId && !previewId" class="upload-banner">
                <div class="banner-content">
                  <h2>{{ t('heroTitle') }}</h2><p>{{ t('heroBody') }}</p>
                  <button class="banner-button" @click="chooseFiles()"><Plus :size="17" /> {{ t('upload') }}</button>
                </div>
                <div class="banner-art" aria-hidden="true">
                  <div class="orbit one"></div><div class="orbit two"></div><div class="orbit three"></div>
                  <div class="cloud-tile back-tile"><Folder :size="48" /></div>
                  <div class="cloud-tile front-tile"><CloudUpload :size="66" :stroke-width="1.5" /></div>
                  <i class="art-spark spark-one"></i><i class="art-spark spark-two"></i><i class="art-spark spark-three"></i>
                </div>
              </section>

              <div v-if="loading" class="loading" role="status"><LoaderCircle :size="22" /> {{ t('loading') }}</div>
              <div v-else-if="error" class="empty" role="alert"><Info :size="36" /><h2>{{ error }}</h2><UButton @click="load()">{{ t('retry') }}</UButton></div>
              <template v-else>
                <section v-if="split && folders.length" class="folders-section" aria-labelledby="folders-title">
                  <div class="section-head"><h2 id="folders-title">{{ t('viewFolders') }}</h2><button class="text-button" @click="startOperation('folder')"><FolderPlus :size="16" /> {{ t('newFolder') }}</button></div>
                  <div class="folders-grid">
                    <article v-for="node in folders" :key="node.id" class="folder-card" :class="{ selected: selectedIds.includes(node.id) }" tabindex="0"
                      @click="select(node, $event)" @dblclick="open(node)" @keydown.enter.stop="open(node)" @keydown.space.prevent.stop="open(node)" @contextmenu.prevent="showMenu($event, 'item', node, true)">
                      <span class="folder-glyph" :class="'tone-' + tone(node)"><Folder :size="27" /></span>
                      <button class="icon-button node-menu" :aria-label="t('actions') + ' ' + node.name" @click.stop="showMenu($event,'item',node)"><Ellipsis :size="18" /></button>
                      <strong>{{ node.name }}</strong><small>{{ t('folder') }}</small>
                    </article>
                  </div>
                </section>

                <section class="files-section">
                  <div class="section-head file-section-head">
                    <h2>{{ isDirectory && !folderId && filter === 'all' ? t('recentFiles') : t(page === 'trash' ? 'trash' : 'files') }}</h2>
                    <div class="view-controls">
                      <button v-if="selectedIds.length > 1" class="icon-button bulk-button" :aria-label="t('delete')" @click="startOperation(page === 'trash' ? 'purge' : 'delete')"><Trash2 :size="17" /></button>
                      <label class="filter-control"><SlidersHorizontal :size="16" /><select v-model="filter" :aria-label="t('filter')"><option v-for="item in filterOptions" :key="item" :value="item">{{ t(item) }}</option></select></label>
                      <button class="icon-button sort-button" :aria-label="t('sort')" :title="t('sort')" @click="showMenu($event, 'sort')"><ArrowUpDown :size="16" /></button>
                      <div class="segmented" :aria-label="t('details')">
                        <button :class="{ active: state.view === 'list' }" :aria-label="t('list')" :aria-pressed="state.view === 'list'" @click="state.view = 'list'"><List :size="17" /></button>
                        <button :class="{ active: state.view === 'grid' }" :aria-label="t('grid')" :aria-pressed="state.view === 'grid'" @click="state.view = 'grid'"><LayoutGrid :size="16" /></button>
                      </div>
                    </div>
                  </div>
                  <div v-if="!(split ? files : state.nodes).length" class="empty files-empty">
                    <span class="empty-icon"><component :is="sectionIcon" :size="28" /></span>
                    <h3>{{ t(emptyTitle) }}</h3><p v-if="emptyDesc">{{ t(emptyDesc) }}</p>
                    <UButton v-if="isDirectory" color="neutral" variant="outline" @click="chooseFiles()"><Plus :size="16" /> {{ t('upload') }}</UButton>
                  </div>
                  <div v-else-if="state.view === 'list'" class="table-shell">
                    <table class="file-table">
                      <thead><tr><th scope="col"><button @click="pickSort('name')">{{ t('name') }} <ChevronDown v-if="sort === 'name' && direction === 'desc'" :size="13" /><ChevronUp v-if="sort === 'name' && direction === 'asc'" :size="13" /></button></th><th class="type-column" scope="col">{{ t('type') }}</th><th class="date-column" scope="col"><button @click="pickSort('updated_at')">{{ t(page === 'trash' ? 'dateDeleted' : 'updated') }} <ChevronDown v-if="sort === 'updated_at' && direction === 'desc'" :size="13" /><ChevronUp v-if="sort === 'updated_at' && direction === 'asc'" :size="13" /></button></th><th class="size-column" scope="col"><button @click="pickSort('size')">{{ t('size') }} <ChevronDown v-if="sort === 'size' && direction === 'desc'" :size="13" /><ChevronUp v-if="sort === 'size' && direction === 'asc'" :size="13" /></button></th><th scope="col" class="row-actions"><span class="sr-only">{{ t('actions') }}</span></th></tr></thead>
                      <tbody><tr v-for="node in (split ? files : state.nodes)" :key="node.id" :class="{ selected: selectedIds.includes(node.id) }" tabindex="0"
                        @click="select(node,$event)" @dblclick="open(node)" @keydown.enter.stop="open(node)" @keydown.space.prevent.stop="open(node)" @contextmenu.prevent="showMenu($event,'item',node,true)">
                        <td><div class="file-name"><span class="file-glyph" :class="'tone-' + tone(node)"><component :is="fileIcon(node)" :size="19" /></span><strong>{{ node.name }}</strong><Star v-if="node.starred" :size="14" class="star-mark" /></div></td>
                        <td class="type-column"><span class="file-type">{{ fileLabel(node) }}</span></td>
                        <td class="date-column">{{ displayDate(page === 'trash' ? node.deleted_at : node.updated_at) }}</td>
                        <td class="size-column">{{ node.type === 'folder' ? '—' : bytes(node.size) }}</td>
                        <td class="row-actions"><button class="icon-button node-menu" :aria-label="t('actions') + ' ' + node.name" @click.stop="showMenu($event,'item',node)"><Ellipsis :size="18" /></button></td>
                      </tr></tbody>
                    </table>
                  </div>
                  <div v-else class="folders-grid file-grid">
                    <article v-for="node in (split ? files : state.nodes)" :key="node.id" class="folder-card file-card" :class="{ selected: selectedIds.includes(node.id) }"
                      tabindex="0" @click="select(node,$event)" @dblclick="open(node)" @keydown.enter.stop="open(node)" @keydown.space.prevent.stop="open(node)" @contextmenu.prevent="showMenu($event,'item',node,true)">
                      <span class="folder-glyph" :class="'tone-' + tone(node)"><component :is="fileIcon(node)" :size="27" /></span>
                      <button class="icon-button node-menu" :aria-label="t('actions') + ' ' + node.name" @click.stop="showMenu($event,'item',node)"><Ellipsis :size="18" /></button>
                      <strong>{{ node.name }}</strong><small>{{ fileLabel(node) }}{{ node.type === 'file' ? ' · ' + bytes(node.size) : '' }}</small>
                    </article>
                  </div>
                  <button v-if="cursor" class="text-button pagination" @click="load(true)">{{ t('loadMore') }}</button>
                </section>
              </template>
            </template>
          </div>

          <aside v-if="state.inspector" class="inspector glass" :aria-label="t('details')">
            <div class="inspector-head"><h2>{{ t('details') }}</h2><button class="icon-button" :aria-label="t('close')" @click="state.inspector = false"><X :size="18" /></button></div>
            <template v-if="selected">
              <span class="folder-glyph" :class="'tone-' + tone(selected)"><component :is="fileIcon(selected)" :size="26" /></span>
              <h3>{{ selected.name }}</h3><p v-if="selectedIds.length > 1">{{ t('selected') }} {{ selectedIds.length }}</p>
              <dl><div><dt>{{ t('type') }}</dt><dd>{{ fileLabel(selected) }}</dd></div><div><dt>{{ t('size') }}</dt><dd>{{ selected.type === 'folder' ? '—' : bytes(selected.size) }}</dd></div><div><dt>{{ t('updated') }}</dt><dd>{{ displayDate(selected.updated_at) }}</dd></div></dl>
              <UButton v-if="page !== 'trash'" color="neutral" variant="outline" @click="open(selected)">{{ t(selected.type === 'folder' ? 'open' : 'preview') }}</UButton>
            </template>
            <div v-else class="inspector-empty"><Info :size="23" /><p>{{ t('selectItem') }}</p></div>
          </aside>
        </template>
      </main>

      <nav class="mobile-nav glass" :aria-label="t('workspace')">
        <NuxtLink v-for="item in nav.filter(item => ['drive','recent','starred','shared'].includes(item.id))" :key="item.id" :to="item.path" :class="{ active: page === item.id }"><component :is="item.icon" :size="20" /><span>{{ t(item.id) }}</span></NuxtLink>
        <button :aria-label="t('create')" @click="showMenu($event, 'new')"><Plus :size="22" /><span>{{ t('create') }}</span></button>
      </nav>
    </div>

    <div v-if="dragDepth" class="drop-overlay" aria-live="polite"><CloudUpload :size="46" /><strong>{{ t('uploadDrop') }}</strong></div>

    <section v-if="showTransfers" class="transfer-panel glass" :aria-label="t('transfers')">
      <div class="transfer-head"><span class="transfer-symbol"><CloudUpload :size="18" /></span><strong>{{ t('transfers') }}</strong><button class="icon-button" :aria-label="t('close')" @click="showTransfers = false"><X :size="17" /></button></div>
      <p v-if="!transfers.length" class="transfer-empty">{{ t('empty') }}</p>
      <div v-for="transfer in transfers" :key="transfer.key" class="transfer-row">
        <div><strong>{{ transfer.name }}</strong><small>{{ transfer.error || transferLabel(transfer) }}<template v-if="transfer.state === 'running' && transfer.speed"> · {{ bytes(transfer.speed) }}/s</template></small></div>
        <div class="transfer-controls">
          <button v-if="['running','queued'].includes(transfer.state)" class="icon-button" :aria-label="t('pause')" @click="pause(transfer)"><Pause :size="15" /></button>
          <button v-if="['paused','error'].includes(transfer.state)" class="icon-button" :aria-label="t(transfer.file ? 'resume' : 'chooseOriginal')" @click="resume(transfer)"><Play :size="15" /></button>
          <button v-if="['running','paused','queued','error'].includes(transfer.state)" class="icon-button" :aria-label="t('cancel')" @click="cancelTransfer(transfer)"><X :size="15" /></button>
          <Check v-if="transfer.state === 'done'" :size="17" class="transfer-ok" />
          <Info v-if="transfer.state === 'degraded'" :size="17" />
        </div>
        <progress v-if="activeCount && transfer.state !== 'done' && transfer.state !== 'degraded'" :value="transfer.progress" max="100" :aria-label="transfer.name"></progress>
      </div>
      <button v-if="transfers.some(item => ['done','degraded'].includes(item.state))" class="text-button transfer-clear" @click="transfers = transfers.filter(item => !['done','degraded'].includes(item.state))">{{ t('clear') }}</button>
    </section>

    <input ref="fileInput" type="file" multiple hidden @change="onFiles($event)" />
    <input ref="folderInput" type="file" multiple webkitdirectory hidden @change="onFiles($event, true)" />
    <input ref="originalInput" type="file" hidden @change="onOriginal" />
  </div>
  <Teleport to="body">
    <div v-if="menu" class="menu-dismiss" @click="menu = undefined"></div>
    <div v-if="menu" class="pop-menu glass" :style="{ left: menu.x + 'px', [menu.reverse ? 'bottom' : 'top']: menu.y + 'px' }" @keydown="menuKey">
      <template v-if="menu.type === 'new'">
        <button @click="startOperation('folder')"><FolderPlus :size="17" /> {{ t('newFolder') }}</button>
        <button @click="chooseFiles()"><CloudUpload :size="17" /> {{ t('upload') }}</button>
        <button @click="chooseFiles(true)"><FolderOpen :size="17" /> {{ t('uploadFolder') }}</button>
      </template>
      <template v-else-if="menu.type === 'sort'">
        <button v-for="option in [{id:'name', label:'name'},{id:'updated_at',label:'updated'},{id:'size',label:'size'}] as const" :key="option.id" @click="pickSort(option.id)">
          <ArrowUpDown :size="16" /> {{ t(option.label) }} <Check v-if="sort === option.id" :size="16" class="menu-check" />
        </button>
      </template>
      <template v-else-if="menu.type === 'account'">
        <div class="menu-account"><strong>{{ state.account?.name || t('demo') }}</strong><small>{{ state.account?.email || t('demoOnly') }}</small></div>
        <button @click="router.push('/settings'); menu = undefined"><Settings :size="17" /> {{ t('settings') }}</button>
        <button v-if="state.demo" @click="router.push('/login'); menu = undefined"><ExternalLink :size="17" /> {{ t('signIn') }}</button>
        <button v-else @click="signOut"><ExternalLink :size="17" /> {{ t('signOut') }}</button>
      </template>
      <template v-else-if="menu.item">
        <template v-if="page === 'trash'">
          <button @click="restore(menu!.item!)"><RotateCcw :size="17" /> {{ t('restore') }}</button>
          <button class="danger-text" @click="startOperation('purge', menu!.item!)"><Trash2 :size="17" /> {{ t('purge') }}</button>
        </template>
        <template v-else>
          <button @click="open(menu!.item!); menu = undefined"><component :is="menu.item.type === 'folder' ? FolderOpen : File" :size="17" /> {{ t(menu.item.type === 'folder' ? 'open' : 'preview') }}</button>
          <button v-if="menu.item.type === 'file'" @click="download(menu!.item!)"><ArrowDownToLine :size="17" /> {{ t('download') }}</button>
          <button v-if="menu.item.type === 'file'" @click="startOperation('share',menu!.item!)"><Link2 :size="17" /> {{ t('share') }}</button>
          <button @click="star(menu!.item!)"><Star :size="17" /> {{ t(menu.item.starred ? 'removeStar' : 'addStar') }}</button>
          <button @click="startOperation('rename',menu!.item!)"><FileText :size="17" /> {{ t('rename') }}</button>
          <button @click="startOperation('move',menu!.item!)"><Folder :size="17" /> {{ t('move') }}</button>
          <button @click="selectedIds = [menu!.item!.id]; state.inspector = true; menu = undefined"><Info :size="17" /> {{ t('details') }}</button>
          <button class="danger-text" @click="startOperation('delete',menu!.item!)"><Trash2 :size="17" /> {{ t('delete') }}</button>
        </template>
      </template>
    </div>
    <div v-if="notice" class="local-toast glass" role="status"><Info :size="18" /> <span>{{ notice }}</span><button class="icon-button" :aria-label="t('close')" @click="notice = ''"><X :size="16" /></button></div>
  </Teleport>

  <UModal v-model:open="dialogOpen" :title="t(operation === 'folder' ? 'newFolder' : operation || 'actions')" :description="operationNode?.name || undefined">
    <template #body>
      <form class="form-stack" @submit.prevent="saveOperation">
        <template v-if="operation === 'folder' || operation === 'rename'">
          <label>{{ t('name') }}<input v-model="operationValue" :placeholder="t('newFolderPlaceholder')" required maxlength="200" /></label>
          <div v-if="operation === 'folder'" class="palette">
            <button v-for="color in folderColors" :key="color" type="button" class="color-button" :class="'tone-' + color" :aria-label="color" :aria-pressed="operationColor === color" @click="operationColor = color"><Check v-if="operationColor === color" :size="16" /><Folder v-else :size="17" /></button>
          </div>
        </template>
        <label v-if="operation === 'move'">{{ t('selectFolder') }}<select v-model="operationValue"><option value="">{{ t('root') }}</option><option v-for="folder in destinations" :key="folder.id" :value="folder.id">{{ folder.name }}</option></select></label>
        <p v-if="operation === 'delete' || operation === 'purge'">{{ t(operation === 'delete' ? 'deleteConfirm' : 'purgeConfirm') }}</p>
        <template v-if="operation === 'share'">
          <template v-if="state.demo"><p>{{ t('demoShare') }}</p><div class="form-actions"><UButton to="/login" @click="operation = null">{{ t('signIn') }}</UButton></div></template>
          <template v-else>
            <label>{{ t('linkPassword') }}<input v-model="shareForm.password" type="password" :placeholder="t('optional')" minlength="6" maxlength="72" /></label>
            <label>{{ t('expiry') }}<input v-model="shareForm.expiry" type="datetime-local" /></label>
            <label>{{ t('maxDownloads') }}<input v-model.number="shareForm.max" type="number" min="1" max="100000" :placeholder="t('optional')" /></label>
            <div v-if="shareUrl" class="copy-box"><input :value="shareUrl" :aria-label="t('link')" readonly @focus="($event.currentTarget as HTMLInputElement).select()" /><UButton type="button" @click="copyLink">{{ t('copy') }}</UButton></div>
            <div v-if="shareLinks.length" class="link-list"><strong>{{ t('links') }}</strong><div v-for="link in shareLinks" :key="link.id"><Link2 :size="15" /><span>{{ link.expires_at ? displayDate(link.expires_at) : '∞' }}</span><button type="button" class="text-button danger-text" @click="revoke(link.id)">{{ t('revoke') }}</button></div></div>
          </template>
        </template>
        <p v-if="operationError" class="form-error" role="alert">{{ operationError }}</p>
        <div v-if="operation !== 'share' || !state.demo" class="form-actions">
          <UButton type="button" color="neutral" variant="outline" @click="operation = null">{{ t('cancel') }}</UButton>
          <UButton type="submit" :color="operation === 'delete' || operation === 'purge' ? 'error' : 'primary'" :loading="operationBusy">
            {{ t(operation === 'share' ? 'createLink' : operation === 'folder' ? 'create' : operation === 'delete' || operation === 'purge' ? operation : 'save') }}
          </UButton>
        </div>
      </form>
    </template>
  </UModal>

  <UModal v-model:open="previewOpen" :title="preview?.name || t('preview')" :description="preview ? fileLabel(preview) + ' · ' + bytes(preview.size) : undefined" :ui="{ content:'quicklook-modal' }">
    <template #body>
      <div v-if="previewBusy" class="loading"><LoaderCircle :size="23" /> {{ t('loading') }}</div>
      <p v-else-if="previewError" class="form-error" role="alert">{{ previewError }}</p>
      <div v-else-if="preview" class="quicklook">
        <img v-if="mediaType(preview) === 'image'" :src="previewUrl" :alt="preview.name" @error="previewError = t('noPreview')" />
        <video v-else-if="mediaType(preview) === 'video'" :src="previewUrl" controls @error="previewError = t('noPreview')"></video>
        <audio v-else-if="mediaType(preview) === 'audio'" :src="previewUrl" controls @error="previewError = t('noPreview')"></audio>
        <iframe v-else-if="mediaType(preview) === 'pdf'" :src="previewUrl" :title="preview.name"></iframe>
        <pre v-else-if="mediaType(preview) === 'text'">{{ previewText }}</pre>
        <p v-else>{{ t('unsupported') }}</p>
      </div>
    </template>
    <template v-if="preview" #footer>
      <div class="preview-footer">
        <div class="preview-adjacent">
          <button class="icon-button" :disabled="files.findIndex(item => item.id === preview?.id) < 1" :aria-label="t('back')" @click="adjacentPreview(-1)"><ArrowLeft :size="17" /></button>
          <button class="icon-button" :disabled="files.findIndex(item => item.id === preview?.id) < 0 || files.findIndex(item => item.id === preview?.id) >= files.length - 1" :aria-label="t('next')" @click="adjacentPreview(1)"><ArrowRight :size="17" /></button>
        </div>
        <UButton color="neutral" variant="outline" @click="startOperation('share',preview)"><Link2 :size="16" /> {{ t('share') }}</UButton>
        <UButton @click="download(preview!)"><ArrowDownToLine :size="17" /> {{ t('download') }}</UButton>
      </div>
    </template>
  </UModal>
</template>
