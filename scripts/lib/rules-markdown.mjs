// scripts/lib/rules-markdown.mjs
// Renders rules.json chapters (the parser's sections, blocks and spans) as Markdown. Shared by
// export-markdown.mjs (the rules-markdown repo) and export-srd.mjs (the SRD).
//
// ctx: { hrefFor(file, anchor) -> link target or "" (plain text), imageUrl(src) -> URL or "" (left out),
//        anchorFor?(section) -> the heading's anchor id (default: its slug) }

export const SAFE_SLUG_RE = /^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/;

// Escape characters that would otherwise turn plain rule text into Markdown/HTML syntax.
export function escapeInline(text) {
  return String(text ?? "")
    .replace(/\\/g, "\\\\")
    .replace(/([*_`\[\]<>])/g, "\\$1");
}

// Escape Markdown block syntax at the start of a line (headings, quotes, list markers).
function escapeLineStarts(text) {
  return text
    .split("\n")
    .map((line) => line.replace(/^(\s*)([#>+-]|\d+\.)(?=\s|$)/, "$1\\$2"))
    .join("\n");
}

// Parser links look like "combat.yaml#flanking": ctx.hrefFor(file, anchor) says where they point
// ("" leaves the words as plain text). Web links pass through.
function resolveHref(href, ctx) {
  const value = String(href || "").trim();
  if (!value) return "";
  if (/^https?:\/\//i.test(value)) return value;
  const [file, anchor = ""] = value.split("#");
  return ctx.hrefFor(file, anchor);
}

function wrapSpan(text, style, href) {
  const escaped = escapeInline(text);
  let out = escaped;
  if (style.includes("italic")) out = `*${out}*`;
  if (style.includes("bold")) out = `**${out}**`;
  if (href) out = `[${out}](${href})`;
  return out;
}

// Apply bold/italic/link spans. Spans are substrings of the text in order of appearance.
export function renderRichText(node, ctx) {
  const text = String(node?.text ?? "");
  const spans = Array.isArray(node?.spans) ? node.spans : [];
  let out = "";
  let cursor = 0;
  for (const span of spans) {
    const spanText = String(span?.text ?? "");
    if (!spanText) continue;
    const at = text.indexOf(spanText, cursor);
    if (at < 0) continue;
    const style = String(span.style || "");
    const href = style.includes("link") ? resolveHref(span.href, ctx) : "";
    if (!style.match(/bold|italic/) && !href) continue;
    out += escapeInline(text.slice(cursor, at));
    out += wrapSpan(spanText, style, href);
    cursor = at + spanText.length;
  }
  out += escapeInline(text.slice(cursor));
  return out.trim();
}

function renderList(block, ctx, indent = "") {
  return (block.items || [])
    .map((item, index) => {
      const marker = block.ordered ? `${index + 1}.` : "-";
      const continuation = `${indent}${" ".repeat(marker.length + 1)}`;
      const body = renderRichText(item, ctx).replace(/\n/g, `\n${continuation}`);
      return `${indent}${marker} ${body}`;
    })
    .join("\n");
}

function renderCellParts(cell, ctx) {
  const parts = [];
  const text = renderRichText(cell, ctx);
  if (text && text !== "-") parts.push(text);
  for (const block of cell?.blocks || []) {
    if (block.type === "list") {
      for (const item of block.items || []) parts.push(`• ${renderRichText(item, ctx)}`);
    } else if (block.type === "paragraph") {
      parts.push(renderRichText(block, ctx));
    } else if (block.type === "table") {
      parts.push(renderNestedTable(block, ctx));
    }
  }
  if (!parts.length && text === "-") parts.push("-");
  return parts.join("<br>").replace(/\n+/g, "<br>");
}

// A table inside a table cell: Markdown pipe tables can't nest, but GitHub renders
// inline HTML tables in a cell (cell text inside still uses Markdown emphasis).
function renderNestedTable(block, ctx) {
  const rows = (block.rows || []).map((row, rowIndex) => {
    const tag = rowIndex === 0 ? "th" : "td";
    return `<tr>${row.map((cell) => `<${tag}>${renderCellParts(cell, ctx)}</${tag}>`).join("")}</tr>`;
  });
  return rows.length ? `<table>${rows.join("")}</table>` : "";
}

function renderCell(cell, ctx) {
  return renderCellParts(cell, ctx).replace(/\|/g, "\\|");
}

export function renderTable(block, ctx) {
  const rows = (block.rows || []).map((row) => row.map((cell) => renderCell(cell, ctx)));
  if (!rows.length) return "";
  const width = Math.max(...rows.map((row) => row.length));
  const pad = (row) => [...row, ...Array(width - row.length).fill("")];
  const line = (row) => `| ${pad(row).join(" | ")} |`;
  const [header, ...body] = rows;
  return [line(header), `|${" --- |".repeat(width)}`, ...body.map(line)].join("\n");
}

export function renderBlock(block, ctx) {
  switch (block?.type) {
    case "paragraph":
      return escapeLineStarts(renderRichText(block, ctx));
    case "list":
      return renderList(block, ctx);
    case "table":
      return renderTable(block, ctx);
    case "image": {
      const src = String(block.src || "").replace(/^\/+/, "");
      if (!src) return "";
      const url = /^https?:\/\//i.test(src) ? src : ctx.imageUrl(src);
      return url ? `![${escapeInline(block.alt || "")}](${url})` : "";
    }
    default:
      return "";
  }
}

// Explicit anchors keep the parser's slugs (used by cross-chapter links) working on GitHub,
// whose own heading anchors are derived differently.
export function renderSection(section, depth, ctx, intro = "") {
  const parts = [];
  const level = Math.min(depth, 6);
  const id = ctx.anchorFor ? ctx.anchorFor(section) : section.slug;
  const anchor = SAFE_SLUG_RE.test(id || "") ? `<a id="${id}"></a>\n` : "";
  parts.push(`${anchor}${"#".repeat(level)} ${escapeInline(section.title || "Untitled")}`);
  if (intro) parts.push(intro);
  let previous = null;
  for (const block of section.content || []) {
    const rendered = renderBlock(block, ctx);
    if (!rendered) continue;
    // The parser emits nested list levels as consecutive list blocks; keep them in one
    // tight list instead of separating them with blank lines.
    if (previous?.type === "list" && block.type === "list" && previous.ordered === block.ordered) {
      parts[parts.length - 1] += `\n${rendered}`;
    } else {
      parts.push(rendered);
    }
    previous = block;
  }
  for (const child of section.sections || []) {
    parts.push(renderSection(child, depth + 1, ctx));
  }
  return parts.join("\n\n");
}
