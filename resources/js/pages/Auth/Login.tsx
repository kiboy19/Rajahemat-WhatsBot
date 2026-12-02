import type { FormEvent } from 'react';
import { Head, useForm } from '@inertiajs/react';

export default function Login() {
    const form = useForm({
        email: '',
        password: '',
        remember: false,
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/login');
    };

    return (
        <div className="min-h-screen flex items-center justify-center bg-slate-100 px-4">
            <Head title="Masuk" />
            <div className="w-full max-w-md bg-white rounded-xl shadow-sm border border-slate-200 p-6 sm:p-8">
                <div className="flex items-center gap-3 mb-6">
                    <span className="inline-flex h-10 w-10 items-center justify-center rounded-lg bg-emerald-600 text-white font-bold">
                        RH
                    </span>
                    <div>
                        <h1 className="text-lg font-semibold text-slate-900">Rajahemat WhatsBOT</h1>
                        <p className="text-xs text-slate-500">Dashboard Multi-Nomor WhatsApp Bisnis</p>
                    </div>
                </div>

                <form onSubmit={submit} className="space-y-4">
                    <div>
                        <label htmlFor="email" className="block text-sm font-medium text-slate-700 mb-1">
                            Email
                        </label>
                        <input
                            id="email"
                            type="email"
                            value={form.data.email}
                            onChange={(e) => form.setData('email', e.target.value)}
                            required
                            autoFocus
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                        />
                        {form.errors.email && <p className="mt-1 text-xs text-rose-600">{form.errors.email}</p>}
                    </div>

                    <div>
                        <label htmlFor="password" className="block text-sm font-medium text-slate-700 mb-1">
                            Kata Sandi
                        </label>
                        <input
                            id="password"
                            type="password"
                            value={form.data.password}
                            onChange={(e) => form.setData('password', e.target.value)}
                            required
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                        />
                    </div>

                    <label className="flex items-center gap-2 text-sm text-slate-600">
                        <input
                            type="checkbox"
                            checked={form.data.remember}
                            onChange={(e) => form.setData('remember', e.target.checked)}
                            className="rounded border-slate-300 text-emerald-600 focus:ring-emerald-500"
                        />
                        Ingat sesi saya
                    </label>

                    <button
                        type="submit"
                        disabled={form.processing}
                        className="w-full rounded-lg bg-emerald-600 px-4 py-2.5 text-sm font-medium text-white hover:bg-emerald-700 disabled:opacity-60"
                    >
                        {form.processing ? 'Memproses...' : 'Masuk Dashboard'}
                    </button>
                </form>
            </div>
        </div>
    );
}
