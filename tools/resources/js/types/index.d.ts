import { InertiaLinkProps } from '@inertiajs/react';
import { LucideIcon } from 'lucide-react';

export interface Auth {
    user: User;
    permisos?: Record<
        string,
        { ver: boolean; crear: boolean; editar: boolean; borrar: boolean }
    >;
    // Opciones de la cuenta que el rol puede usar (Gestor de Permisos (menú de usuario)):
    // perfil, password, two-factor, eliminar-cuenta.
    menuUsuario?: Record<string, boolean>;
    // Sede en la que trabaja la sesión (la de la opción por la que ingresó)
    // y las que el rol tiene habilitadas. Null sin sesión.
    sede?: {
        clave: 'cali' | 'cartago';
        nombre: string;
        permitidas: string[];
    } | null;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavGroup {
    title: string;
    items: NavItem[];
}

export interface NavItem {
    title: string;
    href?: NonNullable<InertiaLinkProps['href']>;
    icon?: LucideIcon | null;
    isActive?: boolean;
    items?: NavItem[];
    roles?: string[];
}

export interface SharedData {
    name: string;
    quote: { message: string; author: string };
    auth: Auth;
    flash: {
        success?: string | null;
        error?: string | null;
        createdEspecialidad?: { id: number; Nombre: string } | null;
        casoRadicado?: number | string | null;
    };
    // Falta asociar este navegador a su equipo (Seguimiento).
    identificarEquipo?: boolean;
    sidebarOpen: boolean;
    [key: string]: unknown;
}

export interface User {
    id: number;
    name: string;
    email: string;
    rol: string;
    avatar?: string;
    email_verified_at: string | null;
    two_factor_enabled?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown; // This allows for additional properties...
}
