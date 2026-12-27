<?php

namespace App\Controller\Concern;

use App\Entity\User;

/**
 * Access rules for the service tracker (/services):
 * - only users of the main (admin) tenant
 * - only when the user's "services" module permission is enabled
 * Used by all /api/clients*, /api/service-periods*, /api/client-service-periods* endpoints.
 */
trait ServiceTrackerAccessTrait
{
    private function ensureUserIsActive(User $user): void
    {
        if (!$user->isActive()) {
            throw $this->createAccessDeniedException('User account is inactive');
        }
    }

    private function ensureServiceTrackerAccess(?User $user): void
    {
        if (!$user) {
            throw $this->createAccessDeniedException('Authentication required');
        }
        $tenant = $user->getTenant();
        if (!$tenant || !$tenant->isAdmin()) {
            throw $this->createAccessDeniedException('The service tracker is available only in the main tenant');
        }
        if (!$user->hasPermission('services')) {
            throw $this->createAccessDeniedException('You do not have access to the service tracker');
        }
    }
}
