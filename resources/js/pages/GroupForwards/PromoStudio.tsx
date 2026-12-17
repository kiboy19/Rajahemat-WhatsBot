import { useEffect, useMemo, useRef, useState, type ChangeEvent, type ReactNode } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AppLayout } from '../../layouts/AppLayout';
import { formatWibTime, type SharedProps } from '../../types';

interface AccountOption {
    id: number;
    label: string;
    waha_session_name: string;
    connection_status: string;
    can_send: boolean;
    default_staging_phone: string;
}

interface PriceTier {
    qty: string;
    price_idr: string;
    price_usdt: string;
}

interface ProductBlock {
    title: string;
    subtitle: string;
    price_tiers: PriceTier[];
}

interface CtaLink {
    label: string;
    url: string;
}

interface PromoTemplateRow {
    id: number;
    whatsapp_account_id: number | null;
    name: string;
    title: string;
    auto_timestamp: boolean;
    product_title: string;
    product_subtitle: string;
    price_tiers: PriceTier[];
    products: ProductBlock[];
    usdt_rate_idr: number;
    auto_convert_usdt: boolean;
    highlights: string;
    cta_heading: string;
    cta_links: CtaLink[];
    custom_caption: string;
    banner_media_asset_id: number | null;
    banner_filename: string | null;
    banner_url: string | null;
    last_staged_phone: string | null;
    last_staged_chat_id: string | null;
    last_staged_provider_message_id: string | null;
    last_staged_at: string | null;
    updated_at: string | null;
}

interface StagedResult {
    provider_message_id: string;
    chat_id: string;
    staging_phone: string;
    has_media: boolean;
    caption: string;
    preview: string;
    sender_label: string;
    banner_media_asset_id: number | null;
    banner_url: string | null;
    template_id: number | null;
    forward_create_url: string;
    contact_forward_create_url: string;
}

interface Props {
    accounts: AccountOption[];
    templates: PromoTemplateRow[];
    activeTemplateId?: number | null;
}

const DEFAULT_USDT_RATE_IDR = 18300;

function calculateUsdtFromIdr(priceIdr: string, rateIdr: number): string {
    if (!Number.isFinite(rateIdr) || rateIdr <= 0) return '';
    const digits = priceIdr.replace(/\D+/g, '');
    if (!digits) return '';
    const idr = Number(digits);
    if (!Number.isFinite(idr) || idr <= 0) return '';
    const cents = Math.floor((idr * 100 + rateIdr - 1) / rateIdr);
    return `≈ ${(cents / 100).toFixed(2)} USDT`;
}

function recalculateProductsUsdt(list: ProductBlock[], rateIdr: number): ProductBlock[] {
    return list.map((prod) => ({
        ...prod,
        price_tiers: prod.price_tiers.map((tier) => ({
            ...tier,
            price_usdt: tier.price_idr.trim() ? calculateUsdtFromIdr(tier.price_idr, rateIdr) : '',
        })),
    }));
}

function cloneProducts(list: ProductBlock[]): ProductBlock[] {
    return list.map((p) => ({
        title: p.title,
        subtitle: p.subtitle,
        price_tiers: p.price_tiers.map((t) => ({ ...t })),
    }));
}

function extractTemplateProducts(tpl: PromoTemplateRow): ProductBlock[] {
    if (Array.isArray(tpl.products) && tpl.products.length > 0) {
        return cloneProducts(tpl.products);
    }

    return [
        {
            title: tpl.product_title || '',
            subtitle: tpl.product_subtitle || '',
            price_tiers:
                tpl.price_tiers.length > 0
                    ? tpl.price_tiers.map((t) => ({ ...t }))
                    : [{ qty: '', price_idr: '', price_usdt: '' }],
        },
    ];
}

const DEFAULT_CHATGPT_PRESET = {
    templateName: 'Promo ChatGPT Plus Private',
    title: '🔥 PROMO SPESIAL — OFFICIAL RAJAHEMAT',
    autoTimestamp: true,
    usdtRateIdr: DEFAULT_USDT_RATE_IDR,
    autoConvertUsdt: true,
    products: [
        {
            title: '✅ ChatGPT Plus 1 Bulan Private',
            subtitle: '🔹 BILL PIX - Garansi 1 Hari (Stok: 13)',
            price_tiers: [
                { qty: '1-4 pcs', price_idr: 'Rp30.000', price_usdt: '≈ 1.64 USDT' },
                { qty: '5-9 pcs', price_idr: 'Rp28.000', price_usdt: '≈ 1.54 USDT' },
                { qty: '10-14 pcs', price_idr: 'Rp26.000', price_usdt: '≈ 1.43 USDT' },
                { qty: '15+ pcs', price_idr: 'Rp25.000', price_usdt: '≈ 1.37 USDT' },
            ],
        },
    ] as ProductBlock[],
    highlights:
        '⚡ *Kirim Otomatis 24/7* — Tanpa antre admin, akun langsung masuk setelah bayar.\n💳 *Bayar Bebas & Mudah* — QRIS, Saldo, atau Crypto USDT (Binance Pay · 0% Fee).',
    ctaHeading: '👇 Amankan stok Anda sekarang lewat tautan di bawah:',
    ctaLinks: [
        { label: '⚡ Order di Bot Telegram', url: 'https://t.me/OfficialRajahematBot' },
        { label: '🌐 Buka Website Store', url: 'https://rajahemat.id' },
    ],
};

const DEFAULT_BOOSTER_PRESET = {
    templateName: 'Promo Booster IG Bergaransi',
    title: '🚀 PROMO BOOSTER SOSMED — OFFICIAL RAJAHEMAT',
    autoTimestamp: true,
    usdtRateIdr: DEFAULT_USDT_RATE_IDR,
    autoConvertUsdt: false,
    products: [
        {
            title: '✅ Instagram Followers HQ Bergaransi',
            subtitle: '🔹 Refill 30 Hari · Tanpa Password (Ready 24/7)',
            price_tiers: [
                { qty: '1.000 flw', price_idr: 'Rp25.000', price_usdt: '' },
                { qty: '5.000 flw', price_idr: 'Rp115.000', price_usdt: '' },
                { qty: '10.000 flw', price_idr: 'Rp210.000', price_usdt: '' },
            ],
        },
    ] as ProductBlock[],
    highlights:
        '⚡ *Proses Cepat & Aman* — Cukup kirim username, tanpa password akun.\n🛡️ *Bergaransi Refill 30 Hari* — Cocok untuk jualan, personal branding, & reseller.',
    ctaHeading: '👇 Order langsung via WhatsApp Admin:',
    ctaLinks: [{ label: '📲 WhatsApp Admin Resmi', url: 'https://wa.me/6282112488834' }],
};

function readCsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

function formatNowWibLabel(): { full: string; hm: string } {
    const now = new Date();
    const parts = new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Asia/Jakarta',
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(now);

    const get = (t: string) => parts.find((p) => p.type === t)?.value ?? '';
    const hm = `${get('hour')}:${get('minute')}`;
    return {
        full: `${get('day')} ${get('month')} ${get('year')}, ${hm} WIB`,
        hm,
    };
}

function buildAlignedTierText(tiers: PriceTier[]): string {
    const clean = tiers
        .map((t) => ({
            qty: t.qty.trim(),
            price_idr: t.price_idr.trim(),
            price_usdt: t.price_usdt.trim(),
        }))
        .filter((t) => t.qty !== '' || t.price_idr !== '' || t.price_usdt !== '');

    if (clean.length === 0) return '';

    const padWidth = Math.max(6, ...clean.map((t) => t.qty.length));
    return clean
        .map((t) => {
            const spaces = ' '.repeat(Math.max(1, padWidth - t.qty.length + 1));
            const suffix = t.price_usdt ? ` (${t.price_usdt})` : '';
            return `${t.qty}${spaces}: ${t.price_idr}${suffix}`.trim();
        })
        .join('\n');
}

function buildStructuredCaption(params: {
    title: string;
    autoTimestamp: boolean;
    wibFull: string;
    products: ProductBlock[];
    highlights: string;
    ctaHeading: string;
    ctaLinks: CtaLink[];
}): string {
    const blocks: string[] = [];

    const headerLines: string[] = [];
    if (params.title.trim()) headerLines.push(`*${params.title.trim()}*`);
    if (params.autoTimestamp) headerLines.push(`_Diperbarui: ${params.wibFull}_`);
    if (headerLines.length > 0) blocks.push(headerLines.join('\n'));

    for (const prod of params.products) {
        const productLines: string[] = [];
        if (prod.title.trim()) productLines.push(`> *${prod.title.trim()}*`);
        if (prod.subtitle.trim()) productLines.push(`> ${prod.subtitle.trim()}`);
        const mono = buildAlignedTierText(prod.price_tiers);
        if (mono) productLines.push(`\`\`\`\n${mono}\n\`\`\``);
        if (productLines.length > 0) blocks.push(productLines.join('\n'));
    }

    if (params.highlights.trim()) blocks.push(params.highlights.trim());

    const cleanLinks = params.ctaLinks
        .map((l) => ({ label: l.label.trim() || 'Order Sekarang', url: l.url.trim() }))
        .filter((l) => l.url !== '');
    if (cleanLinks.length > 0) {
        const ctaLines: string[] = [];
        if (params.ctaHeading.trim()) ctaLines.push(`*${params.ctaHeading.trim()}*`);
        for (const l of cleanLinks) {
            ctaLines.push(`*${l.label}:*\n${l.url}`);
        }
        blocks.push(ctaLines.join('\n\n'));
    }

    return blocks.join('\n\n').trim();
}

