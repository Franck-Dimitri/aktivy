import { Head, router, useForm } from "@inertiajs/react";
import {
    Camera,
    ClipboardCheck,
    Download,
    Minus,
    Plus,
    Send,
    X,
} from "lucide-react";
import { useEffect, useRef, useState, type FormEvent } from "react";
import { ActionButton, buttonClass } from "@/components/page/buttons";
import { EmptyState } from "@/components/page/empty-state";
import { TextInput } from "@/components/page/form-fields";
import { Page } from "@/components/page/page";
import { ProductImage } from "@/components/page/product-image";
import { StatusBadge, type StatusTone } from "@/components/page/status-badge";
import { compressImage } from "@/lib/compress-image";
import { toastFormError } from "@/lib/form-toast";
import { cn } from "@/lib/utils";
import {
    index,
    paper,
    pdf,
    photos as photosRoute,
    store,
} from "@/routes/terrain/orders";

type Product = {
    id: number;
    name: string;
    unit: string;
    image_url: string | null;
    stock: number;
    low: boolean;
    already_ordered: number;
    suggested: number;
};

type OrderSite = {
    id: string;
    name: string;
    requested_before: string | null;
    products: Product[];
};

type Order = {
    id: string;
    number: string;
    site: string | null;
    status: "sent" | "delivered" | "cancelled";
    is_automatic: boolean;
    is_paper: boolean;
    photos: number;
    late: boolean;
    sent_on: string | null;
    due_on: string | null;
    units: number;
};

const card = "rounded-2xl border border-slate-200/80 bg-white";

function orderState(o: Order): [StatusTone, string] {
    if (o.status === "delivered") return ["success", "Livré"];
    if (o.status === "cancelled") return ["neutral", "Annulé"];
    return o.late ? ["danger", "En retard"] : ["info", "Envoyé"];
}

/** Quantité : − / + au doigt, ou saisie au clavier. */
function Stepper({
    label,
    value,
    onChange,
}: {
    label: string;
    value: number;
    onChange: (v: number) => void;
}) {
    const button =
        "flex size-11 shrink-0 items-center justify-center rounded-xl border border-slate-200 text-slate-600 active:bg-slate-100 disabled:opacity-40";
    return (
        <div className="flex shrink-0 items-center gap-1">
            <button
                type="button"
                className={button}
                aria-label={`Moins de ${label}`}
                disabled={value === 0}
                onClick={() => onChange(Math.max(0, value - 1))}
            >
                <Minus className="size-4" />
            </button>
            <input
                type="number"
                inputMode="numeric"
                min={0}
                value={value === 0 ? "" : value}
                placeholder="0"
                onChange={(e) =>
                    onChange(
                        Math.max(0, Math.floor(Number(e.target.value) || 0)),
                    )
                }
                aria-label={`Quantité de ${label}`}
                className="h-11 w-13 rounded-xl border border-slate-200 text-center text-base font-semibold text-ink tabular-nums outline-none focus:border-motriks focus:ring-4 focus:ring-motriks/15"
            />
            <button
                type="button"
                className={button}
                aria-label={`Plus de ${label}`}
                onClick={() => onChange(value + 1)}
            >
                <Plus className="size-4" />
            </button>
        </div>
    );
}

