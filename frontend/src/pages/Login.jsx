import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { useQueryClient } from '@tanstack/react-query';
import { login } from '../api/auth';
import AuthShell from '../components/AuthShell';
import GoogleAuthButton from '../components/GoogleAuthButton';
import { Button, Field, inputClass } from '../components/ui';

export default function Login() {
    const [form, setForm] = useState({ email: '', password: '' });
    const [showPassword, setShowPassword] = useState(false);
    const [error, setError] = useState(null);
    const [params] = useSearchParams();
    const navigate = useNavigate();
    const qc = useQueryClient();

    const submit = async (e) => {
        e.preventDefault();
        setError(null);
        try {
            const res = await login(form);
            // Seed the cache so the route guard doesn't see a stale logged-out value.
            qc.setQueryData(['me'], res.data.data);
            navigate('/');
        } catch (err) {
            setError(err.response?.data?.errors?.email?.[0] ?? err.response?.data?.message ?? 'Login failed');
        }
    };

    const googleError = params.get('google_error');

    return (
        <AuthShell title="Sign in" footer={<>No account? <Link className="text-blue-600 hover:underline" to="/register">Create one</Link></>}>
            {params.get('reset') && <p className="text-sm text-green-700">Password updated. Sign in with your new password.</p>}
            {googleError && !error && <p className="text-sm text-red-600">{googleError}</p>}
            <GoogleAuthButton mode="login" label="Continue with Google" />
            <form onSubmit={submit} className="space-y-4">
                {error && <p className="text-sm text-red-600">{error}</p>}
                <Field label="Email"><input className={inputClass} type="email" autoComplete="username" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} /></Field>
                <Field label="Password">
                    <div className="relative">
                        <input
                            className={`${inputClass} pr-10`}
                            type={showPassword ? 'text' : 'password'}
                            autoComplete="current-password"
                            value={form.password}
                            onChange={(e) => setForm({ ...form, password: e.target.value })}
                        />
                        <button
                            type="button"
                            onClick={() => setShowPassword((prev) => !prev)}
                            aria-label={showPassword ? 'Hide password' : 'Show password'}
                            className="absolute inset-y-0 right-0 flex items-center px-3 text-gray-500 hover:text-gray-700"
                        >
                            {showPassword ? (
                                <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}>
                                    <path strokeLinecap="round" strokeLinejoin="round" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l18 18" />
                                </svg>
                            ) : (
                                <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}>
                                    <path strokeLinecap="round" strokeLinejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                    <path strokeLinecap="round" strokeLinejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                                </svg>
                            )}
                        </button>
                    </div>
                </Field>
                <Button className="w-full">Sign in</Button>
                <Link className="block text-center text-sm text-blue-600 hover:underline" to="/forgot-password">Forgot your password?</Link>
            </form>
        </AuthShell>
    );
}
