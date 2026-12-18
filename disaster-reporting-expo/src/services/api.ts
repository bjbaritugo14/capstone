import { Platform } from 'react-native';
import { BarangayOption, Report, ReportPayload, User, VehicularAccident, VehicularAccidentPayload } from '../types';

const baseUrl = (process.env.EXPO_PUBLIC_API_BASE_URL || 'http://127.0.0.1:8000/api').replace(/\/$/, '');

export class ApiError extends Error {
  constructor(message: string, readonly status: number) {
    super(message);
  }
}

async function request<T>(endpoint: string, token?: string, method = 'GET', body?: FormData | object): Promise<T> {
  let response: Response;
  const multipart = body instanceof FormData;
  try {
    response = await fetch(baseUrl + endpoint, {
      method,
      headers: {
        Accept: 'application/json',
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
        ...(body && !multipart ? { 'Content-Type': 'application/json' } : {}),
      },
      body: multipart ? body : body && JSON.stringify(body),
    });
  } catch {
    throw new Error('Cannot reach the Laravel server. Check the network and API address.');
  }
  const data = await response.json().catch(() => null);
  if (!response.ok) {
    const validation = data?.errors ? Object.values(data.errors).flat().join('\n') : '';
    throw new ApiError(validation || data?.message || `Request failed (${response.status}).`, response.status);
  }
  return data as T;
}

async function appendPhoto(form: FormData, field: string, retainedField: string | undefined, uri: string) {
  if (/^https?:\/\//i.test(uri)) {
    if (retainedField) form.append(retainedField + '[]', uri);
    return;
  }
  const suffix = uri.split(/[?#]/)[0].match(/\.(jpe?g|png|gif|webp|heic|heif|bmp)$/i)?.[1]?.toLowerCase() ?? 'jpg';
  const filename = `evidence.${suffix}`;
  if (Platform.OS === 'web') {
    const response = await fetch(uri);
    if (!response.ok) throw new Error('Cannot read the selected photo.');
    form.append(field + '[]', await response.blob(), filename);
  } else {
    const photo = { uri, name: filename, type: `image/${suffix === 'jpg' ? 'jpeg' : suffix}` };
    form.append(field + '[]', photo as unknown as Blob);
  }
}

async function save<T>(endpoint: string, payload: ReportPayload | VehicularAccidentPayload, token?: string, id?: number) {
  const form = new FormData();
  const { photos, ...fields } = payload;
  for (const [field, value] of Object.entries(fields)) {
    if (field === 'families') continue;
    form.append(field, typeof value === 'object' ? JSON.stringify(value) : String(value ?? ''));
  }
  if (id !== undefined) form.append('_method', 'PUT');
  if ('families' in payload) {
    const families = payload.families.map(({ photos: _photos, ...family }) => family);
    form.append('families', JSON.stringify(families));
    for (const [index, family] of payload.families.entries()) {
      for (const photo of family.photos) {
        await appendPhoto(form, `family_photos_${index}`, id === undefined ? undefined : `existing_family_photos_${index}`, photo);
      }
    }
  }
  for (const photo of photos) {
    await appendPhoto(form, 'photos', id === undefined ? undefined : 'existing_photos', photo);
  }
  return request<T>(id === undefined ? endpoint : `${endpoint}/${id}`, token, 'POST', form);
}

export const api = {
  getProfile: (token: string) => request<User>('/profile', token),
  login: (email: string, password: string) => request<{ token: string; user: User }>('/login', undefined, 'POST', { email: email.trim(), password }),
  logout: (token?: string) => request('/logout', token, 'POST'),
  getReports: (token?: string) => request<Report[]>('/reports', token),
  getBarangays: (token?: string) => request<BarangayOption[]>('/barangays', token),
  createReport: (payload: ReportPayload, token?: string) => save<Report>('/reports', payload, token),
  updateReport: (id: number, payload: ReportPayload, token?: string) => save<Report>('/reports', payload, token, id),
  async deleteReport(id: number, token?: string) { await request(`/reports/${id}`, token, 'DELETE'); return true; },
  updatePassword: (currentPassword: string, newPassword: string, token?: string) => request('/profile/password', token, 'PUT', {
    current_password: currentPassword, password: newPassword, password_confirmation: newPassword,
  }),
  getVehicularAccidents: (token?: string) => request<VehicularAccident[]>('/vehicular-accidents', token),
  createVehicularAccident: (payload: VehicularAccidentPayload, token?: string) => save<VehicularAccident>('/vehicular-accidents', payload, token),
  updateVehicularAccident: (id: number, payload: VehicularAccidentPayload, token?: string) => save<VehicularAccident>('/vehicular-accidents', payload, token, id),
  async deleteVehicularAccident(id: number, token?: string) { await request(`/vehicular-accidents/${id}`, token, 'DELETE'); return true; },
};
