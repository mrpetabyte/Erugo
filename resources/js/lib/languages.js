import { ref } from 'vue'

// The visitor menu uses native names. Administrators see translated names.
// Fork note: this fork only maintains English and German translations,
// so the selector is intentionally limited to these two languages.
export const languages = [
  { code: 'en', name: 'English', label: 'english', flag: 'gb' },
  { code: 'de', name: 'Deutsch', label: 'german', flag: 'de' }
]

export function languageOptions(preferred, configured) {
  const supported = code => languages.some(language => language.code === code)
  return {
    language: [preferred, configured].find(supported) || 'en',
    fallbackLanguage: 'en'
  }
}

// Date and size formatters also follow in-page language changes. Intl uses
// Brazilian Portuguese for bare 'pt', which here means Portugal.
export const formatLocale = ref('en-GB')

export function localeFor(code, browserLocale) {
  if (code === 'pt') return 'pt-PT'
  if (browserLocale?.split('-')[0] === code) return browserLocale
  return code === 'en' ? 'en-GB' : code
}

// EmailTemplatesController returns the unversioned template name, e.g.
// reverseShareInviteMail, whose translation key is "Reverse Share Invite".
export function emailTemplateKey(name) {
  return name.replace(/mail$/i, '')
    .replace(/_/g, ' ')
    .replace(/([a-z])([A-Z])/g, '$1 $2')
    .replace(/\b\w/g, char => char.toUpperCase())
}
