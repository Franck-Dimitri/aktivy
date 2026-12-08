import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowUpDown,
    Eye,
    MapPin,
    MoreHorizontal,
    Pencil,
    Plus,
    Search,
    Trash2,
    Users,
    X,
} from 'lucide-react';
import { useCallback, useState, type ReactNode } from 'react';
import { ActionButton, ActionLink } from '@/components/page/buttons';
import { useDeleteDialog } from '@/components/page/confirm-dialog';
import { EmptyState } from '@/components/page/empty-state';
import { TextInput } from '@/components/page/form-fields';
import { useListQuery } from '@/components/page/list-query';
import { Page, Panel } from '@/components/page/page';
import { Pagination, type Paginated } from '@/components/page/pagination';
import { StatusBadge } from '@/components/page/status-badge';
import { MetricStrip } from '@/components/page/surface';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';
import {
    index as personnelIndex,
    create as personnelCreate,
    show as personnelShow,
    destroy as personnelDestroy,
} from '@/routes/personnel';
import type { RoleOption, StaffListItem } from '@/types';
import { CreateMemberModal } from './create-member-modal';
import { initials } from '@/lib/initials';

type Props = {
    /** Page de membres déjà filtrée et triée par le serveur (filtres de l'URL). */
    staff: Paginated<StaffListItem>;
    filters: {
        role: Exclude<RoleFilter, 'all'> | null;
        statut: Exclude<StatusFilter, 'all'> | null;
        en_poste: boolean;
        tri: SortKey;
        q: string;
    };
    /** Compteurs des filtres, sur toute l'équipe visible (pas seulement la page affichée). */
    counts: Record<RoleFilter | Exclude<StatusFilter, 'all'>, number> & {
        on_site: number;
    };
    /** Optionnel : fourni par le contrôleur. Sans lui, « Ajouter un membre » ouvre l'ancienne page. */
    roles?: RoleOption[];
};

type RoleFilter =
    | 'all'
    | 'field_agent'
    | 'supervisor'
    | 'commercial'
    | 'accountant'
    | 'company_admin';
type StatusFilter = 'all' | 'active' | 'suspended';
type SortKey = 'name' | 'visits';

const roleShort: Record<string, string> = {
    company_admin: 'Gérant',
    supervisor: 'Superviseur',
    field_agent: 'Hôtesse',
    commercial: 'Commercial',
    accountant: 'Comptable',
};

const avatarTone: Record<string, string> = {
    company_admin: 'bg-violet-50 text-violet-700 ring-violet-600/15',
    field_agent: 'bg-green-50 text-motriks-deep ring-green-600/15',
    commercial: 'bg-amber-50 text-amber-800 ring-amber-600/15',
    supervisor: 'bg-blue-50 text-blue-700 ring-blue-600/15',
    accountant: 'bg-slate-100 text-slate-600 ring-slate-500/15',
};

const roleText: Record<string, string> = {
    company_admin: 'text-violet-700',
    field_agent: 'text-motriks-deep',
    commercial: 'text-amber-800',
    supervisor: 'text-blue-700',
    accountant: 'text-slate-600',
};

const roleFilters: { value: RoleFilter; label: string }[] = [
    { value: 'all', label: 'Tous' },
    { value: 'field_agent', label: 'Hôtesses' },
    { value: 'supervisor', label: 'Superviseurs' },
    { value: 'commercial', label: 'Commerciaux' },
    { value: 'accountant', label: 'Comptables' },
    { value: 'company_admin', label: 'Co-gérants' },
];

const statusFilters: { value: StatusFilter; label: string }[] = [
    { value: 'all', label: 'Tous statuts' },
    { value: 'active', label: 'Actifs' },
    { value: 'suspended', label: 'Suspendus' },
];

/** Sur téléphone : une ligne de filtres qui défile d'un bord à l'autre ; à partir de sm, retour à la ligne normal. */
const chipRow =
    '-mx-4 flex items-center gap-2 overflow-x-auto px-4 [scrollbar-width:none] sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0 [&::-webkit-scrollbar]:hidden';

