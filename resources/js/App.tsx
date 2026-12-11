import { ErrorState, Skeleton } from '@/components/States';
import { Toasts } from '@/components/Toasts';
import { basePath } from '@/lib/api';
import { AppShell } from '@/layouts/AppShell';
import AccountPage from '@/pages/AccountPage';
import AuditLogsPage from '@/pages/AuditLogsPage';
import BranchesPage from '@/pages/BranchesPage';
import BusinessTypesPage from '@/pages/BusinessTypesPage';
import CompaniesPage from '@/pages/CompaniesPage';
import CompanyFormPage from '@/pages/CompanyFormPage';
import CompanyProfilePage from '@/pages/CompanyProfilePage';
import ModulesPage from '@/pages/ModulesPage';
import DashboardPage from '@/pages/DashboardPage';
import { NoAccessPage, NotFoundPage } from '@/pages/ErrorPages';
import ForgotPasswordPage from '@/pages/ForgotPasswordPage';
import LoginPage from '@/pages/LoginPage';
import ResetPasswordPage from '@/pages/ResetPasswordPage';
import SettingsPage from '@/pages/SettingsPage';
import EmployeesPage from '@/pages/people/EmployeesPage';
import ForcePasswordPage from '@/pages/people/ForcePasswordPage';
import LookupPage from '@/pages/people/LookupPage';
import ManagersPage from '@/pages/people/ManagersPage';
import RolesPage from '@/pages/people/RolesPage';
import SessionsPage from '@/pages/people/SessionsPage';
import UserFormPage from '@/pages/people/UserFormPage';
import UserProfilePage from '@/pages/people/UserProfilePage';
import UsersPage from '@/pages/people/UsersPage';
import { AppProvider, useApp } from '@/state/AppContext';
import type { ReactNode } from 'react';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import AccountsOverviewPage from '@/pages/accounts/OverviewPage';
import AccountsEntriesPage from '@/pages/accounts/EntriesPage';
import TransactionsPage from '@/pages/finance/TransactionsPage';
import { AccountsPage as FinAccountsPage, CategoriesPage, RecurringPage } from '@/pages/finance/ManagePages';
import FinReportsPage from '@/pages/finance/ReportsPage';
import FinDocumentPage from '@/pages/finance/DocumentPage';
import PartiesPage from '@/pages/billing/PartiesPage';
import EduDashboardPage from '@/pages/education/EduDashboardPage';
import EduCategoriesPage from '@/pages/education/EduCategoriesPage';
import EduCoursesPage from '@/pages/education/EduCoursesPage';
import EduAdmissionPage from '@/pages/education/EduAdmissionPage';
import EduStudentsPage from '@/pages/education/EduStudentsPage';
import EduAttendancePage from '@/pages/education/EduAttendancePage';
import EduExamsPage from '@/pages/education/EduExamsPage';
import EduCertificatesPage from '@/pages/education/EduCertificatesPage';
import ManagerFormPage from '@/pages/people/ManagerFormPage';
import EduMonthlyReportPage from '@/pages/education/EduMonthlyReportPage';
import { TrackingPage } from '@/pages/education/TrackingPage';
import { AssetsPage, AssignmentsPage, BudgetPage, ComplaintsPage, DailyReportsPage, MyWorkPage } from '@/pages/education/OfficePages';
import { CashPage, MyAttendancePage, StaffAttendancePage, StaffFormPage, StaffListPage, StaffSalaryPage } from '@/pages/education/StaffPages';
import CeoMonthlyReportsPage from '@/pages/ceo/CeoMonthlyReportsPage';
import CeoReportTemplatePage from '@/pages/ceo/CeoReportTemplatePage';
import EduExamDetailPage from '@/pages/education/EduExamDetailPage';
import EduExamMarksPage from '@/pages/education/EduExamMarksPage';
import EduMarksheetPage from '@/pages/education/EduMarksheetPage';
import EduStudentProfilePage from '@/pages/education/EduStudentProfilePage';
import EduBatchesPage from '@/pages/education/EduBatchesPage';
import CrmPage from '@/pages/crm/CrmPage';
import LeadPage from '@/pages/crm/LeadPage';
import MarketingPage, { CampaignPage } from '@/pages/crm/MarketingPage';
import InvoicesPage from '@/pages/billing/InvoicesPage';
import PaymentsPage from '@/pages/billing/PaymentsPage';
import ReceivablesPage from '@/pages/billing/ReceivablesPage';
import { InvoicePrintPage, ReceiptPrintPage } from '@/pages/billing/DocsPages';
import AccountingOverviewPage from '@/pages/accounting/OverviewPage';
import BooksPage from '@/pages/accounting/BooksPage';
import ChartPage from '@/pages/accounting/ChartPage';
import FinancialAccountsPage from '@/pages/accounting/FinancialAccountsPage';
import JournalsPage from '@/pages/accounting/JournalsPage';
import JournalFormPage from '@/pages/accounting/JournalFormPage';
import JournalDetailPage from '@/pages/accounting/JournalDetailPage';
import LedgerPage from '@/pages/accounting/LedgerPage';
import TrialBalancePage from '@/pages/accounting/TrialBalancePage';
import OpeningBalancePage from '@/pages/accounting/OpeningBalancePage';
import PeriodsPage from '@/pages/accounting/PeriodsPage';
import ReportsPage from '@/pages/accounting/ReportsPage';

