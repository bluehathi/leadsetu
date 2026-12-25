import { useState } from 'react';
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';
import { useQueryClient } from '@tanstack/react-query';
import { logout, resendVerification } from '../api/auth';
import { useMe } from '../hooks/useMe';
import NotificationBell from './NotificationBell';
import Icon from './icons';

const SECTIONS = [
    { title: 'Overview', items: [
        { to: '/dashboard', label: 'Dashboard', permission: 'view_dashboard', icon: 'home' },
    ] },
    { title: 'Sales', items: [
        { to: '/leads', label: 'Leads', permission: 'view_leads', icon: 'target' },
        { to: '/quotes', label: 'Quotes', permission: 'view_quotes', icon: 'doc' },
        { to: '/invoices', label: 'Invoices', permission: 'view_invoices', icon: 'receipt' },
        { to: '/items', label: 'Items', permission: 'view_items', icon: 'box' },
    ] },
    { title: 'Audience', items: [
        { to: '/companies', label: 'Customers', permission: 'view_companies', icon: 'building' },
        { to: '/contacts', label: 'Contacts', permission: 'view_contacts', icon: 'user' },
        { to: '/prospect-lists', label: 'Prospect lists', permission: 'view_prospect_lists', icon: 'list' },
    ] },
    { title: 'Marketing', items: [
        { to: '/campaigns', label: 'Campaigns', permission: 'view_campaigns', icon: 'mail' },
        { to: '/social', label: 'Growth Studio', permission: 'view_social_accounts', icon: 'trend' },
    ] },
    { title: 'Administration', items: [
        { to: '/users', label: 'Users', permission: 'view_users', icon: 'users' },
        { to: '/roles', label: 'Roles', permission: 'view_roles', icon: 'shield' },
        { to: '/permissions', label: 'Permissions', permission: 'view_permissions', icon: 'key' },
        { to: '/activity-logs', label: 'Activity log', permission: 'view_activity_logs', icon: 'clock' },
        { to: '/business', label: 'Business & taxes', permission: 'manage_business_profile', icon: 'briefcase' },
        { to: '/workspace', label: 'Workspace', permission: 'view_workspaces', icon: 'sliders' },
        { to: '/settings/smtp', label: 'SMTP settings', permission: 'manage_smtp_settings', icon: 'server' },
    ] },
];

const initials = (name = '') => name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('') || '?';

export default function Layout() {
    const { me, can } = useMe();
    const navigate = useNavigate();
    // Growth Studio brings its own side panel, so the main menu shrinks to icons there.
    const inStudio = useLocation().pathname.replace(/\/$/, '') === '/social';
    const qc = useQueryClient();
    const [menuOpen, setMenuOpen] = useState(false);

    const [resent, setResent] = useState(false);
    const resend = async () => {
        try { await resendVerification(); setResent(true); } catch { /* throttled: keep the button */ }
    };

    const signOut = async () => {
        await logout();
        qc.clear();
        navigate('/login');
    };

    const sections = SECTIONS
        .map((s) => ({ ...s, items: s.items.filter((n) => can(n.permission)) }))
        .filter((s) => s.items.length > 0);

    return (
        <div className="flex min-h-screen">
            {menuOpen && <div className="fixed inset-0 z-20 bg-gray-900/45 lg:hidden" onClick={() => setMenuOpen(false)} />}
            <aside className={`fixed inset-y-0 left-0 z-30 flex w-60 shrink-0 flex-col overflow-y-auto border-r border-gray-200 bg-white px-3 py-4 transition-transform [scrollbar-width:thin] lg:sticky lg:top-0 lg:h-screen lg:translate-x-0 ${inStudio ? 'lg:w-[60px]' : ''} ${menuOpen ? 'translate-x-0' : '-translate-x-full'}`}>
                <Link to="/" className={`mb-5 flex items-center gap-2.5 ${inStudio ? 'px-0.5' : 'px-2'}`}>
                    <img src="/favicon.svg" alt="" className="h-8 w-8" />
                    <span className={`text-base font-semibold tracking-tight text-gray-900 ${inStudio ? 'lg:hidden' : ''}`}>LeadSetu</span>
                </Link>
                <nav className="flex-1 space-y-5">
                    {sections.map((s) => (
                        <div key={s.title}>
                            <div className={`mb-1 px-2.5 text-xs font-medium text-gray-500 ${inStudio ? 'lg:hidden' : ''}`}>{s.title}</div>
                            <div className="space-y-px">
                                {s.items.map((n) => (
                                    <NavLink key={n.to} to={n.to} title={inStudio ? n.label : undefined} aria-label={n.label} onClick={() => setMenuOpen(false)}
                                        className={({ isActive }) =>
                                            `flex min-h-9 items-center gap-2.5 rounded-lg ${inStudio ? 'px-2' : 'px-2.5'} text-sm transition ${isActive
                                                ? 'bg-indigo-50 font-semibold text-indigo-800'
                                                : 'text-gray-700 hover:bg-gray-100 hover:text-gray-900'}`}>
                                        <Icon name={n.icon} className="h-[18px] w-[18px]" /><span className={inStudio ? 'lg:hidden' : ''}>{n.label}</span>
                                    </NavLink>
                                ))}
                            </div>
                        </div>
                    ))}
                </nav>
            </aside>
            <div className="min-w-0 flex-1">
                {me && !me.email_verified && (
                    <div className="border-b border-amber-200 bg-amber-50 px-4 py-2 text-xs sm:px-6 sm:text-sm text-amber-800">
                        Please verify your email address ({me.email}).{' '}
                        {resent ? 'Verification email sent.' : <button className="font-medium underline" onClick={resend}>Resend email</button>}
                    </div>
                )}
                <header className="sticky top-0 z-10 flex items-center justify-between gap-2 h-14 border-b border-gray-200 bg-white px-3 text-sm sm:px-4 lg:px-8">
                    <div className="flex min-w-0 items-center gap-2 sm:gap-3">
                        <button className="btn btn-icon btn-ghost lg:hidden" onClick={() => setMenuOpen(true)} aria-label="Open menu">
                            <Icon name="menu" className="h-5 w-5" />
                        </button>
                        {me?.workspace?.name && (
                            <span className="max-w-[150px] truncate text-sm font-medium text-gray-700 sm:max-w-xs">
                                {me.workspace.name}
                            </span>
                        )}
                    </div>
                    <span className="flex shrink-0 items-center gap-1 sm:gap-2">
                        <NotificationBell timezone={me?.workspace?.timezone || 'Asia/Kolkata'} />
                        <Link to="/profile" className="flex items-center gap-2 rounded-full p-1 hover:bg-gray-100 sm:py-1 sm:pl-1 sm:pr-3">
                            <span className="flex h-8 w-8 items-center justify-center rounded-full bg-indigo-100 text-xs font-semibold text-indigo-800">{initials(me?.name)}</span>
                            <span className="hidden font-medium sm:inline">{me?.name}</span>
                        </Link>
                        <button onClick={signOut} className="btn btn-ghost" aria-label="Sign out"><Icon name="logout" /><span className="hidden sm:inline">Sign out</span></button>
                    </span>
                </header>
                <main className={inStudio ? '' : 'mx-auto max-w-[1480px] p-4 lg:px-8 lg:py-7'}><Outlet /></main>
            </div>
        </div>
    );
}
