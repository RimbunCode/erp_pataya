// Pasangan `OwnImageGuard` (PHP): gambar editor hanya dari alamat aplikasi sendiri. Server tetap penentu.
export function isOwnImageSrc(src, origin = window.location.origin) {
  if (src === null || src === undefined || src === "") return true;
  if (typeof src !== "string") return false;
  const value = src.trim();
  // eslint-disable-next-line no-control-regex
  if (/[\u0000-\u001f\u007f\\]/.test(value) || value.startsWith("//")) {
    return false;
  }
  if (!/^[a-z][a-z0-9+.-]*:/i.test(value)) return true;
  if (!/^https?:\/\//i.test(value)) return false;
  try {
    const url = new URL(value);
    return !url.username && !url.password && url.host === new URL(origin).host;
  } catch {
    return false;
  }
}

export function htmlHasForeignImage(html, origin) {
  if (!html) return false;
  const doc = new DOMParser().parseFromString(html, "text/html");
  return Array.from(doc.querySelectorAll("img")).some(
    (img) =>
      img.hasAttribute("srcset") ||
      !isOwnImageSrc(img.getAttribute("src"), origin),
  );
}

export function foreignImageCount(node) {
  let count = 0;
  node.descendants((child) => {
    if (child.type.name === "image" && !isOwnImageSrc(child.attrs.src)) {
      count += 1;
    }
  });
  return count;
}
