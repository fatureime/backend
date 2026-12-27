<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Grants per-module access based on the user's permissions JSON.
 * Attribute MODULE_<NAME> maps to permissions.<name-lowercase>, e.g.
 * #[IsGranted('MODULE_INVOICES')] checks permissions.invoices === true.
 */
class ModuleAccessVoter extends Voter
{
    protected function supports(string $attribute, mixed $subject): bool
    {
        return str_starts_with($attribute, 'MODULE_') && strtoupper($attribute) === $attribute;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        $module = strtolower(substr($attribute, strlen('MODULE_')));
        $permissions = $user->getPermissions() ?? [];

        return ($permissions[$module] ?? false) === true;
    }
}
