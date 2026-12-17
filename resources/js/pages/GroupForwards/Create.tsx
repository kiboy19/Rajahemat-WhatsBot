import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { formatWibTime, type SharedProps } from '../../types';

interface AccountOption {
    id: number;
    label: string;
    waha_session_name: string;
    connection_status: string;
    can_send: boolean;
}

interface GroupOption {
    id: number;
    whatsapp_account_id: number;
    group_jid: string;
    subject: string;
    is_announce: boolean;
    tags: string[] | null;
}

interface SourceChatOption {
    chat_id: string;
    label: string;
    is_group: boolean;
}

interface SourceMessageOption {
    provider_message_id: string;
    chat_id: string;
    sender_label: string;
    body: string | null;
    has_media: boolean;
    timestamp: string | null;
}

interface StagedSourceProp {
    whatsapp_account_id: number | null;
    name: string;
    source_type: 'promo_studio';
    source_chat_id: string;
    source_provider_message_id: string;
    source_preview: string;
    source_has_media: boolean;
    source_sender_label: string;
    banner_url: string | null;
    staging_phone: string | null;
}

interface Props {
    accounts: AccountOption[];
    groups: GroupOption[];
    stagedSource?: StagedSourceProp | null;
}

const DAY_LABELS = [
    { day: 1, label: 'Sen' },
    { day: 2, label: 'Sel' },
    { day: 3, label: 'Rab' },
    { day: 4, label: 'Kam' },
    { day: 5, label: 'Jum' },
    { day: 6, label: 'Sab' },
    { day: 0, label: 'Min' },
];

const MAX_MULTI_ONCE_SLOTS = 100;
const MAX_RECURRING_TIMES_PER_DAY = 24;

function pad2(n: number): string {
    return String(n).padStart(2, '0');
}

function nowWibPlusHours(hoursOffset: number): string {
    const target = new Date(Date.now() + hoursOffset * 3600_000);
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Jakarta',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(target);

    const get = (type: string) => parts.find((p) => p.type === type)?.value ?? '00';
    return `${get('year')}-${get('month')}-${get('day')}T${get('hour')}:${get('minute')}`;
}

function addHoursToDatetimeLocal(value: string, hoursToAdd: number): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/.exec(value.trim());
    if (!match) {
        return nowWibPlusHours(hoursToAdd);
    }
    const [, y, m, d, hh, mm] = match;
    const ms = Date.UTC(Number(y), Number(m) - 1, Number(d), Number(hh), Number(mm)) + hoursToAdd * 3600_000;
    const dt = new Date(ms);
    return `${dt.getUTCFullYear()}-${pad2(dt.getUTCMonth() + 1)}-${pad2(dt.getUTCDate())}T${pad2(dt.getUTCHours())}:${pad2(dt.getUTCMinutes())}`;
}

function addOneHourToTime(hm: string, existing: string[]): string | null {
    const match = /^(\d{2}):(\d{2})$/.exec(hm.trim());
    const baseHour = match ? Number(match[1]) : 8;
    const baseMin = match ? Number(match[2]) : 0;

    for (let step = 1; step <= 24; step++) {
        const candidate = `${pad2((baseHour + step) % 24)}:${pad2(baseMin)}`;
        if (!existing.includes(candidate)) {
            return candidate;
        }
    }
    return null;
}

function generateHourlyRangeTimes(startHm: string, endHm: string): string[] {
    const sm = /^(\d{2}):(\d{2})$/.exec(startHm.trim());
    const em = /^(\d{2}):(\d{2})$/.exec(endHm.trim());
    if (!sm || !em) return [];

    const startH = Number(sm[1]);
    const startMin = Number(sm[2]);
    const endH = Number(em[1]);
    const times: string[] = [];

    for (let i = 0; i < 24; i++) {
        const h = (startH + i) % 24;
        times.push(`${pad2(h)}:${pad2(startMin)}`);
        if (h === endH) break;
    }

    return times;
}

