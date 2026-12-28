# Frontdesk

A Laravel hub that connects a GoHighLevel (GHL) AI receptionist to Slack. The
voice agent answers calls and books appointments in GHL; Frontdesk reports what
happened in Slack and lets staff act on it with slash commands.

The demo company is a fictional heating and air business, "Breeze Heating & Air".

## What it does

- Posts call summaries, new bookings and cancellations to Slack as they happen.
  Call summaries can go to a separate call-logs channel.
- Lists today's and upcoming appointments (next 14 days), each with a short code.
- Cancels an appointment by code, name or phone number.
- Starts an outbound AI call to a customer, optionally about a specific
  appointment (reschedule, cancel, or collect details).
- Refuses to start a call when the contact has Do Not Disturb on, has no phone
  number, or it is outside calling hours, and says why in Slack.
- Sends SMS and email through GHL.
- Keeps an idempotent log of events: redelivered webhooks and Slack commands do not run twice.

GHL stays the source of truth for contacts, calls and appointments. The app stores
one table, `events`, and keeps only a short summary of each call (no transcripts).

## Architecture

![Architecture](docs-img/architecture.png)


- Webhooks and slash commands are authenticated (shared secret and Slack request signature), validated, recorded, and handed to queued jobs so they respond within Slack's 3 second limit.
- Jobs that contact a customer (calls, SMS, cancellations) never retry. Only Slack notifications retry.
- `GhlClient` is an interface with a real implementation and an in-memory fake, selected by `GHL_DRIVER`.

## Tech stack

- PHP 8.4, Laravel 13
- SQLite, database-backed queue and cache
- GoHighLevel API v2 (Private Integration token), Slack slash commands and incoming webhooks
- Pest for tests

## Slack commands

Slack reserves `/call`, so the call command is registered as `/ava_call`.

| Command | Description |
|---|---|
| `/today` | Today's appointments. |
| `/upcoming` | Booked appointments for the next 14 days, soonest first, cancelled ones excluded. Each line has a short code: the last 4 characters of the GHL appointment ID (6 if two collide). |
| `/cancel A7K2` | Cancel the appointment with that code. |
| `/cancel Maria Lopez` | Search the next 14 days by name or phone. One match is cancelled; several are listed with codes. |
| `/ava_call Maria Lopez \| confirm your AC tune-up` | Outbound AI call. The reason after `\|` is optional. |
| `/ava_call A7K2 reschedule` | Call about an appointment. Purpose is `reschedule`, `cancel` or `details`, optionally followed by extra text that is appended to the reason. |
| `/text Maria Lopez: message` | Send an SMS. |

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan serve
php artisan queue:work      # separate terminal
```

Slack and GHL must reach the app over public HTTPS (a tunnel such as ngrok or
cloudflared works locally).

Environment keys (see `.env.example`; values are secrets and are never committed):

```
GHL_DRIVER                  # fake or real
GHL_PRIVATE_TOKEN
GHL_LOCATION_ID
GHL_CALENDAR_ID
GHL_OUTBOUND_WORKFLOW_ID
GHL_WEBHOOK_SECRET
GHL_TIMEZONE
SLACK_WEBHOOK_URL
SLACK_CALL_LOGS_WEBHOOK_URL # optional
SLACK_SIGNING_SECRET
SLACK_ALLOWED_USER_IDS
```

With `GHL_DRIVER=fake` the app runs against sample data and needs no GHL account.

GHL side:

1. Create a Private Integration with scopes `contacts.readonly`, `contacts.write`, `conversations/message.write`, `calendars/events.readonly`, `calendars/events.write`, `locations/customFields.readonly`.
2. Create a contact custom field named `Call Reason`, and have the outbound workflow's voice agent read it.
3. Add a Custom Webhook action to the workflows for call ended, appointment booked and appointment cancelled. Each POSTs JSON to `/webhooks/ghl` with the header `X-Webhook-Secret`.

Slack side: create an app with the slash commands above, all pointing to `/slack/commands`, and an incoming webhook for the channel.

## Running tests

```bash
php artisan test
```

Tests use an in-memory database and fake all HTTP. They never contact GHL or Slack.

## Notes

- SMS to US numbers needs an approved A2P 10DLC campaign. Until then, texting is not available; email works.
- Outbound calls are limited to 8 AM to 8 PM in `GHL_TIMEZONE`, and GHL allows one call per number per day. "Call started" means GHL accepted the request.
- A queued `/text` job holds its message in the `jobs` table until it runs. Do not `queue:retry` a failed call or SMS job without checking GHL first, since it could contact the customer twice.
