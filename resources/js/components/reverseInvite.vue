<script setup>
import { ref } from 'vue'
import { useTranslate } from '@tolgee/vue'
import { MailPlus, Link2, Mail, Copy, Check, CircleX } from 'lucide-vue-next'
import { sendReverseShareInvite } from '../api'
import { useToast } from 'vue-toastification'
import { domData } from '../domData'
import { useBusy } from '../composables/useBusy'
import BusyButton from './busyButton.vue'
import SlideUpSheet from './SlideUpSheet.vue'

const { t } = useTranslate()
const toast = useToast()
const { busy: sending, run } = useBusy()
const open = ref(false)
const mode = ref('link')
const emptyInvite = () => ({ label: '', email: '', name: '', message: '' })
const invite = ref(emptyInvite())
const generatedLink = ref('')
const linkCopied = ref(false)
const errors = ref({})

const resetForm = () => {
  invite.value = emptyInvite()
  errors.value = {}
  generatedLink.value = ''
  linkCopied.value = false
}

const buildInviteLink = (inviteCode) => {
  const appUrl = domData().application_url || window.location.origin
  return `${appUrl}/?invite_code=${inviteCode}`
}

const sendReverseInvite = () => run(async () => {
  errors.value = {}
  const isLinkMode = mode.value === 'link'
  const label = isLinkMode ? invite.value.label.trim() : ''

  if (isLinkMode && !label) {
    errors.value.label = t.value('reverse_invite_send.label_required')
    return
  }

  if (!isLinkMode && !invite.value.email.trim()) {
    errors.value.email = t.value('reverse_invite_send.email_required')
    return
  }

  if (!isLinkMode && !invite.value.name.trim()) {
    errors.value.name = t.value('reverse_invite_send.name_required')
    return
  }

  try {
    const result = await sendReverseShareInvite(
      isLinkMode ? '' : invite.value.email.trim(),
      isLinkMode ? '' : invite.value.name.trim(),
      invite.value.message.trim(),
      label
    )
    if (isLinkMode) {
      const inviteCode = result?.data?.invite?.invite_code
      generatedLink.value = buildInviteLink(inviteCode)
    } else {
      open.value = false
      resetForm()
      toast.success(t.value('reverse_invite_send.success'))
    }
  } catch (error) {
    if (error.message === 'No account found for this email') {
      toast.error(t.value('reverse_invite_send.no_account_error'))
    } else {
      toast.error(error.message || t.value('reverse_invite_send.error'))
    }
  }
})

const copyLink = async () => {
  try {
    await navigator.clipboard.writeText(generatedLink.value)
    linkCopied.value = true
    setTimeout(() => {
      linkCopied.value = false
    }, 1500)
  } catch {
    toast.error(t.value('settings.myShares.link_copy_failed'))
  }
}

defineExpose({
  showReverseInviteForm: () => {
    resetForm()
    mode.value = 'link'
    open.value = true
  }
})
</script>