function Splash() {
    const { t } = useApp();
    return (
        <div role="status" className="flex min-h-screen items-center justify-center">
            <span className="sr-only">{t('common.loading')}</span>
            <Skeleton className="h-10 w-48" />
        </div>
    );
}

function Gate({ children }: { children: ReactNode }) {
    const { status, refresh } = useApp();
    if (status === 'loading') return <Splash />;
    if (status === 'error') return <ErrorState onRetry={() => void refresh()} />;
    return <>{children}</>;
}

function GuestOnly({ children }: { children: ReactNode }) {
    const { status, me } = useApp();
    if (status === 'authed') return <Navigate to={me?.home_path ?? '/no-access'} replace />;
    return <>{children}</>;
}

function RequireAuth() {
    const { status, me } = useApp();
    if (status !== 'authed') return <Navigate to="/login" replace />;
    if (me?.user.must_change_password) return <ForcePasswordPage />;
    return <AppShell />;
}

/** Hides pages the server did not list for this user; the server still enforces every request. */
function Allowed({ path, children }: { path: string; children: ReactNode }) {
    const { me } = useApp();
    const allowed = new Set<string>([me?.home_path ?? '', '/account']);
    me?.navigation.forEach((g) => g.items.forEach((i) => i.status === 'implemented' && i.path && allowed.add(i.path)));
    me?.workspaces?.education.forEach((g) => g.items.forEach((i) => i.status === 'implemented' && i.path && allowed.add(i.path)));
    return allowed.has(path) ? <>{children}</> : <NotFoundPage />;
}

function Home() {
    const { me } = useApp();
    return <Navigate to={me?.home_path ?? '/no-access'} replace />;
}

