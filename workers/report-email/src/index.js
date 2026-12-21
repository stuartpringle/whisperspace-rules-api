// Mail to reports@whisperspace.com (a Cloudflare Email Routing rule sends it here) becomes an
// emailed report in the Whisperspace moderation queue: the sender, subject and text are posted to
// rules-api (public/character-api/report-email.php) with the shared key. Attachments aren't sent.
// If rules-api can't take it, the email is refused, so the sender's mail server tells them.
// autoReplyOk tells rules-api whether a thank-you is safe to send back (canAutoReply).
import PostalMime from "postal-mime";

const TEXT_MAX = 20000;

/** Plain text from an HTML-only email: tags out, breaks kept, common entities decoded. */
export function htmlToText(html) {
  return html
    .replace(/<(script|style)[\s\S]*?<\/\1>/gi, "")
    .replace(/<br\s*\/?>|<\/(p|div|li|tr|h[1-6])>/gi, "\n")
    .replace(/<[^>]+>/g, "")
    .replace(/&nbsp;/g, " ").replace(/&lt;/g, "<").replace(/&gt;/g, ">").replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&amp;/g, "&")
    .replace(/\n{3,}/g, "\n\n")
    .trim();
}

/** A header's values (all of them, joined), case-insensitive, from postal-mime's parsed headers. */
const headerText = (parsed, name) => (parsed.headers ?? []).filter((h) => h.key?.toLowerCase() === name).map((h) => h.value).join(" ");

/**
 * True when a thank-you to the sender is safe: their own domain vouched for the mail (DMARC
 * passed, or a DKIM signature from the From domain passed, in the authentication results the
 * receiving server added), so the address isn't forged, and it isn't automated mail (auto-replies,
 * mailing lists, bulk, no-reply and bounce addresses), so replies can't loop or spam.
 */
export function canAutoReply(parsed, from) {
  const domain = (from.split("@")[1] ?? "").toLowerCase();
  const auth = `${headerText(parsed, "authentication-results")} ${headerText(parsed, "arc-authentication-results")}`.toLowerCase();
  const dkimFromDomain = [...auth.matchAll(/dkim=pass[^;]*?header\.(?:d|i)=@?([a-z0-9.-]+)/g)].some((m) => m[1] === domain || domain.endsWith(`.${m[1]}`));
  const authenticated = /\bdmarc=pass\b/.test(auth) || dkimFromDomain;
  const autoSubmitted = headerText(parsed, "auto-submitted").trim().toLowerCase();
  const automated = (autoSubmitted !== "" && autoSubmitted !== "no")
    || /\b(bulk|list|junk)\b/i.test(headerText(parsed, "precedence"))
    || headerText(parsed, "list-id") !== ""
    || /^(no-?reply|do-?not-?reply|mailer-daemon|postmaster|bounces?)([+.@-]|$)/i.test(from);
  return authenticated && !automated;
}

/** The report rules-api expects, from a parsed email and the envelope sender. */
export function reportFromEmail(parsed, envelopeFrom) {
  let text = (parsed.text || (parsed.html ? htmlToText(parsed.html) : "")).trim();
  const attachments = parsed.attachments?.length ?? 0;
  if (attachments) text += `\n\n(${attachments} attachment${attachments === 1 ? "" : "s"} not included.)`;
  const from = parsed.from?.address || envelopeFrom;
  return {
    from,
    fromName: parsed.from?.name || null,
    subject: parsed.subject || "",
    text: text.slice(0, TEXT_MAX),
    autoReplyOk: canAutoReply(parsed, from),
  };
}

export default {
  async email(message, env) {
    const parsed = await PostalMime.parse(message.raw);
    // What the receiving server said about the sender (no addresses), to check thank-yous can go out.
    const auth = `${headerText(parsed, "authentication-results")} ${headerText(parsed, "arc-authentication-results")}`;
    console.log(`auth results: ${["dmarc", "dkim", "spf"].map((k) => `${k}=${auth.match(new RegExp(`${k}=(\\w+)`, "i"))?.[1] ?? "none"}`).join(" ")}`);
    const res = await fetch(env.REPORT_ENDPOINT, {
      method: "POST",
      headers: { "Content-Type": "application/json", "X-WS-Inbound-Key": env.WS_REPORT_EMAIL_KEY },
      body: JSON.stringify(reportFromEmail(parsed, message.from)),
    });
    if (!res.ok) {
      console.log(`rules-api answered ${res.status}`);
      message.setReject(res.status >= 500 ? "Whisperspace couldn't take your report just now. Please try again later." : "Whisperspace couldn't read this report.");
    }
  },
};
