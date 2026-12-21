# reports@whisperspace.com (Cloudflare Email Worker)

whisperspace.com's mail already runs through Cloudflare Email Routing. A routing rule sends
`reports@whisperspace.com` to this Worker, which posts the sender, subject and text to rules-api
(`POST /character-api/inbound/report-email`, `public/character-api/report-email.php`) with a shared
key. The email becomes an item in the moderation queue and gets the AI first look like any report.
Attachments are not sent on; the queue notes how many there were. If rules-api can't take the
email, the Worker refuses it, so the sender is told.

Setup and later changes (cf CLI, signed in with `cf auth login`; Node 22 via `.tool-versions`):

    cd /hdd/sites/whisperspace/rules-api/workers/report-email
    ./setup.sh

`setup.sh` creates `WS_REPORT_EMAIL_KEY` in rules-api's `.env` if it's missing, deploys the
Worker (`cf deploy`, configured by `cloudflare.config.ts`) with the same key as its secret from a
private temporary file (never printed), and adds the Email Routing rule for the custom address
`reports@whisperspace.com` with the action "Send to a Worker" if it isn't there. It is safe to
run again. Wrangler stays a dev dependency only because `cf deploy` uses it to bundle.

Test: `npm test` (the handler on a sample MIME message, with fetch stubbed).
