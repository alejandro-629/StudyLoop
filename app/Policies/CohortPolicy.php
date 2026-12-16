<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\CohortRole;
use App\Models\Cohort;
use App\Models\User;

/**
 * Cohort access. Org admins manage every cohort in their organization;
 * instructors manage their own cohorts; TAs and learners only see the
 * cohorts they belong to. Nothing crosses organizations.
 */
final class CohortPolicy
{
    public function view(User $user, Cohort $cohort): bool
    {
        return $user->cohortRole($cohort) !== null
            || $user->isOrganizationAdmin($cohort->organizationId());
    }

    public function manageInvitations(User $user, Cohort $cohort): bool
    {
        return $user->isOrganizationAdmin($cohort->organizationId())
            || $user->cohortRole($cohort) === CohortRole::Instructor;
    }

    /**
     * Invite someone with a specific role. Instructors may only invite TAs
     * and learners; only org admins can appoint instructors.
     */
    public function invite(User $user, Cohort $cohort, CohortRole $role): bool
    {
        if ($user->isOrganizationAdmin($cohort->organizationId())) {
            return true;
        }

        return $user->cohortRole($cohort) === CohortRole::Instructor
            && in_array($role, CohortRole::invitableByInstructors(), true);
    }

    /**
     * Create decks, choose their items and publish them. Only for the
     * cohort's instructors and org admins; TAs review but do not publish.
     */
    public function manageDecks(User $user, Cohort $cohort): bool
    {
        return $this->manageInvitations($user, $cohort);
    }

    /**
     * See the latest published deck versions (what learners study).
     */
    public function viewPublishedDecks(User $user, Cohort $cohort): bool
    {
        return $user->cohortRole($cohort) !== null
            || $user->isOrganizationAdmin($cohort->organizationId());
    }

    /**
     * Answer review cards. Only the cohort's learners have a schedule;
     * staff preview decks on the decks page instead.
     */
    public function review(User $user, Cohort $cohort): bool
    {
        return $user->cohortRole($cohort) === CohortRole::Learner;
    }

    /**
     * Dispute a card. Only learners have cards to dispute.
     */
    public function dispute(User $user, Cohort $cohort): bool
    {
        return $this->review($user, $cohort);
    }

    /**
     * Work the cohort's dispute queue and decide disputes: its TAs and
     * instructors, and org admins.
     */
    public function resolveDisputes(User $user, Cohort $cohort): bool
    {
        return $user->isOrganizationAdmin($cohort->organizationId())
            || in_array($user->cohortRole($cohort), [CohortRole::Instructor, CohortRole::TeachingAssistant], true);
    }

    /**
     * The cohort analytics dashboard: aggregate item statistics only, with
     * small groups suppressed. The cohort's TAs and instructors, and org
     * admins; never learners.
     */
    public function viewAnalytics(User $user, Cohort $cohort): bool
    {
        return $this->resolveDisputes($user, $cohort);
    }
}
