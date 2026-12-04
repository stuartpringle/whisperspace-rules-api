// Plain text of a rules table cell, shared by the data generators.
// A cell's paragraphs are its `text` plus any `paragraph` blocks (the parser
// keeps paragraphs that follow a list as blocks, in document order). Lists
// are not part of the plain text, matching the generators' historic input.
export function cellText(cell) {
  const parts = [];
  const text = String(cell?.text ?? "").trim();
  if (text) {
    parts.push(text);
  } else if (Array.isArray(cell?.spans) && cell.spans.length) {
    const fromSpans = cell.spans.map((s) => String(s?.text ?? "").trim()).join("").trim();
    if (fromSpans) parts.push(fromSpans);
  }
  for (const block of cell?.blocks ?? []) {
    if (block?.type === "paragraph") {
      const paragraph = String(block.text ?? "").trim();
      if (paragraph) parts.push(paragraph);
    }
  }
  return parts.join("\n");
}
