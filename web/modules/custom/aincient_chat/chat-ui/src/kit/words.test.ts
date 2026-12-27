import { expect, it } from "vitest";
import { toolName, words } from "./words";

it.each([
  ["social_proof", "Social proof"],
  ["faq-list", "Faq list"],
  ["article--teaser", "Article teaser"],
  ["", ""],
])("%j in words is %j", (name, text) => expect(words(name)).toBe(text));

it.each([
  ["aincient_generate_alt_text", "Generate alt text"],
  ["aincient_flows_aincient_publish_page", "Publish page"],
  ["aincient_media:pick_image", "Pick image"],
  ["search", "Search"],
])("the tool %j is %j", (id, text) => expect(toolName(id)).toBe(text));