function OrderForm({ site }: { site: OrderSite }) {
    const form = useForm<{
        site: string;
        quantities: Record<string, number>;
        notes: string;
    }>({
        site: site.id,
        quantities: Object.fromEntries(
            site.products.map((p) => [p.id, p.suggested]),
        ),
        notes: "",
    });
    const total = Object.values(form.data.quantities).reduce(
        (a, b) => a + b,
        0,
    );

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(store().url, {
            preserveScroll: true,
            onError: toastFormError,
        });
    };

    return (
        <form onSubmit={submit} className={card}>
            <div className="border-b border-slate-100 px-4 py-4 sm:px-5">
                <h2 className="text-[15px] font-semibold text-ink">
                    {site.name}
                </h2>
                <p
                    className={cn(
                        "mt-0.5 text-sm",
                        site.requested_before
                            ? "font-medium text-amber-700"
                            : "text-slate-500",
                    )}
                >
                    {site.requested_before
                        ? `À envoyer avant ${site.requested_before}, sinon le bon part automatiquement.`
                        : "Livraison demandée sous une semaine."}
                </p>
            </div>
            <ul className="divide-y divide-slate-100">
                {site.products.map((p) => (
                    <li
                        key={p.id}
                        className="flex items-center gap-3 px-4 py-3.5 sm:px-5"
                    >
                        <ProductImage
                            src={p.image_url}
                            alt={p.name}
                            className="size-11"
                        />
                        <div className="min-w-0 flex-1">
                            <p className="text-sm font-semibold text-ink">
                                {p.name}
                            </p>
                            <p
                                className={cn(
                                    "text-xs tabular-nums",
                                    p.low ? "text-red-600" : "text-slate-500",
                                )}
                            >
                                Reste {p.stock} {p.unit}
                            </p>
                            {p.already_ordered > 0 && (
                                <p className="text-xs text-sky-700 tabular-nums">
                                    Déjà commandé : {p.already_ordered}
                                </p>
                            )}
                        </div>
                        <Stepper
                            label={p.name}
                            value={form.data.quantities[p.id] ?? 0}
                            onChange={(v) =>
                                form.setData("quantities", {
                                    ...form.data.quantities,
                                    [p.id]: v,
                                })
                            }
                        />
                    </li>
                ))}
            </ul>
            <div className="grid gap-3 border-t border-slate-100 px-4 py-4 sm:px-5">
                <TextInput
                    value={form.data.notes}
                    maxLength={500}
                    onChange={(e) => form.setData("notes", e.target.value)}
                    placeholder="Note pour le responsable (facultatif)"
                    aria-label="Note pour le responsable"
                />
                <ActionButton
                    type="submit"
                    icon={<Send />}
                    loading={form.processing}
                    disabled={total === 0}
                    className="h-12 w-full"
                    data-test="send-order"
                >
                    Envoyer le bon ({total} unité{total > 1 ? "s" : ""})
                </ActionButton>
            </div>
        </form>
    );
}

/**
 * Photographier un bon papier : un appui ouvre l'appareil photo, un second envoie. Plusieurs pages
 * possibles. Sans `orderId`, la photo crée un bon ; avec, elle s'ajoute au bon déjà envoyé.
 */
function PaperPhoto({
    siteId,
    orderId,
    compact = false,
}: {
    siteId: string;
    orderId?: string;
    compact?: boolean;
}) {
    const input = useRef<HTMLInputElement>(null);
    const [files, setFiles] = useState<{ file: File; url: string }[]>([]);
    const [preparing, setPreparing] = useState(false);
    const [sending, setSending] = useState(false);
    const previews = useRef<string[]>([]);

    useEffect(
        () => () => previews.current.forEach((u) => URL.revokeObjectURL(u)),
        [],
    );

    const add = async (list: FileList | null) => {
        if (!list?.length) return;
        setPreparing(true);
        const added = await Promise.all(
            Array.from(list).map(async (f) => {
                // 2400 px : l'écriture à la main reste lisible
                const file = await compressImage(f, { maxSide: 2400 });
                const url = URL.createObjectURL(file);
                previews.current.push(url);
                return { file, url };
            }),
        );
        setFiles((current) => [...current, ...added].slice(0, 4));
        setPreparing(false);
        if (input.current) input.current.value = "";
    };

    const send = () =>
        router.post(
            orderId ? photosRoute(orderId).url : paper().url,
            {
                photos: files.map((f) => f.file),
                ...(orderId ? {} : { site: siteId }),
            },
            {
                forceFormData: true,
                preserveScroll: true,
                onStart: () => setSending(true),
                onSuccess: () => setFiles([]),
                onError: toastFormError,
                onFinish: () => setSending(false),
            },
        );

    return (
        <div className="grid gap-3">
            <input
                ref={input}
                type="file"
                accept="image/*"
                capture="environment"
                className="sr-only"
                tabIndex={-1}
                aria-hidden="true"
                data-test="paper-input"
                onChange={(e) => void add(e.target.files)}
            />
            {files.length > 0 && (
                <div className="flex flex-wrap gap-2">
                    {files.map(({ url }, i) => (
                        <div key={url} className="relative">
                            <img
                                src={url}
                                alt={`Page ${i + 1} du bon`}
                                className="h-32 rounded-xl border border-slate-200 object-cover"
                            />
                            <button
                                type="button"
                                aria-label={`Retirer la page ${i + 1}`}
                                onClick={() =>
                                    setFiles(files.filter((f) => f.url !== url))
                                }
                                className="absolute top-1 right-1 flex size-9 items-center justify-center rounded-full bg-white/90 text-slate-700 shadow"
                            >
                                <X className="size-4" />
                            </button>
                        </div>
                    ))}
                </div>
            )}
            <div className="flex flex-wrap gap-2">
                {files.length < 4 && (
                    <ActionButton
                        type="button"
                        variant={
                            files.length || compact ? "secondary" : "primary"
                        }
                        size={compact ? "sm" : "md"}
                        icon={<Camera />}
                        loading={preparing}
                        onClick={() => input.current?.click()}
                        className={compact ? undefined : "h-12 flex-1"}
                    >
                        {files.length
                            ? "Autre page"
                            : compact
                              ? "Photo du bon papier"
                              : "Photographier mon bon"}
                    </ActionButton>
                )}
                {files.length > 0 && (
                    <ActionButton
                        type="button"
                        size={compact ? "sm" : "md"}
                        icon={<Send />}
                        loading={sending}
                        onClick={send}
                        data-test="send-paper"
                        className={compact ? undefined : "h-12 flex-1"}
                    >
                        Envoyer
                    </ActionButton>
                )}
            </div>
        </div>
    );
}

