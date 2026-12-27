# Messages and calls (2026-12-27)

Every employee can message or call every colleague without knowing an e-mail address or a mobile number. No outside service:
the messages, the live line, the ringing and the calls all run on our own servers, on open-source software, with no fee.

## What people see

- The speech-bubble button in the top bar opens Messages: search by name or employee code, then write or call. A result shows
  name, employee code and manager, nothing else.
- One-to-one conversations, groups (up to 500), group calls, and "Add people" in any call. Whole departments, or everyone, are added at once by those who may create groups.
- Up to 300 in one call (`HUMIQ_CALL_SERVER_MAX`). From the 13th on, people enter muted; who started the call can mute everyone.
- A call rings with sound on every open HumIQ tab, with a browser notification once allowed. It rings for 40 seconds, then reads "missed".
- Moving between pages keeps the call. Voice only; no video, no attachments.

## Who may

| | |
|---|---|
| Message and call | Everyone with an active employee record and sign-in. No permission needed. Not pre-joiners, leavers, partners or platform operators (`ChatAccess`) |
| Create a group | `chat.create_group`. By default: account owner, HR admin, HR manager, HR executive, department head, manager. Administration → Roles gives it to others |
| Change a group | Its administrator |
| Read others' conversations | `chat.review`. By default: account owner. Administration → Roles gives it to others |
| Switch it all off | Feature `communication.chat` |

Only the members of a conversation read it, and administrators with `chat.review`. They choose a person and give a reason;
that opens the person's conversations for 30 minutes, read only (`ChatReview`). The audit trail keeps who looked, at whom, which
conversation and why, never the text. Messages tells everyone that administrators can do this: people should know before they write.

Messages are stored in our database as written
(not end-to-end encrypted). Chat records are left out of the audit trail on purpose: it would copy private messages into it.

## How it works

- `app/Domain/Chat`: `ChatDirectory` (search), `Conversations`, `Calls`, `ChatFeed` (what is new for one person), `ChatSignal`.
- The browser (`resources/js/chat.js`, `$store.chat`, kept across pages by `@persist`) asks `POST /chat/sync` "anything new?".
  A stamp per person in the cache makes the usual "no" cheap. The live line (Laravel Reverb) only says "ask now"; it carries no
  content, except a ring, which brings the caller's name along so that it sounds at once. Without it browsers ask every 1–8
  seconds, so everything still works, a few seconds later.
- A call runs through our own call server (LiveKit, open source, one program): each browser sends its voice once and receives the
  people speaking. HumIQ decides who may enter and signs a two-minute pass (`CallServer`); the server takes nobody without one.
  It includes the relay, and gives browsers only our own address (its default would be Google's). Sound is not recorded.
- Without the call server (`humiq.chat.media` empty, local development) browsers connect to each other: up to 12 people
  (`HUMIQ_CALL_MAX`), one network unless a coturn relay is set (`HUMIQ_CALL_RELAY_*`). HumIQ passes on what they need to find each
  other (`chat_call_signals`, deleted once received). Whoever joins offers to those already in, so two never offer at once.
- Above 25 people HumIQ tells only those a change concerns; presence, mute and speaking come from the call server. News for many
  people is spread over a moment, so 200 browsers do not ask in the same instant.
- A browser silent for 45 seconds is out of the call. `humiq:chat:tidy` (every minute) ends calls nobody is minding.
- Locks: the conversation row first, then the call row.

## Traps

- `routes/chat.php` is loaded by `bootstrap/app.php` outside the `web` group. Chat reads the session but must never write it
  (`ReadOnlySession`): it would overwrite what the open page has just saved. `withoutMiddleware('web')` instead would also drop
  that step (a subclass of the excluded `StartSession`) and the forgery check. `actingAs()` hides this in tests, so
  `ChatTest` checks the middleware the router really resolves.
- `ChatCallController::signal` passes on the payload from the raw request. The framework trims input, and a session description
  without its last line break is refused by the other browser: it rings, is answered, and stays silent.
- Reverb is not auto-discovered (`composer.json`): on a server whose cached settings are older than Reverb it would stop every
  command. `AppServiceProvider` registers it, and needs both of its providers.
- The relay refuses private addresses. Behind an address translation the call server has one itself: `deploy/calls-setup.sh`
  allows exactly that one.

Setting up the server: `docs/operations/chat-and-calls.md`. Tests: `tests/Feature/Chat`.
