import { describe, it, expect } from "vitest";
import { sanitizeCommentHTML, sanitizeHTML } from "./htmlSanitizer";

describe("sanitizeHTML", () => {
  it("return kosong untuk input kosong/whitespace", () => {
    expect(sanitizeHTML("")).toEqual({
      sanitizedHTML: "",
      warnings: [],
      removedTags: [],
      removedAttributes: [],
    });
    expect(sanitizeHTML("   ")).toEqual({
      sanitizedHTML: "",
      warnings: [],
      removedTags: [],
      removedAttributes: [],
    });
  });

  it("meloloskan tag & atribut yang di-whitelist tanpa perubahan", () => {
    const result = sanitizeHTML('<p class="text">Hello</p>');
    expect(result.sanitizedHTML).toBe('<p class="text">Hello</p>');
    expect(result.removedTags).toEqual([]);
    expect(result.removedAttributes).toEqual([]);
  });

  it("menghapus tag berbahaya (script)", () => {
    const result = sanitizeHTML("<p>Hi</p><script>alert(1)</script>");
    expect(result.sanitizedHTML).not.toContain("<script>");
    expect(result.removedTags).toContain("script");
    expect(result.warnings.some((w) => w.includes("script"))).toBe(true);
  });

  it("menghapus tag yang tidak ada di whitelist (mis. iframe)", () => {
    const result = sanitizeHTML('<iframe src="evil.com"></iframe>');
    expect(result.sanitizedHTML).not.toContain("<iframe");
    expect(result.removedTags).toContain("iframe");
  });

  it("menghapus atribut event handler (onclick dkk)", () => {
    const result = sanitizeHTML('<p onclick="alert(1)">Hi</p>');
    expect(result.sanitizedHTML).not.toContain("onclick");
    expect(result.removedAttributes).toContain("onclick");
  });

  it("menghapus atribut yang tidak di-whitelist", () => {
    const result = sanitizeHTML('<p data-evil="x">Hi</p>');
    expect(result.sanitizedHTML).not.toContain("data-evil");
    expect(result.removedAttributes).toContain("data-evil");
  });

  it("menolak href dengan javascript: protocol", () => {
    const result = sanitizeHTML('<a href="javascript:alert(1)">click</a>');
    expect(result.sanitizedHTML).not.toContain("javascript:");
    expect(result.removedAttributes).toContain("href");
  });

  it("menolak src dengan data:...script", () => {
    const result = sanitizeHTML('<img src="data:text/html;base64,script">');
    expect(result.removedAttributes).toContain("src");
  });

  it("meloloskan href relatif dan http(s)/mailto/tel yang aman", () => {
    const relative = sanitizeHTML('<a href="/path">link</a>');
    expect(relative.sanitizedHTML).toContain('href="/path"');

    const https = sanitizeHTML('<a href="https://example.com">link</a>');
    expect(https.sanitizedHTML).toContain('href="https://example.com"');

    const mailto = sanitizeHTML('<a href="mailto:a@b.com">mail</a>');
    expect(mailto.sanitizedHTML).toContain('href="mailto:a@b.com"');
  });

  it("memproses nested children secara rekursif", () => {
    const result = sanitizeHTML(
      '<div><p>ok</p><script>bad()</script><span onclick="x()">text</span></div>',
    );
    expect(result.sanitizedHTML).not.toContain("<script>");
    expect(result.sanitizedHTML).not.toContain("onclick");
    expect(result.sanitizedHTML).toContain("<p>ok</p>");
    expect(result.sanitizedHTML).toContain("text");
  });

  it("mengumpulkan removedTags/removedAttributes tanpa duplikat", () => {
    const result = sanitizeHTML("<script>a</script><script>b</script>");
    expect(result.removedTags).toEqual(["script"]);
  });
});

describe("sanitizeHTML: keluaran", () => {
  it("teks ber-entitas tetap teks", () => {
    expect(sanitizeHTML("&lt;b&gt;x&lt;/b&gt;").sanitizedHTML).toBe(
      "&lt;b&gt;x&lt;/b&gt;",
    );
  });

  it("alamat diperiksa tanpa spasi dan karakter kontrol", () => {
    const result = sanitizeHTML('<a href="ft&#9;p://contoh.test">x</a>');
    expect(result.removedAttributes).toContain("href");
  });
});

describe("sanitizeHTML: skema alamat", () => {
  it.each([
    "data:image/png;base64,AAAA",
    "web+contoh://x",
    "a-b.c:x",
    "file:///x",
  ])("membuang href berskema %s", (url) => {
    expect(sanitizeHTML(`<a href="${url}">x</a>`).removedAttributes).toContain(
      "href",
    );
  });

  it.each(["HTTPS://contoh.test", "tel:123", "halaman?a=b:c", "#bagian"])(
    "mempertahankan href %s",
    (url) => {
      expect(sanitizeHTML(`<a href="${url}">x</a>`).removedAttributes).toEqual(
        [],
      );
    },
  );
});

describe("sanitizeCommentHTML", () => {
  it("tautan tab baru dipertahankan tanpa akses ke halaman asal", () => {
    expect(
      sanitizeCommentHTML(
        '<a href="/a" target="_blank" rel="opener">a</a><a href="/b" target="top">b</a>',
      ),
    ).toBe(
      '<a href="/a" target="_blank" rel="noopener noreferrer">a</a><a href="/b">b</a>',
    );
  });

  it("hanya mempertahankan atribut editor komentar", () => {
    const html = sanitizeCommentHTML(
      '<p id="a" style="text-align: center">x</p><a href="/y" class="tiptap-link fixed" style="position:fixed">z</a><span class="mention">@a</span>',
    );

    expect(html).toBe(
      '<p style="text-align: center">x</p><a href="/y" class="tiptap-link">z</a><span class="mention">@a</span>',
    );
  });

  it("tidak membuang format editor teks", () => {
    const html =
      '<blockquote><p><u>a</u><s>b</s></p></blockquote><pre><code>c</code></pre><hr><ol start="3"><li><p>d</p></li></ol>';

    expect(sanitizeCommentHTML(html)).toBe(html);
  });
});
