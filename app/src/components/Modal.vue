<script setup>
// ---------------------------------------------------------------
// MODALE GÉNÉRIQUE (Bootstrap)
// ---------------------------------------------------------------
//   Utilisation déclarative (recommandée) :
//     <Modal v-model="open" title="Titre"> …corps… </Modal>
//
//   Utilisation impérative (compatibilité Test.vue) :
//     modalRef.value.showModal(callback)
//     modalRef.value.close()
//
//   Le composant gère : téléportation dans <body>, fond assombri,
//   fermeture par Échap / clic sur le fond, verrouillage du défilement
//   de la page, focus initial et piège de tabulation.
// ---------------------------------------------------------------
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { t } from '../i18n'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  title: { type: String, default: '' },
  // sm | lg | xl (taille Bootstrap) ; vide = taille par défaut.
  size: { type: String, default: 'lg' },
  scrollable: { type: Boolean, default: true },
  closeOnBackdrop: { type: Boolean, default: true },
  closeOnEscape: { type: Boolean, default: true },
  busy: { type: Boolean, default: false }
})

const emit = defineEmits(['update:modelValue', 'close', 'opened'])

const visible = ref(props.modelValue)
const dialogRef = ref(null)
const previouslyFocused = ref(null)
const titleId = `modal-title-${Math.random().toString(36).slice(2, 9)}`

const dialogClass = computed(() => [
  props.scrollable ? 'modal-dialog-scrollable' : '',
  props.size ? `modal-${props.size}` : ''
])

watch(() => props.modelValue, value => {
  if (value !== visible.value) visible.value = value
})

watch(visible, async value => {
  if (value !== props.modelValue) emit('update:modelValue', value)

  if (value) {
    previouslyFocused.value = document.activeElement
    document.body.classList.add('modal-open')
    await nextTick()
    // Priorité au premier champ de saisie : le bouton de fermeture, présent
    // avant lui dans le DOM, capterait sinon le focus d'ouverture.
    const target = dialogRef.value?.querySelector(
      'input:not([disabled]), select:not([disabled]), textarea:not([disabled])'
    ) || dialogRef.value?.querySelector(
      '[autofocus], button:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])'
    )
    target?.focus?.()
    emit('opened')
  } else {
    document.body.classList.remove('modal-open')
    previouslyFocused.value?.focus?.()
  }
})

const close = (reason = 'close') => {
  if (props.busy) return
  visible.value = false
  emit('close', reason)
}

const onBackdrop = event => {
  if (event.target === event.currentTarget && props.closeOnBackdrop) close('backdrop')
}

const onKeydown = event => {
  if (!visible.value) return

  if (event.key === 'Escape' && props.closeOnEscape) {
    event.preventDefault()
    close('escape')
    return
  }

  if (event.key !== 'Tab' || !dialogRef.value) return

  const focusables = [...dialogRef.value.querySelectorAll(
    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
  )].filter(element => element.offsetParent !== null)

  if (!focusables.length) return

  const first = focusables[0]
  const last = focusables[focusables.length - 1]

  if (event.shiftKey && document.activeElement === first) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && document.activeElement === last) {
    event.preventDefault()
    first.focus()
  }
}

const showModal = callback => {
  visible.value = true
  if (typeof callback === 'function') nextTick(callback)
}

const hideModal = () => close('programmatic')

onMounted(() => window.addEventListener('keydown', onKeydown))

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown)
  document.body.classList.remove('modal-open')
})

defineExpose({ showModal, hideModal, close })
</script>

<template>
  <Teleport to="body">
    <div
      v-if="visible"
      class="modal fade show d-block"
      tabindex="-1"
      role="dialog"
      aria-modal="true"
      :aria-labelledby="title ? titleId : undefined"
      @click="onBackdrop"
    >
      <div ref="dialogRef" class="modal-dialog modal-dialog-centered" :class="dialogClass" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <slot name="header">
              <h5 v-if="title" :id="titleId" class="modal-title">{{ title }}</h5>
            </slot>
            <button
              type="button"
              class="btn-close"
              :aria-label="t('common.close')"
              :disabled="busy"
              @click="close('close-button')"
            ></button>
          </div>
          <slot />
        </div>
      </div>
    </div>

    <div v-if="visible" class="modal-backdrop fade show"></div>
  </Teleport>
</template>
