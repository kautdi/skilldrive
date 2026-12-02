import { defineStore } from 'pinia'
import type { Account, Node } from '~/lib/drive'

export const useWorkspace = defineStore('workspace', () => {
  const account = ref<Account | null>(null)
  const nodes = ref<Node[]>([])
  const demo = ref(true)
  const inspector = ref(false)
  const view = ref<'list' | 'grid'>('list')
  const theme = ref('system')
  const reducedTransparency = ref(false)
  function preferences() {
    view.value = localStorage.getItem('cd-view') === 'grid' ? 'grid' : 'list'
    theme.value = localStorage.getItem('cd-theme') || 'system'
    reducedTransparency.value = localStorage.getItem('cd-opacity') === 'true'
  }
  return { account, nodes, demo, inspector, view, theme, reducedTransparency, preferences }
})
