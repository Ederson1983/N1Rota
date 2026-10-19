import { apiRequest } from '../../lib/api/http'
import type { ProfileType, Resource, TenantContext, User } from '../../lib/api/contracts'
import type { Attribution } from '../../lib/tracking/attribution'

export interface LoginInput {
  email: string
  password: string
}

export interface RegisterInput {
  name: string
  email: string
  password: string
  password_confirmation: string
  profile_type: ProfileType
  /** Telefone/WhatsApp opcional (fixo ou celular com DDD). */
  phone?: string
  /** Origem da campanha (opcional; o cadastro funciona igual sem ela). */
  attribution?: Attribution
  consent?: { analytics: boolean; advertising: boolean }
}

export async function fetchCurrentUser(options: { passive?: boolean } = {}): Promise<User> {
  const response = await apiRequest<Resource<User>>('/me', { passive: options.passive })
  return response.data
}

export async function fetchTenantContext(): Promise<TenantContext> {
  const response = await apiRequest<Resource<TenantContext>>('/tenant-context')
  return response.data
}

export async function login(input: LoginInput): Promise<User> {
  const response = await apiRequest<Resource<User>>('/auth/login', { method: 'POST', body: input })
  return response.data
}

export interface PendingRegistration {
  pending_activation: true
  checkout_id: string | null
  message?: string
}

export async function register(input: RegisterInput): Promise<PendingRegistration> {
  const response = await apiRequest<Resource<PendingRegistration>>('/auth/register', {
    method: 'POST',
    body: input,
  })
  return response.data
}

export async function logout(): Promise<void> {
  await apiRequest<undefined>('/auth/logout', { method: 'POST' })
}

export interface ResetPasswordInput {
  token: string
  email: string
  password: string
  password_confirmation: string
}

/** Parâmetros do link de confirmação enviado por e-mail. */
export interface EmailVerificationLink {
  id: string
  hash: string
  expires: string
  signature: string
}

interface MessageResponse {
  data: { message: string }
}

/** Resposta sempre genérica: não revela se o e-mail tem conta. */
export async function requestPasswordReset(email: string): Promise<string> {
  const response = await apiRequest<MessageResponse>('/auth/forgot-password', {
    method: 'POST',
    body: { email },
  })
  return response.data.message
}

export async function resetPassword(input: ResetPasswordInput): Promise<string> {
  const response = await apiRequest<MessageResponse>('/auth/reset-password', {
    method: 'POST',
    body: input,
  })
  return response.data.message
}

export async function verifyEmail(link: EmailVerificationLink): Promise<void> {
  await apiRequest<unknown>(
    `/auth/email/verify/${encodeURIComponent(link.id)}/${encodeURIComponent(link.hash)}`,
    { method: 'POST', query: { expires: link.expires, signature: link.signature } },
  )
}

export async function resendEmailVerification(): Promise<void> {
  await apiRequest<unknown>('/auth/email/verification-notification', { method: 'POST' })
}
