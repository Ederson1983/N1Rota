import { BrowserRouter, Navigate, Route, Routes, useParams } from 'react-router'
import { AppShell } from '../components/layout/AppShell'
import { ToastProvider } from '../components/ui/toast/ToastProvider'
import { ProfilePage } from '../features/account/ProfilePage'
import { ForgotPasswordPage } from '../features/auth/ForgotPasswordPage'
import { LoginPage } from '../features/auth/LoginPage'
import { RegisterPage } from '../features/auth/RegisterPage'
import { ResetPasswordPage } from '../features/auth/ResetPasswordPage'
import { VerifyEmailPage } from '../features/auth/VerifyEmailPage'
import { AdminAccountDetailPage } from '../features/admin/AdminAccountDetailPage'
import { AdminAccountsPage } from '../features/admin/AdminAccountsPage'
import { AdminAuditPage } from '../features/admin/AdminAuditPage'
import { AdminSupportPage } from '../features/admin/AdminSupportPage'
import { AdminFinancePage } from '../features/admin/AdminFinancePage'
import { AdminLegalDocumentPage, AdminLegalPage } from '../features/admin/AdminLegalPage'
import { AdminOverviewPage } from '../features/admin/AdminOverviewPage'
import { AdminPlansPage } from '../features/admin/AdminPlansPage'
import { AdminSettingsPage } from '../features/admin/AdminSettingsPage'
import { AdminSubscriptionDetailPage } from '../features/admin/AdminSubscriptionDetailPage'
import { AdminSubscriptionsPage } from '../features/admin/AdminSubscriptionsPage'
import { AdminEvaluationPage } from '../features/admin/AdminEvaluationPage'
import { AdminFunnelPage } from '../features/admin/AdminFunnelPage'
import { AdminLayout } from '../features/admin/AdminLayout'
import { AdminSessionProvider } from '../features/admin/AdminSession'
import { SubscriptionPage } from '../features/billing/SubscriptionPage'
import { SupportPage, SupportTicketPage } from '../features/support/SupportPage'
import { EvaluationPage } from '../features/evaluation/EvaluationPage'
import { CostsPage } from '../features/costs/CostsPage'
import { DailyTargetPage } from '../features/dailyTarget/DailyTargetPage'
import { DashboardPage } from '../features/dashboard/DashboardPage'
import { DebtsPage } from '../features/debts/DebtsPage'
import { EarningsPage } from '../features/earnings/EarningsPage'
import { GoalsPage } from '../features/goals/GoalsPage'
import { MeiPage } from '../features/mei/MeiPage'
import { PersonalExpensesPage } from '../features/personalExpenses/PersonalExpensesPage'
import { RentalPage } from '../features/rental/RentalPage'
import { ReportsPage } from '../features/reports/ReportsPage'
import { ConfirmDeletionPage } from '../features/privacy/ConfirmDeletionPage'
import { ActivationPage } from '../features/sales/ActivationPage'
import { LegalDocumentPage } from '../features/legal/LegalDocumentPage'
import { ContractPage } from '../features/sales/ContractPage'
import { IntentStatusPage } from '../features/sales/IntentStatusPage'
import { SimulatedCheckoutPage } from '../features/sales/SimulatedCheckoutPage'
import { SessionProvider } from '../features/session/SessionProvider'
import { MaintenancePage } from '../features/vehicle/MaintenancePage'
import { VehiclePage } from '../features/vehicle/VehiclePage'
import { ScrollManager } from '../components/layout/ScrollManager'
import { GuestOnly, OnlyForProfile, RequireSession } from './RouteGuards'

function LegacyAccountRedirect() {
  const { id = '' } = useParams()
  return <Navigate to={`/admin/clientes/${id}`} replace />
}

export function App() {
  return (
    <BrowserRouter>
      <ScrollManager />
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
        path="/esqueci-senha"
        element={
          <GuestOnly>
            <ForgotPasswordPage />
          </GuestOnly>
        }
      />
      {/* Abertos com ou sem sessão: chegam por links de e-mail. */}
      <Route path="/redefinir-senha" element={<ResetPasswordPage />} />
      <Route path="/verificar-email" element={<VerifyEmailPage />} />
      <Route path="/confirmar-exclusao" element={<ConfirmDeletionPage />} />
      {/* Contratação (página de vendas → identificação → pagamento → ativação): com ou sem sessão. */}
      <Route path="/contratar" element={<ContractPage />} />
      <Route path="/documentos/:type" element={<LegalDocumentPage />} />
      <Route path="/contratar/:id" element={<IntentStatusPage />} />
      <Route path="/pagamento-simulado/:reference" element={<SimulatedCheckoutPage />} />
      <Route path="/ativar" element={<ActivationPage />} />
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
        <Route path="despesas" element={<PersonalExpensesPage />} />
        <Route path="dividas" element={<DebtsPage />} />
        <Route
          path="aluguel"
          element={
            <OnlyForProfile type="renter">
              <RentalPage />
            </OnlyForProfile>
          }
        />
        <Route
          path="veiculo"
          element={
            <OnlyForProfile type="owner">
              <VehiclePage />
            </OnlyForProfile>
          }
        />
        <Route
          path="manutencao"
          element={
            <OnlyForProfile type="owner">
              <MaintenancePage />
            </OnlyForProfile>
          }
        />
        <Route path="mei" element={<MeiPage />} />
        <Route path="relatorios" element={<ReportsPage />} />
        <Route path="assinatura" element={<SubscriptionPage />} />
        <Route path="suporte" element={<SupportPage />} />
        <Route path="suporte/:id" element={<SupportTicketPage />} />
        <Route path="avaliar" element={<EvaluationPage />} />
      </Route>
      <Route
        path="/admin"
        element={
          <AdminSessionProvider>
            <AdminLayout />
          </AdminSessionProvider>
        }
      >
        <Route index element={<AdminOverviewPage />} />
        <Route path="clientes" element={<AdminAccountsPage />} />
        <Route path="clientes/:id" element={<AdminAccountDetailPage />} />
        <Route path="assinaturas" element={<AdminSubscriptionsPage />} />
        <Route path="avaliacao" element={<AdminEvaluationPage />} />
        <Route path="assinaturas/:id" element={<AdminSubscriptionDetailPage />} />
        <Route path="financeiro" element={<AdminFinancePage />} />
        <Route path="aquisicao" element={<AdminFunnelPage />} />
        <Route path="planos" element={<AdminPlansPage />} />
        <Route path="termos" element={<AdminLegalPage />} />
        <Route path="termos/:id" element={<AdminLegalDocumentPage />} />
        <Route path="suporte" element={<AdminSupportPage />} />
        <Route path="auditoria" element={<AdminAuditPage />} />
        <Route path="configuracoes" element={<AdminSettingsPage />} />
        {/* Endereços anteriores do painel. */}
        <Route path="contas/:id" element={<LegacyAccountRedirect />} />
        <Route path="cobranca" element={<Navigate to="/admin/financeiro" replace />} />
      </Route>
      <Route path="*" element={<Navigate to="/" replace />} />
    </Routes>
  )
}
