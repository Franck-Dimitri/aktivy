import { router } from '@inertiajs/react';
import { Trash2, type LucideIcon } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { toast } from 'sonner';
import { ActionButton } from '@/components/page/buttons';
import { Input } from '@/components/ui/input';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { cn } from '@/lib/utils';

type ConfirmDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description: ReactNode;
    confirmLabel?: string;
    loading?: boolean;
    icon?: LucideIcon;
    tone?: 'danger' | 'primary';
    /** Si présent : le bouton reste grisé tant que ce texte n'est pas retapé (suppressions lourdes). */
    confirmText?: string | null;
    onConfirm: (typed: string) => void;
};

/** Majuscules, accents et espaces en trop ne comptent pas : même règle que côté serveur. */
const normalize = (v: string) =>
    v
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/\s+/g, ' ')
        .trim()
        .toLowerCase();

/**
 * Remplace window.confirm() : boîte de dialogue propre, avec chargement sur le bouton de confirmation.
 * Le fond flouté et le style (filet, ombre, contour) viennent de <DialogContent> dans ui/dialog.tsx.
 */
export function ConfirmDialog({
    open,
    onOpenChange,
    title,
    description,
    confirmLabel = 'Supprimer',
    loading = false,
    icon: Icon = Trash2,
    tone = 'danger',
    confirmText = null,
    onConfirm,
}: ConfirmDialogProps) {
    const danger = tone === 'danger';
    const [typed, setTyped] = useState('');
    const blocked =
        !!confirmText && normalize(typed) !== normalize(confirmText);

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                if (loading) return;
                if (!next) setTyped('');
                onOpenChange(next);
            }}
        >
            <DialogContent
                accent={danger ? 'red' : 'green'}
                className={cn(
                    'gap-0 p-0 sm:max-w-md',
                    danger &&
                        'shadow-[0_24px_80px_-12px_rgba(220,38,38,0.22)] ring-red-600/15',
                )}
            >
                <div className="flex gap-4 p-5 sm:p-6">
                    <span
                        className={cn(
                            'flex size-11 shrink-0 items-center justify-center rounded-xl border',
                            danger
                                ? 'border-red-100 bg-red-50 text-red-600'
                                : 'border-green-200 bg-green-50 text-motriks-deep',
                        )}
                    >
                        <Icon className="size-5" />
                    </span>
                    <div className="min-w-0 pt-0.5">
                        <DialogTitle className="text-base font-semibold text-ink">
                            {title}
                        </DialogTitle>
                        <DialogDescription className="mt-1.5 text-sm leading-relaxed text-slate-500">
                            {description}
                        </DialogDescription>
                        {confirmText && (
                            <label className="mt-4 block text-sm text-slate-600">
                                Pour confirmer, tapez{' '}
                                <b className="text-ink">{confirmText}</b>
                                <Input
                                    className="mt-1.5"
                                    value={typed}
                                    autoComplete="off"
                                    onChange={(e) => setTyped(e.target.value)}
                                    onKeyDown={(e) =>
                                        e.key === 'Enter' &&
                                        !blocked &&
                                        !loading &&
                                        onConfirm(typed)
                                    }
                                />
                            </label>
                        )}
                    </div>
                </div>
                <div
                    className={cn(
                        'flex flex-col-reverse gap-2 border-t bg-white px-5 py-4 sm:flex-row sm:justify-end sm:px-6',
                        danger ? 'border-slate-100' : 'border-green-100',
                    )}
                >
                    <ActionButton
                        variant="secondary"
                        disabled={loading}
                        onClick={() => onOpenChange(false)}
                    >
                        Annuler
                    </ActionButton>
                    <ActionButton
                        variant={danger ? 'danger' : 'primary'}
                        loading={loading}
                        disabled={blocked}
                        onClick={() => onConfirm(typed)}
                    >
                        {confirmLabel}
                    </ActionButton>
                </div>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Suppression avec confirmation + toasts. Usage :
 *   const { ask, dialog } = useDeleteDialog<Item>({ ... });
 *   <button onClick={() => ask(item)} />  …  {dialog}
 */
export function useDeleteDialog<T>({
    getUrl,
    getTitle,
    getDescription,
    getSuccessMessage,
    confirmLabel = 'Supprimer',
    icon,
    getConfirmText,
}: {
    getUrl: (item: T) => string;
    getTitle: (item: T) => string;
    getDescription: (item: T) => ReactNode;
    getSuccessMessage: (item: T) => string;
    confirmLabel?: string;
    icon?: LucideIcon;
    /** Texte à retaper avant de confirmer (null : simple clic). Envoyé au serveur dans confirm_name. */
    getConfirmText?: (item: T) => string | null;
}) {
    const [open, setOpen] = useState(false);
    const [target, setTarget] = useState<T | null>(null);
    const [processing, setProcessing] = useState(false);

    const ask = (item: T) => {
        setTarget(item);
        setOpen(true);
    };

    const confirmText =
        target === null ? null : (getConfirmText?.(target) ?? null);

    const confirm = (typed: string) => {
        if (target === null) return;

        router.delete(getUrl(target), {
            data: confirmText ? { confirm_name: typed } : {},
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onSuccess: () => {
                toast.success(getSuccessMessage(target));
                setOpen(false);
            },
            onError: (errors) =>
                toast.error('Action impossible', {
                    // Le serveur explique pourquoi (ex. produit présent dans des rapports) : on l'affiche
                    description:
                        Object.values(errors)[0] ??
                        'Une erreur est survenue. Réessayez.',
                }),
            onFinish: () => setProcessing(false),
        });
    };

    const dialog =
        target === null ? null : (
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title={getTitle(target)}
                description={getDescription(target)}
                confirmLabel={confirmLabel}
                icon={icon}
                loading={processing}
                confirmText={confirmText}
                onConfirm={confirm}
            />
        );

    return { ask, dialog };
}
