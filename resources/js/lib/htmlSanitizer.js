import axios from "axios";
import { gooeyToast } from "@/lib/gooeyToast";

/**
 * Allowed HTML tags (whitelist) - matches backend HTMLSanitizerService
 */
const ALLOWED_TAGS = [
  "div",
  "span",
  "p",
  "h1",
  "h2",
  "h3",
  "h4",
  "h5",
  "h6",
  "table",
  "tr",
  "td",
  "th",
  "ul",
  "ol",
  "li",
  "a",
  "img",
  "strong",
  "em",
  "br",
];

/**
 * Allowed HTML attributes (whitelist) - matches backend HTMLSanitizerService
 */
const ALLOWED_ATTRIBUTES = [
  "class",
  "id",
  "style",
  "href",
  "src",
  "alt",
  "title",
];

/**
 * Dangerous tags that should be blocked - matches backend HTMLSanitizerService
 */
const DANGEROUS_TAGS = [
  "script",
  "iframe",
  "object",
  "embed",
  "form",
  "input",
  "button",
];

/**
 * Dangerous attribute patterns - matches backend HTMLSanitizerService
 */
const DANGEROUS_ATTRIBUTE_PATTERNS = [
  /^on\w+/i, // onclick, onerror, onload, etc.
  /javascript:/i, // javascript: protocol
];

/**
 * Validate URL for href and src attributes.
 * Matches backend isValidUrl() logic.
 * @param {string} url
 * @returns {boolean}
 */
function isValidUrl(url) {
  if (!url) {
    return true;
  }

  // Browser mengabaikan spasi dan karakter kontrol di dalam nama skema, jadi dibuang sebelum dicocokkan.
  // eslint-disable-next-line no-control-regex
  const compact = url.replace(/[\x00-\x20]+/g, "");

  // Berskema: hanya http, https, mailto, dan tel. Tanpa skema berarti URL relatif.
  const scheme = compact.match(/^([a-z][a-z0-9+.-]*):/i);

  return (
    !scheme ||
    ["http", "https", "mailto", "tel"].includes(scheme[1].toLowerCase())
  );
}

/**
 * Check if an attribute name matches any dangerous pattern.
 * @param {string} attrName
 * @returns {boolean}
 */
function isDangerousAttribute(attrName) {
  return DANGEROUS_ATTRIBUTE_PATTERNS.some((pattern) => pattern.test(attrName));
}

/**
 * Check if an attribute value matches any dangerous pattern.
 * @param {string} attrValue
 * @returns {boolean}
 */
function isDangerousAttributeValue(attrValue) {
  return DANGEROUS_ATTRIBUTE_PATTERNS.some((pattern) =>
    pattern.test(attrValue),
  );
}

/**
 * Client-side HTML sanitization matching backend HTMLSanitizerService rules.
 *
 * Uses a whitelist approach for tags and attributes, removes dangerous
 * event handlers and validates URLs in href/src attributes.
 * @param {string} html - Raw HTML content to sanitize
 * @param {{ tags?: string[], attributes?: string[] }} [rules] - tag dan atribut tambahan
 * @returns {{ sanitizedHTML: string, warnings: string[], removedTags: string[], removedAttributes: string[] }}
 */
export function sanitizeHTML(html, rules = {}) {
  const removedTags = [];
  const removedAttributes = [];
  const warnings = [];

  if (!html || !html.trim()) {
    return {
      sanitizedHTML: "",
      warnings: [],
      removedTags: [],
      removedAttributes: [],
    };
  }

  // Parse HTML using DOMParser
  const parser = new DOMParser();
  const doc = parser.parseFromString(`<div>${html}</div>`, "text/html");
  const wrapper = doc.body.firstChild;

  if (wrapper) {
    processNode(wrapper, removedTags, removedAttributes, {
      tags: [...ALLOWED_TAGS, ...(rules.tags ?? [])],
      attributes: [...ALLOWED_ATTRIBUTES, ...(rules.attributes ?? [])],
    });
  }

  // Serialisasi oleh browser: simpul teks tetap di-escape.
  const sanitizedHTML = wrapper?.innerHTML ?? "";

  // Generate warnings
  const uniqueRemovedTags = [...new Set(removedTags)];
  const uniqueRemovedAttributes = [...new Set(removedAttributes)];

  if (uniqueRemovedTags.length > 0) {
    warnings.push("Removed dangerous tags: " + uniqueRemovedTags.join(", "));
  }

  if (uniqueRemovedAttributes.length > 0) {
    warnings.push(
      "Removed dangerous attributes: " + uniqueRemovedAttributes.join(", "),
    );
  }

  return {
    sanitizedHTML,
    warnings,
    removedTags: uniqueRemovedTags,
    removedAttributes: uniqueRemovedAttributes,
  };
}

