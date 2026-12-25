import { Link } from 'react-router-dom';
import Icon from './icons';

const POINTS = ['Leads, quotes and invoices in one place', 'Email campaigns with open tracking', 'YouTube & Instagram growth studio'];

// Split-screen layout used by the public account screens.
export default function AuthShell({ title, children, footer }) {
    return (
        <div className="flex min-h-screen">
            <div className="relative hidden w-[42%] flex-col justify-between overflow-hidden bg-indigo-900 p-12 text-white lg:flex">
                <Link to="/" className="flex items-center gap-2.5 text-xl font-semibold"><img src="/favicon.svg" alt="" className="h-9 w-9" />LeadSetu</Link>
                <div className="relative space-y-6">
                    <h2 className="text-4xl font-semibold leading-tight tracking-tight">The bridge between<br />your leads and revenue.</h2>
                    <ul className="space-y-3 text-indigo-100">
                        {POINTS.map((p) => (
                            <li key={p} className="flex items-center gap-3">
                                <Icon name="check" className="h-5 w-5 text-indigo-300" />{p}
                            </li>
                        ))}
                    </ul>
                </div>
                <p className="relative text-sm text-indigo-200">© {new Date().getFullYear()} LeadSetu</p>
            </div>
            <div className="flex flex-1 items-center justify-center bg-white p-6">
                <div className="w-full max-w-sm space-y-5">
                    <Link to="/" className="block text-lg font-bold text-indigo-700 lg:hidden">LeadSetu</Link>
                    <h1 className="text-2xl font-semibold">{title}</h1>
                    {children}
                    {footer && <div className="border-t pt-4 text-sm text-gray-600">{footer}</div>}
                </div>
            </div>
        </div>
    );
}
