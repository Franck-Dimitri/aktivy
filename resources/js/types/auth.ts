export type Role =
    | 'super_admin'
    | 'company_admin'
    | 'supervisor'
    | 'field_agent'
    | 'commercial'
    | 'accountant';

export type User = {
    id: number;
    company_id: number | null;
    role: Role;
    name: string;
    email: string | null;
    phone: string | null;
    must_change_password: boolean;
    avatar?: string;
    email_verified_at: string | null;
    /* @chisel-2fa */
    two_factor_enabled?: boolean;
    /* @end-chisel-2fa */
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type Company = {
    id: number;
    name: string;
    logo_path: string | null;
    primary_color: string | null;
    status: string | null;
};

export type Auth = {
    user: User;
    /** Tableau de bord du rôle (null si personne n’est connecté). */
    home?: string | null;
    company: Company | null;
    can: {
        /** Gérant : suppression de sites, événements, export. */
        manageCompany: boolean;
        /** Gérant ou superviseur : équipe, sites, catalogue, affectations, objectifs. */
        manageTeam: boolean;
    };
    /** Hôtesse ou superviseur rattaché à aucun point de vente. */
    noSite: boolean;
    /** Forfait en vigueur de l'entreprise. */
    plan: { key: string; label: string } | null;
    /** Fonctions comprises dans le forfait (modules internes). */
    modules: string[];
    /** Fonctions non comprises, avec le forfait (nom court) qui les débloque. */
    lockedModules?: Record<string, string>;
    /** Notifications non lues (cloche). */
    unreadNotifications: number;
    /** Super administrateur connecté « en tant que » ce compte. */
    impersonator: { id: number; name: string } | null;
};

/* @chisel-passkeys */
export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};
/* @end-chisel-passkeys */

/* @chisel-2fa */
export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};
/* @end-chisel-2fa */
