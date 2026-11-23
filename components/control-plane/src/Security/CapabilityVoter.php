<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Project;
use App\Entity\ProjectOwned;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/** Attribute = capability. Subject = project (or something owned by one); no subject = platform-wide. */
final class CapabilityVoter extends Voter
{
    protected function supports(string $attribute, mixed $subject): bool
    {
        return Capabilities::isKnown($attribute);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }
        $project = match (true) {
            $subject instanceof Project => $subject,
            $subject instanceof ProjectOwned => $subject->getProject(),
            default => null,
        };

        return $user->isGranted($attribute, $project);
    }
}
