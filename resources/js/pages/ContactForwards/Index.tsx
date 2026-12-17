import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { formatWibTime, type SharedProps } from '../../types';

interface AccountOption {
    id: number;
    label: string;
    waha_session_name: string;
    connection_status: string;
    can_send: boolean;
}

interface ContactGroupRow {
    id: number;
    whatsapp_account_id: number;
    account_label: string;
    name: string;
    description: string | null;
    color: string;
    total_contacts: number;
    ready_contacts: number;
    opted_out_contacts: number;
    contact_ids: number[];
}

interface ContactOption {
    id: number;
    whatsapp_account_id: number;
    display_name: string;
    phone_e164: string | null;
    external_chat_id: string | null;
    consent_status: 'opted_in' | 'unknown' | 'opted_out';
    group_ids: number[];
    has_valid_chat: boolean;
}

interface JobRow {
    id: number;
    name: string;
    account_label: string;
    status: string;
    schedule_mode: 'single_random' | 'multi_session_random';
    source_type: string;
    source_preview: string | null;
    source_has_media: boolean;
    target_contacts_count: number;
    total_runs: number;
    completed_runs: number;
    total_deliveries: number;
    next_run_at: string | null;
    pacing_status_note: string | null;
    created_at: string | null;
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

interface PlannedSession {
    session_number: number;
    scheduled_at_utc: string;
    start_wib_label: string;
    items: {
        id: number;
        chat_id: string;
        name: string;
        phone: string | null;
        scheduled_at_utc: string;
        time_wib_hms: string;
        date_wib: string;
        delay_from_prev_sec: number;
    }[];
}

interface SchedulePreview {
    mode: string;
    timezone: string;
    sessions: PlannedSession[];
    summary: {
        sessions_count: number;
        total_deliveries: number;
        unique_targets: number;
        first_at_wib: string | null;
        last_at_wib: string | null;
        delay_min_sec: number;
        delay_max_sec: number;
    };
    warnings: string[];
    skipped_opted_out_count: number;
    skipped_invalid_count: number;
}

interface Props {
    accounts: AccountOption[];
    contactGroups: ContactGroupRow[];
    contacts: ContactOption[];
    jobs: JobRow[];
    stagedSource?: StagedSourceProp | null;
    initialTab?: 'create' | 'groups' | 'jobs';
    initialGroupId?: number | null;
}

const GROUP_COLORS: Record<string, { badge: string; dot: string }> = {
    indigo: { badge: 'bg-indigo-50 text-indigo-700 border-indigo-200', dot: 'bg-indigo-600' },
    emerald: { badge: 'bg-emerald-50 text-emerald-700 border-emerald-200', dot: 'bg-emerald-600' },
    amber: { badge: 'bg-amber-50 text-amber-800 border-amber-200', dot: 'bg-amber-500' },
    rose: { badge: 'bg-rose-50 text-rose-700 border-rose-200', dot: 'bg-rose-500' },
    sky: { badge: 'bg-sky-50 text-sky-700 border-sky-200', dot: 'bg-sky-500' },
};

const JOB_STATUS_BADGE: Record<string, { label: string; cls: string }> = {
    active: { label: 'Aktif', cls: 'bg-emerald-100 text-emerald-800' },
    paused: { label: 'Dijeda', cls: 'bg-amber-100 text-amber-800' },
    completed: { label: 'Selesai', cls: 'bg-slate-200 text-slate-700' },
    cancelled: { label: 'Dibatalkan', cls: 'bg-rose-100 text-rose-800' },
};

function readCsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

function nowWibPlusMinutes(minutesOffset: number): string {
    const target = new Date(Date.now() + minutesOffset * 60_000);
    const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Jakarta',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(target);
    const get = (t: string) => parts.find((p) => p.type === t)?.value ?? '00';
    return `${get('year')}-${get('month')}-${get('day')}T${get('hour')}:${get('minute')}`;
}

export default function ContactForwardsIndex({
    accounts,
    contactGroups,
    contacts,
    jobs,
    stagedSource = null,
    initialTab = 'create',
    initialGroupId = null,
}: Props) {
    const { errors: pageErrors } = usePage<SharedProps>().props;
    const firstReady = accounts.find((a) => a.can_send) ?? accounts[0];
    const initialAccountId = stagedSource?.whatsapp_account_id ?? firstReady?.id ?? 0;

    const [activeTab, setActiveTab] = useState<'create' | 'groups' | 'jobs'>(initialTab);
    const [accountId, setAccountId] = useState<number>(initialAccountId);

    // Source message state
    const [activeStagedSource, setActiveStagedSource] = useState<StagedSourceProp | null>(stagedSource);
    const [showSourcePicker, setShowSourcePicker] = useState(!stagedSource);
    const [sourcePickerTab, setSourcePickerTab] = useState<'inbox' | 'waha_chat'>('inbox');
    const [sourceType, setSourceType] = useState<'promo_studio' | 'inbox' | 'waha_chat'>(
        stagedSource ? 'promo_studio' : 'inbox',
    );
    const [sourceChatId, setSourceChatId] = useState(stagedSource?.source_chat_id ?? '');
    const [sourceProviderMessageId, setSourceProviderMessageId] = useState(
        stagedSource?.source_provider_message_id ?? '',
    );
    const [sourcePreview, setSourcePreview] = useState(stagedSource?.source_preview ?? '');
    const [sourceHasMedia, setSourceHasMedia] = useState(stagedSource?.source_has_media ?? false);
    const [sourceSenderLabel, setSourceSenderLabel] = useState(stagedSource?.source_sender_label ?? '');
    const [inboxSearch, setInboxSearch] = useState('');
    const [wahaChats, setWahaChats] = useState<SourceChatOption[]>([]);
    const [selectedWahaChatId, setSelectedWahaChatId] = useState('');
    const [sourceMessages, setSourceMessages] = useState<SourceMessageOption[]>([]);
    const [loadingSources, setLoadingSources] = useState(false);
    const [sourceError, setSourceError] = useState<string | null>(null);

    // Target Contact Groups & Contacts selection
    const [filterGroupId, setFilterGroupId] = useState<number | 'all'>(initialGroupId ?? 'all');
    const [contactSearch, setContactSearch] = useState('');
    const [selectedGroupIds, setSelectedGroupIds] = useState<number[]>(initialGroupId ? [initialGroupId] : []);
    const [selectedContactIds, setSelectedContactIds] = useState<number[]>(() => {
        if (initialGroupId) {
            const grp = contactGroups.find((g) => g.id === initialGroupId);
            if (grp) {
                return contacts
                    .filter((c) => grp.contact_ids.includes(c.id) && c.consent_status !== 'opted_out' && c.has_valid_chat)
                    .map((c) => c.id);
            }
        }
        return [];
    });

    // Random Schedule Config
    const [jobName, setJobName] = useState(stagedSource?.name ?? '');
    const [scheduleMode, setScheduleMode] = useState<'single_random' | 'multi_session_random'>('single_random');
    const [startAtWib, setStartAtWib] = useState(() => nowWibPlusMinutes(2));
    const [delayMinSec, setDelayMinSec] = useState(30);
    const [delayMaxSec, setDelayMaxSec] = useState(100);
    const [shuffle, setShuffle] = useState(true);
    const [batchRestEnabled, setBatchRestEnabled] = useState(false);
    const [batchRestEvery, setBatchRestEvery] = useState(15);
    const [sessionCount, setSessionCount] = useState(3);
    const [sessionGapMinH, setSessionGapMinH] = useState(2);
    const [sessionGapMaxH, setSessionGapMaxH] = useState(4);
    const [maxPerSession, setMaxPerSession] = useState<string>('');

    // Preview & Submit state
    const [previewLoading, setPreviewLoading] = useState(false);
    const [previewError, setPreviewError] = useState<string | null>(null);
    const [preview, setPreview] = useState<SchedulePreview | null>(null);
    const [submittingJob, setSubmittingJob] = useState(false);

    // Contact Group Modal state (Create / Edit / Sync Members)
    const [groupModalOpen, setGroupModalOpen] = useState(false);
    const [editingGroup, setEditingGroup] = useState<ContactGroupRow | null>(null);
    const [gmName, setGmName] = useState('');
    const [gmDesc, setGmDesc] = useState('');
    const [gmColor, setGmColor] = useState('indigo');
    const [gmAccountId, setGmAccountId] = useState<number>(initialAccountId);
    const [gmMemberIds, setGmMemberIds] = useState<number[]>([]);
    const [gmSearch, setGmSearch] = useState('');
    const [gmBusy, setGmBusy] = useState(false);

    const accountContacts = useMemo(
        () => contacts.filter((c) => c.whatsapp_account_id === accountId),
        [contacts, accountId],
    );

    const accountGroups = useMemo(
        () => contactGroups.filter((g) => g.whatsapp_account_id === accountId),
        [contactGroups, accountId],
    );

    const visibleContacts = useMemo(() => {
        const needle = contactSearch.trim().toLowerCase();
        return accountContacts.filter((c) => {
            if (filterGroupId !== 'all' && !c.group_ids.includes(filterGroupId)) return false;
            if (needle) {
                const hay = `${c.display_name} ${c.phone_e164 ?? ''} ${c.external_chat_id ?? ''}`.toLowerCase();
                if (!hay.includes(needle)) return false;
            }
            return true;
        });
    }, [accountContacts, filterGroupId, contactSearch]);

    const optedOutCountInView = useMemo(
        () => visibleContacts.filter((c) => c.consent_status === 'opted_out').length,
        [visibleContacts],
    );

    const selectedAccount = useMemo(
        () => accounts.find((a) => a.id === accountId) ?? null,
        [accounts, accountId],
    );

    // Fetch source messages when picker is open
    const loadInboxMessages = async (searchText = inboxSearch) => {
        if (!accountId) return;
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
            });
            const json = await res.json().catch(() => null);
            if (!res.ok) {
                setSourceError(json?.message ?? 'Gagal memuat pesan Inbox.');
                return;
            }
            setSourceMessages(json?.messages ?? []);
        } catch {
            setSourceError('Gagal terhubung ke server.');
        } finally {
            setLoadingSources(false);
        }
    };

    const loadWahaChats = async () => {
        if (!accountId) return;
        setLoadingSources(true);
        setSourceError(null);
        try {
            const res = await fetch(`/group-forwards/source-chats?whatsapp_account_id=${accountId}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const json = await res.json().catch(() => null);
            if (!res.ok) {
                setWahaChats([]);
                setSourceError(json?.message ?? 'Gagal memuat daftar chat WAHA.');
                return;
            }
            setWahaChats(json?.chats ?? []);
        } catch {
            setSourceError('Gagal terhubung ke server.');
        } finally {
            setLoadingSources(false);
        }
    };

    const loadWahaChatMessages = async (chatId: string) => {
        setSelectedWahaChatId(chatId);
        if (!accountId || !chatId) {
            setSourceMessages([]);
            return;
        }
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
            });
            const json = await res.json().catch(() => null);
            if (!res.ok) {
                setSourceError(json?.message ?? 'Gagal memuat pesan dari WAHA.');
                return;
            }
            setSourceMessages(json?.messages ?? []);
        } catch {
            setSourceError('Gagal terhubung ke server.');
        } finally {
            setLoadingSources(false);
        }
    };

    useEffect(() => {
        if (!showSourcePicker || !accountId) return;
        if (sourcePickerTab === 'inbox') {
            loadInboxMessages('');
        } else {
            setSelectedWahaChatId('');
            setWahaChats([]);
            setSourceMessages([]);
            loadWahaChats();
        }
    }, [showSourcePicker, sourcePickerTab, accountId]);

    const handleAccountChange = (newId: number) => {
        setAccountId(newId);
        setFilterGroupId('all');
        setSelectedGroupIds([]);
        setSelectedContactIds([]);
        setPreview(null);
        setActiveStagedSource(null);
        setSourceProviderMessageId('');
        setSourceChatId('');
        setSourcePreview('');
        setShowSourcePicker(true);
    };

    const toggleContact = (id: number) => {
        setPreview(null);
        setSelectedContactIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));
    };

    const selectGroupMembers = (group: ContactGroupRow) => {
        setPreview(null);
        setFilterGroupId(group.id);
        const eligibleIds = accountContacts
            .filter((c) => group.contact_ids.includes(c.id) && c.consent_status !== 'opted_out' && c.has_valid_chat)
            .map((c) => c.id);
        setSelectedGroupIds((prev) => Array.from(new Set([...prev, group.id])));
        setSelectedContactIds((prev) => Array.from(new Set([...prev, ...eligibleIds])));
    };

    const selectAllVisible = (flag: boolean) => {
        setPreview(null);
        const visibleEligible = visibleContacts
            .filter((c) => c.consent_status !== 'opted_out' && c.has_valid_chat)
            .map((c) => c.id);
        if (flag) {
            setSelectedContactIds((prev) => Array.from(new Set([...prev, ...visibleEligible])));
        } else {
            const visibleSet = new Set(visibleEligible);
            setSelectedContactIds((prev) => prev.filter((id) => !visibleSet.has(id)));
            if (filterGroupId !== 'all') {
                setSelectedGroupIds((prev) => prev.filter((gid) => gid !== filterGroupId));
            } else {
                setSelectedGroupIds([]);
            }
        }
    };

    const handleGeneratePreview = async () => {
        if (previewLoading) return;
        setPreviewError(null);

        if (!accountId) {
            setPreviewError('Pilih nomor WhatsApp pengirim terlebih dahulu.');
            return;
        }
        if (selectedContactIds.length === 0) {
            setPreviewError('Centang minimal 1 kontak atau klik Grup Kontak pada Panel Kiri.');
            return;
        }

        setPreviewLoading(true);
        try {
            const payload = {
                whatsapp_account_id: accountId,
                contact_group_ids: selectedGroupIds,
                target_contact_ids: selectedContactIds,
                schedule_mode: scheduleMode,
                start_at_wib: startAtWib ? startAtWib.replace('T', ' ') : null,
                delay_min_sec: Math.max(5, Number(delayMinSec) || 30),
                delay_max_sec: Math.max(Number(delayMinSec) || 30, Number(delayMaxSec) || 100),
                shuffle,
                batch_rest_enabled: batchRestEnabled,
                batch_rest_every: batchRestEvery,
                session_count: scheduleMode === 'multi_session_random' ? sessionCount : 1,
                session_gap_min_hours: sessionGapMinH,
                session_gap_max_hours: Math.max(sessionGapMinH, sessionGapMaxH),
                max_per_session: maxPerSession.trim() ? Number(maxPerSession) : null,
            };

            const res = await fetch('/contact-forwards/preview-schedule', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': readCsrfToken(),
                },
                body: JSON.stringify(payload),
            });

            if (res.status === 401 || res.status === 419) {
                setPreviewError('Sesi login Anda habis. Muat ulang halaman lalu login kembali.');
                return;
            }
            const json = await res.json().catch(() => null);
            if (!res.ok) {
                const firstErr =
                    json?.errors && typeof json.errors === 'object' ? Object.values(json.errors).flat()[0] : null;
                setPreviewError(String(firstErr || json?.message || `Gagal membuat preview (HTTP ${res.status}).`));
                return;
            }
            setPreview(json.preview);
        } catch {
            setPreviewError('Tidak dapat terhubung ke server.');
        } finally {
            setPreviewLoading(false);
        }
    };

    const handleConfirmSchedule = () => {
        if (submittingJob) return;
        setPreviewError(null);
        if (!sourceProviderMessageId) {
            setPreviewError('Pilih pesan sumber terlebih dahulu (dari Promo Studio, Inbox, atau Chat WAHA).');
            setShowSourcePicker(true);
            return;
        }
        if (!jobName.trim()) {
            setPreviewError('Isi Nama Tugas Forward terlebih dahulu.');
            return;
        }

        const plannedPayload = preview
            ? preview.sessions.map((s) => ({
                  session_number: s.session_number,
                  items: s.items.map((i) => ({ id: i.id, scheduled_at_utc: i.scheduled_at_utc })),
              }))
            : null;

        router.post(
            '/contact-forwards',
            {
                whatsapp_account_id: accountId,
                name: jobName.trim(),
                source_type: sourceType,
                source_chat_id: sourceChatId,
                source_provider_message_id: sourceProviderMessageId,
                source_preview: sourcePreview,
                source_has_media: sourceHasMedia,
                source_sender_label: sourceSenderLabel,
                contact_group_ids: selectedGroupIds,
                target_contact_ids: selectedContactIds,
                schedule_mode: scheduleMode,
                start_at_wib: startAtWib ? startAtWib.replace('T', ' ') : null,
                delay_min_sec: Math.max(5, Number(delayMinSec) || 30),
                delay_max_sec: Math.max(Number(delayMinSec) || 30, Number(delayMaxSec) || 100),
                shuffle,
                batch_rest_enabled: batchRestEnabled,
                batch_rest_every: batchRestEvery,
                session_count: scheduleMode === 'multi_session_random' ? sessionCount : 1,
                session_gap_min_hours: sessionGapMinH,
                session_gap_max_hours: Math.max(sessionGapMinH, sessionGapMaxH),
                max_per_session: maxPerSession.trim() ? Number(maxPerSession) : null,
                planned_sessions: plannedPayload,
            } as never,
            {
                onStart: () => setSubmittingJob(true),
                onFinish: () => setSubmittingJob(false),
            },
        );
    };

    // Group Modal helpers
    const openCreateGroupModal = () => {
        setEditingGroup(null);
        setGmName('');
        setGmDesc('');
        setGmColor('indigo');
        setGmAccountId(accountId || firstReady?.id || 0);
        setGmMemberIds([]);
        setGmSearch('');
        setGroupModalOpen(true);
    };

    const openEditGroupModal = (g: ContactGroupRow) => {
        setEditingGroup(g);
        setGmName(g.name);
        setGmDesc(g.description ?? '');
        setGmColor(g.color || 'indigo');
        setGmAccountId(g.whatsapp_account_id);
        setGmMemberIds([...g.contact_ids]);
        setGmSearch('');
        setGroupModalOpen(true);
    };

    const gmFilteredContacts = useMemo(() => {
        const needle = gmSearch.trim().toLowerCase();
        return contacts.filter((c) => {
            if (c.whatsapp_account_id !== gmAccountId) return false;
            if (needle) {
                const hay = `${c.display_name} ${c.phone_e164 ?? ''}`.toLowerCase();
                if (!hay.includes(needle)) return false;
            }
            return true;
        });
    }, [contacts, gmAccountId, gmSearch]);

    const submitGroupModal = (e: FormEvent) => {
        e.preventDefault();
        if (gmBusy || !gmName.trim()) return;

        if (editingGroup) {
            router.patch(
                `/contact-groups/${editingGroup.id}`,
                {
                    name: gmName.trim(),
                    description: gmDesc.trim() || null,
                    color: gmColor,
                    contact_ids: gmMemberIds,
                },
                {
                    preserveScroll: true,
                    onStart: () => setGmBusy(true),
                    onSuccess: () => setGroupModalOpen(false),
                    onFinish: () => setGmBusy(false),
                },
            );
        } else {
            router.post(
                '/contact-groups',
                {
                    whatsapp_account_id: gmAccountId,
                    name: gmName.trim(),
                    description: gmDesc.trim() || null,
                    color: gmColor,
                    contact_ids: gmMemberIds,
                },
                {
                    preserveScroll: true,
                    onStart: () => setGmBusy(true),
                    onSuccess: () => setGroupModalOpen(false),
                    onFinish: () => setGmBusy(false),
                },
            );
        }
    };

    const handleDeleteGroup = (g: ContactGroupRow) => {
        if (!window.confirm(`Hapus Grup Kontak "${g.name}"? (Kontaknya sendiri tidak dihapus)`)) return;
        router.delete(`/contact-groups/${g.id}`, { preserveScroll: true });
    };

    const allPageErrors = Object.values(pageErrors).filter(Boolean);

    return (
        <AppLayout title="Forward Kontak & Grup Kontak (Distribusi Acak)">
            <Head title="Forward Kontak" />

            {/* Dual-Panel Commander Segmented Top Bar */}
            <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
                <div className="inline-flex rounded-2xl bg-white border border-[#E2E7F5] p-1 shadow-sm gap-1">
                    <button
                        type="button"
                        onClick={() => setActiveTab('create')}
                        className={`px-3.5 py-2 rounded-xl text-xs font-bold flex items-center gap-2 transition-all ${
                            activeTab === 'create'
                                ? 'bg-indigo-600 text-white shadow-sm'
                                : 'text-[#515678] hover:bg-[#F3F5FB]'
                        }`}
                    >
                        <i className="fa-solid fa-paper-plane" aria-hidden="true" />
                        <span>Buat &amp; Preview Forward</span>
                    </button>
                    <button
                        type="button"
                        onClick={() => setActiveTab('groups')}
                        className={`px-3.5 py-2 rounded-xl text-xs font-bold flex items-center gap-2 transition-all ${
                            activeTab === 'groups'
                                ? 'bg-indigo-600 text-white shadow-sm'
                                : 'text-[#515678] hover:bg-[#F3F5FB]'
                        }`}
                    >
                        <i className="fa-solid fa-address-book" aria-hidden="true" />
                        <span>Kelola Grup Kontak ({contactGroups.length})</span>
                    </button>
                    <button
                        type="button"
                        onClick={() => setActiveTab('jobs')}
                        className={`px-3.5 py-2 rounded-xl text-xs font-bold flex items-center gap-2 transition-all ${
                            activeTab === 'jobs'
                                ? 'bg-indigo-600 text-white shadow-sm'
                                : 'text-[#515678] hover:bg-[#F3F5FB]'
                        }`}
                    >
                        <i className="fa-solid fa-list-check" aria-hidden="true" />
                        <span>Daftar Tugas ({jobs.length})</span>
                    </button>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <Link href="/group-forwards/promo-studio" className="royale-btn-emerald text-xs py-2 px-3.5">
                        <i className="fa-solid fa-wand-magic-sparkles" aria-hidden="true" />
                        <span>Buka Promo Studio</span>
                    </Link>
                    <Link href="/contacts" className="royale-btn-soft text-xs py-2 px-3.5">
                        <i className="fa-solid fa-rotate text-indigo-600" aria-hidden="true" />
                        <span>Tarik Kontak WAHA</span>
                    </Link>
                </div>
            </div>

            {allPageErrors.length > 0 && (
                <div className="mb-4 rounded-2xl bg-rose-50 border border-rose-200 p-4 text-xs text-rose-700 space-y-1">
                    <div className="font-bold flex items-center gap-1.5">
                        <i className="fa-solid fa-circle-exclamation" aria-hidden="true" />
                        Validasi Gagal:
                    </div>
                    <ul className="list-disc list-inside">
                        {allPageErrors.map((err, i) => (
                            <li key={i}>{err}</li>
                        ))}
                    </ul>
                </div>
            )}

            {/* TAB 1: DUAL-PANEL COMMANDER (BUAT & PREVIEW FORWARD KONTAK) */}
            {activeTab === 'create' && (
                <div className="space-y-5">
                    {/* Locked Master Promo Strip OR Source Picker */}
                    <section className="royale-card-lg p-4">
                        {sourceProviderMessageId && !showSourcePicker ? (
                            <div className="rounded-2xl bg-gradient-to-r from-emerald-50 to-teal-50/60 border border-emerald-200 p-3.5 flex flex-wrap items-center justify-between gap-3">
                                <div className="flex items-center gap-3 min-w-0">
                                    {activeStagedSource?.banner_url ? (
                                        <img
                                            src={activeStagedSource.banner_url}
                                            alt="Banner Master"
                                            className="h-12 w-16 rounded-xl object-cover border border-emerald-200 shrink-0"
                                        />
                                    ) : (
                                        <span className="inline-flex h-11 w-11 items-center justify-center rounded-xl bg-emerald-600 text-white shrink-0">
                                            <i className="fa-solid fa-lock" aria-hidden="true" />
                                        </span>
                                    )}
                                    <div className="min-w-0">
                                        <div className="text-xs font-extrabold text-emerald-900 flex items-center gap-1.5 flex-wrap">
                                            <i className="fa-solid fa-circle-check text-emerald-600" aria-hidden="true" />
                                            <span>
                                                Pesan Sumber Terkunci ({sourceSenderLabel || sourceType}) ·{' '}
                                                {selectedAccount?.label ?? '-'}
                                            </span>
                                        </div>
                                        <div className="text-xs text-emerald-800 truncate max-w-2xl mt-0.5">
                                            {sourceHasMedia ? '[Media/Banner] ' : ''}
                                            {sourcePreview || '(Pesan media tanpa teks)'}
                                        </div>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setShowSourcePicker(true)}
                                    className="royale-btn-soft py-1.5 px-3 text-xs shrink-0"
                                >
                                    <i className="fa-solid fa-arrows-rotate text-indigo-600" aria-hidden="true" />
                                    <span>Ganti Sumber Pesan</span>
                                </button>
                            </div>
                        ) : (
                            <div className="space-y-3">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="text-xs font-bold text-[#14162E] flex items-center gap-2">
                                        <span className="inline-flex h-6 w-6 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600">
                                            <i className="fa-regular fa-message" aria-hidden="true" />
                                        </span>
                                        Pilih Pesan Sumber yang Akan Di-Forward
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <button
                                            type="button"
                                            onClick={() => setSourcePickerTab('inbox')}
                                            className={`px-3 py-1 rounded-lg border text-xs font-semibold ${
                                                sourcePickerTab === 'inbox'
                                                    ? 'border-indigo-600 bg-indigo-50 text-indigo-900'
                                                    : 'border-slate-300 text-slate-600'
                                            }`}
                                        >
                                            Dari Inbox
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setSourcePickerTab('waha_chat')}
                                            className={`px-3 py-1 rounded-lg border text-xs font-semibold ${
                                                sourcePickerTab === 'waha_chat'
                                                    ? 'border-indigo-600 bg-indigo-50 text-indigo-900'
                                                    : 'border-slate-300 text-slate-600'
                                            }`}
                                        >
                                            Dari Chat / Grup WAHA
                                        </button>
                                        <Link
                                            href="/group-forwards/promo-studio"
                                            className="royale-btn-emerald py-1 px-3 text-xs"
                                        >
                                            <i className="fa-solid fa-wand-magic-sparkles" aria-hidden="true" />
                                            <span>Buat di Promo Studio</span>
                                        </Link>
                                        {sourceProviderMessageId && (
                                            <button
                                                type="button"
                                                onClick={() => setShowSourcePicker(false)}
                                                className="text-xs text-slate-500 underline"
                                            >
                                                Tutup
                                            </button>
                                        )}
                                    </div>
                                </div>

                                {sourcePickerTab === 'inbox' ? (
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
                                            placeholder="Cari kata di pesan Inbox..."
                                            className="royale-input flex-1 text-xs"
                                        />
                                        <button
                                            type="button"
                                            onClick={() => loadInboxMessages(inboxSearch)}
                                            className="royale-btn-primary py-1.5 px-3.5 text-xs"
                                        >
                                            Cari
                                        </button>
                                    </div>
                                ) : (
                                    <div className="flex flex-wrap gap-2">
                                        <select
                                            value={selectedWahaChatId}
                                            onChange={(e) => loadWahaChatMessages(e.target.value)}
                                            className="royale-input flex-1 text-xs min-w-[220px]"
                                        >
                                            <option value="">-- Pilih Chat / Grup Sumber di WAHA --</option>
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
                                            className="royale-btn-soft py-1.5 px-3 text-xs"
                                        >
                                            Muat Ulang
                                        </button>
                                    </div>
                                )}

                                {sourceError && (
                                    <div className="rounded-xl bg-rose-50 border border-rose-200 px-3 py-2 text-xs text-rose-700">
                                        {sourceError}
                                    </div>
                                )}

                                <div className="max-h-48 overflow-y-auto border border-[#E2E7F5] rounded-xl divide-y divide-slate-100">
                                    {loadingSources ? (
                                        <p className="p-4 text-xs text-slate-400 text-center">Memuat pesan...</p>
                                    ) : sourceMessages.length === 0 ? (
                                        <p className="p-4 text-xs text-slate-400 text-center">
                                            {sourcePickerTab === 'waha_chat' && !selectedWahaChatId
                                                ? 'Pilih chat/grup WAHA di atas atau buat pesan baru lewat Promo Studio.'
                                                : 'Tidak ada pesan ditemukan.'}
                                        </p>
                                    ) : (
                                        sourceMessages.map((msg) => {
                                            const picked = sourceProviderMessageId === msg.provider_message_id;
                                            return (
                                                <button
                                                    key={msg.provider_message_id}
                                                    type="button"
                                                    onClick={() => {
                                                        setActiveStagedSource(null);
                                                        setSourceType(sourcePickerTab);
                                                        setSourceChatId(msg.chat_id);
                                                        setSourceProviderMessageId(msg.provider_message_id);
                                                        setSourcePreview(
                                                            (msg.body ?? (msg.has_media ? '[Media / Lampiran]' : '')).slice(0, 450),
                                                        );
                                                        setSourceHasMedia(msg.has_media);
                                                        setSourceSenderLabel(msg.sender_label);
                                                        setShowSourcePicker(false);
                                                    }}
                                                    className={`w-full text-left px-3.5 py-2 text-xs transition-colors ${
                                                        picked ? 'bg-emerald-50 border-l-4 border-emerald-600' : 'hover:bg-slate-50'
                                                    }`}
                                                >
                                                    <div className="flex justify-between gap-2">
                                                        <span className="font-bold text-slate-900">
                                                            {msg.sender_label}{' '}
                                                            {msg.has_media && (
                                                                <span className="ml-1 px-1.5 py-0.5 rounded bg-sky-100 text-sky-800 text-[10px]">
                                                                    Media
                                                                </span>
                                                            )}
                                                        </span>
                                                        <span className="text-[11px] text-slate-400">
                                                            {formatWibTime(msg.timestamp)}
                                                        </span>
                                                    </div>
                                                    <p className="text-slate-600 truncate mt-0.5">
                                                        {msg.body || '(Pesan media tanpa teks)'}
                                                    </p>
                                                </button>
                                            );
                                        })
                                    )}
                                </div>
                            </div>
                        )}
                    </section>

                    {/* DUAL-PANEL: LEFT TARGETS + RIGHT RANDOM SCHEDULER */}
                    <div className="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
                        {/* PANEL KIRI: GRUP KONTAK & CHECKLIST KONTAK */}
                        <section className="lg:col-span-7 royale-card-lg p-5 space-y-3.5">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h2 className="font-display text-sm font-bold text-[#14162E] flex items-center gap-2">
                                    <span className="inline-flex h-6 w-6 items-center justify-center rounded-full bg-indigo-600 text-white text-xs font-extrabold">
                                        1
                                    </span>
                                    Pilih Grup Kontak &amp; Daftar Pelanggan
                                </h2>
                                <span className="royale-badge bg-emerald-50 text-emerald-700">
                                    {selectedContactIds.length} kontak siap kirim
                                </span>
                            </div>

                            {/* Account Selector (1 Akun per Tugas) */}
                            <div className="flex flex-wrap items-center gap-2">
                                <label className="text-xs font-bold text-[#515678]">Akun WA Pengirim:</label>
                                <select
                                    value={accountId}
                                    onChange={(e) => handleAccountChange(Number(e.target.value))}
                                    className="royale-input py-1.5 px-3 text-xs w-auto min-w-[210px]"
                                >
                                    {accounts.map((a) => (
                                        <option key={a.id} value={a.id}>
                                            {a.label} ({a.can_send ? 'Working · Siap' : a.connection_status})
                                        </option>
                                    ))}
                                </select>
                                <button
                                    type="button"
                                    onClick={openCreateGroupModal}
                                    className="ml-auto royale-btn-soft py-1.5 px-3 text-xs border-indigo-200 text-indigo-800"
                                >
                                    <i className="fa-solid fa-folder-plus text-indigo-600" aria-hidden="true" />
                                    <span>Buat Grup Kontak</span>
                                </button>
                            </div>

                            {/* Filter Pills by Grup Kontak */}
                            <div className="flex flex-wrap gap-1.5">
                                <button
                                    type="button"
                                    onClick={() => setFilterGroupId('all')}
                                    className={`px-3 py-1 rounded-full text-xs font-bold border transition-all ${
                                        filterGroupId === 'all'
                                            ? 'bg-indigo-600 border-indigo-600 text-white'
                                            : 'bg-[#F8FAFE] border-[#DCE2F2] text-[#515678] hover:border-indigo-300'
                                    }`}
                                >
                                    Semua Kontak ({accountContacts.length})
                                </button>
                                {accountGroups.map((g) => (
                                    <button
                                        key={g.id}
                                        type="button"
                                        onClick={() => selectGroupMembers(g)}
                                        title="Klik untuk memfilter sekaligus mencentang seluruh anggota aktif Grup Kontak ini"
                                        className={`px-3 py-1 rounded-full text-xs font-bold border transition-all inline-flex items-center gap-1.5 ${
                                            filterGroupId === g.id
                                                ? 'bg-indigo-600 border-indigo-600 text-white'
                                                : 'bg-[#F8FAFE] border-[#DCE2F2] text-[#515678] hover:border-indigo-300'
                                        }`}
                                    >
                                        <span>{g.name}</span>
                                        <span className="opacity-80">({g.ready_contacts})</span>
                                    </button>
                                ))}
                            </div>

                            {/* Search + Select All / Clear */}
                            <div className="flex flex-wrap gap-2">
                                <input
                                    type="text"
                                    value={contactSearch}
                                    onChange={(e) => setContactSearch(e.target.value)}
                                    placeholder="Cari nama pelanggan atau nomor WA..."
                                    className="royale-input flex-1 text-xs min-w-[180px]"
                                />
                                <button
                                    type="button"
                                    onClick={() => selectAllVisible(true)}
                                    className="royale-btn-soft py-1.5 px-3 text-xs"
                                >
                                    Pilih Semua
                                </button>
                                <button
                                    type="button"
                                    onClick={() => selectAllVisible(false)}
                                    className="royale-btn-soft py-1.5 px-3 text-xs"
                                >
                                    Bersihkan
                                </button>
                            </div>

                            {/* Contact Checklist */}
                            <div className="max-h-72 overflow-y-auto border border-[#E2E7F5] rounded-2xl divide-y divide-slate-100">
                                {visibleContacts.length === 0 ? (
                                    <div className="p-6 text-center text-xs text-slate-400">
                                        Belum ada kontak untuk nomor ini. Silakan{' '}
                                        <Link href="/contacts" className="text-indigo-600 font-bold hover:underline">
                                            Tarik Kontak dari WAHA
                                        </Link>{' '}
                                        terlebih dahulu.
                                    </div>
                                ) : (
                                    visibleContacts.map((c) => {
                                        const isOptedOut = c.consent_status === 'opted_out';
                                        const disabled = isOptedOut || !c.has_valid_chat;
                                        const checked = selectedContactIds.includes(c.id);
                                        const memberGroups = accountGroups.filter((g) => c.group_ids.includes(g.id));
                                        return (
                                            <label
                                                key={c.id}
                                                className={`flex items-center justify-between gap-2 px-3.5 py-2.5 text-xs ${
                                                    disabled
                                                        ? 'bg-rose-50/40 opacity-60 cursor-not-allowed'
                                                        : 'hover:bg-slate-50 cursor-pointer'
                                                }`}
                                            >
                                                <div className="flex items-center gap-2.5 min-w-0">
                                                    <input
                                                        type="checkbox"
                                                        disabled={disabled}
                                                        checked={checked}
                                                        onChange={() => toggleContact(c.id)}
                                                        className="rounded border-slate-300 text-indigo-600"
                                                    />
                                                    <div className="min-w-0">
                                                        <div className="font-bold text-[#14162E] truncate">
                                                            {c.display_name}
                                                        </div>
                                                        <div className="font-mono text-[11px] text-[#7C82A1] truncate">
                                                            {c.phone_e164 || c.external_chat_id || '-'}
                                                        </div>
                                                    </div>
                                                </div>
                                                <div className="flex flex-wrap gap-1 justify-end shrink-0">
                                                    {isOptedOut ? (
                                                        <span className="px-2 py-0.5 rounded-full bg-rose-100 text-rose-700 text-[10px] font-bold">
                                                            Opted-Out · Skip
                                                        </span>
                                                    ) : !c.has_valid_chat ? (
                                                        <span className="px-2 py-0.5 rounded-full bg-slate-100 text-slate-500 text-[10px] font-bold">
                                                            Chat ID Kosong
                                                        </span>
                                                    ) : (
                                                        memberGroups.map((g) => (
                                                            <span
                                                                key={g.id}
                                                                className={`px-2 py-0.5 rounded-full border text-[10px] font-bold ${
                                                                    (GROUP_COLORS[g.color] ?? GROUP_COLORS.indigo).badge
                                                                }`}
                                                            >
                                                                {g.name}
                                                            </span>
                                                        ))
                                                    )}
                                                </div>
                                            </label>
                                        );
                                    })
                                )}
                            </div>

                            <div className="flex flex-wrap items-center justify-between gap-2 text-[11px] text-[#515678]">
                                <span>
                                    <i className="fa-solid fa-shield-halved text-emerald-600 mr-1" aria-hidden="true" />
                                    Kontak yang dipilih / berada di Grup Kontak langsung boleh dikirim tanpa wajib Opt-In manual.
                                </span>
                                {optedOutCountInView > 0 && (
                                    <span className="px-2 py-0.5 rounded-full bg-rose-50 text-rose-700 font-bold">
                                        {optedOutCountInView} Opted-Out otomatis dilewati
                                    </span>
                                )}
                            </div>
                        </section>

                        {/* PANEL KANAN: PENGATURAN DISTRIBUSI ACAK RINGKAS */}
                        <section className="lg:col-span-5 royale-card-lg p-5 space-y-3.5">
                            <div className="flex items-center justify-between gap-2">
                                <h2 className="font-display text-sm font-bold text-[#14162E] flex items-center gap-2">
                                    <span className="inline-flex h-6 w-6 items-center justify-center rounded-full bg-indigo-600 text-white text-xs font-extrabold">
                                        2
                                    </span>
                                    Pengaturan Sebar Acak (Ringkas)
                                </h2>
                                <span className="royale-badge bg-indigo-50 text-indigo-700 text-[10px]">
                                    1 Akun · {selectedAccount?.label ?? '-'}
                                </span>
                            </div>

                            {/* Mode Switch */}
                            <div className="grid grid-cols-2 gap-2">
                                <button
                                    type="button"
                                    onClick={() => {
                                        setScheduleMode('single_random');
                                        setPreview(null);
                                    }}
                                    className={`rounded-2xl border p-3 text-left transition-all ${
                                        scheduleMode === 'single_random'
                                            ? 'border-indigo-600 bg-indigo-50/80'
                                            : 'border-[#E2E7F5] bg-[#F8FAFE] hover:border-indigo-200'
                                    }`}
                                >
                                    <div className="text-xs font-extrabold text-[#14162E]">
                                        <i className="fa-solid fa-bolt text-amber-500 mr-1" aria-hidden="true" />
                                        1x Kirim
                                    </div>
                                    <div className="text-[11px] text-[#515678] mt-0.5">
                                        Tiap kontak terima 1x, jeda acak
                                    </div>
                                </button>
                                <button
                                    type="button"
                                    onClick={() => {
                                        setScheduleMode('multi_session_random');
                                        setPreview(null);
                                    }}
                                    className={`rounded-2xl border p-3 text-left transition-all ${
                                        scheduleMode === 'multi_session_random'
                                            ? 'border-indigo-600 bg-indigo-50/80'
                                            : 'border-[#E2E7F5] bg-[#F8FAFE] hover:border-indigo-200'
                                    }`}
                                >
                                    <div className="text-xs font-extrabold text-[#14162E]">
                                        <i className="fa-solid fa-repeat text-indigo-600 mr-1" aria-hidden="true" />
                                        Multi-Sesi
                                    </div>
                                    <div className="text-[11px] text-[#515678] mt-0.5">
                                        Ulangi beberapa sesi jarak acak
                                    </div>
                                </button>
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-xs font-bold text-[#515678] mb-1">
                                        Nama Tugas Forward
                                    </label>
                                    <input
                                        type="text"
                                        value={jobName}
                                        onChange={(e) => setJobName(e.target.value)}
                                        placeholder="Contoh: Promo ChatGPT — Buyer"
                                        className="royale-input w-full text-xs"
                                    />
                                </div>
                                <div>
                                    <label className="block text-xs font-bold text-[#515678] mb-1">
                                        Mulai Kirim (WIB)
                                    </label>
                                    <input
                                        type="datetime-local"
                                        value={startAtWib}
                                        onChange={(e) => {
                                            setStartAtWib(e.target.value);
                                            setPreview(null);
                                        }}
                                        className="royale-input w-full text-xs"
                                    />
                                </div>
                            </div>

                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-xs font-bold text-[#515678] mb-1">
                                        Sebar Min (Detik)
                                    </label>
                                    <input
                                        type="number"
                                        min={5}
                                        max={600}
                                        value={delayMinSec}
                                        onChange={(e) => {
                                            setDelayMinSec(Number(e.target.value));
                                            setPreview(null);
                                        }}
                                        className="royale-input w-full text-xs font-mono"
                                    />
                                </div>
                                <div>
                                    <label className="block text-xs font-bold text-[#515678] mb-1">
                                        Sebar Maks (Detik)
                                    </label>
                                    <input
                                        type="number"
                                        min={5}
                                        max={900}
                                        value={delayMaxSec}
                                        onChange={(e) => {
                                            setDelayMaxSec(Number(e.target.value));
                                            setPreview(null);
                                        }}
                                        className="royale-input w-full text-xs font-mono"
                                    />
                                </div>
                            </div>

                            {scheduleMode === 'multi_session_random' && (
                                <div className="space-y-3 rounded-2xl bg-[#F8FAFE] border border-[#E2E7F5] p-3">
                                    <div className="grid grid-cols-2 gap-3">
                                        <div>
                                            <label className="block text-[11px] font-bold text-[#515678] mb-1">
                                                Jumlah Sesi (2–30)
                                            </label>
                                            <input
                                                type="number"
                                                min={2}
                                                max={30}
                                                value={sessionCount}
                                                onChange={(e) => {
                                                    setSessionCount(Number(e.target.value));
                                                    setPreview(null);
                                                }}
                                                className="royale-input w-full bg-white text-xs font-mono"
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-[11px] font-bold text-[#515678] mb-1">
                                                Maks. Kontak / Sesi (Opsional)
                                            </label>
                                            <input
                                                type="number"
                                                min={1}
                                                value={maxPerSession}
                                                onChange={(e) => {
                                                    setMaxPerSession(e.target.value);
                                                    setPreview(null);
                                                }}
                                                placeholder="Kosong = semua"
                                                className="royale-input w-full bg-white text-xs font-mono"
                                            />
                                        </div>
                                    </div>
                                    <div className="grid grid-cols-2 gap-3">
                                        <div>
                                            <label className="block text-[11px] font-bold text-[#515678] mb-1">
                                                Jarak Sesi Min (Jam)
                                            </label>
                                            <input
                                                type="number"
                                                min={1}
                                                max={48}
                                                value={sessionGapMinH}
                                                onChange={(e) => {
                                                    setSessionGapMinH(Number(e.target.value));
                                                    setPreview(null);
                                                }}
                                                className="royale-input w-full bg-white text-xs font-mono"
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-[11px] font-bold text-[#515678] mb-1">
                                                Jarak Sesi Maks (Jam)
                                            </label>
                                            <input
                                                type="number"
                                                min={1}
                                                max={72}
                                                value={sessionGapMaxH}
                                                onChange={(e) => {
                                                    setSessionGapMaxH(Number(e.target.value));
                                                    setPreview(null);
                                                }}
                                                className="royale-input w-full bg-white text-xs font-mono"
                                            />
                                        </div>
                                    </div>
                                </div>
                            )}

                            <div className="rounded-xl bg-[#F8FAFE] border border-[#E2E7F5] p-3 space-y-2 text-xs text-[#515678]">
                                <label className="flex items-center gap-2 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={shuffle}
                                        onChange={(e) => {
                                            setShuffle(e.target.checked);
                                            setPreview(null);
                                        }}
                                        className="rounded border-slate-300 text-indigo-600"
                                    />
                                    <span>Acak urutan penerima (shuffle) agar pola selalu natural</span>
                                </label>
                                <label className="flex items-center gap-2 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={batchRestEnabled}
                                        onChange={(e) => {
                                            setBatchRestEnabled(e.target.checked);
                                            setPreview(null);
                                        }}
                                        className="rounded border-slate-300 text-indigo-600"
                                    />
                                    <span>Istirahat ekstra 3–5 menit tiap</span>
                                    <input
                                        type="number"
                                        min={5}
                                        max={100}
                                        value={batchRestEvery}
                                        onChange={(e) => setBatchRestEvery(Number(e.target.value))}
                                        className="w-14 rounded-lg border border-slate-300 bg-white px-1.5 py-0.5 text-center font-mono text-xs"
                                    />
                                    <span>kontak</span>
                                </label>
                            </div>

                            {previewError && (
                                <div className="rounded-xl bg-rose-50 border border-rose-200 px-3 py-2 text-xs text-rose-700">
                                    {previewError}
                                </div>
                            )}

                            <button
                                type="button"
                                disabled={previewLoading || selectedContactIds.length === 0}
                                onClick={handleGeneratePreview}
                                className="royale-btn-primary w-full text-xs disabled:opacity-50"
                            >
                                <i
                                    className={`fa-solid ${previewLoading ? 'fa-spinner fa-spin' : 'fa-wand-magic-sparkles'}`}
                                    aria-hidden="true"
                                />
                                <span>{previewLoading ? 'Menyusun Jadwal Acak...' : 'Buat Preview Jadwal Acak'}</span>
                            </button>
                        </section>
                    </div>

                    {/* BOTTOM FULL-WIDTH: PREVIEW JADWAL EKSAK + SOFT WARNING + KONFIRMASI */}
                    {preview && (
                        <section className="royale-card-lg p-5 space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h2 className="font-display text-sm font-bold text-[#14162E] flex items-center gap-2">
                                    <span className="inline-flex h-6 w-6 items-center justify-center rounded-full bg-emerald-600 text-white text-[11px]">
                                        <i className="fa-solid fa-check" aria-hidden="true" />
                                    </span>
                                    Preview Jadwal Acak Eksak (Siap Konfirmasi)
                                </h2>
                                <button
                                    type="button"
                                    disabled={previewLoading}
                                    onClick={handleGeneratePreview}
                                    className="royale-btn-soft py-1.5 px-3 text-xs"
                                >
                                    <i className="fa-solid fa-shuffle text-indigo-600" aria-hidden="true" />
                                    <span>Acak Ulang Preview</span>
                                </button>
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                <div className="rounded-2xl bg-[#F8FAFE] border border-[#E2E7F5] p-3.5">
                                    <div className="text-[11px] text-[#7C82A1]">Total Sesi &amp; Pengiriman</div>
                                    <div className="font-display font-extrabold text-base text-[#14162E]">
                                        {preview.summary.sessions_count} sesi · {preview.summary.total_deliveries}{' '}
                                        pengiriman
                                    </div>
                                </div>
                                <div className="rounded-2xl bg-[#F8FAFE] border border-[#E2E7F5] p-3.5">
                                    <div className="text-[11px] text-[#7C82A1]">Beban Akun Pengirim</div>
                                    <div className="font-display font-extrabold text-base text-[#14162E]">
                                        {selectedAccount?.label ?? '-'} ({preview.summary.unique_targets} kontak unik)
                                    </div>
                                </div>
                                <div className="rounded-2xl bg-[#F8FAFE] border border-[#E2E7F5] p-3.5">
                                    <div className="text-[11px] text-[#7C82A1]">Estimasi Selesai</div>
                                    <div className="font-display font-extrabold text-base text-[#14162E]">
                                        {preview.summary.last_at_wib || '-'}
                                    </div>
                                </div>
                            </div>

                            {preview.warnings.length > 0 && (
                                <div className="rounded-2xl bg-amber-50 border border-amber-200 p-3.5 text-xs text-amber-900">
                                    <div className="font-bold flex items-center gap-1.5 mb-1">
                                        <i className="fa-solid fa-shield-halved text-amber-600" aria-hidden="true" />
                                        Pengingat Batas Aman Anti-Spam (Informatif · Tidak Memblokir):
                                    </div>
                                    <ul className="list-disc list-inside space-y-0.5">
                                        {preview.warnings.map((w, i) => (
                                            <li key={i}>{w}</li>
                                        ))}
                                    </ul>
                                </div>
                            )}

                            <div className="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                                {preview.sessions.map((sess) => (
                                    <div
                                        key={sess.session_number}
                                        className="rounded-2xl bg-[#F8FAFE] border border-[#E2E7F5] p-3.5 space-y-2.5"
                                    >
                                        <div className="flex items-center justify-between text-xs font-extrabold text-indigo-700">
                                            <span>
                                                Sesi #{sess.session_number} · Mulai {sess.start_wib_label}
                                            </span>
                                            <span>{sess.items.length} kontak</span>
                                        </div>
                                        <div className="flex flex-wrap gap-1.5 max-h-56 overflow-y-auto">
                                            {sess.items.map((item, idx) => (
                                                <span
                                                    key={`${sess.session_number}-${item.id}-${idx}`}
                                                    className="inline-flex items-center gap-1.5 rounded-full bg-white border border-[#DCE2F2] px-2.5 py-1 text-[11px]"
                                                >
                                                    <span className="font-mono font-bold text-indigo-700">
                                                        {item.time_wib_hms}
                                                    </span>
                                                    <span className="text-[#14162E]">{item.name}</span>
                                                </span>
                                            ))}
                                        </div>
                                    </div>
                                ))}
                            </div>

                            <div className="flex flex-wrap items-center justify-between gap-3 pt-2 border-t border-[#E2E7F5]">
                                <div className="text-xs text-[#515678]">
                                    <i className="fa-solid fa-circle-info text-indigo-600 mr-1" aria-hidden="true" />
                                    Jam eksak di atas akan disimpan per kontak dan dijalankan via{' '}
                                    <code className="font-mono">POST /api/forwardMessage</code>.
                                </div>
                                <button
                                    type="button"
                                    disabled={submittingJob || !selectedAccount?.can_send}
                                    onClick={handleConfirmSchedule}
                                    className="royale-btn-emerald text-xs disabled:opacity-50"
                                >
                                    <i
                                        className={`fa-solid ${submittingJob ? 'fa-spinner fa-spin' : 'fa-rocket'}`}
                                        aria-hidden="true"
                                    />
                                    <span>
                                        {submittingJob
                                            ? 'Menjadwalkan...'
                                            : `Konfirmasi & Jadwalkan (${preview.summary.total_deliveries} Pengiriman)`}
                                    </span>
                                </button>
                            </div>
                        </section>
                    )}
                </div>
            )}

            {/* TAB 2: KELOLA GRUP KONTAK */}
            {activeTab === 'groups' && (
                <section className="space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <p className="text-xs sm:text-sm text-[#515678]">
                            Kelompokkan kontak hasil tarikan WAHA ke dalam segmen pelanggan agar tinggal 1 klik saat
                            menjadwalkan Forward Kontak.
                        </p>
                        <button type="button" onClick={openCreateGroupModal} className="royale-btn-primary text-xs">
                            <i className="fa-solid fa-plus" aria-hidden="true" />
                            <span>Buat Grup Kontak</span>
                        </button>
                    </div>

                    {contactGroups.length === 0 ? (
                        <div className="royale-card-lg p-10 text-center space-y-3">
                            <div className="inline-flex h-12 w-12 items-center justify-center rounded-2xl bg-indigo-50 text-indigo-600 text-lg">
                                <i className="fa-solid fa-address-book" aria-hidden="true" />
                            </div>
                            <div className="font-display font-bold text-sm text-[#14162E]">
                                Belum Ada Grup Kontak
                            </div>
                            <p className="text-xs text-[#515678] max-w-md mx-auto">
                                Buat Grup Kontak pertama Anda (mis. <strong>Buyer ChatGPT</strong> atau{' '}
                                <strong>Reseller Aktif</strong>) lalu centang kontak hasil tarikan WAHA.
                            </p>
                            <button type="button" onClick={openCreateGroupModal} className="royale-btn-primary text-xs">
                                <i className="fa-solid fa-plus" aria-hidden="true" />
                                <span>Buat Grup Kontak Pertama</span>
                            </button>
                        </div>
                    ) : (
                        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                            {contactGroups.map((g) => {
                                const colorMeta = GROUP_COLORS[g.color] ?? GROUP_COLORS.indigo;
                                return (
                                    <article
                                        key={g.id}
                                        className="royale-card-lg p-5 flex flex-col justify-between gap-4"
                                    >
                                        <div>
                                            <div className="flex items-center justify-between gap-2 mb-2">
                                                <span
                                                    className={`px-2.5 py-0.5 rounded-full border text-[11px] font-bold ${colorMeta.badge}`}
                                                >
                                                    {g.name}
                                                </span>
                                                <span className="text-[11px] text-[#7C82A1] font-semibold">
                                                    {g.account_label}
                                                </span>
                                            </div>
                                            <div className="font-display text-2xl font-extrabold text-[#14162E]">
                                                {g.total_contacts} Kontak
                                            </div>
                                            <div className="text-xs text-[#515678] mt-1">
                                                <strong className="text-emerald-700">{g.ready_contacts}</strong> siap
                                                kirim
                                                {g.opted_out_contacts > 0 && (
                                                    <>
                                                        {' '}
                                                        ·{' '}
                                                        <span className="text-rose-600 font-semibold">
                                                            {g.opted_out_contacts} Opted-Out (skip)
                                                        </span>
                                                    </>
                                                )}
                                            </div>
                                            {g.description && (
                                                <p className="text-[11px] text-[#7C82A1] mt-1.5">{g.description}</p>
                                            )}
                                        </div>

                                        <div className="flex flex-wrap items-center gap-2 pt-3 border-t border-[#EEF2F9]">
                                            <button
                                                type="button"
                                                onClick={() => openEditGroupModal(g)}
                                                className="royale-btn-soft flex-1 py-1.5 px-2.5 text-xs"
                                            >
                                                <i className="fa-solid fa-users-gear text-indigo-600" aria-hidden="true" />
                                                <span>Kelola Anggota</span>
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setAccountId(g.whatsapp_account_id);
                                                    setFilterGroupId(g.id);
                                                    setSelectedGroupIds([g.id]);
                                                    const readyIds = contacts
                                                        .filter(
                                                            (c) =>
                                                                c.whatsapp_account_id === g.whatsapp_account_id &&
                                                                g.contact_ids.includes(c.id) &&
                                                                c.consent_status !== 'opted_out' &&
                                                                c.has_valid_chat,
                                                        )
                                                        .map((c) => c.id);
                                                    setSelectedContactIds(readyIds);
                                                    setPreview(null);
                                                    setActiveTab('create');
                                                }}
                                                className="royale-btn-emerald flex-1 py-1.5 px-2.5 text-xs"
                                            >
                                                <i className="fa-solid fa-paper-plane" aria-hidden="true" />
                                                <span>Forward</span>
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => handleDeleteGroup(g)}
                                                className="rounded-xl border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-xs text-rose-600 hover:bg-rose-100"
                                                title="Hapus Grup Kontak"
                                            >
                                                <i className="fa-solid fa-trash" aria-hidden="true" />
                                            </button>
                                        </div>
                                    </article>
                                );
                            })}
                        </div>
                    )}
                </section>
            )}

            {/* TAB 3: DAFTAR TUGAS FORWARD KONTAK */}
            {activeTab === 'jobs' && (
                <section className="royale-card-lg overflow-x-auto">
                    <div className="px-5 py-3.5 border-b border-[#E2E7F5] flex items-center justify-between">
                        <h2 className="font-display text-sm font-bold text-[#14162E] flex items-center gap-2">
                            <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 text-xs">
                                <i className="fa-solid fa-paper-plane" aria-hidden="true" />
                            </span>
                            Daftar Tugas Forward Kontak
                        </h2>
                        <span className="royale-badge bg-indigo-50 text-indigo-700">{jobs.length} tugas</span>
                    </div>
                    <table className="w-full text-left text-xs">
                        <thead className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase">
                            <tr>
                                <th className="px-4 py-3">Tugas &amp; Cuplikan Pesan</th>
                                <th className="px-4 py-3">Nomor WA</th>
                                <th className="px-4 py-3">Mode &amp; Target</th>
                                <th className="px-4 py-3">Progres</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {jobs.length === 0 ? (
                                <tr>
                                    <td colSpan={6} className="px-4 py-8 text-center text-slate-400">
                                        Belum ada tugas forward kontak. Buat di tab &ldquo;Buat &amp; Preview Forward&rdquo;.
                                    </td>
                                </tr>
                            ) : (
                                jobs.map((job) => {
                                    const badge = JOB_STATUS_BADGE[job.status] ?? JOB_STATUS_BADGE.active;
                                    return (
                                        <tr key={job.id} className="hover:bg-slate-50/70">
                                            <td className="px-4 py-3 max-w-xs">
                                                <div className="font-semibold text-slate-900 flex items-center gap-1.5 flex-wrap">
                                                    <span>{job.name}</span>
                                                    {job.source_type === 'promo_studio' && (
                                                        <span className="px-1.5 py-0.5 rounded bg-indigo-50 text-indigo-700 text-[10px] font-bold">
                                                            Promo Studio
                                                        </span>
                                                    )}
                                                </div>
                                                <div className="text-[11px] text-slate-500 truncate">
                                                    {job.source_has_media ? '[Media] ' : ''}
                                                    {job.source_preview || '(Pesan media)'}
                                                </div>
                                                {job.pacing_status_note && (
                                                    <div className="text-[11px] text-sky-700 mt-0.5">
                                                        {job.pacing_status_note}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-slate-700">{job.account_label}</td>
                                            <td className="px-4 py-3">
                                                <div className="font-medium text-slate-800">
                                                    {job.schedule_mode === 'multi_session_random'
                                                        ? 'Multi-Sesi Acak'
                                                        : '1x Kirim Acak'}
                                                </div>
                                                <div className="text-[11px] text-slate-500">
                                                    {job.target_contacts_count} kontak · {job.total_deliveries}{' '}
                                                    pengiriman · {formatWibTime(job.next_run_at)}
                                                </div>
                                            </td>
                                            <td className="px-4 py-3 text-slate-700">
                                                <strong>{job.completed_runs}</strong> / {job.total_runs} sesi
                                            </td>
                                            <td className="px-4 py-3">
                                                <span
                                                    className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${badge.cls}`}
                                                >
                                                    {badge.label}
                                                </span>
                                            </td>
                                            <td className="px-4 py-3 text-right">
                                                <Link
                                                    href={`/contact-forwards/${job.id}`}
                                                    className="text-emerald-700 font-semibold hover:underline"
                                                >
                                                    Detail &amp; Monitor &rarr;
                                                </Link>
                                            </td>
                                        </tr>
                                    );
                                })
                            )}
                        </tbody>
                    </table>
                </section>
            )}

            {/* MODAL BUAT / EDIT GRUP KONTAK & ANGGOTA MASSAL */}
            {groupModalOpen && (
                <div className="fixed inset-0 z-50 bg-black/45 flex items-center justify-center p-4">
                    <form
                        onSubmit={submitGroupModal}
                        className="bg-white rounded-2xl max-w-2xl w-full p-5 space-y-4 shadow-2xl max-h-[90vh] flex flex-col"
                    >
                        <div className="flex items-center justify-between">
                            <h3 className="font-display font-bold text-base text-[#14162E]">
                                {editingGroup ? `Kelola Grup Kontak — ${editingGroup.name}` : 'Buat Grup Kontak Baru'}
                            </h3>
                            <button
                                type="button"
                                onClick={() => setGroupModalOpen(false)}
                                className="text-slate-400 hover:text-slate-700"
                            >
                                <i className="fa-solid fa-xmark" aria-hidden="true" />
                            </button>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                            <div>
                                <label className="block font-bold text-[#515678] mb-1">Nama Grup Kontak</label>
                                <input
                                    type="text"
                                    required
                                    value={gmName}
                                    onChange={(e) => setGmName(e.target.value)}
                                    placeholder="Contoh: Buyer ChatGPT"
                                    className="royale-input w-full text-xs"
                                />
                            </div>
                            {!editingGroup ? (
                                <div>
                                    <label className="block font-bold text-[#515678] mb-1">Akun WhatsApp</label>
                                    <select
                                        value={gmAccountId}
                                        onChange={(e) => {
                                            setGmAccountId(Number(e.target.value));
                                            setGmMemberIds([]);
                                        }}
                                        className="royale-input w-full text-xs"
                                    >
                                        {accounts.map((a) => (
                                            <option key={a.id} value={a.id}>
                                                {a.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            ) : (
                                <div>
                                    <label className="block font-bold text-[#515678] mb-1">Deskripsi (Opsional)</label>
                                    <input
                                        type="text"
                                        value={gmDesc}
                                        onChange={(e) => setGmDesc(e.target.value)}
                                        placeholder="Catatan segmen..."
                                        className="royale-input w-full text-xs"
                                    />
                                </div>
                            )}
                        </div>

                        <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                            <div className="flex items-center gap-1.5">
                                <span className="font-bold text-[#515678]">Warna Badge:</span>
                                {Object.keys(GROUP_COLORS).map((c) => (
                                    <button
                                        key={c}
                                        type="button"
                                        onClick={() => setGmColor(c)}
                                        className={`h-6 w-6 rounded-full ${GROUP_COLORS[c].dot} transition-transform ${
                                            gmColor === c ? 'ring-2 ring-offset-2 ring-indigo-600 scale-110' : 'opacity-60'
                                        }`}
                                        aria-label={`Warna ${c}`}
                                    />
                                ))}
                            </div>
                            <span className="font-bold text-indigo-700">
                                {gmMemberIds.length} kontak dipilih
                            </span>
                        </div>

                        <div className="flex gap-2">
                            <input
                                type="text"
                                value={gmSearch}
                                onChange={(e) => setGmSearch(e.target.value)}
                                placeholder="Cari kontak untuk dimasukkan ke grup ini..."
                                className="royale-input flex-1 text-xs"
                            />
                            <button
                                type="button"
                                onClick={() =>
                                    setGmMemberIds((prev) =>
                                        Array.from(new Set([...prev, ...gmFilteredContacts.map((c) => c.id)])),
                                    )
                                }
                                className="royale-btn-soft py-1.5 px-3 text-xs"
                            >
                                Pilih Semua
                            </button>
                            <button
                                type="button"
                                onClick={() => setGmMemberIds([])}
                                className="royale-btn-soft py-1.5 px-3 text-xs"
                            >
                                Kosongkan
                            </button>
                        </div>

                        <div className="flex-1 min-h-[160px] max-h-64 overflow-y-auto border border-[#E2E7F5] rounded-xl divide-y divide-slate-100">
                            {gmFilteredContacts.length === 0 ? (
                                <p className="p-4 text-xs text-slate-400 text-center">
                                    Tidak ada kontak pada nomor WA ini.
                                </p>
                            ) : (
                                gmFilteredContacts.map((c) => {
                                    const checked = gmMemberIds.includes(c.id);
                                    return (
                                        <label
                                            key={c.id}
                                            className="flex items-center justify-between gap-2 px-3 py-2 text-xs hover:bg-slate-50 cursor-pointer"
                                        >
                                            <div className="flex items-center gap-2 min-w-0">
                                                <input
                                                    type="checkbox"
                                                    checked={checked}
                                                    onChange={() =>
                                                        setGmMemberIds((prev) =>
                                                            prev.includes(c.id)
                                                                ? prev.filter((id) => id !== c.id)
                                                                : [...prev, c.id],
                                                        )
                                                    }
                                                    className="rounded border-slate-300 text-indigo-600"
                                                />
                                                <span className="font-semibold text-[#14162E] truncate">
                                                    {c.display_name}
                                                </span>
                                                <span className="font-mono text-[11px] text-slate-400">
                                                    {c.phone_e164 || c.external_chat_id}
                                                </span>
                                            </div>
                                            {c.consent_status === 'opted_out' && (
                                                <span className="px-1.5 py-0.5 rounded bg-rose-100 text-rose-700 text-[10px]">
                                                    Opted-Out
                                                </span>
                                            )}
                                        </label>
                                    );
                                })
                            )}
                        </div>

                        <div className="flex justify-end gap-2 pt-2 border-t border-[#EEF2F9]">
                            <button
                                type="button"
                                onClick={() => setGroupModalOpen(false)}
                                className="royale-btn-soft text-xs py-2 px-4"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={gmBusy || !gmName.trim()}
                                className="royale-btn-primary text-xs py-2 px-4 disabled:opacity-50"
                            >
                                {gmBusy ? 'Menyimpan...' : editingGroup ? 'Simpan Perubahan' : 'Buat Grup Kontak'}
                            </button>
                        </div>
                    </form>
                </div>
            )}
        </AppLayout>
    );
}