/**
 * Safely renders inline WhatsApp formatting (*bold*, _italic_, ~strike~, URLs) as React nodes (no dangerouslySetInnerHTML).
 */
function renderWaInline(text: string, isLight: boolean): ReactNode[] {
    const tokenRegex = /(https?:\/\/[^\s]+|\*[^*\n]+\*|_[^_\n]+_|~[^~\n]+~)/g;
    const parts = text.split(tokenRegex);
    return parts.map((part, idx) => {
        if (/^https?:\/\//.test(part)) {
            return (
                <span key={idx} className={`underline break-all ${isLight ? 'text-[#027EB5]' : 'text-[#53BDEB]'}`}>
                    {part}
                </span>
            );
        }
        if (part.startsWith('*') && part.endsWith('*') && part.length > 2) {
            return (
                <strong key={idx} className="font-bold">
                    {part.slice(1, -1)}
                </strong>
            );
        }
        if (part.startsWith('_') && part.endsWith('_') && part.length > 2) {
            return (
                <em key={idx} className="italic">
                    {part.slice(1, -1)}
                </em>
            );
        }
        if (part.startsWith('~') && part.endsWith('~') && part.length > 2) {
            return (
                <span key={idx} className="line-through">
                    {part.slice(1, -1)}
                </span>
            );
        }
        return <span key={idx}>{part}</span>;
    });
}

function renderCustomWaBody(raw: string, isLight: boolean): ReactNode {
    const segments = raw.split(/(```[\s\S]*?```)/g);
    return segments.map((seg, i) => {
        if (seg.startsWith('```') && seg.endsWith('```') && seg.length >= 6) {
            const code = seg.slice(3, -3).replace(/^\n|\n$/g, '');
            return (
                <pre
                    key={i}
                    className={`my-1.5 rounded-lg px-2.5 py-2 font-mono text-[11px] overflow-x-auto whitespace-pre ${
                        isLight ? 'bg-black/5 text-emerald-900' : 'bg-black/25 text-emerald-200'
                    }`}
                >
                    {code}
                </pre>
            );
        }

        const lines = seg.split('\n');
        return (
            <div key={i}>
                {lines.map((line, li) => {
                    if (line.startsWith('> ')) {
                        return (
                            <div
                                key={li}
                                className={`border-l-[3.5px] pl-2.5 py-0.5 my-0.5 rounded-r ${
                                    isLight
                                        ? 'border-emerald-600 bg-black/5'
                                        : 'border-emerald-400 bg-black/20'
                                }`}
                            >
                                {renderWaInline(line.slice(2), isLight)}
                            </div>
                        );
                    }
                    if (line === '') {
                        return <div key={li} className="h-2" />;
                    }
                    return (
                        <div key={li} className="leading-relaxed">
                            {renderWaInline(line, isLight)}
                        </div>
                    );
                })}
            </div>
        );
    });
}