export default function GroupForwardsCreate({ accounts, groups, stagedSource = null }: Props) {
    const { errors: pageErrors } = usePage<SharedProps>().props;
    const firstReady = accounts.find((a) => a.can_send) ?? accounts[0];
    const initialAccountId = stagedSource?.whatsapp_account_id ?? firstReady?.id ?? ('' as string | number);

    const [step, setStep] = useState<1 | 2 | 3 | 4>(stagedSource ? 2 : 1);
    const [activeStagedSource, setActiveStagedSource] = useState<StagedSourceProp | null>(stagedSource);
    const [sourceTab, setSourceTab] = useState<'inbox' | 'waha_chat'>('inbox');
    const [inboxSearch, setInboxSearch] = useState('');
    const [wahaChats, setWahaChats] = useState<SourceChatOption[]>([]);
    const [selectedWahaChatId, setSelectedWahaChatId] = useState('');
    const [sourceMessages, setSourceMessages] = useState<SourceMessageOption[]>([]);
    const [loadingSources, setLoadingSources] = useState(false);
    const [sourceError, setSourceError] = useState<string | null>(null);
    const [groupSearch, setGroupSearch] = useState('');
    const [hourlyBatchCount, setHourlyBatchCount] = useState(6);
    const [recurringRangeStart, setRecurringRangeStart] = useState('08:00');
    const [recurringRangeEnd, setRecurringRangeEnd] = useState('22:00');
    const fetchAbortRef = useRef<AbortController | null>(null);
    const fetchSeqRef = useRef(0);

    const form = useForm({
        whatsapp_account_id: initialAccountId,
        name: stagedSource?.name ?? '',
        source_type: (stagedSource ? 'promo_studio' : 'inbox') as 'inbox' | 'waha_chat' | 'promo_studio',
        source_chat_id: stagedSource?.source_chat_id ?? '',
        source_provider_message_id: stagedSource?.source_provider_message_id ?? '',
        source_preview: stagedSource?.source_preview ?? '',
        source_has_media: stagedSource?.source_has_media ?? false,
        source_sender_label: stagedSource?.source_sender_label ?? '',
        target_group_jids: [] as string[],
        schedule_mode: 'now' as 'now' | 'multi_once' | 'recurring',
        scheduled_slots_wib: [''] as string[],
        days_of_week: [1, 3, 5] as number[],
        times_wib: ['09:00'] as string[],
        start_date: '',
        end_date: '',
    });

    const accountId = Number(form.data.whatsapp_account_id || 0);
    const accountGroups = useMemo(
        () => groups.filter((g) => g.whatsapp_account_id === accountId),
        [groups, accountId],
    );
    const writableAccountGroups = useMemo(
        () => accountGroups.filter((g) => !g.is_announce),
        [accountGroups],
    );
    const allGroupTags = useMemo(() => {
        const set = new Set<string>();
        writableAccountGroups.forEach((g) => (g.tags ?? []).forEach((t) => set.add(t)));
        return Array.from(set).sort();
    }, [writableAccountGroups]);

    const filteredGroups = useMemo(() => {
        const needle = groupSearch.trim().toLowerCase();
        if (!needle) return accountGroups;
        return accountGroups.filter(
            (g) =>
                g.subject.toLowerCase().includes(needle) ||
                (g.tags ?? []).some((t) => t.toLowerCase().includes(needle)),
        );
    }, [accountGroups, groupSearch]);

    const startFetch = () => {
        fetchAbortRef.current?.abort();
        const controller = new AbortController();
        fetchAbortRef.current = controller;
        const seq = ++fetchSeqRef.current;
        return { controller, seq };
    };

    const parseJsonSafe = async (res: Response, fallbackError: string) => {
        if (res.status === 401 || res.status === 419) {
            return { ok: false, error: 'Sesi login Anda habis. Silakan muat ulang halaman lalu login kembali.', data: null };
        }
        if (res.status === 429) {
            return { ok: false, error: 'Terlalu banyak permintaan. Tunggu beberapa detik lalu coba lagi.', data: null };
        }
        const contentType = res.headers.get('content-type') ?? '';
        if (!contentType.includes('application/json')) {
            return { ok: false, error: `${fallbackError} (HTTP ${res.status})`, data: null };
        }
        try {
            const json = await res.json();
            if (!res.ok) {
                return { ok: false, error: json?.message ?? `${fallbackError} (HTTP ${res.status})`, data: null };
            }
            return { ok: true, error: null, data: json };
        } catch {
            return { ok: false, error: `${fallbackError} (respons tidak valid).`, data: null };
        }
    };

    const loadInboxMessages = async (searchText = inboxSearch) => {
        if (!accountId) return;
        const { controller, seq } = startFetch();
        setLoadingSources(true);
        setSourceError(null);
        try {
            const params = new URLSearchParams({
                whatsapp_account_id: String(accountId),
                source_type: 'inbox',
            });
            if (searchText.trim()) params.set('search', searchText.trim());
            const res = await fetch(`/group-forwards/source-messages?${params.toString()}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: controller.signal,
            });
            if (seq !== fetchSeqRef.current) return;
            const parsed = await parseJsonSafe(res, 'Gagal memuat pesan Inbox.');
            if (!parsed.ok) {
                setSourceError(parsed.error);
                return;
            }
            setSourceMessages(parsed.data?.messages ?? []);
        } catch (err) {
            if (err instanceof DOMException && err.name === 'AbortError') return;
            if (seq === fetchSeqRef.current) setSourceError('Gagal terhubung ke server.');
        } finally {
            if (seq === fetchSeqRef.current) setLoadingSources(false);
        }
    };

    const loadWahaChats = async () => {
        if (!accountId) return;
        const { controller, seq } = startFetch();
        setLoadingSources(true);
        setSourceError(null);
        try {
            const res = await fetch(`/group-forwards/source-chats?whatsapp_account_id=${accountId}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: controller.signal,
            });
            if (seq !== fetchSeqRef.current) return;
            const parsed = await parseJsonSafe(res, 'Gagal memuat chat/grup WAHA.');
            if (!parsed.ok) {
                setWahaChats([]);
                setSourceError(parsed.error);
                return;
            }
            setWahaChats(parsed.data?.chats ?? []);
        } catch (err) {
            if (err instanceof DOMException && err.name === 'AbortError') return;
            if (seq === fetchSeqRef.current) setSourceError('Gagal terhubung ke server.');
        } finally {
            if (seq === fetchSeqRef.current) setLoadingSources(false);
        }
    };

    const loadWahaChatMessages = async (chatId: string) => {
        setSelectedWahaChatId(chatId);
        if (!accountId || !chatId) {
            setSourceMessages([]);
            setSourceError(null);
            return;
        }
        const { controller, seq } = startFetch();
        setLoadingSources(true);
        setSourceError(null);
        try {
            const params = new URLSearchParams({
                whatsapp_account_id: String(accountId),
                source_type: 'waha_chat',
                chat_id: chatId,
            });
            const res = await fetch(`/group-forwards/source-messages?${params.toString()}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: controller.signal,
            });
            if (seq !== fetchSeqRef.current) return;
            const parsed = await parseJsonSafe(res, 'Gagal memuat 20 pesan terakhir dari WAHA.');
            if (!parsed.ok) {
                setSourceError(parsed.error);
                return;
            }
            setSourceMessages(parsed.data?.messages ?? []);
        } catch (err) {
            if (err instanceof DOMException && err.name === 'AbortError') return;
            if (seq === fetchSeqRef.current) setSourceError('Gagal terhubung ke server.');
        } finally {
            if (seq === fetchSeqRef.current) setLoadingSources(false);
        }
    };

    useEffect(() => {
        if (!accountId || step !== 1) return;
        if (sourceTab === 'inbox') {
            loadInboxMessages('');
        } else {
            setSelectedWahaChatId('');
            setWahaChats([]);
            setSourceMessages([]);
            loadWahaChats();
        }
        return () => {
            fetchAbortRef.current?.abort();
        };
    }, [accountId, sourceTab, step]);

    const selectSourceMessage = (msg: SourceMessageOption) => {
        setActiveStagedSource(null);
        form.setData({
            ...form.data,
            source_type: sourceTab,
            source_chat_id: msg.chat_id,
            source_provider_message_id: msg.provider_message_id,
            source_preview: (msg.body ?? (msg.has_media ? '[Media / Lampiran]' : '')).slice(0, 450),
            source_has_media: msg.has_media,
            source_sender_label: msg.sender_label,
        });
    };

    const toggleGroupJid = (jid: string) => {
        const exists = form.data.target_group_jids.includes(jid);
        form.setData(
            'target_group_jids',
            exists ? form.data.target_group_jids.filter((j) => j !== jid) : [...form.data.target_group_jids, jid],
        );
    };

    const selectGroupsByTag = (tag: string) => {
        const matchingJids = writableAccountGroups
            .filter((g) => (g.tags ?? []).includes(tag))
            .map((g) => g.group_jid);
        const merged = Array.from(new Set([...form.data.target_group_jids, ...matchingJids]));
        form.setData('target_group_jids', merged);
    };

    const step1Valid = Boolean(form.data.name.trim() && form.data.source_provider_message_id);
    const step2Valid = form.data.target_group_jids.length > 0;
    const step3Valid =
        form.data.schedule_mode === 'now'
            ? true
            : form.data.schedule_mode === 'multi_once'
                ? form.data.scheduled_slots_wib.some((s) => s.trim().length > 0)
                : Boolean(
                      form.data.days_of_week.length > 0 &&
                          form.data.times_wib.some((t) => t.trim().length > 0) &&
                          form.data.start_date &&
                          form.data.end_date,
                  );

    const canJumpToStep = (target: 1 | 2 | 3 | 4): boolean => {
        if (target <= step) return true;
        if (target === 2) return step1Valid;
        if (target === 3) return step1Valid && step2Valid;
        return step1Valid && step2Valid && step3Valid;
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (step !== 4) return;
        form.transform((data) => ({
            ...data,
            scheduled_slots_wib: data.scheduled_slots_wib
                .map((s) => s.replace('T', ' ').trim())
                .filter(Boolean),
            times_wib: data.times_wib.map((t) => t.trim()).filter(Boolean),
        }));
        form.post('/group-forwards');
    };

    const allErrors = Object.values(pageErrors).filter(Boolean);

    return (
        <AppLayout title="Buat Jadwal Forward Grup (Wizard 4 Langkah)">
            <Head title="Buat Forward Grup" />

            <div className="mb-4">
                <Link href="/group-forwards" className="royale-btn-soft py-1.5 px-3 text-xs">
                    <i className="fa-solid fa-arrow-left" aria-hidden="true" />
                    Kembali ke Forward Grup
                </Link>
            </div>

            {allErrors.length > 0 && (
                <div className="mb-4 rounded-2xl bg-rose-50 border border-rose-200 p-4 text-xs text-rose-700 space-y-1">
                    <div className="font-bold flex items-center gap-1.5">
                        <i className="fa-solid fa-circle-exclamation" aria-hidden="true" />
                        Validasi Gagal:
                    </div>
                    <ul className="list-disc list-inside">
                        {allErrors.map((err, i) => (
                            <li key={i}>{err}</li>
                        ))}
                    </ul>
                </div>
            )}

            {/* Stepper */}
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 mb-5">
                {[
                    [1, '1. Pesan Sumber', 'fa-regular fa-message'],
                    [2, '2. Grup Tujuan', 'fa-solid fa-users-rectangle'],
                    [3, '3. Jadwal Kirim', 'fa-regular fa-calendar-days'],
                    [4, '4. Konfirmasi', 'fa-solid fa-circle-check'],
                ].map(([num, label, icon]) => {
                    const target = num as 1 | 2 | 3 | 4;
                    const allowed = canJumpToStep(target);
                    return (
                        <button
                            key={num}
                            type="button"
                            disabled={!allowed}
                            onClick={() => allowed && setStep(target)}
                            className={`rounded-2xl border px-3.5 py-2.5 text-xs font-bold text-left flex items-center gap-2 transition-all disabled:opacity-45 disabled:cursor-not-allowed ${
                                step === num
                                    ? 'border-indigo-700 bg-indigo-700 text-white shadow-[0_4px_12px_rgba(67,56,202,0.22)]'
                                    : 'border-[#E2E7F5] bg-white text-[#515678] hover:bg-indigo-50/50'
                            }`}
                        >
                            <i className={icon as string} aria-hidden="true" />
                            <span>{label}</span>
                        </button>
                    );
                })}
            </div>

            <form onSubmit={submit} className="royale-card-lg p-5 sm:p-6 space-y-5">
                {step === 1 && (
                    <div className="space-y-4">
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label className="block text-xs font-medium text-slate-600 mb-1">Nomor WhatsApp Pengirim</label>
                                <select
                                    required
                                    value={form.data.whatsapp_account_id}
                                    onChange={(e) => {
                                        setSelectedWahaChatId('');
                                        setWahaChats([]);
                                        setSourceMessages([]);
                                        setInboxSearch('');
                                        setSourceError(null);
                                        setActiveStagedSource(null);
                                        form.setData({
                                            ...form.data,
                                            whatsapp_account_id: Number(e.target.value),
                                            source_type: sourceTab,
                                            source_chat_id: '',
                                            source_provider_message_id: '',
                                            source_preview: '',
                                            source_has_media: false,
                                            source_sender_label: '',
                                            target_group_jids: [],
                                        });
                                    }}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs"
                                >
                                    {accounts.map((a) => (
                                        <option key={a.id} value={a.id}>
                                            {a.label} ({a.can_send ? 'Siap Kirim' : `Status: ${a.connection_status}`})
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="block text-xs font-medium text-slate-600 mb-1">Nama Tugas Forward</label>
                                <input
                                    type="text"
                                    required
                                    value={form.data.name}
                                    onChange={(e) => form.setData('name', e.target.value)}
                                    placeholder="Contoh: Forward Promo Supplier ke Grup Jual Beli"
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs"
                                />
                            </div>
                        </div>

                        {/* Source Tabs */}
                        <div className="border-t border-slate-100 pt-4 space-y-3">
                            <div className="flex flex-wrap gap-2 items-center justify-between">
                                <div className="flex flex-wrap gap-2 items-center">
                                    <button
                                        type="button"
                                        onClick={() => setSourceTab('inbox')}
                                        className={`px-3 py-1.5 rounded-lg border text-xs font-semibold ${
                                            sourceTab === 'inbox'
                                                ? 'border-emerald-600 bg-emerald-50 text-emerald-900'
                                                : 'border-slate-300 text-slate-600'
                                        }`}
                                    >
                                        Pilih dari Inbox
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setSourceTab('waha_chat')}
                                        className={`px-3 py-1.5 rounded-lg border text-xs font-semibold ${
                                            sourceTab === 'waha_chat'
                                                ? 'border-emerald-600 bg-emerald-50 text-emerald-900'
                                                : 'border-slate-300 text-slate-600'
                                        }`}
                                    >
                                        Ambil dari Chat / Grup WAHA
                                    </button>
                                </div>
                                <Link
                                    href="/group-forwards/promo-studio"
                                    className="royale-btn-soft py-1.5 px-3 text-xs border-indigo-200 text-indigo-800"
                                >
                                    <i className="fa-solid fa-wand-magic-sparkles text-indigo-600" aria-hidden="true" />
                                    <span>Buat Pesan Promo di Promo Studio</span>
                                </Link>
                            </div>

                            {sourceTab === 'inbox' ? (
                                <div className="flex gap-2">
                                    <input
                                        type="text"
                                        value={inboxSearch}
                                        onChange={(e) => setInboxSearch(e.target.value)}
                                        onKeyDown={(e) => {
                                            if (e.key === 'Enter') {
                                                e.preventDefault();
                                                loadInboxMessages(inboxSearch);
                                            }
                                        }}
                                        placeholder="Cari kata dalam pesan Inbox..."
                                        className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs flex-1"
                                    />
                                    <button
                                        type="button"
                                        onClick={() => loadInboxMessages(inboxSearch)}
                                        className="px-3 py-1.5 rounded-lg bg-slate-900 text-white text-xs font-medium"
                                    >
                                        Cari
                                    </button>
                                </div>
                            ) : (
                                <div className="flex flex-wrap gap-2 items-center">
                                    <select
                                        value={selectedWahaChatId}
                                        onChange={(e) => loadWahaChatMessages(e.target.value)}
                                        className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs flex-1 min-w-[220px]"
                                    >
                                        <option value="">-- Pilih Chat atau Grup Sumber di WAHA --</option>
                                        {wahaChats.map((c) => (
                                            <option key={c.chat_id} value={c.chat_id}>
                                                {c.is_group ? '[Grup] ' : '[Chat] '}
                                                {c.label}
                                            </option>
                                        ))}
                                    </select>
                                    <button
                                        type="button"
                                        onClick={loadWahaChats}
                                        className="px-3 py-1.5 rounded-lg border border-slate-300 text-xs text-slate-700 hover:bg-slate-50"
                                    >
                                        Muat Ulang Chat
                                    </button>
                                </div>
                            )}

                            {sourceError && (
                                <div className="rounded-lg bg-rose-50 border border-rose-200 px-3 py-2 text-xs text-rose-700">
                                    {sourceError}
                                </div>
                            )}

                            <div className="max-h-64 overflow-y-auto border border-slate-200 rounded-lg divide-y divide-slate-100">
                                {loadingSources ? (
                                    <p className="p-4 text-xs text-slate-400 text-center">Memuat daftar pesan...</p>
                                ) : sourceMessages.length === 0 ? (
                                    <p className="p-4 text-xs text-slate-400 text-center">
                                        {sourceTab === 'waha_chat' && !selectedWahaChatId
                                            ? 'Pilih salah satu chat/grup sumber di atas untuk melihat 20 pesan terakhir.'
                                            : 'Tidak ada pesan ditemukan.'}
                                    </p>
                                ) : (
                                    sourceMessages.map((msg) => {
                                        const isSelected = form.data.source_provider_message_id === msg.provider_message_id;
                                        return (
                                            <button
                                                key={msg.provider_message_id}
                                                type="button"
                                                onClick={() => selectSourceMessage(msg)}
                                                className={`w-full text-left px-3.5 py-2.5 text-xs transition-colors ${
                                                    isSelected ? 'bg-emerald-50 border-l-4 border-emerald-600' : 'hover:bg-slate-50'
                                                }`}
                                            >
                                                <div className="flex items-center justify-between gap-2">
                                                    <span className="font-semibold text-slate-900">
                                                        {msg.sender_label}{' '}
                                                        {msg.has_media && (
                                                            <span className="ml-1 px-1.5 py-0.5 rounded bg-sky-100 text-sky-800 text-[10px]">
                                                                Media
                                                            </span>
                                                        )}
                                                    </span>
                                                    <span className="text-[11px] text-slate-400">{formatWibTime(msg.timestamp)}</span>
                                                </div>
                                                <p className="text-slate-700 mt-0.5 line-clamp-2 whitespace-pre-wrap">
                                                    {msg.body || '(Pesan media tanpa teks)'}
                                                </p>
                                            </button>
                                        );
                                    })
                                )}
                            </div>

                            {form.data.source_provider_message_id && (
                                <div className="rounded-xl bg-emerald-50 border border-emerald-200 p-3 text-xs text-emerald-900 flex items-center gap-3">
                                    {form.data.source_type === 'promo_studio' && activeStagedSource?.banner_url && (
                                        <img
                                            src={activeStagedSource.banner_url}
                                            alt="Banner Master Promo"
                                            className="h-11 w-14 rounded-lg object-cover border border-emerald-200 shrink-0"
                                        />
                                    )}
                                    <div className="min-w-0">
                                        <strong>
                                            {form.data.source_type === 'promo_studio'
                                                ? 'Pesan Master Promo Studio Terkunci:'
                                                : 'Pesan Terpilih:'}
                                        </strong>{' '}
                                        {form.data.source_sender_label} —{' '}
                                        <span className="text-emerald-800">{form.data.source_preview || '[Media]'}</span>
                                    </div>
                                </div>
                            )}
                        </div>

                        <div className="flex justify-end">
                            <button
                                type="button"
                                disabled={!form.data.source_provider_message_id || !form.data.name.trim()}
                                onClick={() => setStep(2)}
                                className="px-4 py-2 rounded-lg bg-slate-900 text-white text-xs font-semibold disabled:opacity-40"
                            >
                                Lanjut Pilih Grup Tujuan &rarr;
                            </button>
                        </div>
                    </div>
                )}

                {step === 2 && (
                    <div className="space-y-4">
                        {form.data.source_type === 'promo_studio' && activeStagedSource && (
                            <div className="rounded-2xl bg-emerald-50 border border-emerald-200 p-3.5 flex flex-wrap items-center justify-between gap-3 text-xs">
                                <div className="flex items-center gap-3 min-w-0">
                                    {activeStagedSource.banner_url && (
                                        <img
                                            src={activeStagedSource.banner_url}
                                            alt="Banner Master Promo"
                                            className="h-12 w-16 rounded-xl object-cover border border-emerald-200 shrink-0"
                                        />
                                    )}
                                    <div className="min-w-0">
                                        <div className="font-bold text-emerald-900 flex items-center gap-1.5">
                                            <i className="fa-solid fa-lock text-emerald-600" aria-hidden="true" />
                                            <span>Sumber Terkunci dari Promo Studio — {form.data.name}</span>
                                        </div>
                                        <div className="text-[11px] text-emerald-800 truncate max-w-xl">
                                            {form.data.source_sender_label} · {form.data.source_preview || '[Banner Promo]'}
                                        </div>
                                    </div>
                                </div>
                                <Link
                                    href="/group-forwards/promo-studio"
                                    className="text-emerald-800 font-semibold hover:underline shrink-0"
                                >
                                    Edit di Promo Studio &rarr;
                                </Link>
                            </div>
                        )}

                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="text-xs text-slate-700">
                                Grup terpilih: <strong className="text-emerald-700">{form.data.target_group_jids.length}</strong> dari{' '}
                                {writableAccountGroups.length} grup siap kirim
                            </div>
                            <div className="flex gap-2 text-xs">
                                <button
                                    type="button"
                                    onClick={() => form.setData('target_group_jids', writableAccountGroups.map((g) => g.group_jid))}
                                    className="px-2.5 py-1 rounded border border-slate-300 hover:bg-slate-50"
                                >
                                    Pilih Semua Siap Kirim
                                </button>
                                <button
                                    type="button"
                                    onClick={() => form.setData('target_group_jids', [])}
                                    className="px-2.5 py-1 rounded border border-slate-300 hover:bg-slate-50"
                                >
                                    Hapus Pilihan
                                </button>
                            </div>
                        </div>

                        {allGroupTags.length > 0 && (
                            <div className="flex flex-wrap gap-1.5 items-center text-xs">
                                <span className="text-slate-500">Pilih cepat via Preset Label:</span>
                                {allGroupTags.map((tag) => (
                                    <button
                                        key={tag}
                                        type="button"
                                        onClick={() => selectGroupsByTag(tag)}
                                        className="px-2.5 py-0.5 rounded-full bg-sky-50 border border-sky-200 text-sky-800 hover:bg-sky-100"
                                    >
                                        + #{tag}
                                    </button>
                                ))}
                            </div>
                        )}

                        <input
                            type="text"
                            value={groupSearch}
                            onChange={(e) => setGroupSearch(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') e.preventDefault();
                            }}
                            placeholder="Cari nama grup..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        />

                        <div className="max-h-72 overflow-y-auto border border-slate-200 rounded-lg divide-y divide-slate-100">
                            {filteredGroups.length === 0 ? (
                                <p className="p-4 text-xs text-slate-400 text-center">
                                    Belum ada grup tersinkron untuk nomor ini. Sinkronkan dulu di halaman utama Forward Grup.
                                </p>
                            ) : (
                                filteredGroups.map((g) => {
                                    const checked = form.data.target_group_jids.includes(g.group_jid);
                                    return (
                                        <label
                                            key={g.id}
                                            className={`flex items-center justify-between gap-2 px-3.5 py-2.5 text-xs ${
                                                g.is_announce ? 'bg-slate-50 text-slate-400 cursor-not-allowed' : 'hover:bg-slate-50 cursor-pointer'
                                            }`}
                                        >
                                            <div className="flex items-center gap-2.5 min-w-0">
                                                <input
                                                    type="checkbox"
                                                    disabled={g.is_announce}
                                                    checked={checked}
                                                    onChange={() => toggleGroupJid(g.group_jid)}
                                                    className="rounded border-slate-300 text-emerald-600"
                                                />
                                                <div className="truncate">
                                                    <div className="font-medium text-slate-800 truncate">{g.subject}</div>
                                                    {(g.tags ?? []).length > 0 && (
                                                        <div className="text-[10px] text-slate-500">
                                                            {(g.tags ?? []).map((t) => `#${t}`).join(' ')}
                                                        </div>
                                                    )}
                                                </div>
                                            </div>
                                            {g.is_announce && (
                                                <span className="px-2 py-0.5 rounded bg-amber-100 text-amber-800 text-[10px] shrink-0">
                                                    Hanya Admin
                                                </span>
                                            )}
                                        </label>
                                    );
                                })
                            )}
                        </div>

                        <div className="flex justify-between">
                            <button type="button" onClick={() => setStep(1)} className="text-xs text-slate-500 underline">
                                &larr; Kembali
                            </button>
                            <button
                                type="button"
                                disabled={form.data.target_group_jids.length === 0}
                                onClick={() => setStep(3)}
                                className="px-4 py-2 rounded-lg bg-slate-900 text-white text-xs font-semibold disabled:opacity-40"
                            >
                                Lanjut Atur Jadwal &rarr;
                            </button>
                        </div>
                    </div>
                )}

                {step === 3 && (
                    <div className="space-y-4 text-xs">
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                            {(
                                [
                                    ['now', 'Kirim Sekarang', 'Langsung masuk antrean aman saat ini (24 jam)'],
                                    ['multi_once', 'Multi Tanggal & Jam', 'Tambah beberapa jadwal spesifik / tiap +1 jam (maks 100)'],
                                    ['recurring', 'Jadwal Berulang', 'Pilih hari & jam rutin / tiap 1 jam + batas selesai'],
                                ] as const
                            ).map(([mode, title, desc]) => (
                                <button
                                    key={mode}
                                    type="button"
                                    onClick={() => form.setData('schedule_mode', mode)}
                                    className={`text-left rounded-xl border p-3 transition-colors ${
                                        form.data.schedule_mode === mode
                                            ? 'border-indigo-600 bg-indigo-50 text-indigo-950'
                                            : 'border-[#E2E7F5] hover:bg-[#F8FAFE] text-slate-700'
                                    }`}
                                >
                                    <div className="font-semibold">{title}</div>
                                    <div className="text-[11px] text-slate-500 mt-0.5">{desc}</div>
                                </button>
                            ))}
                        </div>

                        {form.data.schedule_mode === 'multi_once' && (
                            <div className="space-y-3 rounded-xl bg-[#F8FAFE] border border-[#E2E7F5] p-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="font-semibold text-[#14162E]">
                                        <i className="fa-regular fa-clock text-indigo-600 mr-1.5" aria-hidden="true" />
                                        Daftar Tanggal &amp; Jam Kirim (WIB) — {form.data.scheduled_slots_wib.filter(Boolean).length} slot
                                    </div>
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <span className="text-[11px] text-slate-500">Isi cepat tiap 1 jam:</span>
                                        <input
                                            type="number"
                                            min={2}
                                            max={48}
                                            value={hourlyBatchCount}
                                            onChange={(e) =>
                                                setHourlyBatchCount(Math.max(2, Math.min(48, Number(e.target.value) || 2)))
                                            }
                                            className="w-16 rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs text-center"
                                            title="Jumlah slot per 1 jam"
                                        />
                                        <button
                                            type="button"
                                            onClick={() => {
                                                const nonEmpty = form.data.scheduled_slots_wib.filter((s) => s.trim() !== '');
                                                const startBase = nonEmpty[nonEmpty.length - 1] ?? nowWibPlusHours(1);
                                                const generated: string[] = [...nonEmpty];
                                                const offsetStart = nonEmpty.length > 0 ? 1 : 0;
                                                for (let i = 0; i < hourlyBatchCount; i++) {
                                                    if (generated.length >= MAX_MULTI_ONCE_SLOTS) break;
                                                    const nextSlot = addHoursToDatetimeLocal(startBase, offsetStart + i);
                                                    if (!generated.includes(nextSlot)) {
                                                        generated.push(nextSlot);
                                                    }
                                                }
                                                form.setData('scheduled_slots_wib', generated.length > 0 ? generated : ['']);
                                            }}
                                            className="px-2.5 py-1 rounded-lg bg-indigo-700 text-white text-[11px] font-semibold hover:bg-indigo-800"
                                        >
                                            <i className="fa-solid fa-wand-magic-sparkles mr-1" aria-hidden="true" />
                                            Generate {hourlyBatchCount}x (+1 Jam)
                                        </button>
                                    </div>
                                </div>

                                <div className="space-y-2 max-h-64 overflow-y-auto pr-1">
                                    {form.data.scheduled_slots_wib.map((slot, idx) => (
                                        <div key={idx} className="flex items-center gap-2">
                                            <span className="text-[11px] font-mono text-slate-400 w-6">#{idx + 1}</span>
                                            <input
                                                type="datetime-local"
                                                value={slot}
                                                onChange={(e) => {
                                                    const next = [...form.data.scheduled_slots_wib];
                                                    next[idx] = e.target.value;
                                                    form.setData('scheduled_slots_wib', next);
                                                }}
                                                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                            />
                                            {form.data.scheduled_slots_wib.length > 1 && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        form.setData(
                                                            'scheduled_slots_wib',
                                                            form.data.scheduled_slots_wib.filter((_, i) => i !== idx),
                                                        )
                                                    }
                                                    className="text-rose-600 hover:underline text-xs"
                                                >
                                                    Hapus
                                                </button>
                                            )}
                                        </div>
                                    ))}
                                </div>

                                <div className="flex flex-wrap items-center gap-2 pt-1">
                                    {form.data.scheduled_slots_wib.length < MAX_MULTI_ONCE_SLOTS && (
                                        <>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    const nonEmpty = form.data.scheduled_slots_wib.filter((s) => s.trim() !== '');
                                                    const nextSlot =
                                                        nonEmpty.length > 0
                                                            ? addHoursToDatetimeLocal(nonEmpty[nonEmpty.length - 1], 1)
                                                            : nowWibPlusHours(1);
                                                    const cleaned =
                                                        form.data.scheduled_slots_wib.length === 1 &&
                                                        form.data.scheduled_slots_wib[0].trim() === ''
                                                            ? [nextSlot]
                                                            : [...form.data.scheduled_slots_wib, nextSlot];
                                                    form.setData('scheduled_slots_wib', cleaned);
                                                }}
                                                className="px-3 py-1.5 rounded-lg bg-indigo-50 border border-indigo-300 text-indigo-800 font-semibold hover:bg-indigo-100"
                                            >
                                                <i className="fa-solid fa-plus mr-1" aria-hidden="true" />
                                                Tambah (+1 Jam)
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    form.setData('scheduled_slots_wib', [...form.data.scheduled_slots_wib, ''])
                                                }
                                                className="px-3 py-1.5 rounded-lg border border-slate-300 bg-white text-slate-700 font-medium hover:bg-slate-50"
                                            >
                                                + Tambah Slot Manual
                                            </button>
                                        </>
                                    )}
                                    {form.data.scheduled_slots_wib.length > 1 && (
                                        <button
                                            type="button"
                                            onClick={() => form.setData('scheduled_slots_wib', [''])}
                                            className="ml-auto text-[11px] text-rose-600 hover:underline"
                                        >
                                            Reset Semua Slot
                                        </button>
                                    )}
                                </div>
                            </div>
                        )}

                        {form.data.schedule_mode === 'recurring' && (
                            <div className="space-y-3 rounded-xl bg-[#F8FAFE] border border-[#E2E7F5] p-4">
                                <div>
                                    <div className="font-semibold text-slate-800 mb-1.5">Pilih Hari Aktif:</div>
                                    <div className="flex flex-wrap gap-1.5">
                                        {DAY_LABELS.map(({ day, label }) => {
                                            const active = form.data.days_of_week.includes(day);
                                            return (
                                                <button
                                                    key={day}
                                                    type="button"
                                                    onClick={() => {
                                                        const next = active
                                                            ? form.data.days_of_week.filter((d) => d !== day)
                                                            : [...form.data.days_of_week, day];
                                                        form.setData('days_of_week', next);
                                                    }}
                                                    className={`px-3 py-1.5 rounded-lg border font-medium ${
                                                        active
                                                            ? 'bg-indigo-700 text-white border-indigo-700'
                                                            : 'bg-white text-slate-700 border-slate-300'
                                                    }`}
                                                >
                                                    {label}
                                                </button>
                                            );
                                        })}
                                    </div>
                                </div>

                                <div className="space-y-2">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div className="font-semibold text-slate-800">
                                            Jam Kirim per Hari (WIB · {form.data.times_wib.length}/{MAX_RECURRING_TIMES_PER_DAY} jam):
                                        </div>
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <span className="text-[11px] text-slate-500">Tiap 1 jam:</span>
                                            <input
                                                type="time"
                                                value={recurringRangeStart}
                                                onChange={(e) => setRecurringRangeStart(e.target.value)}
                                                className="rounded-lg border border-slate-300 bg-white px-2 py-1 text-[11px]"
                                            />
                                            <span className="text-[11px] text-slate-400">s/d</span>
                                            <input
                                                type="time"
                                                value={recurringRangeEnd}
                                                onChange={(e) => setRecurringRangeEnd(e.target.value)}
                                                className="rounded-lg border border-slate-300 bg-white px-2 py-1 text-[11px]"
                                            />
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    const generated = generateHourlyRangeTimes(
                                                        recurringRangeStart,
                                                        recurringRangeEnd,
                                                    );
                                                    if (generated.length > 0) {
                                                        form.setData('times_wib', generated);
                                                    }
                                                }}
                                                className="px-2.5 py-1 rounded-lg bg-indigo-700 text-white text-[11px] font-semibold hover:bg-indigo-800"
                                            >
                                                Isi Tiap 1 Jam
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    form.setData('times_wib', generateHourlyRangeTimes('00:00', '23:00'))
                                                }
                                                className="px-2.5 py-1 rounded-lg border border-indigo-300 bg-indigo-50 text-indigo-800 text-[11px] font-semibold hover:bg-indigo-100"
                                            >
                                                24 Jam Penuh
                                            </button>
                                        </div>
                                    </div>

                                    <div className="flex flex-wrap gap-2 items-center">
                                        {form.data.times_wib.map((t, idx) => (
                                            <div key={idx} className="flex items-center gap-1">
                                                <input
                                                    type="time"
                                                    value={t}
                                                    onChange={(e) => {
                                                        const next = [...form.data.times_wib];
                                                        next[idx] = e.target.value;
                                                        form.setData('times_wib', next);
                                                    }}
                                                    className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5"
                                                />
                                                {form.data.times_wib.length > 1 && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            form.setData(
                                                                'times_wib',
                                                                form.data.times_wib.filter((_, i) => i !== idx),
                                                            )
                                                        }
                                                        className="text-rose-600 text-[11px] px-1 hover:bg-rose-50 rounded"
                                                    >
                                                        &times;
                                                    </button>
                                                )}
                                            </div>
                                        ))}
                                        {form.data.times_wib.length < MAX_RECURRING_TIMES_PER_DAY && (
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    const lastTime =
                                                        form.data.times_wib[form.data.times_wib.length - 1] ?? '08:00';
                                                    const nextTime = addOneHourToTime(lastTime, form.data.times_wib);
                                                    if (nextTime) {
                                                        form.setData('times_wib', [...form.data.times_wib, nextTime]);
                                                    }
                                                }}
                                                className="px-2.5 py-1.5 rounded-lg border border-indigo-300 bg-indigo-50 text-indigo-800 font-semibold hover:bg-indigo-100"
                                            >
                                                <i className="fa-solid fa-plus mr-1" aria-hidden="true" />
                                                Tambah (+1 Jam)
                                            </button>
                                        )}
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <div>
                                        <label className="block font-medium text-slate-700 mb-1">Tanggal Mulai</label>
                                        <input
                                            type="date"
                                            value={form.data.start_date}
                                            onChange={(e) => form.setData('start_date', e.target.value)}
                                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5"
                                        />
                                    </div>
                                    <div>
                                        <label className="block font-medium text-slate-700 mb-1">
                                            Tanggal Berakhir (Wajib · Maks 90 Hari)
                                        </label>
                                        <input
                                            type="date"
                                            value={form.data.end_date}
                                            onChange={(e) => form.setData('end_date', e.target.value)}
                                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5"
                                        />
                                    </div>
                                </div>
                            </div>
                        )}

                        <div className="flex justify-between">
                            <button type="button" onClick={() => setStep(2)} className="text-xs text-slate-500 underline">
                                &larr; Kembali
                            </button>
                            <button
                                type="button"
                                disabled={!step3Valid}
                                onClick={() => setStep(4)}
                                className="px-4 py-2 rounded-lg bg-slate-900 text-white text-xs font-semibold disabled:opacity-40"
                            >
                                Lanjut ke Konfirmasi &rarr;
                            </button>
                        </div>
                    </div>
                )}

                {step === 4 && (
                    <div className="space-y-4 text-xs">
                        <h2 className="text-sm font-semibold text-slate-900">Konfirmasi Tugas Forward Grup</h2>
                        <dl className="grid grid-cols-1 sm:grid-cols-2 gap-3 rounded-lg bg-slate-50 border border-slate-200 p-4">
                            <div>
                                <dt className="text-slate-400">Nama Tugas</dt>
                                <dd className="font-semibold text-slate-900">{form.data.name}</dd>
                            </div>
                            <div>
                                <dt className="text-slate-400">Jumlah Grup Tujuan</dt>
                                <dd className="font-semibold text-emerald-700">{form.data.target_group_jids.length} grup aktif</dd>
                            </div>
                            <div className="sm:col-span-2">
                                <dt className="text-slate-400">Pesan Sumber ({form.data.source_sender_label})</dt>
                                <dd className="text-slate-800 whitespace-pre-wrap mt-0.5">
                                    {form.data.source_has_media ? '[Media] ' : ''}
                                    {form.data.source_preview || '(Pesan media)'}
                                </dd>
                            </div>
                            <div className="sm:col-span-2">
                                <dt className="text-slate-400">Mode Jadwal</dt>
                                <dd className="font-medium text-slate-900">
                                    {form.data.schedule_mode === 'now'
                                        ? 'Kirim Sekarang (otomatis mengikuti pacing & kuota aman akun)'
                                        : form.data.schedule_mode === 'multi_once'
                                            ? `Multi Tanggal & Jam (${form.data.scheduled_slots_wib.filter(Boolean).length} slot)`
                                            : `Berulang (${form.data.start_date} s/d ${form.data.end_date}, ${form.data.times_wib.length} jam/hari)`}
                                </dd>
                            </div>
                        </dl>

                        <div className="rounded-xl bg-indigo-50 border border-indigo-200 p-3.5 text-indigo-950">
                            <i className="fa-solid fa-clock text-indigo-600 mr-1.5" aria-hidden="true" />
                            Forward Grup berjalan <strong>24 jam tanpa pembatasan jam kerja &amp; tanpa kuota harian</strong>, namun tetap mematuhi jeda acak, istirahat batch, kuota per jam gabungan, serta rem darurat error beruntun.
                        </div>

                        <div className="flex justify-between items-center">
                            <button type="button" onClick={() => setStep(3)} className="text-xs text-slate-500 underline">
                                &larr; Kembali
                            </button>
                            <button
                                type="submit"
                                disabled={form.processing}
                                className="px-5 py-2.5 rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700 disabled:opacity-50"
                            >
                                {form.processing ? 'Menyimpan Jadwal...' : 'Buat & Aktifkan Forward Grup'}
                            </button>
                        </div>
                    </div>
                )}
            </form>
        </AppLayout>
    );
}
