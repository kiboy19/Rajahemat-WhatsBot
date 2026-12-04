import type { ReactNode } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import type { SharedProps } from '../types';

interface AppLayoutProps {
    title: string;
    children: ReactNode;
    fullHeight?: boolean;
}

export function AppLayout({ title, children, fullHeight = false }: AppLayoutProps) {
    const { auth, flash } = usePage<SharedProps>().props;
    const user = auth.user;
    const currentPath = typeof window !== 'undefined' ? window.location.pathname : '';

    const navItems = [
        { label: 'Inbox Bersama', href: '/inbox', show: true },
        { label: 'Nomor WA & QR', href: '/accounts', show: user?.role === 'owner' },
        { label: 'Kontak & Izin', href: '/contacts', show: user?.role === 'owner' },
        { label: 'Kampanye', href: '/campaigns', show: user?.role === 'owner' },
        { label: 'Forward Grup', href: '/group-forwards', show: user?.role === 'owner' },
        { label: 'Kesehatan', href: '/health', show: user?.role === 'owner' },
        { label: 'Audit Log', href: '/audit-logs', show: user?.role === 'owner' },
        { label: 'Pengguna', href: '/users', show: user?.role === 'owner' },
    ].filter((item) => item.show);

    return (
        <div className={`min-h-screen flex flex-col bg-slate-50 text-slate-900 ${fullHeight ? 'h-screen overflow-hidden' : ''}`}>
            <header className="bg-white border-b border-slate-200 px-4 sm:px-6 min-h-14 py-2 flex flex-wrap items-center justify-between gap-3 shrink-0">
                <div className="flex items-center gap-4 min-w-0 flex-1">
                    <Link href="/inbox" className="flex items-center gap-2 font-semibold text-slate-900 shrink-0">
                        <span className="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-600 text-white text-sm font-bold">
                            RH
                        </span>
                        <span className="tracking-tight hidden sm:inline">Rajahemat WhatsBOT</span>
                    </Link>

                    <nav
                        className="flex items-center gap-1 overflow-x-auto max-w-full pb-0.5"
                        aria-label="Navigasi utama"
                    >
                        {navItems.map((item) => {
                            const active = currentPath.startsWith(item.href);
                            return (
                                <Link
                                    key={item.href}
                                    href={item.href}
                                    className={`px-2.5 py-1.5 rounded-md text-xs sm:text-sm font-medium whitespace-nowrap transition-colors shrink-0 ${
                                        active
                                            ? 'bg-emerald-50 text-emerald-700'
                                            : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
                                    }`}
                                >
                                    {item.label}
                                </Link>
                            );
                        })}
                    </nav>
                </div>

                {user && (
                    <div className="flex items-center gap-3">
                        <div className="text-right hidden sm:block">
                            <div className="text-sm font-medium text-slate-800 leading-tight">{user.name}</div>
                            <div className="text-xs text-slate-500 uppercase tracking-wide">
                                {user.role === 'owner' ? 'Pemilik' : 'Admin Inbox'}
                            </div>
                        </div>
                        <button
                            type="button"
                            onClick={() => router.post('/logout')}
                            className="px-3 py-1.5 rounded-md border border-slate-300 text-xs font-medium text-slate-700 hover:bg-slate-100"
                        >
                            Keluar
                        </button>
                    </div>
                )}
            </header>

            {(flash.success || flash.error) && (
                <div className="px-4 sm:px-6 pt-3 shrink-0">
                    {flash.success && (
                        <div className="rounded-lg bg-emerald-50 border border-emerald-200 px-4 py-2.5 text-sm text-emerald-800">
                            {flash.success}
                        </div>
                    )}
                    {flash.error && (
                        <div className="rounded-lg bg-rose-50 border border-rose-200 px-4 py-2.5 text-sm text-rose-800">
                            {flash.error}
                        </div>
                    )}
                </div>
            )}

            <main className={fullHeight ? 'flex-1 min-h-0 flex flex-col' : 'flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 py-6'}>
                {!fullHeight && <h1 className="text-xl font-semibold text-slate-900 mb-5">{title}</h1>}
                {children}
            </main>
        </div>
    );
}