const chipBase =
    'inline-flex shrink-0 items-center gap-1.5 rounded-full whitespace-nowrap border px-3 py-1.5 text-xs font-medium transition-colors focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none';

function Chip({
    active,
    onClick,
    count,
    children,
}: {
    active: boolean;
    onClick: () => void;
    count?: number;
    children: ReactNode;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-pressed={active}
            className={`${chipBase} ${
                active
                    ? 'border-green-600/30 bg-green-50 text-motriks-deep'
                    : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300 hover:bg-slate-50'
            }`}
        >
            {children}
            {count !== undefined && (
                <span
                    className={`tabular-nums ${active ? 'text-motriks-deep/70' : 'text-slate-500'}`}
                >
                    {count}
                </span>
            )}
        </button>
    );
}

export default function PersonnelIndex({
    staff,
    filters,
    counts,
    roles,
}: Props) {
    // Supprimer ou désactiver un compte : le gérant seul
    const { manageCompany } = usePage().props.auth.can;
    // Fenêtre de création : montée uniquement quand elle est visible (le formulaire repart de zéro à chaque ouverture).
    const [creating, setCreating] = useState(false);
    const closeCreate = useCallback(() => setCreating(false), []);

    // Bouton « ajouter un membre » : ouvre la fenêtre si les rôles sont fournis, sinon l'ancienne page.
    const newButton = (label: string) =>
        roles ? (
            <ActionButton type="button" onClick={() => setCreating(true)}>
                <span className="inline-flex items-center gap-2">
                    <Plus className="size-4" />
                    {label}
                </span>
            </ActionButton>
        ) : (
            <ActionLink href={personnelCreate().url} icon={<Plus />}>
                {label}
            </ActionLink>
        );

    // Filtres gardés dans l'URL et appliqués par le serveur : « Tous » et le tri par nom sont les valeurs par défaut
    const list = useListQuery(personnelIndex().url, {
        ...filters,
        tri: filters.tri === 'name' ? null : filters.tri,
    });
    const role: RoleFilter = filters.role ?? 'all';
    const status: StatusFilter = filters.statut ?? 'all';
    const onSiteOnly = filters.en_poste;
    const sort: SortKey = filters.tri;
    const setRole = (value: RoleFilter) =>
        list.apply({ role: value === 'all' ? null : value });
    const setStatus = (value: StatusFilter) =>
        list.apply({ statut: value === 'all' ? null : value });
    const setSort = (value: SortKey) =>
        list.apply({ tri: value === 'name' ? null : value });

    const { ask, dialog } = useDeleteDialog<StaffListItem>({
        getUrl: (m) => personnelDestroy({ personnel: m.uuid }).url,
        getTitle: (m) => `Supprimer « ${m.name} » ?`,
        getDescription: () =>
            'Ce membre ne pourra plus se connecter. Ses visites et affectations passées restent consultables.',
        getSuccessMessage: (m) => `${m.name} a été supprimé.`,
        confirmLabel: 'Supprimer',
        icon: Trash2,
    });

    // Compteurs sur toute l'équipe visible, pas seulement la page affichée
    const total = counts.all;
    const hostesses = counts.field_agent;
    const supervisors = counts.supervisor;
    const onSite = counts.on_site;

    const roleCounts: Record<RoleFilter, number> = {
        all: total,
        field_agent: hostesses,
        supervisor: supervisors,
        commercial: counts.commercial ?? 0,
        accountant: counts.accountant,
        company_admin: counts.company_admin ?? 0,
    };
    const statusCounts: Record<StatusFilter, number> = {
        all: total,
        active: counts.active,
        suspended: counts.suspended,
    };

    const hasFilters =
        list.search.trim() !== '' ||
        role !== 'all' ||
        status !== 'all' ||
        onSiteOnly;

    // Le tri n'est pas un filtre : il reste tel quel
    const resetFilters = () =>
        list.reset({ role: null, statut: null, en_poste: null });

    // Page déjà filtrée et triée par le serveur
    const visible = staff.data;

    return (
        <>
            <Head title="Personnel" />

            <Page
                title="Personnel"
                description="Les membres de votre équipe terrain."
                actions={newButton('Ajouter un membre')}
            >
                {total === 0 ? (
                    <Panel>
                        <EmptyState
                            icon={Users}
                            title="Aucun membre pour l'instant"
                            description="Ajoutez vos superviseurs, hôtesses et comptables."
                            action={newButton('Ajouter un membre')}
                        />
                    </Panel>
                ) : (
                    <div className="flex flex-col gap-6">
                        <MetricStrip
                            items={[
                                { label: 'Total', value: total },
                                { label: 'Hôtesses', value: hostesses },
                                { label: 'Superviseurs', value: supervisors },
                                {
                                    label: 'En poste',
                                    value: onSite,
                                    live: onSite > 0,
                                },
                            ]}
                        />

                        {/* Recherche, tri et filtres. Sur téléphone : recherche pleine largeur, chaque groupe
                            de filtres défile sur une ligne, et le tri se range à droite du compteur. */}
                        <div className="flex flex-wrap items-center gap-3">
                            <div className="order-1 w-full sm:max-w-sm sm:flex-1">
                                <TextInput
                                    icon={Search}
                                    type="search"
                                    value={list.search}
                                    onChange={(e) =>
                                        list.setSearch(e.target.value)
                                    }
                                    placeholder="Rechercher un nom ou un téléphone"
                                    aria-label="Rechercher un membre"
                                />
                            </div>

                            <label className="relative order-5 ml-auto flex shrink-0 items-center sm:order-2">
                                <ArrowUpDown className="pointer-events-none absolute left-3 size-4 text-slate-400" />
                                <select
                                    value={sort}
                                    onChange={(e) =>
                                        setSort(e.target.value as SortKey)
                                    }
                                    aria-label="Trier les membres"
                                    className="h-10 rounded-xl border border-slate-200 bg-white pr-8 pl-9 text-sm text-slate-700 focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none"
                                >
                                    <option value="name">Nom (A–Z)</option>
                                    <option value="visits">
                                        Plus de visites
                                    </option>
                                </select>
                            </label>

                            <div className="order-3 flex w-full flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:gap-x-5 sm:gap-y-2">
                                <div
                                    className={chipRow}
                                    role="group"
                                    aria-label="Filtrer par rôle"
                                >
                                    {roleFilters
                                        // Co-gérants : filtre utile seulement s'il y en a (et pour le gérant)
                                        .filter(
                                            (f) =>
                                                f.value !== 'company_admin' ||
                                                roleCounts.company_admin > 0,
                                        )
                                        .map((f) => (
                                            <Chip
                                                key={f.value}
                                                active={role === f.value}
                                                onClick={() => setRole(f.value)}
                                                count={roleCounts[f.value]}
                                            >
                                                {f.label}
                                            </Chip>
                                        ))}
                                </div>

                                <span
                                    className="hidden h-5 w-px bg-slate-200 lg:block"
                                    aria-hidden
                                />

                                {/* Sur téléphone : statuts et « En poste » sur une seule ligne défilante */}
                                <div className={cn(chipRow, 'sm:contents')}>
                                    <div
                                        className="flex shrink-0 items-center gap-2 sm:flex-wrap"
                                        role="group"
                                        aria-label="Filtrer par statut"
                                    >
                                        {statusFilters.map((f) => (
                                            <Chip
                                                key={f.value}
                                                active={status === f.value}
                                                onClick={() =>
                                                    setStatus(f.value)
                                                }
                                                count={statusCounts[f.value]}
                                            >
                                                {f.label}
                                            </Chip>
                                        ))}
                                    </div>

                                    <span
                                        className="h-5 w-px shrink-0 bg-slate-200 sm:hidden lg:block"
                                        aria-hidden
                                    />

                                    <Chip
                                        active={onSiteOnly}
                                        onClick={() =>
                                            list.apply({
                                                en_poste: onSiteOnly
                                                    ? null
                                                    : true,
                                            })
                                        }
                                        count={onSite}
                                    >
                                        <MapPin className="size-3.5" />
                                        En poste
                                    </Chip>

                                    {hasFilters && (
                                        <button
                                            type="button"
                                            onClick={resetFilters}
                                            className="inline-flex shrink-0 items-center gap-1 rounded-full px-2 py-1.5 text-xs font-medium whitespace-nowrap text-slate-500 transition-colors hover:text-slate-800 focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none"
                                        >
                                            <X className="size-3.5" />
                                            Réinitialiser
                                        </button>
                                    )}
                                </div>
                            </div>

                            <p
                                className="order-4 min-w-0 text-sm text-slate-500 sm:basis-full"
                                aria-live="polite"
                            >
                                {staff.total} membre
                                {staff.total > 1 ? 's' : ''}
                                {hasFilters && ` sur ${total}`}
                            </p>
                        </div>

                        {visible.length === 0 ? (
                            <Panel>
                                <EmptyState
                                    icon={Search}
                                    title="Aucun résultat"
                                    description="Aucun membre ne correspond à vos filtres."
                                    action={
                                        <button
                                            type="button"
                                            onClick={resetFilters}
                                            className="rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 transition-colors hover:bg-slate-50 focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none"
                                        >
                                            Réinitialiser les filtres
                                        </button>
                                    }
                                />
                            </Panel>
                        ) : (
                            <ul className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                                {visible.map((member) => (
                                    <MemberCard
                                        key={member.id}
                                        member={member}
                                        onDelete={
                                            manageCompany
                                                ? () => ask(member)
                                                : undefined
                                        }
                                    />
                                ))}
                            </ul>
                        )}

                        {staff.last_page > 1 && (
                            <Pagination page={staff} className="px-0 py-0" />
                        )}
                    </div>
                )}
            </Page>

            {creating && roles && (
                <CreateMemberModal roles={roles} onClose={closeCreate} />
            )}

            {dialog}
        </>
    );
}

