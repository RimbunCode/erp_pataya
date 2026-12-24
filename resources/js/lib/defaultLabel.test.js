import { describe, expect, it } from "vitest";
import { defaultLabel, defaultLabelHtml } from "./defaultLabel";

const texts = {
  "core.default_label.log_terbaru": "Latest Logs",
  "core.default_label.ringkasan_core": "Core Overview",
  "core.default_label.sales_invoice_belum_lunas_ar": "Unpaid (AR)",
};
const t = (key) => texts[key] ?? key;

describe("defaultLabel", () => {
  it("menerjemahkan label bawaan, termasuk yang bertanda baca", () => {
    expect(defaultLabel(t, "Log Terbaru")).toBe("Latest Logs");
    expect(defaultLabel(t, "Sales Invoice Belum Lunas (AR)")).toBe(
      "Unpaid (AR)",
    );
  });

  it("label buatan pengguna dan nilai kosong tampil apa adanya", () => {
    expect(defaultLabel(t, "Target Tim Saya")).toBe("Target Tim Saya");
    expect(defaultLabel(t, null)).toBeNull();
    expect(defaultLabel(() => "", "Log Terbaru")).toBe("Log Terbaru");
  });

  it("judul section: hanya teksnya yang diganti", () => {
    expect(defaultLabelHtml(t, "<strong>Ringkasan Core</strong>")).toBe(
      "<strong>Core Overview</strong>",
    );
    expect(defaultLabelHtml(t, "<p>Judul <em>saya</em></p>")).toBe(
      "<p>Judul <em>saya</em></p>",
    );
    expect(defaultLabelHtml(t, undefined)).toBeUndefined();
  });
});
