import { describe, expect, it } from "vitest";
import { isOwnImageSrc } from "./imageSource";

const origin = "https://erp.test";

describe("isOwnImageSrc", () => {
  it.each(["", null, "/files/abc/preview", "gambar.png", `${origin}/a.png`])(
    "menerima %s",
    (src) => expect(isOwnImageSrc(src, origin)).toBe(true),
  );

  it.each([
    "https://luar.test/a.png",
    "//luar.test/a.png",
    "\\\\luar.test/a.png",
    "/\\luar.test/a.png",
    "data:image/png;base64,AA",
    "https://erp.test.luar.test/a.png",
    "https://erp.test@luar.test/a.png",
    "https:/\n/luar.test",
    "javascript:alert(1)",
    42,
  ])("menolak %s", (src) => expect(isOwnImageSrc(src, origin)).toBe(false));
});
