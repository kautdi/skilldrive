export default defineAppConfig({
  ui: {
    colors: { primary: 'blue', neutral: 'slate' },
    button: { slots: { base: 'rounded-xl font-semibold' } },
    modal: { slots: { content: 'rounded-2xl', title: 'text-lg', body: 'sm:p-6' } },
  },
})