// Sama dengan `CommentHtmlSanitizer` di server.
const EDITOR_RULES = {
  tags: ["blockquote", "pre", "code", "s", "u", "hr"],
  attributes: ["start", "target", "rel"],
};
const COMMENT_CLASSES = ["mention", "tiptap-link"];
const COMMENT_STYLE = /^\s*text-align:\s*(left|center|right|justify)\s*;?\s*$/i;

/**
 * HTML komentar dan isi tiket: hanya tag dan atribut yang ditulis editor teks, sama dengan server.
 * Dipakai juga saat menampilkan isi lama.
 * @param {string} html
 * @returns {string}
 */
export function sanitizeCommentHTML(html) {
  const doc = new DOMParser().parseFromString(
    sanitizeHTML(html, EDITOR_RULES).sanitizedHTML,
    "text/html",
  );

  for (const element of doc.body.querySelectorAll("*")) {
    element.removeAttribute("id");

    const classes = [...element.classList].filter((name) =>
      COMMENT_CLASSES.includes(name),
    );
    if (classes.length > 0) {
      element.setAttribute("class", classes.join(" "));
    } else {
      element.removeAttribute("class");
    }

    const align = element.getAttribute("style")?.match(COMMENT_STYLE);
    if (align) {
      element.setAttribute("style", `text-align: ${align[1].toLowerCase()}`);
    } else {
      element.removeAttribute("style");
    }

    // Tautan hanya boleh membuka tab baru, dan tab itu tidak diberi akses ke halaman asal.
    const newTab =
      element.tagName === "A" && element.getAttribute("target") === "_blank";
    element.removeAttribute("target");
    element.removeAttribute("rel");
    if (newTab) {
      element.setAttribute("target", "_blank");
      element.setAttribute("rel", "noopener noreferrer");
    }
  }

  return doc.body.innerHTML;
}

/**
 * Process a DOM node and its children recursively.
 * Removes dangerous tags and attributes from the node tree.
 * @param {Node} node
 * @param {string[]} removedTags
 * @param {string[]} removedAttributes
 * @param {{ tags: string[], attributes: string[] }} allowed
 */
function processNode(node, removedTags, removedAttributes, allowed) {
  if (!node) {
    return;
  }

  if (node.nodeType === Node.ELEMENT_NODE) {
    const tagName = node.nodeName.toLowerCase();

    // Check if tag is dangerous or not allowed
    if (DANGEROUS_TAGS.includes(tagName) || !allowed.tags.includes(tagName)) {
      removedTags.push(tagName);
      node.parentNode?.removeChild(node);
      return;
    }

    // Process attributes
    if (node.hasAttributes()) {
      const attributesToRemove = [];

      for (const attribute of node.attributes) {
        const attrName = attribute.name.toLowerCase();
        const attrValue = attribute.value;

        // Check if attribute is allowed
        if (!allowed.attributes.includes(attrName)) {
          attributesToRemove.push(attrName);
          removedAttributes.push(attrName);
          continue;
        }

        // Check for dangerous attribute name patterns
        if (isDangerousAttribute(attrName)) {
          attributesToRemove.push(attrName);
          removedAttributes.push(attrName);
          continue;
        }

        // Check for dangerous attribute value patterns
        if (isDangerousAttributeValue(attrValue)) {
          attributesToRemove.push(attrName);
          removedAttributes.push(attrName);
          continue;
        }

        // Validate URLs in href and src attributes
        if (
          (attrName === "href" || attrName === "src") &&
          !isValidUrl(attrValue)
        ) {
          attributesToRemove.push(attrName);
          removedAttributes.push(attrName);
        }
      }

      // Remove dangerous attributes
      for (const attrName of attributesToRemove) {
        node.removeAttribute(attrName);
      }
    }
  }

  // Process child nodes (collect first to avoid mutation issues)
  if (node.hasChildNodes()) {
    const children = [...node.childNodes];
    for (const child of children) {
      processNode(child, removedTags, removedAttributes, allowed);
    }
  }
}

/**
 * Validate HTML by calling the backend `/api/html/sanitize` endpoint.
 *
 * This provides server-side validation to ensure the HTML is safe,
 * complementing the client-side sanitization.
 * @param {string} html - Raw HTML content to validate
 * @returns {Promise<{ sanitizedHTML: string, warnings: string[], removedTags: string[], removedAttributes: string[] }>}
 */
export async function sanitizeHTMLBackend(html) {
  if (!html || !html.trim()) {
    return {
      sanitizedHTML: "",
      warnings: [],
      removedTags: [],
      removedAttributes: [],
    };
  }

  try {
    const response = await axios.post("/api/html/sanitize", { html });

    return {
      sanitizedHTML: response.data.sanitizedHTML ?? "",
      warnings: response.data.warnings ?? [],
      removedTags: response.data.removedTags ?? [],
      removedAttributes: response.data.removedAttributes ?? [],
    };
  } catch (error) {
    gooeyToast.error("Gagal memuat data. Silakan coba lagi.");
    throw error;
  }
}
