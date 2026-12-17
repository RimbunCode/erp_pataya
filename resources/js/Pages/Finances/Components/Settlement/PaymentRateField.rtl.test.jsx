import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";

import { RateTrail } from "./PaymentRateField";

// Jejak kurs: tipe dan sumber diterjemahkan lewat kunci modul Kurs; nilai tak
// dikenal tampil apa adanya. `t` ditiru di sini; keberadaan kunci lang id/en dijaga
// RateTrailLangKeysTest (PHPUnit).

const translations = {
  "finances.paymentAllocation.ui.rate.source_options.manual_input":
    "Input manual",
  "finances.exchangeRate.columns.rate_type.options.transaction": "Transaksi",
  "finances.exchangeRate.columns.source.options.manual": "Manual",
};
const t = (key) => translations[key] ?? key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t }),
}));

const rate = (overrides = {}) => ({
  exchange_rate: "15800.00000000",
  exchange_rate_type: "transaction",
  exchange_rate_date: "2026-12-17",
  exchange_rate_source: "manual_input",
  ...overrides,
});

describe("RateTrail", () => {
  it("menerjemahkan tipe dan sumber kurs", () => {
    render(<RateTrail rate={rate()} />);

    expect(screen.getByText("Transaksi")).toBeInTheDocument();
    expect(screen.getByText("Input manual")).toBeInTheDocument();
    expect(screen.queryByText("manual_input")).not.toBeInTheDocument();
  });

  it("memakai kunci sumber kurs master untuk sumber manual", () => {
    render(<RateTrail rate={rate({ exchange_rate_source: "manual" })} />);

    expect(screen.getByText("Manual")).toBeInTheDocument();
  });

  it("menampilkan nilai tak dikenal apa adanya tanpa galat", () => {
    render(
      <RateTrail
        rate={rate({
          exchange_rate_type: "tipe_baru",
          exchange_rate_source: "sumber_baru",
        })}
      />,
    );

    expect(screen.getByText("tipe_baru")).toBeInTheDocument();
    expect(screen.getByText("sumber_baru")).toBeInTheDocument();
  });

  it("tidak merender apa pun tanpa sumber kurs", () => {
    const { container } = render(
      <RateTrail rate={rate({ exchange_rate_source: null })} />,
    );

    expect(container).toBeEmptyDOMElement();
  });
});
