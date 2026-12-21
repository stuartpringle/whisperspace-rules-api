// Mail to reports@whisperspace.com (a Cloudflare Email Routing rule sends it here) becomes an
// emailed report in the Whisperspace moderation queue: the sender, subject and text are posted to
// rules-api (public/character-api/report-email.php) with the shared key. Attachments aren't sent.
// If rules-api can't take it, the email is refused, so the sender's mail server tells them.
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

/** The report rules-api expects, from a parsed email and the envelope sender. */
export function reportFromEmail(parsed, envelopeFrom) {
  let text = (parsed.text || (parsed.html ? htmlToText(parsed.html) : "")).trim();
  const attachments = parsed.attachments?.length ?? 0;
  if (attachments) text += `\n\n(${attachments} attachment${attachments === 1 ? "" : "s"} not included.)`;
  return {
    from: parsed.from?.address || envelopeFrom,
    fromName: parsed.from?.name || null,
    subject: parsed.subject || "",
    text: text.slice(0, TEXT_MAX),
  };
}

export default {
  async email(message, env) {
    const parsed = await PostalMime.parse(message.raw);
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
