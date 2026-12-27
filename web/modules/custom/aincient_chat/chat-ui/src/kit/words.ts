/** A machine name in words, for one that nobody gave a label:
 *  "nav_alignment" → "Nav alignment", "faq-list" → "Faq list". */
export function words(name: string): string {
  const text = name.replace(/[-_\s]+/g, " ").trim();
  return text ? text[0].toUpperCase() + text.slice(1) : name;
}

/** A tool, step or agent in words, without our modules' prefixes:
 *  "aincient_generate_alt_text" → "Generate alt text". */
export const toolName = (id: string): string => words(id.replace(/^aincient_\w+:/, "").replace(/^(aincient_flows_)?(aincient_)?/, "")) || id;
