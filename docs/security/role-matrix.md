# Role matrix

StudyLoop has two layers of roles:

- **Organization role** (`organization_user.role`): `admin` or `member`. Everyone who belongs to an organization is at least a member.
- **Cohort role** (`cohort_user.role`): `instructor`, `ta` (teaching assistant) or `learner`, per cohort. A person can be an instructor in one cohort and a learner in another.

Org admins do not need a cohort role to manage the organization's cohorts. Nothing is ever granted across organizations: an org admin of Harbor Tech has no rights in Northwind.

## What is enforced today

| Action | Org admin | Instructor (own cohort) | TA | Learner | Anyone in another org | Guest |
|---|---|---|---|---|---|---|
| See the organization in the switcher | ✅ | ✅ | ✅ | ✅ | — | — |
| Organization page (`/organizations/{slug}`) | ✅ | 403 | 403 | 403 | 403 | → sign in |
| "Organization" link in the navigation | ✅ | hidden | hidden | hidden | hidden | — |
| See the cohort on "My cohorts" | only if enrolled | ✅ | ✅ | ✅ | — | → sign in |
| Cohort invitations page | ✅ | ✅ | 403 | 403 | 403 | → sign in |
| Invite a learner or TA | ✅ | ✅ | 403 | 403 | 403 | → sign in |
| Invite an instructor | ✅ | 403 | 403 | 403 | 403 | → sign in |
| Withdraw an invitation | ✅ | ✅ | 403 | 403 | 403 | → sign in |
| Create or edit courses | ✅ | — | — | — | — | — |
| Item bank page (`/courses/{course}/items`, `CoursePolicy::viewItems`) | ✅ | ✅ (any cohort of the course) | ✅ read only | 403 | 403 | → sign in |
| Item editor (`/courses/{course}/items/create`, `…/{item}/edit`, `CoursePolicy::manageItems`) | ✅ | ✅ (any cohort of the course) | 403 | 403 | 403 | → sign in |
| AI draft workbench (`/courses/{course}/drafts`, `CoursePolicy::viewItems`) | ✅ | ✅ (any cohort of the course) | ✅ read only | 403 | 403 | → sign in |
| Request AI drafts, accept or reject a draft (`CoursePolicy::manageItems`) | ✅ | ✅ (any cohort of the course) | 403 | 403 | 403 | → sign in |
| Background jobs page (`/courses/{course}/jobs`, `CoursePolicy::viewMaterials`) | ✅ | ✅ (any cohort of the course) | ✅ | 403 | 403 | → sign in |
| Join the live draft channel (`presence-course.{course}.drafts`, `routes/channels.php`, `CoursePolicy::viewItems`) | ✅ | ✅ (any cohort of the course) | ✅ | 403 | 403 | 403 |
| Decks page (`/cohorts/{cohort}/decks`) | all decks + create | all decks + create | published versions only | published versions only | 403 | → sign in |
| Create a deck, deck builder, publish (`/cohorts/{cohort}/decks/{deck}`, `CohortPolicy::manageDecks`) | ✅ | ✅ | 403 | 403 | 403 | → sign in |
| Review session (`/cohorts/{cohort}/review`, `CohortPolicy::review`) | 403 | 403 | 403 | ✅ own cards only | 403 | → sign in |
| "Why?" explanation in a review session (`RequestExplanation`, `CohortPolicy::review`) | 403 | 403 | 403 | ✅ cards they have answered | 403 | → sign in |
| Dispute a card in a review session (`OpenDispute`, `CohortPolicy::dispute`) | 403 | 403 | 403 | ✅ cards they have answered, once per item version | 403 | → sign in |
| Dispute queue + decisions (`/cohorts/{cohort}/disputes`, `ResolveDispute`, `CohortPolicy::resolveDisputes`) | ✅ | ✅ | ✅ | 403 | 403 | → sign in |
| Cohort analytics (`/cohorts/{cohort}/analytics`, `CohortPolicy::viewAnalytics`) | ✅ aggregates only | ✅ aggregates only | ✅ aggregates only | 403 | 403 | → sign in |

"—" means there is no screen for it yet; the policy method already says no. Policies live in `app/Policies`; the matrix is checked over HTTP in `tests/Feature/Orgs/AccessMatrixTest.php` (items and decks also in `tests/Feature/Items/ItemEditorTest.php` and `DeckBuilderTest.php`, review sessions in `tests/Feature/Reviews/ReviewSessionTest.php`, explanations in `tests/Feature/Explanations/ExplanationTest.php`, disputes in `tests/Feature/Disputes/DisputeTest.php`, analytics in `tests/Feature/Analytics/CohortAnalyticsTest.php`, AI drafts in `tests/Feature/Drafts/DraftWorkbenchTest.php`, the live draft channel in `tests/Feature/Drafts/LiveDraftUpdatesTest.php`, the background jobs page in `tests/Feature/Ops/CourseJobsTest.php`) and at policy level in `tests/Feature/Orgs/RolePoliciesTest.php`.

## Rules behind the matrix

1. **Every page asks its policy.** Controllers call `Gate::authorize(...)` before loading anything else; Blade uses `@can` with the same ability, and the navigation (`App\Support\Navigation`) only lists links whose policy passes. Hiding a link is never the protection — the 403 is.
2. **Instructors cannot create instructors.** `CohortRole::invitableByInstructors()` is TA and learner only; a hand-crafted `role=instructor` request from an instructor is refused by `CohortPolicy::invite`.
3. **Invitations never change an existing role.** Accepting adds a membership and an enrollment only if they do not exist yet.
4. **The current organization is a preference, not a permission.** The switcher stores an id in the session, but `CurrentOrganization` only honours it while the user is still a member; any other id is ignored (dashboard) or refused with 403 (switcher).
5. **Unknown and forbidden look alike.** Switching to an organization that does not exist and to one you are not in both answer 403. An item or deck opened through another course's or cohort's URL answers 404 (scoped route bindings).
6. **Learners see snapshots, not the bank.** The decks page shows learners and TAs the latest published deck versions without answer keys; Livewire actions in the editor and builder re-check the policy on every call.
7. **Only learners have a schedule.** Review sessions are for the cohort's learners; staff (including org admins) get 403 and preview content on the decks page. Answers are graded server-side against the published snapshot the learner was shown, answer keys never reach the browser before an answer is checked, and every query is scoped to the signed-in learner and the cohort.

## Planned rows

These come with their modules and are listed in `docs/product/personas.md`: review suggestions (instructor), resolve disputes (instructor, TA), review due items and open disputes (learner), cohort analytics in aggregate (admin, instructor, TA).
