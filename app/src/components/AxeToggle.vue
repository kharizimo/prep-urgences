<template><div class="axis-toggle btn-group" role="group" :aria-label="t('axis.group')">
    <input type="radio" value="Global" id="axis-global" class="btn-check" v-model="store.STATES.axe">
    <label for="axis-global" class="btn btn-outline-primary">{{ t('axis.global') }}</label>
    <input type="radio" value="Hopitaux" id="axis-hopital" class="btn-check" v-model="store.STATES.axe">
    <label for="axis-hopital" class="btn btn-outline-primary">{{ t('axis.hospitals') }}</label>
    <input type="radio" value="Rapide" id="axis-rapide" class="btn-check" v-model="store.STATES.axe">
    <label for="axis-rapide" class="btn btn-outline-success">{{ t('axis.rapid') }}</label>
</div></template>
<script setup>
import { onMounted } from 'vue'
import { useStore } from '../store';
import { t } from '../i18n';
const store = useStore()
onMounted(()=>{
    if (!store.STATES.axe) {
        store.STATES.axe = store.CONSTANTES.axe?.[0] || 'Global'
    }
})
</script>