export default function App() {
    return (
        <BrowserRouter basename={basePath() || '/'}>
            <AppProvider>
                <Gate>
                    <Routes>
                        <Route path="/login" element={<GuestOnly><LoginPage /></GuestOnly>} />
                        <Route path="/forgot-password" element={<GuestOnly><ForgotPasswordPage /></GuestOnly>} />
                        <Route path="/reset-password/:token" element={<GuestOnly><ResetPasswordPage /></GuestOnly>} />
                        <Route element={<RequireAuth />}>
                            <Route index element={<Home />} />
                            <Route path="/ceo" element={<Allowed path="/ceo"><DashboardPage variant="ceo" /></Allowed>} />
                            <Route path="/admin" element={<Allowed path="/admin"><DashboardPage variant="admin" /></Allowed>} />
                            <Route path="/manager" element={<Allowed path="/manager"><DashboardPage variant="manager" /></Allowed>} />
                            <Route path="/employee" element={<Allowed path="/employee"><DashboardPage variant="employee" /></Allowed>} />
                            <Route path="/companies" element={<Allowed path="/companies"><CompaniesPage /></Allowed>} />
                            <Route path="/companies/new" element={<Allowed path="/companies"><CompanyFormPage /></Allowed>} />
                            <Route path="/companies/:id" element={<Allowed path="/companies"><CompanyProfilePage /></Allowed>} />
                            <Route path="/companies/:id/edit" element={<Allowed path="/companies"><CompanyFormPage /></Allowed>} />
                            <Route path="/branches" element={<Allowed path="/branches"><BranchesPage /></Allowed>} />
                            <Route path="/business-types" element={<Allowed path="/business-types"><BusinessTypesPage /></Allowed>} />
                            <Route path="/modules" element={<Allowed path="/modules"><ModulesPage /></Allowed>} />
                            <Route path="/users" element={<Allowed path="/users"><UsersPage /></Allowed>} />
                            <Route path="/users/new" element={<Allowed path="/users"><UserFormPage /></Allowed>} />
                            <Route path="/users/:id" element={<Allowed path="/users"><UserProfilePage /></Allowed>} />
                            <Route path="/managers" element={<Allowed path="/managers"><ManagersPage /></Allowed>} />
                            <Route path="/managers/new" element={<Allowed path="/managers"><ManagerFormPage /></Allowed>} />
                            <Route path="/managers/:id" element={<Allowed path="/managers"><UserProfilePage manager /></Allowed>} />
                            <Route path="/employees" element={<Allowed path="/employees"><EmployeesPage /></Allowed>} />
                            <Route path="/departments" element={<Allowed path="/departments"><LookupPage kind="departments" /></Allowed>} />
                            <Route path="/designations" element={<Allowed path="/designations"><LookupPage kind="designations" /></Allowed>} />
                            <Route path="/roles" element={<Allowed path="/roles"><RolesPage /></Allowed>} />
                            <Route path="/sessions" element={<Allowed path="/sessions"><SessionsPage /></Allowed>} />
                            <Route path="/settings" element={<Allowed path="/settings"><SettingsPage /></Allowed>} />
                            <Route path="/accounts" element={<Allowed path="/accounts"><AccountsOverviewPage /></Allowed>} />
                            <Route path="/finance/income" element={<Allowed path="/finance/income"><TransactionsPage mode="income" /></Allowed>} />
                            <Route path="/finance/expenses" element={<Allowed path="/finance/expenses"><TransactionsPage mode="expense" /></Allowed>} />
                            <Route path="/finance/transactions" element={<Allowed path="/finance/transactions"><TransactionsPage mode="all" /></Allowed>} />
                            <Route path="/finance/categories/income" element={<Allowed path="/finance/categories/income"><CategoriesPage kind="income" /></Allowed>} />
                            <Route path="/finance/categories/expense" element={<Allowed path="/finance/categories/expense"><CategoriesPage kind="expense" /></Allowed>} />
                            <Route path="/finance/accounts" element={<Allowed path="/finance/accounts"><FinAccountsPage /></Allowed>} />
                            <Route path="/finance/recurring" element={<Allowed path="/finance/recurring"><RecurringPage /></Allowed>} />
                            <Route path="/finance/reports" element={<Allowed path="/finance/reports"><FinReportsPage /></Allowed>} />
                            <Route path="/education" element={<Allowed path="/education"><EduDashboardPage /></Allowed>} />
                            <Route path="/education/categories" element={<Allowed path="/education/categories"><EduCategoriesPage /></Allowed>} />
                            <Route path="/education/courses" element={<Allowed path="/education/courses"><EduCoursesPage /></Allowed>} />
                            <Route path="/education/admission" element={<Allowed path="/education/admission"><EduAdmissionPage /></Allowed>} />
                            <Route path="/education/attendance" element={<Allowed path="/education/attendance"><EduAttendancePage /></Allowed>} />
                            <Route path="/education/reports/monthly" element={<Allowed path="/education/reports/monthly"><EduMonthlyReportPage /></Allowed>} />
                            <Route path="/education/tracking" element={<Allowed path="/education/tracking"><TrackingPage /></Allowed>} />
                            <Route path="/education/assignments" element={<Allowed path="/education/assignments"><AssignmentsPage /></Allowed>} />
                            <Route path="/education/complaints" element={<Allowed path="/education/complaints"><ComplaintsPage /></Allowed>} />
                            <Route path="/education/assets" element={<Allowed path="/education/assets"><AssetsPage /></Allowed>} />
                            <Route path="/education/budget" element={<Allowed path="/education/budget"><BudgetPage /></Allowed>} />
                            <Route path="/education/daily-reports" element={<Allowed path="/education/daily-reports"><DailyReportsPage /></Allowed>} />
                            <Route path="/education/my-work" element={<Allowed path="/education/my-work"><MyWorkPage /></Allowed>} />
                            <Route path="/education/staff" element={<Allowed path="/education/staff"><StaffListPage /></Allowed>} />
                            <Route path="/education/staff/new" element={<StaffFormPage />} />
                            <Route path="/education/staff/attendance" element={<Allowed path="/education/staff/attendance"><StaffAttendancePage /></Allowed>} />
                            <Route path="/education/staff/salary" element={<Allowed path="/education/staff/salary"><StaffSalaryPage /></Allowed>} />
                            <Route path="/education/cash" element={<Allowed path="/education/cash"><CashPage /></Allowed>} />
                            <Route path="/education/my-attendance" element={<Allowed path="/education/my-attendance"><MyAttendancePage /></Allowed>} />
                            <Route path="/ceo/monthly-reports" element={<Allowed path="/ceo/monthly-reports"><CeoMonthlyReportsPage /></Allowed>} />
                            <Route path="/ceo/report-templates" element={<Allowed path="/ceo/report-templates"><CeoReportTemplatePage /></Allowed>} />
                            <Route path="/education/certificates" element={<Allowed path="/education/certificates"><EduCertificatesPage /></Allowed>} />
                            <Route path="/education/exams" element={<Allowed path="/education/exams"><EduExamsPage /></Allowed>} />
                            <Route path="/education/exams/:id" element={<Allowed path="/education/exams"><EduExamDetailPage /></Allowed>} />
                            <Route path="/education/exams/:id/marks" element={<Allowed path="/education/exams"><EduExamMarksPage /></Allowed>} />
                            <Route path="/education/exams/:id/marksheet/:student" element={<Allowed path="/education/exams"><EduMarksheetPage /></Allowed>} />
                            <Route path="/education/students" element={<Allowed path="/education/students"><EduStudentsPage /></Allowed>} />
                            <Route path="/education/students/:id" element={<Allowed path="/education/students"><EduStudentProfilePage /></Allowed>} />
                            <Route path="/education/batches" element={<Allowed path="/education/batches"><EduBatchesPage /></Allowed>} />
                            <Route path="/education/crm" element={<Allowed path="/education/crm"><CrmPage /></Allowed>} />
                            <Route path="/education/crm/leads/:id" element={<Allowed path="/education/crm"><LeadPage /></Allowed>} />
                            <Route path="/education/marketing" element={<Allowed path="/education/marketing"><MarketingPage /></Allowed>} />
                            <Route path="/education/marketing/:id" element={<Allowed path="/education/marketing"><CampaignPage /></Allowed>} />
                            <Route path="/finance/parties" element={<Allowed path="/finance/parties"><PartiesPage /></Allowed>} />
                            <Route path="/finance/invoices" element={<Allowed path="/finance/invoices"><InvoicesPage /></Allowed>} />
                            <Route path="/finance/invoices/:id/print" element={<Allowed path="/finance/invoices"><InvoicePrintPage /></Allowed>} />
                            <Route path="/finance/payments" element={<Allowed path="/finance/payments"><PaymentsPage /></Allowed>} />
                            <Route path="/finance/payments/:id/receipt" element={<Allowed path="/finance/payments"><ReceiptPrintPage /></Allowed>} />
                            <Route path="/finance/receivables" element={<Allowed path="/finance/receivables"><ReceivablesPage /></Allowed>} />
                            <Route path="/finance/document/:id" element={<Allowed path="/finance/transactions"><FinDocumentPage /></Allowed>} />
                            <Route path="/accounts/entries" element={<Allowed path="/accounts/entries"><AccountsEntriesPage /></Allowed>} />
                            <Route path="/accounting" element={<Allowed path="/accounting"><AccountingOverviewPage /></Allowed>} />
                            <Route path="/accounting/books" element={<Allowed path="/accounting"><BooksPage /></Allowed>} />
                            <Route path="/accounting/accounts" element={<Allowed path="/accounting/accounts"><ChartPage /></Allowed>} />
                            <Route path="/accounting/financial-accounts" element={<Allowed path="/accounting/financial-accounts"><FinancialAccountsPage /></Allowed>} />
                            <Route path="/accounting/journals" element={<Allowed path="/accounting/journals"><JournalsPage /></Allowed>} />
                            <Route path="/accounting/journals/new" element={<Allowed path="/accounting/journals"><JournalFormPage /></Allowed>} />
                            <Route path="/accounting/journals/:id" element={<Allowed path="/accounting/journals"><JournalDetailPage /></Allowed>} />
                            <Route path="/accounting/journals/:id/edit" element={<Allowed path="/accounting/journals"><JournalFormPage /></Allowed>} />
                            <Route path="/accounting/ledger" element={<Allowed path="/accounting/ledger"><LedgerPage /></Allowed>} />
                            <Route path="/accounting/trial-balance" element={<Allowed path="/accounting/trial-balance"><TrialBalancePage /></Allowed>} />
                            <Route path="/accounting/opening-balances" element={<Allowed path="/accounting/opening-balances"><OpeningBalancePage /></Allowed>} />
                            <Route path="/accounting/periods" element={<Allowed path="/accounting/periods"><PeriodsPage /></Allowed>} />
                            <Route path="/accounting/reports" element={<Allowed path="/accounting/reports"><ReportsPage /></Allowed>} />
                            <Route path="/audit-logs" element={<Allowed path="/audit-logs"><AuditLogsPage /></Allowed>} />
                            <Route path="/account" element={<AccountPage />} />
                            <Route path="/no-access" element={<NoAccessPage />} />
                            <Route path="*" element={<NotFoundPage />} />
                        </Route>
                    </Routes>
                </Gate>
                <Toasts />
            </AppProvider>
        </BrowserRouter>
    );
}
