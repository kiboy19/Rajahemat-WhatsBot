import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import type { SharedProps } from '../types';

interface AppLayoutProps {
    title: string;
    subtitle?: string;
    children: ReactNode;
    fullHeight?: boolean;
}

interface NavItem {
    label: string;
    href: string;
    icon: string;
    show: boolean;
}

export function AppLayout({ title, subtitle, children, fullHeight = false }: AppLayoutProps) {
    const { auth, flash } = usePage<SharedProps>().props;
    const user = auth.user;
    const isOwner = user?.role === 'owner';
    const currentPath = typeof window !== 'undefined' ? window.location.pathname : '';

    const [systemMenuOpen, setSystemMenuOpen] = useState(false);
    const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
    const dropdownRef = useRef<HTMLDivElement | null>(null);

    useEffect(() => {
        const handleOutside = (e: MouseEvent) => {
            if (dropdownRef.current && !dropdownRef.current.contains(e.target as Node)) {
                setSystemMenuOpen(false);
            }
        };
        document.addEventListener('mousedown', handleOutside);
        return () => document.removeEventListener('mousedown', handleOutside);
    }, []);

    const primaryNav: NavItem[] = [
        { label: 'Inbox', href: '/inbox', icon: 'fa-solid fa-inbox', show: true },
        { label: 'Nomor & QR', href: '/accounts', icon: 'fa-brands fa-whatsapp', show: isOwner },
        { label: 'Kontak', href: '/contacts', icon: 'fa-solid fa-address-book', show: isOwner },
        { label: 'Kampanye', href: '/campaigns', icon: 'fa-solid fa-bullhorn', show: isOwner },
        { label: 'Forward Grup', href: '/group-forwards', icon: 'fa-solid fa-share-from-square', show: isOwner },
        { label: 'Forward Kontak', href: '/contact-forwards', icon: 'fa-solid fa-paper-plane', show: isOwner },
    ].filter((item) => item.show);

    const systemNav: NavItem[] = [
        { label: 'Kesehatan Sistem', href: '/health', icon: 'fa-solid fa-heart-pulse', show: isOwner },
        { label: 'Audit Log', href: '/audit-logs', icon: 'fa-solid fa-clock-rotate-left', show: isOwner },
        { label: 'Pengguna & Tim', href: '/users', icon: 'fa-solid fa-users-gear', show: isOwner },
    ].filter((item) => item.show);

    const isSystemActive = systemNav.some((item) => currentPath.startsWith(item.href));

    const initials = (user?.name ?? 'RH')
        .split(' ')
        .filter(Boolean)
        .slice(0, 2)
        .map((w) => w[0]?.toUpperCase() ?? '')
        .join('');

    return (
        <div
            className={`min-h-screen flex flex-col bg-[#F3F5FB] text-[#14162E] ${
                fullHeight ? 'h-screen overflow-hidden' : ''
            }`}
        >
            {/* Floating Top Command Dock */}
            <div className="sticky top-0 z-30 px-3 sm:px-5 pt-2.5 pb-1 bg-gradient-to-b from-[#F3F5FB] via-[#F3F5FB]/95 to-transparent shrink-0">
                <header className="max-w-[1440px] mx-auto bg-white/95 backdrop-blur-md border border-[#E2E7F5] rounded-2xl px-3 sm:px-4 py-2 flex items-center justify-between gap-3 shadow-[0_2px_14px_rgba(20,22,46,0.05)]">
                    {/* Brand */}
                    <Link href="/inbox" className="flex items-center gap-2.5 shrink-0 group">
                        <span className="inline-flex h-9 w-9 items-center justify-center rounded-xl bg-gradient-to-br from-[#312E81] to-[#4F46E5] text-amber-200 text-sm shadow-[0_4px_12px_rgba(67,56,202,0.28)] transition-transform group-hover:scale-[1.03]">
                            <i className="fa-solid fa-crown" aria-hidden="true" />
                        </span>
                        <div className="leading-tight hidden sm:block">
                            <div className="font-display font-extrabold text-[15px] tracking-tight text-[#14162E]">
                                Rajahemat
                            </div>
                            <div className="text-[10.5px] font-medium text-[#7C82A1] -mt-0.5">
                                WhatsBOT Hub
                            </div>
                        </div>
                    </Link>

                    {/* Desktop Segmented Pill Nav */}
                    <nav
                        className="hidden lg:flex items-center gap-1 bg-[#F3F5FB] p-1 rounded-xl border border-[#E2E7F5]"
                        aria-label="Navigasi utama"
                    >
                        {primaryNav.map((item) => {
                            const active = currentPath.startsWith(item.href);
                            return (
                                <Link
                                    key={item.href}
                                    href={item.href}
                                    className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold whitespace-nowrap transition-all ${
                                        active
                                            ? 'bg-white text-indigo-700 shadow-[0_2px_8px_rgba(67,56,202,0.1)]'
                                            : 'text-[#515678] hover:text-[#14162E] hover:bg-white/70'
                                    }`}
                                >
                                    <i
                                        className={`${item.icon} ${
                                            active ? 'text-indigo-600' : 'text-[#7C82A1]'
                                        }`}
                                        aria-hidden="true"
                                    />
                                    <span>{item.label}</span>
                                </Link>
                            );
                        })}

                        {systemNav.length > 0 && (
                            <div className="relative" ref={dropdownRef}>
                                <button
                                    type="button"
                                    onClick={() => setSystemMenuOpen((open) => !open)}
                                    aria-expanded={systemMenuOpen}
                                    className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold whitespace-nowrap transition-all ${
                                        isSystemActive || systemMenuOpen
                                            ? 'bg-white text-indigo-700 shadow-[0_2px_8px_rgba(67,56,202,0.1)]'
                                            : 'text-[#515678] hover:text-[#14162E] hover:bg-white/70'
                                    }`}
                                >
                                    <i
                                        className={`fa-solid fa-sliders ${
                                            isSystemActive ? 'text-indigo-600' : 'text-[#7C82A1]'
                                        }`}
                                        aria-hidden="true"
                                    />
                                    <span>Sistem</span>
                                    <i
                                        className={`fa-solid fa-chevron-down text-[10px] transition-transform ${
                                            systemMenuOpen ? 'rotate-180' : ''
                                        }`}
                                        aria-hidden="true"
                                    />
                                </button>

                                {systemMenuOpen && (
                                    <div className="absolute right-0 mt-2 w-52 bg-white border border-[#E2E7F5] rounded-2xl shadow-[0_12px_30px_rgba(20,22,46,0.12)] p-1.5 z-50">
                                        {systemNav.map((item) => {
                                            const active = currentPath.startsWith(item.href);
                                            return (
                                                <Link
                                                    key={item.href}
                                                    href={item.href}
                                                    onClick={() => setSystemMenuOpen(false)}
                                                    className={`flex items-center gap-2.5 px-3 py-2 rounded-xl text-xs font-semibold transition-colors ${
                                                        active
                                                            ? 'bg-indigo-50 text-indigo-700'
                                                            : 'text-[#515678] hover:bg-[#F3F5FB] hover:text-[#14162E]'
                                                    }`}
                                                >
                                                    <i
                                                        className={`${item.icon} w-4 text-center ${
                                                            active ? 'text-indigo-600' : 'text-[#7C82A1]'
                                                        }`}
                                                        aria-hidden="true"
                                                    />
                                                    <span>{item.label}</span>
                                                </Link>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        )}
                    </nav>

                    {/* Right User Actions */}
                    <div className="flex items-center gap-2 shrink-0">
                        {user && (
                            <>
                                <div className="hidden sm:flex items-center gap-2.5 pr-1">
                                    <div className="text-right leading-tight">
                                        <div className="text-xs font-bold text-[#14162E]">{user.name}</div>
                                        <div className="inline-flex items-center gap-1 text-[10.5px] font-semibold text-indigo-600">
                                            <i
                                                className={
                                                    isOwner ? 'fa-solid fa-crown text-amber-500' : 'fa-solid fa-headset'
                                                }
                                                aria-hidden="true"
                                            />
                                            <span>{isOwner ? 'Pemilik' : 'Admin Inbox'}</span>
                                        </div>
                                    </div>
                                    <span className="inline-flex h-8 w-8 items-center justify-center rounded-xl bg-indigo-50 border border-indigo-100 text-indigo-700 font-display font-bold text-xs">
                                        {initials || 'RH'}
                                    </span>
                                </div>

                                <button
                                    type="button"
                                    onClick={() => router.post('/logout')}
                                    title="Keluar dari Dashboard"
                                    className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-xl border border-[#DCE2F2] bg-white text-xs font-semibold text-[#515678] hover:text-rose-700 hover:border-rose-200 hover:bg-rose-50 transition-colors"
                                >
                                    <i className="fa-solid fa-right-from-bracket" aria-hidden="true" />
                                    <span className="hidden md:inline">Keluar</span>
                                </button>
                            </>
                        )}

                        <button
                            type="button"
                            onClick={() => setMobileMenuOpen((v) => !v)}
                            aria-label="Buka menu navigasi"
                            className="lg:hidden inline-flex h-8 w-8 items-center justify-center rounded-xl border border-[#DCE2F2] bg-white text-[#515678] hover:bg-indigo-50 hover:text-indigo-700"
                        >
                            <i
                                className={mobileMenuOpen ? 'fa-solid fa-xmark' : 'fa-solid fa-bars'}
                                aria-hidden="true"
                            />
                        </button>
                    </div>
                </header>

                {/* Mobile Navigation Drawer */}
                {mobileMenuOpen && (
                    <div className="lg:hidden max-w-[1440px] mx-auto mt-2 bg-white border border-[#E2E7F5] rounded-2xl shadow-lg p-2.5 grid grid-cols-2 sm:grid-cols-4 gap-1.5">
                        {[...primaryNav, ...systemNav].map((item) => {
                            const active = currentPath.startsWith(item.href);
                            return (
                                <Link
                                    key={item.href}
                                    href={item.href}
                                    onClick={() => setMobileMenuOpen(false)}
                                    className={`flex items-center gap-2 px-3 py-2 rounded-xl text-xs font-semibold ${
                                        active
                                            ? 'bg-indigo-50 text-indigo-700 border border-indigo-100'
                                            : 'text-[#515678] hover:bg-[#F3F5FB]'
                                    }`}
                                >
                                    <i className={`${item.icon} w-4 text-center`} aria-hidden="true" />
                                    <span className="truncate">{item.label}</span>
                                </Link>
                            );
                        })}
                    </div>
                )}
            </div>

            {/* Flash Alerts */}
            {(flash.success || flash.error) && (
                <div className="max-w-[1440px] w-full mx-auto px-3 sm:px-5 pt-2 shrink-0">
                    {flash.success && (
                        <div className="rounded-xl bg-emerald-50 border border-emerald-200 px-4 py-2.5 text-xs sm:text-sm text-emerald-800 flex items-center gap-2.5 shadow-sm">
                            <i className="fa-solid fa-circle-check text-emerald-600 text-base shrink-0" aria-hidden="true" />
                            <span className="font-medium">{flash.success}</span>
                        </div>
                    )}
                    {flash.error && (
                        <div className="rounded-xl bg-rose-50 border border-rose-200 px-4 py-2.5 text-xs sm:text-sm text-rose-800 flex items-center gap-2.5 shadow-sm">
                            <i className="fa-solid fa-circle-exclamation text-rose-600 text-base shrink-0" aria-hidden="true" />
                            <span className="font-medium">{flash.error}</span>
                        </div>
                    )}
                </div>
            )}

            {/* Main Workspace */}
            <main
                className={
                    fullHeight
                        ? 'flex-1 min-h-0 flex flex-col max-w-[1440px] w-full mx-auto px-3 sm:px-5 pt-2 pb-3'
                        : 'flex-1 max-w-[1380px] w-full mx-auto px-3 sm:px-5 py-5'
                }
            >
                {!fullHeight && (
                    <div className="mb-5">
                        <h1 className="font-display text-xl sm:text-2xl font-extrabold tracking-tight text-[#14162E]">
                            {title}
                        </h1>
                        {subtitle && <p className="text-xs sm:text-sm text-[#515678] mt-0.5">{subtitle}</p>}
                    </div>
                )}
                {children}
            </main>
        </div>
    );
}