/** Bons de commande de l'hôtesse : une quantité par produit, déjà proposée, puis l'historique. */
export default function TerrainOrders({
    sites,
    orders,
}: {
    sites: OrderSite[];
    orders: Order[];
}) {
    const [siteId, setSiteId] = useState(
        (sites.find((s) => s.requested_before) ?? sites[0])?.id,
    );
    const site = sites.find((s) => s.id === siteId);

    return (
        <>
            <Head title="Bons de commande" />
            <Page
                title="Bons de commande"
                description="Indiquez la quantité souhaitée pour chaque produit."
            >
                {sites.length > 1 && (
                    <div className="flex flex-wrap gap-2">
                        {sites.map((s) => (
                            <button
                                key={s.id}
                                type="button"
                                onClick={() => setSiteId(s.id)}
                                className={buttonClass(
                                    s.id === siteId ? "primary" : "secondary",
                                    "sm",
                                )}
                            >
                                {s.name}
                            </button>
                        ))}
                    </div>
                )}
                {site && (
                    <section className={cn(card, "px-4 py-4 sm:px-5")}>
                        <h2 className="text-[15px] font-semibold text-ink">
                            Bon papier
                        </h2>
                        <p className="mt-0.5 mb-3 text-sm text-slate-500">
                            Vous avez rempli un bon à la main pour {site.name} ?
                            Photographiez-le : votre responsable le reçoit tout
                            de suite.
                        </p>
                        <PaperPhoto key={site.id} siteId={site.id} />
                    </section>
                )}
                {site && site.products.length > 0 ? (
                    // Nouveau bon envoyé : le formulaire repart des quantités encore à commander
                    <OrderForm
                        key={`${site.id}-${orders[0]?.id ?? ""}`}
                        site={site}
                    />
                ) : (
                    <div className={card}>
                        <EmptyState
                            icon={ClipboardCheck}
                            title="Rien à commander"
                            description="Aucun produit n’est suivi sur votre point de vente."
                        />
                    </div>
                )}

                {orders.length > 0 && (
                    <section className={card}>
                        <h2 className="border-b border-slate-100 px-4 py-4 text-[15px] font-semibold text-ink sm:px-5">
                            Bons envoyés
                        </h2>
                        <ul className="divide-y divide-slate-100">
                            {orders.map((o) => {
                                const [tone, label] = orderState(o);
                                return (
                                    <li
                                        key={o.id}
                                        className="flex items-start gap-3 px-4 py-3 sm:px-5"
                                    >
                                        <div className="min-w-0 flex-1">
                                            <p className="flex flex-wrap items-center gap-2 text-sm font-semibold text-ink">
                                                {o.number}
                                                <StatusBadge tone={tone}>
                                                    {label}
                                                </StatusBadge>
                                            </p>
                                            <p className="mt-0.5 text-xs text-slate-500">
                                                {o.site} ·{" "}
                                                {o.is_paper
                                                    ? "bon papier"
                                                    : `${o.units} unités`}{" "}
                                                · {o.sent_on}
                                                {o.is_automatic &&
                                                    " · automatique"}
                                                {o.status === "sent" &&
                                                    ` · à livrer avant le ${o.due_on}`}
                                                {o.photos > 0 &&
                                                    ` · ${o.photos} photo${o.photos > 1 ? "s" : ""}`}
                                            </p>
                                            {o.status === "sent" &&
                                                o.photos < 4 && (
                                                    <div className="mt-2">
                                                        <PaperPhoto
                                                            siteId=""
                                                            orderId={o.id}
                                                            compact
                                                        />
                                                    </div>
                                                )}
                                        </div>
                                        <a
                                            href={pdf(o.id).url}
                                            className={buttonClass(
                                                "secondary",
                                                "icon",
                                            )}
                                            aria-label={`Télécharger ${o.number} en PDF`}
                                        >
                                            <Download />
                                        </a>
                                    </li>
                                );
                            })}
                        </ul>
                    </section>
                )}
            </Page>
        </>
    );
}

TerrainOrders.layout = {
    breadcrumbs: [{ title: "Bons de commande", href: index().url }],
};
