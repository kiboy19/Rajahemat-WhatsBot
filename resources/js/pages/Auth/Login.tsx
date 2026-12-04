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
        <div className="min-h-screen flex items-center justify-center bg-[#F3F5FB] px-4 py-8">
            <Head title="Masuk" />
            <div className="w-full max-w-4xl bg-white rounded-[26px] border border-[#E2E7F5] shadow-[0_14px_40px_rgba(49,46,129,0.09)] overflow-hidden grid grid-cols-1 md:grid-cols-2">
                {/* Brand Showcase Side */}
                <div className="bg-gradient-to-br from-[#1E1B4B] via-[#3730A3] to-[#4F46E5] text-white p-8 sm:p-10 flex flex-col justify-between gap-8">
                    <div className="flex items-center gap-3">
                        <span className="inline-flex h-11 w-11 items-center justify-center rounded-2xl bg-white/15 border border-white/20 text-amber-300 text-lg shadow-lg">
                            <i className="fa-solid fa-crown" aria-hidden="true" />
                        </span>
                        <div>
                            <div className="font-display text-lg font-extrabold tracking-tight">Official Rajahemat</div>
                            <div className="text-xs text-indigo-200">WhatsBOT Commerce Hub</div>
                        </div>
                    </div>

                    <div className="space-y-3">
                        <h1 className="font-display text-2xl sm:text-3xl font-extrabold leading-tight tracking-tight">
                            Your Friendly Digital Companion.
                        </h1>
                        <p className="text-xs sm:text-sm text-indigo-100/90 leading-relaxed">
                            Satu ruang kendali untuk Inbox CS Bersama, Bot Katalog 24 Jam, Broadcast Pacing 5 Lapis, dan
                            Forward Grup Multi-Jadwal.
                        </p>
                    </div>

                    <div className="grid grid-cols-2 gap-2.5 text-[11.5px]">
                        <div className="rounded-xl bg-white/10 border border-white/15 px-3 py-2.5 flex items-center gap-2">
                            <i className="fa-solid fa-shield-halved text-amber-300" aria-hidden="true" />
                            <span>Pacing 5 Lapis</span>
                        </div>
                        <div className="rounded-xl bg-white/10 border border-white/15 px-3 py-2.5 flex items-center gap-2">
                            <i className="fa-solid fa-share-from-square text-emerald-300" aria-hidden="true" />
                            <span>Forward Grup</span>
                        </div>
                        <div className="rounded-xl bg-white/10 border border-white/15 px-3 py-2.5 flex items-center gap-2">
                            <i className="fa-solid fa-robot text-sky-300" aria-hidden="true" />
                            <span>Auto-Bot WIB</span>
                        </div>
                        <div className="rounded-xl bg-white/10 border border-white/15 px-3 py-2.5 flex items-center gap-2">
                            <i className="fa-solid fa-users-gear text-amber-300" aria-hidden="true" />
                            <span>Multi-Admin RBAC</span>
                        </div>
                    </div>
                </div>

                {/* Form Side */}
                <div className="p-8 sm:p-10 flex flex-col justify-center">
                    <div className="mb-6">
                        <h2 className="font-display text-2xl font-extrabold text-[#14162E]">Selamat Datang Kembali</h2>
                        <p className="text-xs sm:text-sm text-[#7C82A1] mt-1">
                            Masuk untuk mengelola akun WhatsApp bisnis Anda.
                        </p>
                    </div>

                    <form onSubmit={submit} className="space-y-4">
                        <div>
                            <label htmlFor="email" className="block text-xs font-bold text-[#515678] mb-1.5">
                                <i className="fa-regular fa-envelope mr-1.5 text-indigo-500" aria-hidden="true" />
                                Alamat Email
                            </label>
                            <input
                                id="email"
                                type="email"
                                value={form.data.email}
                                onChange={(e) => form.setData('email', e.target.value)}
                                required
                                autoFocus
                                placeholder="owner@rajahemat.id"
                                className="royale-input w-full"
                            />
                            {form.errors.email && (
                                <p className="mt-1.5 text-xs text-rose-600 flex items-center gap-1">
                                    <i className="fa-solid fa-circle-exclamation" aria-hidden="true" />
                                    {form.errors.email}
                                </p>
                            )}
                        </div>

                        <div>
                            <label htmlFor="password" className="block text-xs font-bold text-[#515678] mb-1.5">
                                <i className="fa-solid fa-lock mr-1.5 text-indigo-500" aria-hidden="true" />
                                Kata Sandi
                            </label>
                            <input
                                id="password"
                                type="password"
                                value={form.data.password}
                                onChange={(e) => form.setData('password', e.target.value)}
                                required
                                placeholder="Masukkan kata sandi"
                                className="royale-input w-full"
                            />
                        </div>

                        <label className="flex items-center gap-2 text-xs sm:text-sm text-[#515678] cursor-pointer pt-1">
                            <input
                                type="checkbox"
                                checked={form.data.remember}
                                onChange={(e) => form.setData('remember', e.target.checked)}
                                className="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                            />
                            Ingat sesi saya di perangkat ini
                        </label>

                        <button
                            type="submit"
                            disabled={form.processing}
                            className="royale-btn-primary w-full py-3 mt-2 text-sm"
                        >
                            <i
                                className={
                                    form.processing ? 'fa-solid fa-spinner fa-spin' : 'fa-solid fa-right-to-bracket'
                                }
                                aria-hidden="true"
                            />
                            <span>{form.processing ? 'Memproses...' : 'Masuk ke Dashboard'}</span>
                        </button>
                    </form>
                </div>
            </div>
        </div>
    );
}
