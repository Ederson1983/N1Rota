import { BrowserRouter, Navigate, Route, Routes } from 'react-router'
import { AppShell } from '../components/layout/AppShell'
import { ToastProvider } from '../components/ui/toast/ToastProvider'
import { ProfilePage } from '../features/account/ProfilePage'
import { LoginPage } from '../features/auth/LoginPage'
import { RegisterPage } from '../features/auth/RegisterPage'
import { CostsPage } from '../features/costs/CostsPage'
import { DailyTargetPage } from '../features/dailyTarget/DailyTargetPage'
import { DashboardPage } from '../features/dashboard/DashboardPage'
import { EarningsPage } from '../features/earnings/EarningsPage'
import { GoalsPage } from '../features/goals/GoalsPage'
import { SessionProvider } from '../features/session/SessionProvider'
import { GuestOnly, RequireSession } from './RouteGuards'

export function App() {
  return (
    <BrowserRouter>
      <ToastProvider>
        <SessionProvider>
          <AppRoutes />
        </SessionProvider>
      </ToastProvider>
    </BrowserRouter>
  )
}

export function AppRoutes() {
  return (
    <Routes>
      <Route
        path="/entrar"
        element={
          <GuestOnly>
            <LoginPage />
          </GuestOnly>
        }
      />
      <Route
        path="/cadastro"
        element={
          <GuestOnly>
            <RegisterPage />
          </GuestOnly>
        }
      />
      <Route
        element={
          <RequireSession>
            <AppShell />
          </RequireSession>
        }
      >
        <Route index element={<DashboardPage />} />
        <Route path="ganhos" element={<EarningsPage />} />
        <Route path="regua" element={<DailyTargetPage />} />
        <Route path="metas" element={<GoalsPage />} />
        <Route path="custos" element={<CostsPage />} />
        <Route path="perfil" element={<ProfilePage />} />
      </Route>
      <Route path="*" element={<Navigate to="/" replace />} />
    </Routes>
  )
}
