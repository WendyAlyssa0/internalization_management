<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!function_exists('adminCurrentRole')) {
    function adminCurrentRole(): string
    {
        $role = strtolower(trim((string)($_SESSION['user_role'] ?? $_SESSION['role'] ?? '')));
        return str_replace('_', ' ', $role);
    }
}

if (!function_exists('isSuperAdmin')) {
    function isSuperAdmin(): bool
    {
        return in_array(adminCurrentRole(), ['super admin', 'sa'], true);
    }
}

if (!function_exists('isAdmin')) {
    function isAdmin(): bool
    {
        return in_array(adminCurrentRole(), ['admin', 'ad'], true);
    }
}

if (!function_exists('isApprover')) {
    function isApprover(): bool
    {
        return in_array(adminCurrentRole(), ['approving official', 'bor secretary'], true);
    }
}

if (!function_exists('canManageSystem')) {
    function canManageSystem(): bool
    {
        return isAdmin() || isSuperAdmin();
    }
}

if (!function_exists('canManagePrograms')) {
    function canManagePrograms(): bool
    {
        return canManageSystem() || in_array(adminCurrentRole(), ['campus coordinator', 'ovplia staff'], true);
    }
}

if (!function_exists('canManagePartners')) {
    function canManagePartners(): bool
    {
        return canManagePrograms();
    }
}

if (!function_exists('canManageActivities')) {
    function canManageActivities(): bool
    {
        return canManagePrograms();
    }
}

if (!function_exists('canManageAnnouncements')) {
    function canManageAnnouncements(): bool
    {
        return canManagePrograms();
    }
}

/* =====================================================================
   ADMIN vs SUPER ADMIN
   Super Admin: full control (accounts of staff, settings, audit trail, final decisions).
   Admin:       the daily work (programs, partners, documents, mobility, website, applicants).
   To change who may do something, change it here. The menu, the pages and the save
   requests all use these functions.
===================================================================== */

/* Create, edit or delete staff accounts and choose a person's role */
if (!function_exists('canManageStaffAccounts')) {
    function canManageStaffAccounts(): bool
    {
        return isSuperAdmin();
    }
}

/* May this user edit the account of someone with $targetRole? An admin may also edit their own. */
if (!function_exists('canManageAccount')) {
    function canManageAccount(string $targetRole, bool $isSelf = false): bool
    {
        $targetRole = str_replace('_', ' ', strtolower(trim($targetRole)));
        return canManageStaffAccounts() || $targetRole === 'applicant' || ($isSelf && isAdmin());
    }
}

/* Settings page */
if (!function_exists('canManageSettings')) {
    function canManageSettings(): bool
    {
        return isSuperAdmin();
    }
}

/* Audit Trail page */
if (!function_exists('canViewAuditTrail')) {
    function canViewAuditTrail(): bool
    {
        return isSuperAdmin();
    }
}

/* Final approve / reject of an application (approving officials too) */
if (!function_exists('canDecideApplications')) {
    function canDecideApplications(): bool
    {
        return isApprover() || isSuperAdmin();
    }
}

/* Permanently delete an application */
if (!function_exists('canDeleteApplications')) {
    function canDeleteApplications(): bool
    {
        return isSuperAdmin();
    }
}

/* Dashboard pages only a Super Admin may open: page => name */
if (!function_exists('superAdminPages')) {
    function superAdminPages(): array
    {
        return array_filter([
            'settings'    => canManageSettings() ? '' : 'Settings',
            'audit_trail' => canViewAuditTrail() ? '' : 'Audit Trail',
        ]);
    }
}

/* "Who can do what" list on the User Accounts page: [task, Admin, Super Admin] */
if (!function_exists('adminRoleGuide')) {
    function adminRoleGuide(): array
    {
        return [
            ['Programs, partners and requirements', true, true],
            ['Check documents and requirements', true, true],
            ['Mobility, travel and post-program', true, true],
            ['Announcements and website content', true, true],
            ['Applicant accounts', true, true],
            ['Approve or reject applications', false, true],
            ['Delete applications', false, true],
            ['Staff accounts and roles', false, true],
            ['Settings', false, true],
            ['Audit trail', false, true],
        ];
    }
}
