# Confirm it's you before creating lasting access

**Goal:** someone using a hijacked session can't leave behind access that still works after the owner changes their password.

**Status:** built 2026-12-23 on `fix/confirm-password-for-access`. Follows PR 117 (a password change signs out the other sessions).

**Owner decisions (2026-12-23)**
- Signing in counts as confirming, and a confirmation lasts **two hours**. The first draft said ten minutes and didn't count signing in; the owner found that annoying for the first week, when people set up agents, invitations and webhooks all day. To be tried and changed later if needed.
- Built for all four areas below, as the plan recommended, not only agent tokens and invitations.
- Project roles, groups and custom agent roles ask too (PR 118 review). The first version left them out because they only concern people already in the workspace, but such a person could promote themselves from an Admin's session.

## How it works

1. A route marked `confirm-access` (`App\Http\Middleware\ConfirmAccess`) needs `auth.password_confirmed_at` in the session to be at most `auth.password_timeout` seconds old (`AUTH_PASSWORD_TIMEOUT`, default 7200).
2. That time is set by a sign-in (the `Login` listener in `AppServiceProvider`: password, two-factor, Google, GitHub, registration), by `POST /confirm-password`, and by linking or re-using one's own Google or GitHub account while signed in. A "remember me" visit doesn't set it.
3. Too old: nothing is saved. The web goes back with the form error `confirm_access` and the flash `confirmAccess: {hasPassword, providers}`; JSON gets 423.
4. `ConfirmAccessDialog` opens on that flash, on top of the form, which keeps its content. The person enters the password and does it again (a dropdown shows the saved value until then). It is mounted in `AuthenticatedLayout` and on the OAuth consent page. While it is open it keeps the focus: a confirm that was open underneath closes a moment later and would hand the focus to the page.
5. Wrong passwords use `App\Rules\CurrentPassword`: five a minute per person, across every form.
6. Someone with no password confirms through a linked provider. That leaves the page and lands on the profile.

## What asks

| Area | Routes |
|---|---|
| Agents | `agents.store`, `agents.update`, `agents.resume`, `agents.regenerate`, `passport.authorizations.approve`, `settings.agent-policy.update`, `agents.roles.store`, `agents.roles.update`, `agents.roles.apply` |
| People | `settings.invitations.store`, `settings.invitations.resend`, `projects.invitations.store`, `settings.members.update`, `settings.members.reactivate`, `projects.members.update`, `groups.members.store`, `projects.groups.store`, `projects.groups.update` |
| Webhooks | `projects.webhooks.store`, `projects.webhooks.update`, `projects.webhooks.rotate` |
| AI provider | `settings.ai.update` |

## What doesn't, and why

- **Taking access away** (pause, revoke, remove, deactivate, delete): must stay quick in an emergency. Switching a webhook off, lowering a role or turning all agents off in the agent policy shares a route with the opposite, so those ask.
- **Creating or renaming a group:** an empty group or a name gives nobody anything. Putting people in it or giving it a project role asks.
- **Sign-in and security settings:** they can weaken a rule, but give no person, token or address access.
- **Linking Google or GitHub:** needs the person's own verified email, and changing the email needs the password.
- **GitHub repository connections:** they only bring data in.
- **API and MCP:** agents can't invite people, make agents or change these settings (A-D2).

## Changing it later

- **How long it lasts:** `AUTH_PASSWORD_TIMEOUT` in seconds. No code change.
- **Signing in should not count:** remove the `Login` listener marked ConfirmAccess in `AppServiceProvider`.
- **A new route that creates lasting access:** add `->middleware('confirm-access')` and its name to `CONFIRM_ROUTES` in `tests/Feature/Security/ConfirmAccessTest.php`. A second test fails when a new write route for settings, people, agents, webhooks, GitHub or the account is on neither that list nor `NO_CONFIRM_ROUTES` (which says why each one doesn't ask). It finds them by words in the address, so a sensitive route elsewhere still needs a person to notice.
- **Tests:** `actingAs()` counts as a fresh sign-in (`tests/TestCase.php`). For an old session add `->withSession(['auth.password_confirmed_at' => 0])`.

## Known limits

- A session hijacked within two hours of a sign-in or confirmation isn't asked. This is the price of the longer window.
- Access made before this shipped keeps working: look through agents, webhooks and pending invitations once.
- On an unlocked computer, Google or GitHub may confirm without asking anything, because that browser is already signed in there. Someone who only copied the session can't do this.
- A refused invitation still counts towards the hourly invitation limit.
