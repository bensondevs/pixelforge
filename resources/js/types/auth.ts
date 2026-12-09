export type User = {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    two_factor_enabled?: boolean;
    /**
     * Mirrors the `is_admin` column, and has to be named: the index signature below would otherwise
     * make it `unknown`, which a template cannot put in a condition. `Gate::before()` is what it
     * describes - the sidebar offers the report row on the strength of this and nothing else.
     */
    is_admin?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type Auth = {
    user: User;
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorConfigContent = {
    title: string;
    description: string;
    buttonText: string;
};
