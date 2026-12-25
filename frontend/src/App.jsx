import { Suspense, lazy } from 'react';
import { Navigate, Route, Routes } from 'react-router-dom';
import Layout from './components/Layout';
import { useMe } from './hooks/useMe';

const Companies = lazy(() => import('./pages/Companies'));
const Contacts = lazy(() => import('./pages/Contacts'));
const ActivityLogs = lazy(() => import('./pages/ActivityLogs'));
const BusinessSettings = lazy(() => import('./pages/BusinessSettings'));
const DocumentList = lazy(() => import('./pages/Documents').then((m) => ({ default: m.DocumentList })));
const DocumentEditor = lazy(() => import('./pages/Documents').then((m) => ({ default: m.DocumentEditor })));
const DocumentDetail = lazy(() => import('./pages/Documents').then((m) => ({ default: m.DocumentDetail })));
const Items = lazy(() => import('./pages/Items'));
const CampaignDetail = lazy(() => import('./pages/CampaignDetail'));
const Campaigns = lazy(() => import('./pages/Campaigns'));
const Dashboard = lazy(() => import('./pages/Dashboard'));
const Leads = lazy(() => import('./pages/Leads'));
const ForgotPassword = lazy(() => import('./pages/ForgotPassword'));
const Login = lazy(() => import('./pages/Login'));
const McpAuthorize = lazy(() => import('./pages/McpAuthorize'));
const Permissions = lazy(() => import('./pages/Permissions'));
const Profile = lazy(() => import('./pages/Profile'));
const Register = lazy(() => import('./pages/Register'));
const ResetPassword = lazy(() => import('./pages/ResetPassword'));
const ProspectLists = lazy(() => import('./pages/ProspectLists'));
const Roles = lazy(() => import('./pages/Roles'));
const SmtpSettings = lazy(() => import('./pages/SmtpSettings'));
const BrandAnalytics = lazy(() => import('./pages/BrandAnalytics'));
const ChannelAnalytics = lazy(() => import('./pages/ChannelAnalytics'));
const ContentDetail = lazy(() => import('./pages/ContentDetail'));
const SocialStudio = lazy(() => import('./pages/SocialStudio'));
const VideoAnalytics = lazy(() => import('./pages/VideoAnalytics'));
const Users = lazy(() => import('./pages/Users'));
const Workspace = lazy(() => import('./pages/Workspace'));

function RequireAuth({ children }) {
    const { me, isLoading } = useMe();
    if (isLoading) return <div className="p-8">Loading…</div>;
    if (!me) return <Navigate to="/login" replace />;
    return children;
}

// Land on the first area the user is allowed to see.
const HOME = [
    ['view_dashboard', '/dashboard'], ['view_invoices', '/invoices'], ['view_leads', '/leads'], ['view_contacts', '/contacts'],
    ['view_companies', '/companies'], ['view_campaigns', '/campaigns'], ['view_social_accounts', '/social'], ['view_users', '/users'],
];

function Home() {
    const { can } = useMe();
    const target = HOME.find(([p]) => can(p))?.[1];
    return target ? <Navigate to={target} replace /> : <p className="text-gray-600">Your account has no access to any area yet. Ask an administrator for permissions.</p>;
}

export default function App() {
    return (
        <Suspense fallback={<div className="p-8 text-sm text-gray-500">Loading…</div>}>
        <Routes>
            <Route path="/login" element={<Login />} />
            <Route path="/register" element={<Register />} />
            <Route path="/forgot-password" element={<ForgotPassword />} />
            <Route path="/reset-password" element={<ResetPassword />} />
            <Route path="/mcp/oauth/authorize" element={<McpAuthorize />} />
            <Route element={<RequireAuth><Layout /></RequireAuth>}>
                <Route index element={<Home />} />
                <Route path="/dashboard" element={<Dashboard />} />
                <Route path="/profile" element={<Profile />} />
                <Route path="/activity-logs" element={<ActivityLogs />} />
                <Route path="/leads" element={<Leads />} />
                <Route path="/prospect-lists" element={<ProspectLists />} />
                <Route path="/campaigns" element={<Campaigns />} />
                <Route path="/campaigns/:id" element={<CampaignDetail />} />
                {/* These open inside the studio, over the list they came from. */}
                <Route path="/social" element={<SocialStudio />}>
                    <Route path="contents/:id" element={<ContentDetail />} />
                    <Route path="brands/:id/analytics" element={<BrandAnalytics />} />
                    <Route path="accounts/:id/analytics" element={<ChannelAnalytics />} />
                    <Route path="accounts/:id/videos/:videoId/analytics" element={<VideoAnalytics />} />
                </Route>
                <Route path="/business" element={<BusinessSettings />} />
                <Route path="/items" element={<Items />} />
                <Route path="/quotes" element={<DocumentList kind="quote" />} />
                <Route path="/quotes/new" element={<DocumentEditor kind="quote" />} />
                <Route path="/quotes/:id" element={<DocumentDetail kind="quote" />} />
                <Route path="/quotes/:id/edit" element={<DocumentEditor kind="quote" />} />
                <Route path="/invoices" element={<DocumentList kind="invoice" />} />
                <Route path="/invoices/new" element={<DocumentEditor kind="invoice" />} />
                <Route path="/invoices/:id" element={<DocumentDetail kind="invoice" />} />
                <Route path="/invoices/:id/edit" element={<DocumentEditor kind="invoice" />} />
                <Route path="/companies" element={<Companies />} />
                <Route path="/contacts" element={<Contacts />} />
                <Route path="/users" element={<Users />} />
                <Route path="/roles" element={<Roles />} />
                <Route path="/permissions" element={<Permissions />} />
                <Route path="/workspace" element={<Workspace />} />
                <Route path="/settings/smtp" element={<SmtpSettings />} />
            </Route>
        </Routes>
        </Suspense>
    );
}
