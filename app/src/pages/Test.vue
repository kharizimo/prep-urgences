<template>
    <button type="button" class="btn btn-primary" @click="openModal()">
      {{ t('test.openModal') }}
    </button>
    <Modal ref="modalRef" @confirm="submit"><h1>TTTT</h1></Modal>
</template>
<script setup>
import { ref } from 'vue'
import Modal from '../components/Modal.vue'
import { t } from '../i18n'
const modalRef = ref(null)
function openModal() {
  modalRef.value?.showModal(()=>{
    alert(t('test.modalOpened'))
  })
}
function submit(){
    // alert('Formulaire soumis !')
}
</script>
