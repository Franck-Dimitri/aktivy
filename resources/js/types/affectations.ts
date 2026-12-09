export type AffectationStatus = 'active' | 'completed' | 'cancelled';

export type AffectationListItem = {
    id: number;
    uuid: string;
    agent_id: number;
    agent_uuid: string;
    agent_name: string;
    agent_role: string;
    agent_phone: string | null;
    site_id: number;
    site_uuid: string;
    site_name: string;
    site_city: string;
    site_type: string;
    starts_on: string;
    ends_on: string | null;
    slot_start: string | null;
    slot_end: string | null;
    status: AffectationStatus;
    status_label: string;
    is_current: boolean;
    notes?: string | null;
    /** La fiche du membre est ouverte à l'utilisateur connecté */
    agent_can_open: boolean;
    /** L'utilisateur peut modifier ou supprimer cette affectation */
    can_edit: boolean;
};

export type AffectationStats = {
    total: number;
    active: number;
    current: number;
    completed: number;
};

export type AffectationFormData = {
    site_id: number | '';
    user_id: number | '';
    starts_on: string;
    ends_on: string;
    slot_start: string;
    slot_end: string;
    notes: string;
    status?: string;
};

export type AffectationSelectOption = {
    value: number;
    label: string;
    /** Rôle du membre (« supervisor », « field_agent ») : un superviseur peut avoir plusieurs sites. */
    role?: string;
    role_label?: string;
    phone?: string | null;
};