/** +237673390280 → +237 673 39 02 80 (lecture plus facile) ; les autres formats restent tels quels. */
function prettyPhone(phone: string) {
    const m = /^\+237(\d{3})(\d{2})(\d{2})(\d{2})$/.exec(
        phone.replace(/\s/g, ''),
    );
    return m ? `+237 ${m[1]} ${m[2]} ${m[3]} ${m[4]}` : phone;
}

/** Carte compacte : toute la carte ouvre la fiche ; Modifier / Supprimer sont dans le menu « ⋯ ». */
function MemberCard({
    member,
    onDelete,
}: {
    member: StaffListItem;
    onDelete?: () => void;
}) {
    const showUrl = personnelShow({ personnel: member.uuid }).url;
    const suspended = member.status === 'suspended';
    const onSite = !!member.on_site_now;

    return (
        <li className="group relative">
            <Link
                href={showUrl}
                className="flex h-full flex-col rounded-2xl border border-slate-200/80 bg-white shadow-xs transition-[border-color,box-shadow,transform] duration-200 hover:-translate-y-px hover:border-slate-300 hover:shadow-md hover:shadow-slate-900/5 focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none"
            >
                <div className="flex items-center gap-3 p-4 pr-12">
                    <span
                        className={cn(
                            'relative flex size-10 shrink-0 items-center justify-center rounded-full text-[13px] font-semibold ring-1 ring-inset',
                            avatarTone[member.role] ?? avatarTone.accountant,
                            suspended && 'opacity-50 grayscale',
                        )}
                    >
                        {initials(member.name)}
                        {onSite && (
                            <span
                                className="absolute -right-0.5 -bottom-0.5 flex size-3"
                                aria-hidden
                            >
                                <span className="absolute inline-flex size-full animate-ping rounded-full bg-green-500 opacity-60 motion-reduce:animate-none" />
                                <span className="relative inline-flex size-3 rounded-full bg-green-500 ring-2 ring-white" />
                            </span>
                        )}
                    </span>

                    <div className="min-w-0 flex-1">
                        <div className="flex min-w-0 items-center gap-2">
                            <h3 className="truncate text-[15px] font-semibold text-ink transition-colors group-hover:text-motriks-deep">
                                {member.name}
                            </h3>
                            {suspended && (
                                <StatusBadge tone="warning">
                                    {member.status_label}
                                </StatusBadge>
                            )}
                            {member.password_help && (
                                <StatusBadge tone="danger">
                                    Mot de passe oublié
                                </StatusBadge>
                            )}
                        </div>
                        <p className="mt-0.5 flex min-w-0 items-center gap-1.5 text-[13px] text-slate-500">
                            <span
                                className={cn(
                                    'shrink-0 font-medium',
                                    roleText[member.role] ?? 'text-slate-600',
                                )}
                            >
                                {roleShort[member.role] ?? member.role_label}
                            </span>
                            {member.phone && (
                                <>
                                    <span
                                        aria-hidden
                                        className="text-slate-300"
                                    >
                                        ·
                                    </span>
                                    <span className="truncate tabular-nums">
                                        {prettyPhone(member.phone)}
                                    </span>
                                </>
                            )}
                        </p>
                    </div>
                </div>

                <div className="mt-auto flex items-center justify-between gap-3 border-t border-slate-100 px-4 py-2.5 text-xs">
                    <span
                        className={cn(
                            'flex min-w-0 items-center gap-1.5',
                            onSite
                                ? 'font-medium text-motriks-deep'
                                : 'text-slate-500',
                        )}
                    >
                        <MapPin className="size-3.5 shrink-0" />
                        <span className="truncate">
                            {onSite ? member.on_site_now : 'Hors poste'}
                        </span>
                    </span>
                    <span className="shrink-0 text-slate-500 tabular-nums">
                        <span className="font-semibold text-ink">
                            {member.visits_count}
                        </span>{' '}
                        visite{member.visits_count > 1 ? 's' : ''}
                    </span>
                </div>
            </Link>

            {/* Actions : hors du lien (pas de bouton dans un lien) */}
            <div className="absolute top-3 right-3">
                <DropdownMenu modal={false}>
                    <DropdownMenuTrigger asChild>
                        <button
                            type="button"
                            aria-label={`Actions pour ${member.name}`}
                            className="flex size-11 items-center justify-center rounded-lg text-slate-500 transition-colors hover:bg-slate-100 hover:text-ink focus-visible:ring-2 focus-visible:ring-motriks focus-visible:outline-none data-[state=open]:bg-slate-100 data-[state=open]:text-ink sm:size-8"
                        >
                            <MoreHorizontal className="size-[18px]" />
                        </button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        align="end"
                        className="w-44 rounded-xl p-1"
                    >
                        <DropdownMenuItem
                            asChild
                            className="cursor-pointer rounded-lg"
                        >
                            <Link href={showUrl}>
                                <Eye className="size-4" />
                                Voir la fiche
                            </Link>
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            asChild
                            className="cursor-pointer rounded-lg"
                        >
                            <Link href={`${showUrl}?modifier=1`}>
                                <Pencil className="size-4" />
                                Modifier
                            </Link>
                        </DropdownMenuItem>
                        {onDelete && (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem
                                    onSelect={onDelete}
                                    className="cursor-pointer rounded-lg text-red-600 focus:bg-red-50 focus:text-red-600 [&_svg]:text-red-500"
                                >
                                    <Trash2 className="size-4" />
                                    Supprimer
                                </DropdownMenuItem>
                            </>
                        )}
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </li>
    );
}

PersonnelIndex.layout = {
    breadcrumbs: [
        { title: 'Tableau de bord', href: dashboard() },
        { title: 'Personnel', href: personnelIndex() },
    ],
};
