import {createRouter, createWebHistory} from 'vue-router'
import Home from './pages/HomePage.vue'
import Evaluations from './pages/Evaluations.vue'
import EvaluationDetail from './pages/EvaluationDetail.vue'
import EvaluationActivityPlan from './pages/EvaluationActivityPlan.vue'
import Test from './pages/Test.vue'
import NotFound from './pages/NotFound.vue'
import Referentiel from './pages/Referentiel.vue'
import Login from './pages/Login.vue'
import PasswordForgot from './pages/PasswordForgot.vue'
import PasswordOtp from './pages/PasswordOtp.vue'
import PasswordNew from './pages/PasswordNew.vue'
import Users from './pages/Users.vue'
import Remote from './pages/Remote.vue'
import ReferentielSante from './pages/ReferentielSante.vue'
import {useStore} from './store'

// Écrans « Paramètres » : un seul composant, quatre niveaux du
// référentiel sanitaire. Le niveau est passé en prop par la route.
const territories = roles => ({component: ReferentielSante, meta: {requiresAuth: true, roles}})
const ADMIN = ['Master', 'Admin']

const routes = [
    {path:'/',component:Home,meta:{requiresAuth:true}},
    {path:'/evaluations',component:Evaluations,meta:{requiresAuth:true}},
    {path:'/evaluation/:id/planning',component:EvaluationActivityPlan,meta:{requiresAuth:true}},
    {path:'/evaluation/:id',component:EvaluationDetail,meta:{requiresAuth:true}},
    {path:'/referentiel',component:Referentiel,meta:{requiresAuth:true}},
    {path:'/pyramide-sanitaire',component:ReferentielSante,meta:{requiresAuth:true},props:{niveau:'provinces'}},
    {path:'/users',component:Users,meta:{requiresAuth:true,roles:ADMIN}},
    {path:'/remote',component:Remote,meta:{requiresAuth:true,roles:ADMIN}},
    {path:'/provinces',...territories(),props:{niveau:'provinces'}},
    {path:'/zones-sante',...territories(),props:{niveau:'zones_sante'}},
    {path:'/aires-sante',...territories(),props:{niveau:'aires_sante'}},
    {path:'/ess',...territories(),props:{niveau:'ess'}},
    {path:'/login',component:Login,meta:{requiresAuth:false,authPage:true}},
    // Reinitialisation du mot de passe : les etapes 2 et 3 dependent
    // d'un code/jeton detenu en memoire (cf. passwordReset.js). Un
    // rechargement de page les invalide et renvoie a l'etape 1.
    {path:'/mot-de-passe-oublie',component:PasswordForgot,meta:{requiresAuth:false,authPage:true}},
    {path:'/mot-de-passe-otp',component:PasswordOtp,meta:{requiresAuth:false,authPage:true}},
    {path:'/mot-de-passe-nouveau',component:PasswordNew,meta:{requiresAuth:false,authPage:true}},
    {path:'/test',component:Test,meta:{requiresAuth:true}},
    {path: '/:pathMatch(.*)*',name: 'NotFound',component: NotFound,meta:{requiresAuth:false}}
]

export const router = createRouter({
    history:createWebHistory(),
    routes
})

// ---------------------------------------------------------------
// GARDE DE NAVIGATION — authentification + rôles.
//   - non connecté  -> redirection vers /login (avec retour prévu).
//   - connecté      -> navigation libre, sauf routes restreintes par
//     meta.roles (page Utilisateurs / Remote réservées Master+Admin).
//   - /login        -> zone invité : si déjà connecté, on renvoie à l'accueil.
// ---------------------------------------------------------------
router.beforeEach(to => {
    const store = useStore()

    if (to.meta.requiresAuth === false) {
        if (to.meta.authPage && store.isLoggedIn) return {path: '/'}
        return true
    }

    if (!store.isLoggedIn) {
        return {path: '/login', query: {redirect: to.fullPath}}
    }

    const allowed = to.meta.roles
    if (Array.isArray(allowed) && allowed.length && !allowed.includes(store.role)) {
        return {path: '/'}
    }
    return true
})