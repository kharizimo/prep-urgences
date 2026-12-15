<script setup>
import { onMounted } from 'vue'
import { useRoute } from 'vue-router'
import Navbar from './components/Navbar.vue'
import Footer from './components/Footer.vue'
import Header from './components/Header.vue'
import AxeToggle from './components/AxeToggle.vue';
import BackToTop from './components/BackToTop.vue'
import LanguageSwitcher from './components/LanguageSwitcher.vue'
import { useStore } from './store'

const store = useStore()
const route = useRoute()
onMounted(() => store.loadProvinces())

// Sur les pages hors-layout (connexion : meta.authPage), on masque la coquille.
const isAuthPage = () => route.meta?.authPage === true


</script>
<template>
  <Navbar v-show="!isAuthPage()" />
  <div v-if="isAuthPage()" class="position-fixed top-0 end-0 m-3" style="z-index: 1080">
    <LanguageSwitcher />
  </div>
  <main class="flex-grow-1" :class="isAuthPage() ? '' : 'py-4'">
      <div class="container" v-if="isAuthPage()">
        <RouterView :key="route.path"/>
      </div>
      <div class="container" v-else>
        <Header v-show="true"><div class="page-header-actions">
          <AxeToggle :axes="['Global','Hopitaux','Rapide']"/>
          <div class="text-end" id="custom-btn"></div>
        </div></Header>
        <RouterView :key="route.path"/>
      </div>
    </main>
  <Footer v-show="!isAuthPage()" />
  <BackToTop v-show="!isAuthPage()" />
</template>
