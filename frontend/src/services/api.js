import axios from 'axios';

const api = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || 'http://localhost:8080/api',
  headers: {
    'Content-Type': 'application/json',
    Accept: 'application/json',
  },
});

api.interceptors.request.use(
  (config) => {
    const token = localStorage.getItem('token');

    if (token) {
      config.headers = config.headers || {};
      config.headers.Authorization = `Bearer ${token}`;
    }

    return config;
  },
  (error) => Promise.reject(error)
);

api.interceptors.response.use(
  (response) => response,
  (error) => {
    if (error?.response?.status === 401 && !String(error?.config?.url || '').includes('/login')) {
      const previousRole = String(localStorage.getItem('role') || '').toLowerCase();
      localStorage.removeItem('token');
      localStorage.removeItem('role');
      localStorage.removeItem('kliniku_active_user');

      const isStaffRole = previousRole === 'admin' || previousRole === 'staf' || previousRole === 'dokter';
      window.location.href = isStaffRole ? '/login/admin-dokter' : '/login';
    }
    return Promise.reject(error);
  }
);

export const authApi = {
  checkNik: (nik) => api.post('/check-nik', { nik }),
  register: (payload) => api.post('/register', payload),
  login: (payload) => api.post('/login', payload),
  forgotPassword: (payload) => api.post('/forgot-password', payload),
  resetPassword: (payload) => api.post('/reset-password', payload),
  getMe: () => api.get('/me'),
  updateProfile: (payload) => api.put('/me', payload),
  changePassword: (payload) => api.put('/me/password', payload),
  logout: () => api.post('/logout'),
};

export const publicApi = {
  health: () => api.get('/health'),
  getPolis: () => api.get('/polis'),
  getJadwal: (params) => api.get('/jadwal', { params }),
  getDisplayTv: () => api.get('/display/tv'),
};

export const pasienApi = {
  getBookingDoctors: (params) => api.get('/booking/dokter', { params }),
  checkQuota: (payload) => api.post('/booking/cek-kuota', payload),
  createBooking: (payload) => api.post('/booking', payload),
  rescheduleBooking: (id, payload) => api.put(`/booking/${id}/ubah-jadwal`, payload),
  cancelBooking: (id, payload = {}) => api.post(`/booking/${id}/batal`, payload),
  getTicket: (id) => api.get(`/booking/${id}/tiket`),
  getMyQueue: () => api.get('/antrean/saya'),
  getLiveQueue: (antreanId) => api.get(`/antrean/live/${antreanId}`),
  getMedicalHistory: () => api.get('/pasien/riwayat-medis'),
  getMedicalHistoryDetail: (id) => api.get(`/pasien/riwayat-medis/${id}`),
};

export const dokterApi = {
  getTodayQueue: (params) => api.get('/dokter/antrean-hari-ini', { params }),
  startQueueExamination: (id) => api.post(`/dokter/antrean/${id}/layani`),
  getPatientHistory: (pasienUserId) => api.get(`/dokter/pasien/${pasienUserId}/rekam-medis`),
  saveMedicalRecord: (payload) => api.post('/dokter/rekam-medis', payload),
};

export const loketApi = {
  findPatientByNik: (nik) => api.get('/loket/pasien/cari', { params: { nik } }),
  registerWalkin: (payload) => api.post('/loket/pendaftaran-walkin', payload),
  checkinQr: (payload) => api.post('/loket/checkin-qr', payload),
  getActiveQueues: (params) => api.get('/loket/antrean-hari-ini', { params }),
  callQueue: (id) => api.post(`/loket/antrean/${id}/panggil`),
  recallQueue: (id) => api.post(`/loket/antrean/${id}/panggil-ulang`),
  skipQueue: (id) => api.post(`/loket/antrean/${id}/lewati`),
  serveQueue: (id) => api.post(`/loket/antrean/${id}/layani`),
  completeQueue: (id) => api.post(`/loket/antrean/${id}/selesai`),
};

export const adminApi = {
  getDoctors: () => api.get('/admin/dokter'),
  createDoctor: (payload) => api.post('/admin/dokter', payload),
  getSchedules: (params) => api.get('/admin/jadwal', { params }),
  createSchedule: (payload) => api.post('/admin/jadwal', payload),
  updateSchedule: (id, payload) => api.put(`/admin/jadwal/${id}`, payload),
  deleteSchedule: (id) => api.delete(`/admin/jadwal/${id}`),
  getVisitReport: (params) => api.get('/admin/laporan-kunjungan', { params }),
  exportVisitReportCsv: (params) =>
    api.get('/admin/laporan-kunjungan/export', { params, responseType: 'blob' }),
};

export default api;
