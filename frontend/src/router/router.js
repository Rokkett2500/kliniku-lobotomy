import { createRouter, createWebHistory } from 'vue-router'
import LoginView from '../views/auth/LoginView.vue'
import AdminDokterLoginView from '../views/auth/AdminDokterLoginView.vue'
import ForgotPasswordView from '../views/auth/ForgotPasswordView.vue'
import ResetPasswordView from '../views/auth/ResetPasswordView.vue'
import RegisterView from '../views/auth/RegisterView.vue'
import PatientLayout from '../layouts/PatientLayout.vue'
import BerandaView from '../views/pasien/BerandaView.vue'
import BookingView from '../views/pasien/BookingView.vue'
import RiwayatView from '../views/pasien/RiwayatView.vue'
import ProfilView from '../views/pasien/ProfilView.vue'
import DokterDashboardView from '../views/dokter/DokterDashboardView.vue'
import DashboardView from '../views/admin/DashboardView.vue'
import PendaftaranView from '../views/admin/PendaftaranView.vue'
import JadwalKuotaView from '../views/admin/JadwalKuotaView.vue'
import LaporanView from '../views/admin/LaporanView.vue'
import TvDisplayView from '../views/tv/TvDisplayView.vue'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    {
      path: '/',
      redirect: '/login' // Biar pas dibuka pertama langsung ke halaman Login
    },
    {
      path: '/login',
      name: 'login',
      component: LoginView
    },
    {
      path: '/login/admin-dokter',
      name: 'login-admin-dokter',
      component: AdminDokterLoginView
    },
    {
      path: '/login-admin-dokter',
      redirect: '/login/admin-dokter'
    },
    {
      path: '/login-staff',
      redirect: '/login/admin-dokter'
    },
    {
      path: '/register',
      name: 'register',
      component: RegisterView
    },
    {
      path: '/lupa-kata-sandi',
      name: 'lupa-kata-sandi',
      component: ForgotPasswordView
    },
    {
      path: '/reset-kata-sandi',
      name: 'reset-kata-sandi',
      component: ResetPasswordView
    },
    // Rute Portal Dokter
    {
      path: '/dokter',
      name: 'dokter-dashboard',
      component: DokterDashboardView
    },
    // Rute Portal Admin Loket
    {
      path: '/admin',
      name: 'admin-dashboard',
      component: DashboardView
    },
    {
      path: '/admin/pendaftaran',
      name: 'admin-pendaftaran',
      component: PendaftaranView
    },
    {
      path: '/admin/jadwal',
      name: 'admin-jadwal',
      component: JadwalKuotaView
    },
    {
      path: '/admin/laporan',
      name: 'admin-laporan',
      component: LaporanView
    },
    // Rute Simulasi TV Ruang Tunggu
    {
      path: '/tv',
      name: 'tv-display',
      component: TvDisplayView
    },
    {
      path: '/simulasi-tv',
      redirect: '/tv'
    },
    // Rute Pasien yang dibungkus oleh PatientLayout
    {
      path: '/',
      component: PatientLayout,
      children: [
        {
          path: 'beranda',
          name: 'beranda',
          component: BerandaView
        },
        {
          path: 'booking',
          name: 'booking',
          component: BookingView
        },
        {
          path: 'riwayat',
          name: 'riwayat',
          component: RiwayatView
        },
        {
          path: 'profil',
          name: 'profil',
          component: ProfilView
        }
      ]
    }
  ]
})

const publicRoutes = [
  '/login',
  '/login/admin-dokter',
  '/register',
  '/lupa-kata-sandi',
  '/reset-kata-sandi',
  '/tv',
]

const authOnlyPages = [
  '/login',
  '/login/admin-dokter',
  '/register',
  '/lupa-kata-sandi',
  '/reset-kata-sandi',
]

const patientRoutes = ['/beranda', '/booking', '/riwayat', '/profil']

const getHomeRouteByRole = (role) => {
  if (role === 'dokter') return '/dokter'
  if (role === 'admin' || role === 'staf') return '/admin'
  return '/beranda'
}

router.beforeEach((to) => {
  const token = localStorage.getItem('token')
  const role = String(localStorage.getItem('role') || '').toLowerCase()

  if (!publicRoutes.includes(to.path) && !token) {
    return '/login'
  }

  if (token && authOnlyPages.includes(to.path)) {
    return getHomeRouteByRole(role)
  }

  if (to.path.startsWith('/admin') && role !== 'admin' && role !== 'staf') {
    return '/login/admin-dokter'
  }

  if (to.path.startsWith('/dokter') && role !== 'dokter') {
    return '/login/admin-dokter'
  }

  if (patientRoutes.includes(to.path) && role !== 'pasien') {
    return getHomeRouteByRole(role)
  }
})

export default router