<template>
  <SlideUpSheet
    v-model:open="open"
    :description="$t('settings.reverse_invite.description')"
    :before-close="() => !sending"
  >
    <template #title><MailPlus aria-hidden="true" />{{ $t('settings.title.reverse_invite') }}</template>
    <form id="reverse-invite" class="sheet-form" @submit.prevent="sendReverseInvite">
      <div class="mode-toggle" role="group">
        <button
          type="button"
          class="mode-toggle-btn"
          :class="{ active: mode === 'link' }"
          :aria-pressed="mode === 'link'"
          :disabled="sending"
          @click="mode = 'link'"
        >
          <Link2 aria-hidden="true" />
          {{ $t('reverse_invite_send.mode_link') }}
        </button>
        <button
          type="button"
          class="mode-toggle-btn"
          :class="{ active: mode === 'email' }"
          :aria-pressed="mode === 'email'"
          :disabled="sending"
          @click="mode = 'email'"
        >
          <Mail aria-hidden="true" />
          {{ $t('reverse_invite_send.mode_email') }}
        </button>
      </div>

      <template v-if="mode === 'link'">
        <label>
          {{ $t('reverse_invite_send.label') }}
          <input
            type="text"
            v-model.trim="invite.label"
            data-autofocus
            maxlength="255"
            required
            :placeholder="$t('reverse_invite_send.label_placeholder')"
            :class="{ error: errors.label }"
            :disabled="sending"
          />
          <span class="error-message" v-if="errors.label">{{ errors.label }}</span>
        </label>

        <div class="link-result" v-if="generatedLink">
          <div class="link-result-label">{{ $t('reverse_invite_send.your_link') }}</div>
          <div class="link-result-value">
            <span class="link-url">{{ generatedLink }}</span>
            <button type="button" class="copy-link" @click="copyLink">
              <Check v-if="linkCopied" aria-hidden="true" />
              <Copy v-else aria-hidden="true" />
              {{ linkCopied ? $t('reverse_invite_send.copied') : $t('reverse_invite_send.copy') }}
            </button>
          </div>
        </div>
      </template>

      <template v-else>
        <label>
          {{ $t('settings.users.email') }}
          <input
            type="email"
            v-model.trim="invite.email"
            data-autofocus
            maxlength="255"
            required
            :class="{ error: errors.email }"
            :disabled="sending"
          />
          <span class="error-message" v-if="errors.email">{{ errors.email }}</span>
        </label>
        <label>
          {{ $t('settings.users.name') }}
          <input
            type="text"
            v-model.trim="invite.name"
            maxlength="255"
            required
            :class="{ error: errors.name }"
            :disabled="sending"
          />
          <span class="error-message" v-if="errors.name">{{ errors.name }}</span>
        </label>
        <label>
          {{ $t('invite.labels.message') }}
          <textarea v-model="invite.message" :placeholder="$t('invite.message')" rows="3" :disabled="sending"></textarea>
        </label>
      </template>
    </form>
    <template #footer-end>
      <BusyButton
        type="submit"
        form="reverse-invite"
        :busy="sending"
        :disabled="mode === 'link' ? !invite.label.trim() : (!invite.email.trim() || !invite.name.trim())"
      >
        <template #icon>
          <Link2 v-if="mode === 'link'" aria-hidden="true" />
          <Mail v-else aria-hidden="true" />
        </template>
        {{ mode === 'link' ? $t('reverse_invite_send.create_link') : $t('button.reverse_share_invite_send') }}
      </BusyButton>
      <button type="button" class="secondary" :disabled="sending" @click="open = false">
        <CircleX aria-hidden="true" />{{ $t('settings.cancel') }}
      </button>
    </template>
  </SlideUpSheet>
</template>

<style scoped lang="scss">
.mode-toggle {
  width: 100%;
  display: flex;
  gap: 8px;

  .mode-toggle-btn {
    flex: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding: 8px;
    border-radius: 8px;
    background: var(--panel-item-background-color);
    color: var(--panel-text-color);
    border: 1px solid var(--panel-border-color, transparent);
    cursor: pointer;
    opacity: 0.65;
    transition: all 0.2s ease;

    &.active {
      opacity: 1;
      border-color: var(--primary-button-background-color);
      background: var(--primary-button-background-color);
      color: var(--primary-button-text-color);
    }
  }
}

.link-result {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 6px;
  color: var(--panel-text-color);

  .link-result-label {
    font-weight: 600;
  }

  .link-result-value {
    display: flex;
    align-items: center;
    gap: 8px;

    .link-url {
      flex: 1;
      padding: 8px;
      border-radius: 6px;
      background: var(--panel-item-background-color);
      word-break: break-all;
      font-size: 13px;
    }

    .copy-link {
      width: auto;
      display: flex;
      align-items: center;
      gap: 6px;
      white-space: nowrap;
    }
  }
}
</style>
