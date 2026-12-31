import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { describe, expect, it } from "vitest";

const editorSource = readFileSync(
  resolve(process.cwd(), "resources/js/Pages/Core/PrintTemplate/Editor.jsx"),
  "utf8",
);

describe("blok dasar editor templat cetak", () => {
  it("tidak menawarkan blok yang ditolak saat simpan", () => {
    expect(editorSource).toContain('blocks: ["text", "link", "image"],');
  });
});
