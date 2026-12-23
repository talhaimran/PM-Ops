# Confirm it's you before creating lasting access

**Goal:** someone using a hijacked session can't leave behind access that still works after the owner changes their password.

**Status:** built 2026-12-23 on `fix/confirm-password-for-access`. Follows PR 117 (a password change signs out the other sessions).

**Owner decisions (2026-12-23)**
- Signing in counts as confirming, and a confirmation lasts **two hours**. The first draft said ten minutes and didn't count signing in; the owner found that annoying for the first week, when people set up agents, invitations and webhooks all day. To be tried and changed later if needed.
- Built for all four areas below, as the plan recommended, not only agent tokens and invitations.

## How it works

1. A route marked `confirm-access` (`App\Http\Middleware\ConfirmAccess`) needs `auth.password_confirmed_at` in the session to be at most `auth.password_timeout` seconds old (`AUTH_PASSWORD_TIMEOUT`, default 7200).
2. That time is set by a sign-in (the `Login` listener in `AppServiceProvider`: password, two-factor, Google, GitHub, registration), by `POST /confirm-password`, and by linking or re-using one's own Google or GitHub account while signed in. A "remember me" visit doesn't set it.
3. Too old: nothing is saved. The web goes back with the form error `confirm_access` and the flash `confirmAccess: {hasPassword, providers}`; JSON gets 423.
4. `ConfirmAccessDialog` opens on that flash, on top of the form, which keeps its content. The person enters the password and presses the original button again. It is mounted in `AuthenticatedLayout` and on the OAuth consent page. While it is open it keeps the focus: a confirm that was open underneath closes a moment later and would hand the focus to the page.
5. Wrong passwords use `App\Rules\CurrentPassword`: five a minute per person, across every form.
6. Someone with no password confirms through a linked provider. That leaves the page and lands on the profile.

## What asks

| Area | Routes |
|---|---|
| Agents | `agents.store`, `agents.update`, `agents.resume`, `agents.regenerate`, `passport.authorizations.approve`, `settings.agent-policy.update` |
| People | `settings.invitations.store`, `settings.invitations.resend`, `projects.invitations.store`, `settings.members.update`, `settings.members.reactivate` |
| Webhooks | `projects.webhooks.store`, `projects.webhooks.update`, `projects.webhooks.rotate` |
| AI provider | `settings.ai.update` |

## What doesn't, and why

- **Taking access away** (pause, revoke, remove, deactivate, delete): must stay quick in an emergency. Switching a webhook off, lowering a role or turning all agents off in the agent policy shares a route with the opposite, so those ask.
- **Project roles and groups:** only people already in the workspace.
- **Linking Google or GitHub:** needs the person's own verified email, and changing the email needs the password.
- **GitHub repository connections:** they only bring data in.
- **API and MCP:** agents can't invite people, make agents or change these settings (A-D2).

## Changing it later

- **How long it lasts:** `AUTH_PASSWORD_TIMEOUT` in seconds. No code change.
- **Signing in should not count:** remove the `Login` listener marked ConfirmAccess in `AppServiceProvider`.
- **A new route that creates lasting access:** add `->middleware('confirm-access')` and its name to `CONFIRM_ROUTES` in `tests/Feature/Security/ConfirmAccessTest.php`. That test fails when the two lists differ, but it can't know about a new route nobody marked.
- **Tests:** `actingAs()` counts as a fresh sign-in (`tests/TestCase.php`). For an old session add `->withSession(['auth.password_confirmed_at' => 0])`.

## Known limits

- A session hijacked within two hours of a sign-in or confirmation isn't asked. This is the price of the longer window.
- Access made before this shipped keeps working: look through agents, webhooks and pending invitations once.
- On an unlocked computer, Google or GitHub may confirm without asking anything, because that browser is already signed in there. Someone who only copied the session can't do this.
- A refused invitation still counts towards the hourly invitation limit.
