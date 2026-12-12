<script setup>
import { ref, onMounted, onUnmounted } from 'vue'
import { useRouter, RouterLink } from 'vue-router'
import { authApi } from '@/services/api'
import logoKliniku from '@/assets/logo-kliniku.png'

const router = useRouter()

const nik = ref('')
const email = ref('')
const errorMessage = ref('')
const isSubmitting = ref(false)
const logoSrc = ref(logoKliniku)
const logoLoadError = ref(false)

const handleLogoError = () => {
  if (logoSrc.value !== '/logo-kliniku.png') {
    logoSrc.value = '/logo-kliniku.png'
    return
  }
  logoLoadError.value = true
}

// State Google reCAPTCHA v2
const recaptchaSiteKey = import.meta.env.VITE_RECAPTCHA_SITE_KEY || '6LfEiisuAAAAAM1dgo05Kv4IqPwYUF5NTWbDUN9V'
const recaptchaContainerRef = ref(null)
const recaptchaToken = ref('')
const recaptchaLoadError = ref(false)
let recaptchaWidgetId = null

const renderRecaptchaWidget = () => {
  if (!recaptchaContainerRef.value || !window.grecaptcha?.render || recaptchaWidgetId !== null) {
    return
  }
  try {
    recaptchaWidgetId = window.grecaptcha.render(recaptchaContainerRef.value, {
      sitekey: recaptchaSiteKey,
      callback: (token) => {
        recaptchaToken.value = token
        if (errorMessage.value) {
          errorMessage.value = ''
        }
      },
      'expired-callback': () => {
        recaptchaToken.value = ''
      },
      'error-callback': () => {
        recaptchaToken.value = ''
      },
    })
  } catch (err) {
    console.warn('Gagal merender widget reCAPTCHA:', err)
  }
}

const resetRecaptchaWidget = () => {
  recaptchaToken.value = ''
  if (window.grecaptcha && recaptchaWidgetId !== null) {
    try {
      window.grecaptcha.reset(recaptchaWidgetId)
    } catch (e) {
      // ignore
    }
  }
}

onMounted(() => {
  if (window.grecaptcha?.render) {
    renderRecaptchaWidget()
  } else {
    window.onRecaptchaApiLoad = () => {
      renderRecaptchaWidget()
    }
    const existingScript = document.querySelector('script[src*="google.com/recaptcha/api.js"]')
    if (!existingScript) {
      const script = document.createElement('script')
      script.src = 'https://www.google.com/recaptcha/api.js?onload=onRecaptchaApiLoad&render=explicit'
      script.async = true
      script.defer = true
      script.onerror = () => {
        recaptchaLoadError.value = true
      }
      document.head.appendChild(script)
    }
  }
})

onUnmounted(() => {
  if (window.onRecaptchaApiLoad) {
    delete window.onRecaptchaApiLoad
  }
})

const handleNikInput = (event) => {
  const numericOnly = event.target.value.replace(/\D/g, '').slice(0, 16)
  nik.value = numericOnly
  event.target.value = numericOnly
  if (errorMessage.value) {
    errorMessage.value = ''
  }
}

const handleEmailInput = () => {
  if (errorMessage.value) {
    errorMessage.value = ''
  }
}

const extractApiError = (err, fallback) => {
  const data = err?.response?.data
  if (data?.errors && typeof data.errors === 'object') {
    const firstErr = Object.values(data.errors).flat()[0]
    if (firstErr) return String(firstErr)
  }
  return data?.message || fallback
}

const maskEmailAddress = (rawEmail) => {
  if (!rawEmail || !rawEmail.includes('@')) return rawEmail
  const [localPart, domain] = rawEmail.split('@')
  const visible = localPart.slice(0, Math.min(4, Math.max(1, localPart.length)))
  return `${visible}********@${domain}`
}

const saveSessionAndProceed = ({
  resetSessionId,
  resetToken,
  maskedEmail,
  expiresIn = 600,
}) => {
  try {
    sessionStorage.setItem(
      'kliniku_reset_password_session',
      JSON.stringify({
        reset_session_id: resetSessionId,
        masked_email: maskedEmail,
        expires_in: expiresIn,
        reset_token: resetToken,
      })
    )
  } catch (e) {
    // ignore
  }

  router.push('/reset-kata-sandi')
}

