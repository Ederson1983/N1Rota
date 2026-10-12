import { apiRequest } from '../../lib/api/http'
import type { ProfileType, Resource, TenantContext, User } from '../../lib/api/contracts'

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
}

export async function fetchCurrentUser(): Promise<User> {
  const response = await apiRequest<Resource<User>>('/me')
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

export async function register(input: RegisterInput): Promise<User> {
  const response = await apiRequest<Resource<User>>('/auth/register', {
    method: 'POST',
    body: input,
  })
  return response.data
}

export async function logout(): Promise<void> {
  await apiRequest<undefined>('/auth/logout', { method: 'POST' })
}