export default function PromoStudio({ accounts, templates, activeTemplateId = null }: Props) {
    const { errors: pageErrors } = usePage<SharedProps>().props;
    const firstReady = accounts.find((a) => a.can_send) ?? accounts[0];
    const initialTemplate =
        templates.find((t) => t.id === activeTemplateId) ?? templates[0] ?? null;

    const [selectedTemplateId, setSelectedTemplateId] = useState<number | null>(initialTemplate?.id ?? null);
    const [accountId, setAccountId] = useState<number | string>(
        initialTemplate?.whatsapp_account_id ?? firstReady?.id ?? '',
    );
    const [templateName, setTemplateName] = useState(
        initialTemplate ? initialTemplate.name : DEFAULT_CHATGPT_PRESET.templateName,
    );
    const [title, setTitle] = useState(
        initialTemplate ? initialTemplate.title : DEFAULT_CHATGPT_PRESET.title,
    );
    const [autoTimestamp, setAutoTimestamp] = useState(
        initialTemplate ? initialTemplate.auto_timestamp : DEFAULT_CHATGPT_PRESET.autoTimestamp,
    );
    const [products, setProducts] = useState<ProductBlock[]>(() =>
        initialTemplate ? extractTemplateProducts(initialTemplate) : cloneProducts(DEFAULT_CHATGPT_PRESET.products),
    );
    const [usdtRateIdr, setUsdtRateIdr] = useState<number>(
        initialTemplate ? initialTemplate.usdt_rate_idr || DEFAULT_USDT_RATE_IDR : DEFAULT_USDT_RATE_IDR,
    );
    const [autoConvertUsdt, setAutoConvertUsdt] = useState<boolean>(
        initialTemplate ? (initialTemplate.auto_convert_usdt ?? true) : true,
    );
    const [highlights, setHighlights] = useState(
        initialTemplate ? initialTemplate.highlights : DEFAULT_CHATGPT_PRESET.highlights,
    );
    const [ctaHeading, setCtaHeading] = useState(
        initialTemplate ? initialTemplate.cta_heading : DEFAULT_CHATGPT_PRESET.ctaHeading,
    );
    const [ctaLinks, setCtaLinks] = useState<CtaLink[]>(() =>
        initialTemplate
            ? initialTemplate.cta_links.length > 0
                ? initialTemplate.cta_links.map((l) => ({ ...l }))
                : [{ label: '', url: '' }]
            : DEFAULT_CHATGPT_PRESET.ctaLinks.map((l) => ({ ...l })),
    );

    const [editorMode, setEditorMode] = useState<'structured' | 'custom'>(
        initialTemplate && initialTemplate.custom_caption.trim() !== '' ? 'custom' : 'structured',
    );
    const [customCaption, setCustomCaption] = useState(initialTemplate?.custom_caption ?? '');
    const customTextareaRef = useRef<HTMLTextAreaElement | null>(null);

    const [bannerFile, setBannerFile] = useState<File | null>(null);
    const [bannerObjectUrl, setBannerObjectUrl] = useState<string | null>(null);
    const [existingBannerId, setExistingBannerId] = useState<number | null>(
        initialTemplate?.banner_media_asset_id ?? null,
    );
    const [existingBannerUrl, setExistingBannerUrl] = useState<string | null>(
        initialTemplate?.banner_url ?? null,
    );
    const [bannerFilename, setBannerFilename] = useState<string | null>(
        initialTemplate?.banner_filename ?? null,
    );
    const [removeBanner, setRemoveBanner] = useState(false);

    const [stagingPhone, setStagingPhone] = useState(
        initialTemplate?.last_staged_phone || firstReady?.default_staging_phone || '',
    );
    const [saveDefaultPhone, setSaveDefaultPhone] = useState(true);
    const [saveAsTemplate, setSaveAsTemplate] = useState(true);

    const [waTheme, setWaTheme] = useState<'dark' | 'light'>('dark');
    const [savingTemplate, setSavingTemplate] = useState(false);
    const [stagingBusy, setStagingBusy] = useState(false);
    const [stageError, setStageError] = useState<string | null>(null);
    const [stagedResult, setStagedResult] = useState<StagedResult | null>(null);

    const wibNow = useMemo(() => formatNowWibLabel(), []);

    useEffect(() => {
        return () => {
            if (bannerObjectUrl) {
                URL.revokeObjectURL(bannerObjectUrl);
            }
        };
    }, [bannerObjectUrl]);

    const selectedAccount = useMemo(
        () => accounts.find((a) => a.id === Number(accountId)) ?? null,
        [accounts, accountId],
    );

    const activeTemplate = useMemo(
        () => templates.find((t) => t.id === selectedTemplateId) ?? null,
        [templates, selectedTemplateId],
    );

    const activeBannerUrl = removeBanner ? null : bannerObjectUrl || existingBannerUrl;

    const structuredCaptionPreview = useMemo(
        () =>
            buildStructuredCaption({
                title,
                autoTimestamp,
                wibFull: wibNow.full,
                products,
                highlights,
                ctaHeading,
                ctaLinks,
            }),
        [title, autoTimestamp, wibNow.full, products, highlights, ctaHeading, ctaLinks],
    );

    const finalCaptionPreview =
        editorMode === 'custom' && customCaption.trim() !== '' ? customCaption.trim() : structuredCaptionPreview;

    const previewProducts = useMemo(
        () =>
            products
                .map((prod) => ({
                    title: prod.title.trim(),
                    subtitle: prod.subtitle.trim(),
                    alignedTiers: buildAlignedTierText(prod.price_tiers),
                }))
                .filter((p) => p.title !== '' || p.subtitle !== '' || p.alignedTiers !== ''),
        [products],
    );

    const handleUsdtRateChange = (rawValue: string) => {
        const digits = rawValue.replace(/\D+/g, '');
        const nextRate = digits ? Math.min(10_000_000, Number(digits)) : 0;
        setUsdtRateIdr(nextRate);
        if (autoConvertUsdt && nextRate > 0) {
            setProducts((prev) => recalculateProductsUsdt(prev, nextRate));
        }
    };

    const handleToggleAutoConvertUsdt = (checked: boolean) => {
        setAutoConvertUsdt(checked);
        if (checked && usdtRateIdr > 0) {
            setProducts((prev) => recalculateProductsUsdt(prev, usdtRateIdr));
        }
    };

    const clearAllUsdt = () => {
        setProducts((prev) =>
            prev.map((prod) => ({
                ...prod,
                price_tiers: prod.price_tiers.map((tier) => ({ ...tier, price_usdt: '' })),
            })),
        );
    };

    const updateProductField = (pIdx: number, field: 'title' | 'subtitle', value: string) => {
        setProducts((prev) => prev.map((prod, idx) => (idx === pIdx ? { ...prod, [field]: value } : prod)));
    };

    const updateProductTier = (pIdx: number, tIdx: number, field: keyof PriceTier, value: string) => {
        setProducts((prev) =>
            prev.map((prod, idx) => {
                if (idx !== pIdx) return prod;
                const nextTiers = prod.price_tiers.map((tier, ti) => {
                    if (ti !== tIdx) return tier;
                    const updated: PriceTier = { ...tier, [field]: value };
                    if (field === 'price_idr' && autoConvertUsdt && usdtRateIdr > 0) {
                        updated.price_usdt = value.trim() ? calculateUsdtFromIdr(value, usdtRateIdr) : '';
                    }
                    return updated;
                });
                return { ...prod, price_tiers: nextTiers };
            }),
        );
    };

    const addProductBlock = () => {
        if (products.length >= 15) return;
        setProducts((prev) => [
            ...prev,
            {
                title: '',
                subtitle: '',
                price_tiers: [{ qty: '1-4 pcs', price_idr: '', price_usdt: '' }],
            },
        ]);
    };

    const duplicateProductBlock = (pIdx: number) => {
        if (products.length >= 15) return;
        setProducts((prev) => {
            const source = prev[pIdx];
            if (!source) return prev;
            const copy: ProductBlock = {
                title: source.title,
                subtitle: source.subtitle,
                price_tiers: source.price_tiers.map((t) => ({ ...t })),
            };
            const next = [...prev];
            next.splice(pIdx + 1, 0, copy);
            return next;
        });
    };

    const moveProductBlock = (pIdx: number, delta: -1 | 1) => {
        const target = pIdx + delta;
        if (target < 0 || target >= products.length) return;
        setProducts((prev) => {
            const next = [...prev];
            const [moved] = next.splice(pIdx, 1);
            next.splice(target, 0, moved);
            return next;
        });
    };

    const removeProductBlock = (pIdx: number) => {
        if (products.length <= 1) return;
        setProducts((prev) => prev.filter((_, idx) => idx !== pIdx));
    };

    const addTierToProduct = (pIdx: number) => {
        setProducts((prev) =>
            prev.map((prod, idx) =>
                idx === pIdx && prod.price_tiers.length < 20
                    ? { ...prod, price_tiers: [...prod.price_tiers, { qty: '', price_idr: '', price_usdt: '' }] }
                    : prod,
            ),
        );
    };

    const removeTierFromProduct = (pIdx: number, tIdx: number) => {
        setProducts((prev) =>
            prev.map((prod, idx) =>
                idx === pIdx
                    ? { ...prod, price_tiers: prod.price_tiers.filter((_, ti) => ti !== tIdx) }
                    : prod,
            ),
        );
    };

    const handleAccountChange = (newId: number) => {
        const prevAcc = accounts.find((a) => a.id === Number(accountId));
        const nextAcc = accounts.find((a) => a.id === newId);
        setAccountId(newId);
        if (nextAcc && (!stagingPhone.trim() || stagingPhone.trim() === (prevAcc?.default_staging_phone ?? ''))) {
            setStagingPhone(nextAcc.default_staging_phone);
        }
    };

    const clearLocalBannerFile = () => {
        if (bannerObjectUrl) {
            URL.revokeObjectURL(bannerObjectUrl);
        }
        setBannerFile(null);
        setBannerObjectUrl(null);
    };

    const handleBannerFileChange = (e: ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file) return;
        clearLocalBannerFile();
        const url = URL.createObjectURL(file);
        setBannerFile(file);
        setBannerObjectUrl(url);
        setBannerFilename(file.name);
        setRemoveBanner(false);
    };

    const handleRemoveBanner = () => {
        clearLocalBannerFile();
        setExistingBannerId(null);
        setExistingBannerUrl(null);
        setBannerFilename(null);
        setRemoveBanner(true);
    };

    const loadBuiltInPreset = (kind: 'chatgpt' | 'booster') => {
        const preset = kind === 'chatgpt' ? DEFAULT_CHATGPT_PRESET : DEFAULT_BOOSTER_PRESET;
        setSelectedTemplateId(null);
        setTemplateName(preset.templateName);
        setTitle(preset.title);
        setAutoTimestamp(preset.autoTimestamp);
        setUsdtRateIdr(preset.usdtRateIdr);
        setAutoConvertUsdt(preset.autoConvertUsdt);
        setProducts(cloneProducts(preset.products));
        setHighlights(preset.highlights);
        setCtaHeading(preset.ctaHeading);
        setCtaLinks(preset.ctaLinks.map((l) => ({ ...l })));
        setEditorMode('structured');
        setCustomCaption('');
        setStagedResult(null);
        setStageError(null);
    };

    const loadSavedTemplate = (tpl: PromoTemplateRow) => {
        clearLocalBannerFile();
        setSelectedTemplateId(tpl.id);
        if (tpl.whatsapp_account_id) {
            setAccountId(tpl.whatsapp_account_id);
        }
        setTemplateName(tpl.name);
        setTitle(tpl.title);
        setAutoTimestamp(tpl.auto_timestamp);
        setUsdtRateIdr(tpl.usdt_rate_idr || DEFAULT_USDT_RATE_IDR);
        setAutoConvertUsdt(tpl.auto_convert_usdt ?? true);

        const loadedProducts: ProductBlock[] =
            Array.isArray(tpl.products) && tpl.products.length > 0
                ? cloneProducts(tpl.products)
                : [
                      {
                          title: tpl.product_title || '',
                          subtitle: tpl.product_subtitle || '',
                          price_tiers:
                              tpl.price_tiers.length > 0
                                  ? tpl.price_tiers.map((t) => ({ ...t }))
                                  : [{ qty: '', price_idr: '', price_usdt: '' }],
                      },
                  ];
        setProducts(loadedProducts);

        setHighlights(tpl.highlights);
        setCtaHeading(tpl.cta_heading);
        setCtaLinks(tpl.cta_links.length > 0 ? tpl.cta_links.map((l) => ({ ...l })) : [{ label: '', url: '' }]);
        setCustomCaption(tpl.custom_caption);
        setEditorMode(tpl.custom_caption.trim() !== '' ? 'custom' : 'structured');
        setExistingBannerId(tpl.banner_media_asset_id);
        setExistingBannerUrl(tpl.banner_url);
        setBannerFilename(tpl.banner_filename);
        setRemoveBanner(false);
        if (tpl.last_staged_phone) {
            setStagingPhone(tpl.last_staged_phone);
        }
        setStagedResult(null);
        setStageError(null);
    };

    const resetBlank = () => {
        clearLocalBannerFile();
        setSelectedTemplateId(null);
        setTemplateName('');
        setTitle('');
        setAutoTimestamp(true);
        setUsdtRateIdr(DEFAULT_USDT_RATE_IDR);
        setAutoConvertUsdt(true);
        setProducts([
            {
                title: '',
                subtitle: '',
                price_tiers: [{ qty: '1-4 pcs', price_idr: '', price_usdt: '' }],
            },
        ]);
        setHighlights('');
        setCtaHeading('👇 Order sekarang:');
        setCtaLinks([{ label: '📲 WhatsApp Admin', url: '' }]);
        setCustomCaption('');
        setEditorMode('structured');
        setExistingBannerId(null);
        setExistingBannerUrl(null);
        setBannerFilename(null);
        setRemoveBanner(true);
        setStagedResult(null);
        setStageError(null);
    };

    const switchEditorMode = (nextMode: 'structured' | 'custom') => {
        if (nextMode === 'custom' && customCaption.trim() === '') {
            setCustomCaption(structuredCaptionPreview);
        }
        setEditorMode(nextMode);
    };

    const wrapCustomSelection = (prefix: string, suffix = prefix) => {
        const el = customTextareaRef.current;
        if (!el) return;
        const start = el.selectionStart ?? customCaption.length;
        const end = el.selectionEnd ?? customCaption.length;
        const selected = customCaption.slice(start, end) || 'teks';
        const next = customCaption.slice(0, start) + prefix + selected + suffix + customCaption.slice(end);
        setCustomCaption(next);
        requestAnimationFrame(() => {
            el.focus();
            el.setSelectionRange(start + prefix.length, start + prefix.length + selected.length);
        });
    };

    const buildFormData = (includeStaging: boolean, asNewTemplate = false): FormData => {
        const fd = new FormData();
        if (accountId) fd.append('whatsapp_account_id', String(accountId));
        if (!asNewTemplate && selectedTemplateId !== null) fd.append('template_id', String(selectedTemplateId));
        fd.append('template_name', templateName.trim() || title.trim() || 'Promo Rajahemat');
        fd.append('title', title);
        fd.append('auto_timestamp', autoTimestamp ? '1' : '0');
        const firstProduct = products[0];
        fd.append('product_title', firstProduct?.title ?? '');
        fd.append('product_subtitle', firstProduct?.subtitle ?? '');
        fd.append('price_tiers', JSON.stringify(firstProduct?.price_tiers ?? []));
        fd.append('products', JSON.stringify(products));
        fd.append('usdt_rate_idr', String(usdtRateIdr > 0 ? usdtRateIdr : DEFAULT_USDT_RATE_IDR));
        fd.append('auto_convert_usdt', autoConvertUsdt ? '1' : '0');
        fd.append('highlights', highlights);
        fd.append('cta_heading', ctaHeading);
        fd.append('cta_links', JSON.stringify(ctaLinks));
        fd.append('custom_caption', editorMode === 'custom' ? customCaption : '');
        fd.append('remove_banner', removeBanner ? '1' : '0');

        if (bannerFile) {
            fd.append('banner_image', bannerFile);
        } else if (!removeBanner && existingBannerId !== null) {
            fd.append('banner_media_asset_id', String(existingBannerId));
        }

        if (includeStaging) {
            fd.append('staging_phone', stagingPhone.trim());
            fd.append('save_default_staging_phone', saveDefaultPhone ? '1' : '0');
            fd.append('save_as_template', saveAsTemplate ? '1' : '0');
        }

        return fd;
    };

    const handleSaveTemplate = (asNew = false) => {
        if (savingTemplate) return;
        const fd = buildFormData(false, asNew);
        router.post('/group-forwards/promo-studio/templates', fd, {
            forceFormData: true,
            preserveScroll: true,
            onStart: () => setSavingTemplate(true),
            onSuccess: (page) => {
                const props = page.props as unknown as Partial<Props>;
                const nextTemplates = Array.isArray(props.templates) ? props.templates : [];
                const nextActiveId = props.activeTemplateId ?? nextTemplates[0]?.id ?? null;
                const savedTpl =
                    nextTemplates.find((t) => t.id === nextActiveId) ?? nextTemplates[0] ?? null;

                if (savedTpl) {
                    clearLocalBannerFile();
                    setSelectedTemplateId(savedTpl.id);
                    setTemplateName(savedTpl.name);
                    setExistingBannerId(savedTpl.banner_media_asset_id);
                    setExistingBannerUrl(savedTpl.banner_url);
                    setBannerFilename(savedTpl.banner_filename);
                    setRemoveBanner(false);
                }
            },
            onFinish: () => setSavingTemplate(false),
        });
    };

    const handleDeleteTemplate = (tpl: PromoTemplateRow) => {
        if (!window.confirm(`Hapus template promo "${tpl.name}"?`)) return;
        router.delete(`/group-forwards/promo-studio/templates/${tpl.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                if (selectedTemplateId === tpl.id) {
                    setSelectedTemplateId(null);
                }
            },
        });
    };

    const handleStageSend = async () => {
        if (stagingBusy) return;
        setStageError(null);
        setStagedResult(null);

        if (!selectedAccount?.can_send) {
            setStageError('Nomor WhatsApp pengirim harus berstatus Working & terverifikasi terlebih dahulu.');
            return;
        }
        if (!stagingPhone.trim()) {
            setStageError('Masukkan nomor WhatsApp pribadi penerima pesan master (contoh: 6282112488834).');
            return;
        }
        if (!finalCaptionPreview.trim() && !activeBannerUrl) {
            setStageError('Isi teks promo atau unggah gambar banner sebelum mengirim pesan master.');
            return;
        }

        setStagingBusy(true);
        try {
            const fd = buildFormData(true);
            const res = await fetch('/group-forwards/promo-studio/stage', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': readCsrfToken(),
                },
                body: fd,
            });

            if (res.status === 401 || res.status === 419) {
                setStageError('Sesi login Anda habis. Muat ulang halaman lalu login kembali.');
                return;
            }
            if (res.status === 429) {
                setStageError('Terlalu banyak pengiriman master dalam 1 menit. Tunggu sebentar lalu coba lagi.');
                return;
            }

            const json = await res.json().catch(() => null);
            if (!res.ok) {
                const firstFieldError =
                    json?.errors && typeof json.errors === 'object'
                        ? Object.values(json.errors).flat()[0]
                        : null;
                setStageError(
                    String(firstFieldError || json?.message || `Gagal mengirim pesan master (HTTP ${res.status}).`),
                );
                return;
            }

            const staged = json?.staged;
            if (!staged?.provider_message_id) {
                setStageError('WAHA tidak mengembalikan ID pesan master. Coba lagi.');
                return;
            }

            setStagedResult({
                ...staged,
                forward_create_url: json.forward_create_url || '/group-forwards/create?from_promo_studio=1',
                contact_forward_create_url:
                    json.contact_forward_create_url || '/contact-forwards?from_promo_studio=1',
            });

            if (staged.template_id) {
                setSelectedTemplateId(staged.template_id);
            }
            if (staged.banner_media_asset_id) {
                setExistingBannerId(staged.banner_media_asset_id);
                setExistingBannerUrl(staged.banner_url);
            }
            // Reload saved templates prop quietly so newly saved template appears in the top bar
            router.reload({ only: ['templates', 'accounts'] });
        } catch {
            setStageError('Tidak dapat terhubung ke server. Periksa koneksi Anda.');
        } finally {
            setStagingBusy(false);
        }
    };

    const allPageErrors = Object.values(pageErrors).filter(Boolean);
    const isLight = waTheme === 'light';

    return (
        <AppLayout title="Promo Studio — Buat Pesan Promo & Auto-Stage">
            <Head title="Promo Studio" />

            {/* Top Action & Template Bar */}
            <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap items-center gap-2">
                    <Link href="/group-forwards" className="royale-btn-soft py-1.5 px-3 text-xs">
                        <i className="fa-solid fa-arrow-left" aria-hidden="true" />
                        <span>Kembali ke Forward Grup</span>
                    </Link>
                    <button type="button" onClick={() => loadBuiltInPreset('chatgpt')} className="royale-btn-soft py-1.5 px-3 text-xs">
                        <i className="fa-solid fa-bolt text-amber-500" aria-hidden="true" />
                        <span>Preset: ChatGPT Plus</span>
                    </button>
                    <button type="button" onClick={() => loadBuiltInPreset('booster')} className="royale-btn-soft py-1.5 px-3 text-xs">
                        <i className="fa-solid fa-rocket text-indigo-600" aria-hidden="true" />
                        <span>Preset: Booster IG</span>
                    </button>
                    <button type="button" onClick={resetBlank} className="royale-btn-soft py-1.5 px-3 text-xs">
                        <i className="fa-regular fa-file" aria-hidden="true" />
                        <span>Kosongkan</span>
                    </button>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    {activeTemplate?.last_staged_provider_message_id && (
                        <>
                            <Link
                                href={`/group-forwards/create?staged_template_id=${activeTemplate.id}`}
                                className="royale-btn-soft py-1.5 px-3 text-xs border-emerald-200 text-emerald-800"
                            >
                                <i className="fa-solid fa-users-rectangle text-emerald-600" aria-hidden="true" />
                                <span>Forward ke Grup</span>
                            </Link>
                            <Link
                                href={`/contact-forwards?staged_template_id=${activeTemplate.id}`}
                                className="royale-btn-emerald py-1.5 px-3 text-xs"
                            >
                                <i className="fa-solid fa-paper-plane" aria-hidden="true" />
                                <span>Forward ke Kontak</span>
                            </Link>
                        </>
                    )}
                    <button
                        type="button"
                        disabled={savingTemplate}
                        onClick={() => handleSaveTemplate(false)}
                        className="royale-btn-soft py-1.5 px-3.5 text-xs border-indigo-200 text-indigo-900 disabled:opacity-50"
                    >
                        <i className="fa-solid fa-floppy-disk text-indigo-600" aria-hidden="true" />
                        <span>
                            {savingTemplate
                                ? 'Menyimpan...'
                                : selectedTemplateId
                                  ? 'Simpan Perubahan'
                                  : 'Simpan Template'}
                        </span>
                    </button>
                    {selectedTemplateId !== null && (
                        <button
                            type="button"
                            disabled={savingTemplate}
                            onClick={() => handleSaveTemplate(true)}
                            className="royale-btn-soft py-1.5 px-3 text-xs disabled:opacity-50"
                            title="Simpan sebagai salinan template baru"
                        >
                            <i className="fa-regular fa-copy text-indigo-600" aria-hidden="true" />
                            <span>Simpan Baru</span>
                        </button>
                    )}
                </div>
            </div>

            {/* Saved Templates Shelf */}
            {templates.length > 0 && (
                <div className="royale-card p-3.5 mb-5">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="text-[11px] font-bold uppercase tracking-wider text-[#515678] mr-1 flex items-center gap-1.5">
                            <i className="fa-solid fa-layer-group text-indigo-600" aria-hidden="true" />
                            Template Tersimpan ({templates.length}):
                        </span>
                        {templates.map((tpl) => {
                            const active = selectedTemplateId === tpl.id;
                            return (
                                <div
                                    key={tpl.id}
                                    className={`inline-flex items-center gap-1.5 rounded-xl border px-2.5 py-1 text-xs transition-all ${
                                        active
                                            ? 'border-indigo-600 bg-indigo-50 text-indigo-900 font-bold'
                                            : 'border-[#DCE2F2] bg-[#F8FAFE] text-[#14162E] hover:border-indigo-300'
                                    }`}
                                >
                                    <button
                                        type="button"
                                        onClick={() => loadSavedTemplate(tpl)}
                                        className="flex items-center gap-1.5 text-left"
                                        title={
                                            tpl.last_staged_at
                                                ? `Terakhir dikirim master: ${formatWibTime(tpl.last_staged_at)}`
                                                : 'Klik untuk memuat template'
                                        }
                                    >
                                        {tpl.banner_url && (
                                            <i className="fa-regular fa-image text-indigo-500 text-[11px]" aria-hidden="true" />
                                        )}
                                        <span>{tpl.name}</span>
                                        {tpl.last_staged_provider_message_id && (
                                            <span
                                                className="inline-block h-2 w-2 rounded-full bg-emerald-500"
                                                title="Sudah memiliki pesan master siap forward"
                                            />
                                        )}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => handleDeleteTemplate(tpl)}
                                        className="ml-1 text-slate-400 hover:text-rose-600 text-[11px]"
                                        title="Hapus template"
                                        aria-label={`Hapus template ${tpl.name}`}
                                    >
                                        <i className="fa-solid fa-xmark" aria-hidden="true" />
                                    </button>
                                </div>
                            );
                        })}
                    </div>
                </div>
            )}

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

            {/* KONSEP 1: STUDIO SPLIT-SCREEN */}
            <div className="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
                {/* LEFT COLUMN: STRUCTURED PROMO BUILDER (7 cols) */}
                <div className="lg:col-span-7 space-y-4">
                    {/* Section 1: Banner & Header */}
                    <section className="royale-card-lg p-5 space-y-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="font-display text-sm font-bold text-[#14162E] flex items-center gap-2">
                                <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 text-xs">
                                    <i className="fa-regular fa-image" aria-hidden="true" />
                                </span>
                                1. Banner &amp; Header Promo
                            </h2>
                            <div className="inline-flex rounded-xl bg-[#F3F5FB] border border-[#E2E7F5] p-0.5 text-[11px] font-bold">
                                <button
                                    type="button"
                                    onClick={() => switchEditorMode('structured')}
                                    className={`px-2.5 py-1 rounded-lg transition-all ${
                                        editorMode === 'structured'
                                            ? 'bg-white text-indigo-700 shadow-sm'
                                            : 'text-[#515678]'
                                    }`}
                                >
                                    <i className="fa-solid fa-table-list mr-1" aria-hidden="true" />
                                    Terstruktur
                                </button>
                                <button
                                    type="button"
                                    onClick={() => switchEditorMode('custom')}
                                    className={`px-2.5 py-1 rounded-lg transition-all ${
                                        editorMode === 'custom'
                                            ? 'bg-white text-indigo-700 shadow-sm'
                                            : 'text-[#515678]'
                                    }`}
                                >
                                    <i className="fa-solid fa-pen-nib mr-1" aria-hidden="true" />
                                    Teks Bebas
                                </button>
                            </div>
                        </div>

                        {/* Upload Zone */}
                        <div className="rounded-2xl border-2 border-dashed border-indigo-200 bg-[#F8FAFF] p-3.5 flex flex-wrap items-center justify-between gap-3">
                            <div className="flex items-center gap-3 min-w-0">
                                {activeBannerUrl ? (
                                    <img
                                        src={activeBannerUrl}
                                        alt="Thumbnail banner"
                                        className="h-12 w-16 rounded-xl object-cover border border-indigo-200 shrink-0"
                                    />
                                ) : (
                                    <span className="inline-flex h-11 w-11 items-center justify-center rounded-xl bg-indigo-100 text-indigo-600 text-base shrink-0">
                                        <i className="fa-solid fa-cloud-arrow-up" aria-hidden="true" />
                                    </span>
                                )}
                                <div className="min-w-0">
                                    <div className="text-xs font-bold text-[#14162E] truncate">
                                        {activeBannerUrl
                                            ? bannerFilename || 'Banner Promo Terpasang'
                                            : 'Unggah Poster / Banner Promo (Opsional)'}
                                    </div>
                                    <div className="text-[11px] text-[#7C82A1]">
                                        Format JPEG, PNG, atau WebP · Maks 5 MB
                                    </div>
                                </div>
                            </div>
                            <div className="flex items-center gap-2 shrink-0">
                                <label className="royale-btn-soft py-1.5 px-3 text-xs cursor-pointer">
                                    <i className="fa-solid fa-upload text-indigo-600" aria-hidden="true" />
                                    <span>{activeBannerUrl ? 'Ganti Gambar' : 'Pilih Gambar'}</span>
                                    <input
                                        type="file"
                                        accept="image/jpeg,image/png,image/webp"
                                        onChange={handleBannerFileChange}
                                        className="hidden"
                                    />
                                </label>
                                {activeBannerUrl && (
                                    <button
                                        type="button"
                                        onClick={handleRemoveBanner}
                                        className="rounded-xl border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-100"
                                        title="Hapus banner"
                                    >
                                        <i className="fa-solid fa-trash" aria-hidden="true" />
                                    </button>
                                )}
                            </div>
                        </div>

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label className="block text-xs font-bold text-[#515678] mb-1">
                                    Nama Template / Tugas Forward
                                </label>
                                <input
                                    type="text"
                                    value={templateName}
                                    onChange={(e) => setTemplateName(e.target.value)}
                                    placeholder="Contoh: Promo ChatGPT Plus Mei"
                                    className="royale-input w-full text-xs"
                                />
                            </div>
                            {editorMode === 'structured' ? (
                                <div>
                                    <label className="block text-xs font-bold text-[#515678] mb-1">
                                        Stempel Waktu Otomatis
                                    </label>
                                    <label className="flex items-center gap-2 rounded-xl border border-[#DCE2F2] bg-[#F8FAFE] px-3 py-2 text-xs text-[#14162E] cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={autoTimestamp}
                                            onChange={(e) => setAutoTimestamp(e.target.checked)}
                                            className="rounded border-slate-300 text-indigo-600"
                                        />
                                        <span className="truncate">
                                            Sertakan <em className="text-[#515678]">Diperbarui: {wibNow.full}</em>
                                        </span>
                                    </label>
                                </div>
                            ) : (
                                <div className="flex items-end">
                                    <div className="rounded-xl bg-amber-50 border border-amber-200 px-3 py-2 text-[11px] text-amber-900 w-full">
                                        <i className="fa-solid fa-circle-info mr-1" aria-hidden="true" />
                                        Mode Teks Bebas aktif: isi teks di bawah akan dikirim persis apa adanya ke WA.
                                    </div>
                                </div>
                            )}
                        </div>

                        {editorMode === 'structured' && (
                            <div>
                                <label className="block text-xs font-bold text-[#515678] mb-1">Judul Utama Promo</label>
                                <input
                                    type="text"
                                    value={title}
                                    onChange={(e) => setTitle(e.target.value)}
                                    placeholder="🔥 PROMO SPESIAL — OFFICIAL RAJAHEMAT"
                                    className="royale-input w-full text-xs"
                                />
                            </div>
                        )}
                    </section>

                    {editorMode === 'structured' ? (
                        <>
                            {/* Section 2: Multi-Product & Price Tiers + Auto USDT Rate */}
                            <section className="royale-card-lg p-5 space-y-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <h2 className="font-display text-sm font-bold text-[#14162E] flex items-center gap-2">
                                        <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 text-xs">
                                            <i className="fa-solid fa-tags" aria-hidden="true" />
                                        </span>
                                        2. Blok Produk &amp; Tabel Harga (Kutipan + Monospace)
                                        <span className="royale-badge bg-indigo-50 text-indigo-700 text-[10px]">
                                            {products.length} produk
                                        </span>
                                    </h2>
                                    {products.length < 15 && (
                                        <button
                                            type="button"
                                            onClick={addProductBlock}
                                            className="royale-btn-soft py-1.5 px-3 text-xs border-indigo-200 text-indigo-800"
                                        >
                                            <i className="fa-solid fa-plus text-indigo-600" aria-hidden="true" />
                                            <span>Tambah Produk</span>
                                        </button>
                                    )}
                                </div>

                                {/* Auto IDR -> USDT Rate Bar */}
                                <div className="rounded-2xl border border-indigo-100 bg-[#F8FAFF] px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-2.5 text-xs">
                                    <div className="flex flex-wrap items-center gap-3">
                                        <label className="inline-flex items-center gap-1.5 font-bold text-[#14162E] cursor-pointer">
                                            <input
                                                type="checkbox"
                                                checked={autoConvertUsdt}
                                                onChange={(e) => handleToggleAutoConvertUsdt(e.target.checked)}
                                                className="rounded border-slate-300 text-indigo-600"
                                            />
                                            <span>Auto Hitung USDT</span>
                                        </label>

                                        <div className="inline-flex items-center gap-1.5">
                                            <span className="text-[11px] font-semibold text-[#515678]">1 USDT = Rp</span>
                                            <input
                                                type="text"
                                                inputMode="numeric"
                                                value={usdtRateIdr > 0 ? String(usdtRateIdr) : ''}
                                                onChange={(e) => handleUsdtRateChange(e.target.value)}
                                                placeholder="18300"
                                                className="royale-input w-24 py-1 px-2 text-xs font-mono bg-white text-center"
                                                aria-label="Kurs IDR per 1 USDT"
                                            />
                                        </div>
                                    </div>

                                    <div className="flex items-center gap-2">
                                        {autoConvertUsdt && usdtRateIdr > 0 ? (
                                            <span className="text-[11px] font-mono text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-lg px-2 py-0.5">
                                                Rp30.000 &rarr; {calculateUsdtFromIdr('30000', usdtRateIdr)}
                                            </span>
                                        ) : (
                                            <button
                                                type="button"
                                                onClick={clearAllUsdt}
                                                className="text-[11px] font-semibold text-rose-600 hover:underline"
                                            >
                                                Kosongkan Semua USDT
                                            </button>
                                        )}
                                    </div>
                                </div>

                                {/* Product Cards */}
                                <div className="space-y-4">
                                    {products.map((prod, pIdx) => (
                                        <div
                                            key={pIdx}
                                            className="rounded-2xl border border-[#DCE2F2] bg-[#FAFBFD] p-4 space-y-3"
                                        >
                                            <div className="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-[#E2E7F5]">
                                                <div className="flex items-center gap-2">
                                                    <span className="inline-flex items-center justify-center rounded-lg bg-indigo-600 text-white font-display font-bold text-[11px] px-2 py-0.5">
                                                        Produk #{pIdx + 1}
                                                    </span>
                                                    {prod.title.trim() && (
                                                        <span className="text-xs font-semibold text-[#515678] truncate max-w-[200px] sm:max-w-[260px]">
                                                            {prod.title.trim()}
                                                        </span>
                                                    )}
                                                </div>

                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    {products.length > 1 && (
                                                        <>
                                                            <button
                                                                type="button"
                                                                disabled={pIdx === 0}
                                                                onClick={() => moveProductBlock(pIdx, -1)}
                                                                className="royale-btn-soft py-1 px-2 text-[11px] disabled:opacity-35"
                                                                title="Naikkan urutan"
                                                                aria-label={`Naikkan Produk ${pIdx + 1}`}
                                                            >
                                                                <i className="fa-solid fa-arrow-up" aria-hidden="true" />
                                                            </button>
                                                            <button
                                                                type="button"
                                                                disabled={pIdx === products.length - 1}
                                                                onClick={() => moveProductBlock(pIdx, 1)}
                                                                className="royale-btn-soft py-1 px-2 text-[11px] disabled:opacity-35"
                                                                title="Turunkan urutan"
                                                                aria-label={`Turunkan Produk ${pIdx + 1}`}
                                                            >
                                                                <i className="fa-solid fa-arrow-down" aria-hidden="true" />
                                                            </button>
                                                        </>
                                                    )}
                                                    {products.length < 15 && (
                                                        <button
                                                            type="button"
                                                            onClick={() => duplicateProductBlock(pIdx)}
                                                            className="royale-btn-soft py-1 px-2 text-[11px]"
                                                            title="Duplikat blok produk"
                                                            aria-label={`Duplikat Produk ${pIdx + 1}`}
                                                        >
                                                            <i className="fa-regular fa-copy text-indigo-600" aria-hidden="true" />
                                                        </button>
                                                    )}
                                                    {prod.price_tiers.length < 20 && (
                                                        <button
                                                            type="button"
                                                            onClick={() => addTierToProduct(pIdx)}
                                                            className="royale-btn-soft py-1 px-2.5 text-[11px]"
                                                        >
                                                            <i className="fa-solid fa-plus text-indigo-600" aria-hidden="true" />
                                                            <span>Baris Harga</span>
                                                        </button>
                                                    )}
                                                    {products.length > 1 && (
                                                        <button
                                                            type="button"
                                                            onClick={() => removeProductBlock(pIdx)}
                                                            className="rounded-xl border border-rose-200 bg-rose-50 px-2 py-1 text-[11px] text-rose-600 hover:bg-rose-100"
                                                            title="Hapus produk ini"
                                                            aria-label={`Hapus Produk ${pIdx + 1}`}
                                                        >
                                                            <i className="fa-solid fa-trash" aria-hidden="true" />
                                                        </button>
                                                    )}
                                                </div>
                                            </div>

                                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                                <div>
                                                    <label className="block text-xs font-bold text-[#515678] mb-1">
                                                        Nama Produk
                                                    </label>
                                                    <input
                                                        type="text"
                                                        value={prod.title}
                                                        onChange={(e) => updateProductField(pIdx, 'title', e.target.value)}
                                                        placeholder="✅ ChatGPT Plus 1 Bulan Private"
                                                        className="royale-input w-full bg-white text-xs"
                                                    />
                                                </div>
                                                <div>
                                                    <label className="block text-xs font-bold text-[#515678] mb-1">
                                                        Sub-Info &amp; Stok Live
                                                    </label>
                                                    <input
                                                        type="text"
                                                        value={prod.subtitle}
                                                        onChange={(e) => updateProductField(pIdx, 'subtitle', e.target.value)}
                                                        placeholder="🔹 BILL PIX - Garansi 1 Hari (Stok: 13)"
                                                        className="royale-input w-full bg-white text-xs"
                                                    />
                                                </div>
                                            </div>

                                            <div className="space-y-2">
                                                <div className="flex items-center justify-between text-[11px] font-bold text-[#7C82A1]">
                                                    <span>Tier Harga (otomatis diratakan sejajar dalam blok monospace):</span>
                                                    {autoConvertUsdt && (
                                                        <span className="text-emerald-700 font-semibold">
                                                            <i className="fa-solid fa-calculator mr-1" aria-hidden="true" />
                                                            USDT otomatis saat ketik IDR
                                                        </span>
                                                    )}
                                                </div>
                                                {prod.price_tiers.map((tier, tIdx) => (
                                                    <div
                                                        key={tIdx}
                                                        className="grid grid-cols-1 sm:grid-cols-[1fr_1.1fr_1fr_auto] gap-2 items-center"
                                                    >
                                                        <input
                                                            type="text"
                                                            value={tier.qty}
                                                            onChange={(e) =>
                                                                updateProductTier(pIdx, tIdx, 'qty', e.target.value)
                                                            }
                                                            placeholder="1-4 pcs"
                                                            className="royale-input w-full bg-white text-xs font-mono"
                                                        />
                                                        <input
                                                            type="text"
                                                            value={tier.price_idr}
                                                            onChange={(e) =>
                                                                updateProductTier(pIdx, tIdx, 'price_idr', e.target.value)
                                                            }
                                                            placeholder="Rp30.000"
                                                            className="royale-input w-full bg-white text-xs font-mono"
                                                        />
                                                        <input
                                                            type="text"
                                                            value={tier.price_usdt}
                                                            onChange={(e) =>
                                                                updateProductTier(pIdx, tIdx, 'price_usdt', e.target.value)
                                                            }
                                                            placeholder={
                                                                autoConvertUsdt
                                                                    ? 'Otomatis dari IDR'
                                                                    : '≈ 1.64 USDT (opsional)'
                                                            }
                                                            className={`royale-input w-full text-xs font-mono ${
                                                                autoConvertUsdt ? 'bg-emerald-50/40' : 'bg-white'
                                                            }`}
                                                        />
                                                        <button
                                                            type="button"
                                                            onClick={() => removeTierFromProduct(pIdx, tIdx)}
                                                            className="rounded-xl border border-rose-200 bg-rose-50 px-2.5 py-2 text-xs text-rose-600 hover:bg-rose-100"
                                                            title="Hapus baris"
                                                            aria-label="Hapus baris harga"
                                                        >
                                                            <i className="fa-solid fa-trash" aria-hidden="true" />
                                                        </button>
                                                    </div>
                                                ))}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </section>

                            {/* Section 3: Highlights & CTA Links */}
                            <section className="royale-card-lg p-5 space-y-3.5">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <h2 className="font-display text-sm font-bold text-[#14162E] flex items-center gap-2">
                                        <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 text-xs">
                                            <i className="fa-solid fa-link" aria-hidden="true" />
                                        </span>
                                        3. Highlight Keunggulan &amp; Tautan CTA
                                    </h2>
                                    {ctaLinks.length < 6 && (
                                        <button
                                            type="button"
                                            onClick={() => setCtaLinks([...ctaLinks, { label: '', url: '' }])}
                                            className="royale-btn-soft py-1 px-2.5 text-[11px]"
                                        >
                                            <i className="fa-solid fa-plus text-indigo-600" aria-hidden="true" />
                                            <span>Tambah Tautan</span>
                                        </button>
                                    )}
                                </div>

                                <div>
                                    <label className="block text-xs font-bold text-[#515678] mb-1">
                                        Poin Keunggulan (gunakan <code className="font-mono">*tebal*</code> atau{' '}
                                        <code className="font-mono">_miring_</code>)
                                    </label>
                                    <textarea
                                        rows={3}
                                        value={highlights}
                                        onChange={(e) => setHighlights(e.target.value)}
                                        placeholder="⚡ *Kirim Otomatis 24/7* — Tanpa antre admin..."
                                        className="royale-input w-full text-xs leading-relaxed"
                                    />
                                </div>

                                <div>
                                    <label className="block text-xs font-bold text-[#515678] mb-1">Kalimat Ajakan CTA</label>
                                    <input
                                        type="text"
                                        value={ctaHeading}
                                        onChange={(e) => setCtaHeading(e.target.value)}
                                        placeholder="👇 Amankan stok Anda sekarang lewat tautan di bawah:"
                                        className="royale-input w-full text-xs"
                                    />
                                </div>

                                <div className="space-y-2">
                                    {ctaLinks.map((link, idx) => (
                                        <div
                                            key={idx}
                                            className="grid grid-cols-1 sm:grid-cols-[0.9fr_1.3fr_auto] gap-2 items-center"
                                        >
                                            <input
                                                type="text"
                                                value={link.label}
                                                onChange={(e) => {
                                                    const next = [...ctaLinks];
                                                    next[idx] = { ...next[idx], label: e.target.value };
                                                    setCtaLinks(next);
                                                }}
                                                placeholder="⚡ Order di Bot Telegram"
                                                className="royale-input w-full text-xs"
                                            />
                                            <input
                                                type="text"
                                                value={link.url}
                                                onChange={(e) => {
                                                    const next = [...ctaLinks];
                                                    next[idx] = { ...next[idx], url: e.target.value };
                                                    setCtaLinks(next);
                                                }}
                                                placeholder="https://t.me/OfficialRajahematBot"
                                                className="royale-input w-full text-xs font-mono"
                                            />
                                            <button
                                                type="button"
                                                onClick={() => setCtaLinks(ctaLinks.filter((_, i) => i !== idx))}
                                                className="rounded-xl border border-rose-200 bg-rose-50 px-2.5 py-2 text-xs text-rose-600 hover:bg-rose-100"
                                                title="Hapus tautan"
                                                aria-label="Hapus tautan"
                                            >
                                                <i className="fa-solid fa-trash" aria-hidden="true" />
                                            </button>
                                        </div>
                                    ))}
                                    <p className="text-[11px] text-[#7C82A1]">
                                        <i className="fa-solid fa-circle-info text-indigo-500 mr-1" aria-hidden="true" />
                                        WhatsApp menampilkan URL <code className="font-mono">https://...</code> sebagai
                                        tautan biru yang otomatis dapat diklik langsung di dalam grup.
                                    </p>
                                </div>
                            </section>
                        </>
                    ) : (
                        /* Custom Free-Text Editor */
                        <section className="royale-card-lg p-5 space-y-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h2 className="font-display text-sm font-bold text-[#14162E] flex items-center gap-2">
                                    <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 text-xs">
                                        <i className="fa-solid fa-pen-nib" aria-hidden="true" />
                                    </span>
                                    2. Editor Caption WhatsApp Bebas
                                </h2>
                                <div className="flex flex-wrap gap-1">
                                    <button
                                        type="button"
                                        onClick={() => wrapCustomSelection('*')}
                                        className="royale-btn-soft py-1 px-2 text-[11px] font-bold"
                                        title="Tebal (*teks*)"
                                    >
                                        B
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => wrapCustomSelection('_')}
                                        className="royale-btn-soft py-1 px-2 text-[11px] italic"
                                        title="Miring (_teks_)"
                                    >
                                        I
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => wrapCustomSelection('~')}
                                        className="royale-btn-soft py-1 px-2 text-[11px] line-through"
                                        title="Coret (~teks~)"
                                    >
                                        S
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => wrapCustomSelection('> ', '')}
                                        className="royale-btn-soft py-1 px-2 text-[11px]"
                                        title="Kutipan (> teks)"
                                    >
                                        <i className="fa-solid fa-quote-left" aria-hidden="true" />
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => wrapCustomSelection('```\n', '\n```')}
                                        className="royale-btn-soft py-1 px-2 text-[11px] font-mono"
                                        title="Blok Monospace"
                                    >
                                        {'</>'}
                                    </button>
                                </div>
                            </div>
                            <textarea
                                ref={customTextareaRef}
                                rows={13}
                                value={customCaption}
                                onChange={(e) => setCustomCaption(e.target.value)}
                                placeholder="Tulis pesan promo lengkap dengan format WhatsApp..."
                                className="royale-input w-full text-xs font-mono leading-relaxed"
                            />
                        </section>
                    )}

                    {/* Section 4: Auto-Stage to Personal Number */}
                    <section className="royale-card-lg p-5">
                        <h2 className="font-display text-sm font-bold text-[#14162E] flex items-center gap-2 mb-3.5">
                            <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-emerald-50 text-emerald-600 text-xs">
                                <i className="fa-brands fa-whatsapp" aria-hidden="true" />
                            </span>
                            {editorMode === 'structured' ? '4.' : '3.'} Kirim Pesan Master ke Nomor Pribadi (Auto-Stage)
                        </h2>

                        <div className="rounded-2xl border border-indigo-200 bg-gradient-to-br from-[#EEF2FF] to-[#F8FAFF] p-4 space-y-3.5">
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-xs font-bold text-[#515678] mb-1">
                                        Nomor WA Pengirim (WAHA)
                                    </label>
                                    <select
                                        value={accountId}
                                        onChange={(e) => handleAccountChange(Number(e.target.value))}
                                        className="royale-input w-full bg-white text-xs"
                                    >
                                        {accounts.length === 0 && <option value="">Belum ada akun WhatsApp</option>}
                                        {accounts.map((a) => (
                                            <option key={a.id} value={a.id}>
                                                {a.label} ({a.can_send ? 'Working · Siap' : `Status: ${a.connection_status}`})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <label className="block text-xs font-bold text-[#515678] mb-1">
                                        Nomor Pribadi Penerima Pesan Master
                                    </label>
                                    <input
                                        type="text"
                                        value={stagingPhone}
                                        onChange={(e) => setStagingPhone(e.target.value)}
                                        placeholder="6282112488834 atau 082112488834"
                                        className="royale-input w-full bg-white text-xs font-mono"
                                    />
                                </div>
                            </div>

                            <div className="flex flex-wrap items-center justify-between gap-3 pt-1">
                                <div className="flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-4 text-xs text-[#515678]">
                                    <label className="inline-flex items-center gap-1.5 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={saveDefaultPhone}
                                            onChange={(e) => setSaveDefaultPhone(e.target.checked)}
                                            className="rounded border-slate-300 text-indigo-600"
                                        />
                                        <span>Simpan nomor default</span>
                                    </label>
                                    <label className="inline-flex items-center gap-1.5 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={saveAsTemplate}
                                            onChange={(e) => setSaveAsTemplate(e.target.checked)}
                                            className="rounded border-slate-300 text-indigo-600"
                                        />
                                        <span>Simpan juga sebagai template</span>
                                    </label>
                                </div>

                                <button
                                    type="button"
                                    disabled={stagingBusy || !selectedAccount?.can_send || !stagingPhone.trim()}
                                    onClick={handleStageSend}
                                    className="royale-btn-primary text-xs disabled:opacity-50"
                                >
                                    <i
                                        className={`fa-solid ${stagingBusy ? 'fa-spinner fa-spin' : 'fa-paper-plane'}`}
                                        aria-hidden="true"
                                    />
                                    <span>
                                        {stagingBusy
                                            ? 'Mengirim Pesan Master...'
                                            : 'Kirim Pesan Master & Kunci Sumber Forward'}
                                    </span>
                                </button>
                            </div>

                            {stageError && (
                                <div className="rounded-xl bg-rose-50 border border-rose-200 px-3.5 py-2.5 text-xs text-rose-700 flex items-start gap-2">
                                    <i className="fa-solid fa-circle-exclamation mt-0.5 shrink-0" aria-hidden="true" />
                                    <span>{stageError}</span>
                                </div>
                            )}

                            {stagedResult && (
                                <div className="rounded-2xl bg-emerald-50 border border-emerald-200 p-3.5 text-xs text-emerald-950 flex flex-wrap items-center justify-between gap-3">
                                    <div className="min-w-0">
                                        <div className="font-bold flex items-center gap-1.5 text-emerald-800">
                                            <i className="fa-solid fa-circle-check" aria-hidden="true" />
                                            <span>Pesan Master Terkirim ke +{stagedResult.staging_phone}!</span>
                                        </div>
                                        <div className="font-mono text-[11px] text-emerald-700 mt-0.5 truncate">
                                            WAHA Message ID: {stagedResult.provider_message_id}
                                        </div>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-2 shrink-0">
                                        <Link
                                            href={stagedResult.forward_create_url}
                                            className="royale-btn-soft py-2 px-3 text-xs border-emerald-300 text-emerald-900"
                                        >
                                            <i className="fa-solid fa-users-rectangle text-emerald-600" aria-hidden="true" />
                                            <span>Forward ke Grup WA</span>
                                            <i className="fa-solid fa-arrow-right" aria-hidden="true" />
                                        </Link>
                                        <Link
                                            href={stagedResult.contact_forward_create_url}
                                            className="royale-btn-emerald py-2 px-3.5 text-xs"
                                        >
                                            <i className="fa-solid fa-paper-plane" aria-hidden="true" />
                                            <span>Forward ke Kontak</span>
                                            <i className="fa-solid fa-arrow-right" aria-hidden="true" />
                                        </Link>
                                    </div>
                                </div>
                            )}
                        </div>
                    </section>
                </div>

                {/* RIGHT COLUMN: STICKY LIVE WHATSAPP PHONE MOCKUP (5 cols) */}
                <aside className="lg:col-span-5 lg:sticky lg:top-6 space-y-3">
                    <div className="flex items-center justify-between max-w-[410px] mx-auto">
                        <span className="text-xs font-bold text-[#515678] flex items-center gap-1.5">
                            <i className="fa-solid fa-mobile-screen text-indigo-600" aria-hidden="true" />
                            Live Preview WhatsApp
                        </span>
                        <div className="inline-flex rounded-xl bg-white border border-[#E2E7F5] p-0.5 text-[11px] font-bold">
                            <button
                                type="button"
                                onClick={() => setWaTheme('dark')}
                                className={`px-2.5 py-1 rounded-lg transition-all ${
                                    !isLight ? 'bg-indigo-600 text-white shadow-sm' : 'text-[#515678]'
                                }`}
                            >
                                <i className="fa-solid fa-moon mr-1" aria-hidden="true" />
                                Gelap
                            </button>
                            <button
                                type="button"
                                onClick={() => setWaTheme('light')}
                                className={`px-2.5 py-1 rounded-lg transition-all ${
                                    isLight ? 'bg-amber-500 text-white shadow-sm' : 'text-[#515678]'
                                }`}
                            >
                                <i className="fa-solid fa-sun mr-1" aria-hidden="true" />
                                Terang
                            </button>
                        </div>
                    </div>

                    {/* Phone Frame */}
                    <div className="max-w-[410px] mx-auto rounded-[34px] bg-[#111827] p-3 shadow-[0_20px_50px_rgba(20,22,46,0.18)]">
                        <div
                            className={`rounded-[24px] overflow-hidden flex flex-col transition-colors ${
                                isLight ? 'bg-[#EFEAE2] text-[#111B21]' : 'bg-[#0B141A] text-[#E9EDEF]'
                            }`}
                        >
                            {/* WA Chat Header */}
                            <div
                                className={`px-3.5 py-3 flex items-center justify-between text-xs ${
                                    isLight ? 'bg-[#008069] text-white' : 'bg-[#202C33] text-[#E9EDEF]'
                                }`}
                            >
                                <div className="flex items-center gap-2.5 min-w-0">
                                    <i className="fa-solid fa-arrow-left text-xs" aria-hidden="true" />
                                    <div className="h-8 w-8 rounded-full bg-indigo-700 text-amber-200 font-display font-extrabold text-[11px] flex items-center justify-center shrink-0">
                                        RH
                                    </div>
                                    <div className="min-w-0">
                                        <div className="font-bold text-xs truncate">Nomor Pribadi Anda</div>
                                        <div className="text-[10px] opacity-80 truncate">
                                            {stagingPhone.trim() ? `+${stagingPhone.replace(/\D+/g, '')}` : 'Belum diisi'} ·
                                            Staging
                                        </div>
                                    </div>
                                </div>
                                <i className="fa-solid fa-ellipsis-vertical text-xs opacity-80" aria-hidden="true" />
                            </div>

                            {/* WA Chat Body */}
                            <div className="p-3.5 min-h-[460px] flex flex-col justify-between">
                                <div>
                                    {!activeBannerUrl && (
                                        <div
                                            className={`mb-2 rounded-lg px-2.5 py-1.5 text-[10.5px] flex items-center gap-1.5 ${
                                                isLight
                                                    ? 'bg-white/80 text-slate-600'
                                                    : 'bg-white/10 text-slate-300'
                                            }`}
                                        >
                                            <i className="fa-regular fa-image" aria-hidden="true" />
                                            <span>Mode teks saja · Unggah gambar di kiri untuk menyertakan banner.</span>
                                        </div>
                                    )}

                                    <div
                                        className={`rounded-xl p-2 max-w-[97%] shadow-md text-[12.5px] leading-relaxed ${
                                            isLight ? 'bg-[#D9FDD3] text-[#111B21]' : 'bg-[#005C4B] text-[#E9EDEF]'
                                        }`}
                                    >
                                        {activeBannerUrl && (
                                            <div className="w-full h-44 rounded-lg overflow-hidden mb-2 bg-slate-900">
                                                <img
                                                    src={activeBannerUrl}
                                                    alt="Preview Banner Promo"
                                                    className="w-full h-full object-cover"
                                                />
                                            </div>
                                        )}

                                        <div className="px-1 pb-0.5 break-words">
                                            {editorMode === 'custom' ? (
                                                customCaption.trim() ? (
                                                    renderCustomWaBody(customCaption.trim(), isLight)
                                                ) : (
                                                    <span className="italic opacity-60 text-xs">
                                                        (Caption bebas masih kosong...)
                                                    </span>
                                                )
                                            ) : (
                                                <>
                                                    {title.trim() && <div className="font-bold">{title.trim()}</div>}
                                                    {autoTimestamp && (
                                                        <div className="italic text-[11.5px] opacity-85 mb-1.5">
                                                            Diperbarui: {wibNow.full}
                                                        </div>
                                                    )}

                                                    {previewProducts.map((prod, idx) => (
                                                        <div
                                                            key={idx}
                                                            className={`border-l-[3.5px] rounded-lg px-2.5 py-2 my-2 ${
                                                                isLight
                                                                    ? 'border-emerald-600 bg-black/5'
                                                                    : 'border-emerald-400 bg-black/25'
                                                            }`}
                                                        >
                                                            {prod.title && <div className="font-bold">{prod.title}</div>}
                                                            {prod.subtitle && (
                                                                <div className="text-[11.5px] mt-0.5">{prod.subtitle}</div>
                                                            )}
                                                            {prod.alignedTiers && (
                                                                <pre
                                                                    className={`font-mono text-[11px] whitespace-pre overflow-x-auto mt-1.5 leading-snug ${
                                                                        isLight ? 'text-emerald-900' : 'text-emerald-200'
                                                                    }`}
                                                                >
                                                                    {prod.alignedTiers}
                                                                </pre>
                                                            )}
                                                        </div>
                                                    ))}

                                                    {highlights.trim() && (
                                                        <div className="whitespace-pre-line text-[12px] mt-2 space-y-0.5">
                                                            {highlights.split('\n').map((line, idx) => (
                                                                <div key={idx}>{renderWaInline(line, isLight)}</div>
                                                            ))}
                                                        </div>
                                                    )}

                                                    {ctaLinks.some((l) => l.url.trim() !== '') && (
                                                        <div className="mt-2.5 text-[12px] space-y-1.5">
                                                            {ctaHeading.trim() && (
                                                                <div className="font-bold">{ctaHeading.trim()}</div>
                                                            )}
                                                            {ctaLinks
                                                                .filter((l) => l.url.trim() !== '')
                                                                .map((l, idx) => (
                                                                    <div key={idx}>
                                                                        <div className="font-bold">
                                                                            {l.label.trim() || 'Order Sekarang'}:
                                                                        </div>
                                                                        <div
                                                                            className={`underline break-all text-[11.5px] ${
                                                                                isLight ? 'text-[#027EB5]' : 'text-[#53BDEB]'
                                                                            }`}
                                                                        >
                                                                            {l.url.trim()}
                                                                        </div>
                                                                    </div>
                                                                ))}
                                                        </div>
                                                    )}
                                                </>
                                            )}

                                            <div className="text-right text-[10px] opacity-75 mt-1.5 flex items-center justify-end gap-1">
                                                <span>{wibNow.hm}</span>
                                                <i className="fa-solid fa-check-double text-[#53BDEB]" aria-hidden="true" />
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div
                                    className={`mt-3 rounded-xl px-3 py-2 text-[11px] flex items-start gap-2 ${
                                        isLight
                                            ? 'bg-white/80 text-[#54656F]'
                                            : 'bg-white/10 text-[#8696A0]'
                                    }`}
                                >
                                    <i className="fa-solid fa-share text-emerald-400 mt-0.5 shrink-0" aria-hidden="true" />
                                    <span>
                                        Setelah terkirim ke nomor pribadi, pesan ini akan di-<strong>forward utuh</strong>{' '}
                                        (banner + format rapi) ke seluruh grup sesuai jadwal.
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Raw WhatsApp Markdown Preview */}
                    <details className="max-w-[410px] mx-auto royale-card px-4 py-2.5 text-xs">
                        <summary className="cursor-pointer font-bold text-[#515678] flex items-center justify-between">
                            <span>
                                <i className="fa-solid fa-code text-indigo-600 mr-1.5" aria-hidden="true" />
                                Lihat Teks Mentah WhatsApp ({finalCaptionPreview.length} karakter)
                            </span>
                        </summary>
                        <pre className="mt-2.5 rounded-xl bg-slate-900 text-emerald-200 p-3 font-mono text-[11px] whitespace-pre-wrap break-words max-h-56 overflow-y-auto">
                            {finalCaptionPreview || '(Kosong)'}
                        </pre>
                    </details>
                </aside>
            </div>
        </AppLayout>
    );
}
