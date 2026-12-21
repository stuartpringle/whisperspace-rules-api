# reports@whisperspace.com (Cloudflare Email Worker)

whisperspace.com's mail already runs through Cloudflare Email Routing. A routing rule sends
`reports@whisperspace.com` to this Worker, which posts the sender, subject and text to rules-api
(`POST /character-api/inbound/report-email`, `public/character-api/report-email.php`) with a shared
key. The email becomes an item in the moderation queue and gets the AI first look like any report.
Attachments are not sent on; the queue notes how many there were. If rules-api can't take the
email, the Worker refuses it, so the sender is told.

Setup (once, by Stuart):

    cd /hdd/sites/whisperspace/rules-api/workers/report-email
    npx wrangler login
    ./setup.sh

`setup.sh` creates `WS_REPORT_EMAIL_KEY` in rules-api's `.env` if it's missing, deploys the
Worker, gives it the same key as a secret (neither is printed), and lists the dashboard step: a
routing rule for the custom address `reports` with the action "Send to a Worker".

Test: `npm test` (the handler on a sample MIME message, with fetch stubbed).
Later changes: `npx wrangler deploy` from this folder.