const handleSubmit = async () => {
  if (isSubmitting.value) return

  const trimmedEmail = email.value.trim().toLowerCase()
  if (!nik.value || !trimmedEmail) {
    errorMessage.value = 'NIK dan email terdaftar wajib diisi!'
    return
  }

  if (nik.value.length !== 16) {
    errorMessage.value = 'NIK harus terdiri dari 16 digit angka.'
    return
  }

  const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
  if (!emailRegex.test(trimmedEmail)) {
    errorMessage.value = 'Format alamat email tidak valid!'
    return
  }

  if (!recaptchaToken.value) {
    errorMessage.value = 'Silakan centang verifikasi "Saya bukan robot" (reCAPTCHA) terlebih dahulu.'
    return
  }

  errorMessage.value = ''
  isSubmitting.value = true

  try {
    const response = await authApi.forgotPassword({
      nik: nik.value,
      email: trimmedEmail,
      recaptcha_token: recaptchaToken.value,
    })

    const resData = response.data?.data || {}
    saveSessionAndProceed({
      resetSessionId: resData.reset_session_id || '',
      resetToken: resData.reset_token || '',
      maskedEmail: maskEmailAddress(trimmedEmail),
      expiresIn: resData.expires_in || 600,
    })
  } catch (err) {
    errorMessage.value = extractApiError(
      err,
      'Gagal memproses permintaan lupa kata sandi. Periksa NIK dan email Anda.'
    )
    resetRecaptchaWidget()
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <main class="bg-[#FFF7FA] min-h-screen flex justify-center items-center p-[32px_18px_40px] box-border relative">
    <div class="w-full max-w-[420px] flex flex-col items-center">
      <!-- 1. Logo KLINIKU -->
      <header class="flex justify-center items-center mb-6">
        <img
          v-if="!logoLoadError"
          :src="logoSrc"
          alt="Logo KLINIKU"
          class="w-[120px] max-w-[130px] h-auto object-contain block"
          @error="handleLogoError"
        />

        <div v-else class="w-[90px] h-[90px] flex items-center justify-center" aria-label="Logo KLINIKU">
          <svg class="w-full h-full" viewBox="0 0 100 100" fill="none">
            <rect width="100" height="100" rx="24" fill="#F8D6E6" />
            <path d="M50 20v60M20 50h60" stroke="#6D314F" stroke-width="12" stroke-linecap="round" />
            <path d="M30 50h12l5-12 7 24 6-12h10" stroke="#FFFFFF" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" />
          </svg>
        </div>
      </header>

      <!-- 2. Header Pemulihan Kata Sandi -->
      <section class="flex flex-col items-center text-center mb-[22px] w-full">
        <div class="inline-flex items-center gap-[7px] bg-[#F8D6E6] text-[#6D314F] px-[14px] py-[6px] rounded-full text-[11px] font-bold tracking-[0.6px] uppercase mb-3">
          <svg class="w-[13px] h-[13px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <rect x="3" y="11" width="18" height="11" rx="2" ry="2" />
            <path d="M7 11V7a5 5 0 0 1 10 0v4" />
          </svg>
          <span>PEMULIHAN AKUN PASIEN</span>
        </div>

        <h1 class="text-[#6D314F] text-[26px] font-extrabold leading-[1.25] mb-[10px] tracking-[-0.3px] max-[360px]:text-[22px]">
          Lupa Kata Sandi
        </h1>
        <p class="text-[#2D2428] text-[13.5px] leading-[1.5] max-w-[330px] m-0">
          Masukkan NIK dan alamat email yang terdaftar untuk mereset kata sandi akun Anda.
        </p>
      </section>

      <!-- 3. Banner Peringatan Error -->
      <Transition
        enter-active-class="transition-all duration-250 ease-out"
        enter-from-class="opacity-0 -translate-y-2"
        leave-active-class="transition-all duration-200 ease-in"
        leave-to-class="opacity-0 -translate-y-2"
      >
        <div v-if="errorMessage" class="w-full bg-[#FFB4B4] border border-[#991B1B] rounded-[10px] p-[11px_14px] flex items-center gap-[9px] text-[#DC2626] mb-4 box-border" role="alert">
          <svg class="w-[19px] h-[19px] shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="12" cy="12" r="10" />
            <line x1="12" y1="8" x2="12" y2="12" />
            <line x1="12" y1="16" x2="12.01" y2="16" />
          </svg>
          <span class="text-[13.5px] font-bold tracking-[0.2px] break-words">{{ errorMessage }}</span>
        </div>
      </Transition>

      <!-- 4. Kartu Form Input NIK & Email -->
      <div class="bg-white rounded-[18px] shadow-[0_4px_20px_rgba(109,49,79,0.05),0_1px_3px_rgba(0,0,0,0.03)] p-6 w-full box-border mb-[18px] max-[360px]:p-[18px]">
        <form @submit.prevent="handleSubmit" novalidate>
          <!-- Input 1: NIK -->
          <div class="mb-[18px]">
            <div class="flex justify-between items-center mb-2">
              <label for="forgot-nik-input" class="flex items-center gap-2 text-[#2D2428] text-[13px] font-bold cursor-pointer max-[360px]:text-[12px]">
                <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="#6D314F" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <rect x="2" y="4" width="20" height="16" rx="3" />
                  <circle cx="8" cy="10" r="2.2" />
                  <line x1="14" y1="9" x2="18" y2="9" />
                  <line x1="14" y1="13" x2="18" y2="13" />
                  <line x1="6" y1="16" x2="10" y2="16" />
                </svg>
                <span>NIK</span>
              </label>
              <span class="text-[12px] text-[#8E8489] font-medium">16 digit</span>
            </div>

            <input
              id="forgot-nik-input"
              type="text"
              inputmode="numeric"
              maxlength="16"
              :value="nik"
              @input="handleNikInput"
              placeholder="Masukkan 16 digit NIK KTP Anda"
              class="w-full bg-[#FCE3EE] border-[1.5px] border-transparent rounded-[10px] px-[15px] py-[13px] text-[13.5px] text-[#2D2428] outline-none box-border transition-colors duration-200 placeholder:text-[#A89DA4] focus:border-[#6D314F] focus:bg-[#FFF2F7]"
            />
          </div>

          <!-- Input 2: Email Terdaftar -->
          <div class="mb-[18px]">
            <div class="flex justify-between items-center mb-2">
              <label for="forgot-email-input" class="flex items-center gap-2 text-[#2D2428] text-[13px] font-bold cursor-pointer max-[360px]:text-[12px]">
                <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="#6D314F" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <rect x="2" y="4" width="20" height="16" rx="2" />
                  <polyline points="22,6 12,13 2,6" />
                </svg>
                <span>Email Terdaftar</span>
              </label>
              <span class="text-[12px] text-[#8E8489] font-medium">Untuk kirim OTP</span>
            </div>

            <input
              id="forgot-email-input"
              type="email"
              v-model="email"
              @input="handleEmailInput"
              placeholder="Masukkan email akun pasien Anda"
              autocomplete="email"
              class="w-full bg-[#FCE3EE] border-[1.5px] border-transparent rounded-[10px] px-[15px] py-[13px] text-[13.5px] text-[#2D2428] outline-none box-border transition-colors duration-200 placeholder:text-[#A89DA4] focus:border-[#6D314F] focus:bg-[#FFF2F7]"
            />
          </div>

          <!-- Widget Google reCAPTCHA v2 -->
          <div class="mb-[18px] flex flex-col items-center">
            <div ref="recaptchaContainerRef"></div>
            <p v-if="recaptchaLoadError" class="text-[11.5px] text-[#DC2626] mt-1.5 m-0 text-center">
              Gagal memuat widget reCAPTCHA. Periksa koneksi internet Anda.
            </p>
          </div>

          <!-- Tombol Submit -->
          <button
            type="submit"
            :disabled="isSubmitting"
            class="w-full bg-[#6D314F] text-white border-0 rounded-[10px] p-[14px_18px] text-[15px] font-bold cursor-pointer flex items-center justify-center gap-2 mt-[22px] transition-all duration-200 hover:bg-[#55233C] active:scale-[0.985] group disabled:opacity-70 disabled:cursor-not-allowed"
          >
            <span>{{ isSubmitting ? 'Mengirim OTP...' : 'Kirim Kode OTP' }}</span>
            <svg
              v-if="!isSubmitting"
              class="w-[17px] h-[17px] transition-transform duration-200 group-hover:translate-x-[3px]"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2.5"
              stroke-linecap="round"
              stroke-linejoin="round"
            >
              <line x1="5" y1="12" x2="19" y2="12" />
              <polyline points="12 5 19 12 12 19" />
            </svg>
          </button>
        </form>

        <!-- Link Kembali ke Login -->
        <p class="mt-[18px] text-center text-[13px] text-[#2D2428] flex justify-center gap-[5px]">
          <span>Sudah ingat kata sandi?</span>
          <RouterLink to="/login" class="text-[#6D314F] font-bold no-underline hover:underline transition-all duration-150">
            Kembali ke Masuk
          </RouterLink>
        </p>
      </div>

      <!-- 5. Kartu Bantuan -->
      <aside class="w-full bg-[#F8D0E3] rounded-[14px] p-[13px_18px] flex items-center gap-[14px] box-border">
        <div class="w-[42px] h-[42px] rounded-full bg-white flex items-center justify-center shrink-0 shadow-[0_2px_6px_rgba(109,49,79,0.08)]">
          <svg class="w-[21px] h-[21px]" viewBox="0 0 24 24" fill="none" stroke="#6D314F" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M3 18v-6a9 9 0 0 1 18 0v6" />
            <path d="M21 19a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3zM3 19a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2v-3a2 2 0 0 0-2-2H3z" />
            <path d="M16 19a4 4 0 0 1-4 4h-1" />
          </svg>
        </div>

        <div class="flex flex-col gap-[2px]">
          <span class="text-[12px] font-bold text-[#2D2428] leading-[1.2]">Butuh Bantuan Pemulihan Akun?</span>
          <a href="tel:085951564958" class="text-[16.5px] font-extrabold text-[#6D314F] tracking-[0.5px] no-underline leading-[1.2] transition-opacity duration-150 hover:opacity-85">0800-1-KLINIK</a>
        </div>
      </aside>
    </div>
  </main>
</template>
